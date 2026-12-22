<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Exceptions\CheckoutRejected;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\Sales\InvoiceItem;
use App\Services\BatchService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * A workspace that allows negative stock may sell a product that has no lot
 * at all at the branch (never received there). It goes on sale at its
 * supplier prices' Selling Price; the first sale opens a lot at that price with
 * nothing in it and takes it below zero. See App\Services\NegativeStockLots.
 *
 * The kettle sells at 250 from Alpha, whose Max. Cashier Discount on it is 20,
 * so its Cashier Discount Limit is 230.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $this->branch = testBranch();
    $this->actingAs(spCashier($this->branch, 'pos.access', 'pos.checkout', 'pos.line_discount', 'pos.edit_price'));
    spOpenShift($this->branch);

    $this->alpha = nslSupplier('Alpha Traders');
    $this->product = nslProduct();
    nslPrice($this->product, $this->alpha, 250, 20);

    // Discount limits only hold where the Cost Price is calculated.
    setTenantSettings(['inventory_cost_price_mode' => 'calculated', 'pos_allow_negative_stock' => true]);
});

function nslSupplier(string $name): Supplier
{
    return Supplier::create(['name' => $name, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
}

/** A product with nothing on file at any branch: no lot, no stock. */
function nslProduct(bool $batchTracked = false): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'NSL'], ['name' => 'Never received', 'is_active' => true]);

    return Product::create([
        'name' => 'Kettle '.uniqid(),
        'sku' => 'NSL-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
        'is_batch_tracked' => $batchTracked,
    ]);
}

function nslPrice(Product $product, Supplier $supplier, float $salePrice, ?float $maxDiscount = 0): ProductSupplier
{
    return ProductSupplier::create([
        'product_id' => $product->id,
        'supplier_id' => $supplier->id,
        'sale_price' => $salePrice,
        'max_discount' => $maxDiscount,
    ]);
}

/** Sells the product with no lot on the line, as the terminal sends it. */
function nslSell(Product $product, float $qty = 1, float $price = 250, array $line = []): array
{
    return spPos()->completeCheckout(spPayload([spLine($product, $qty, $price, $line)], cash: $qty * $price));
}

/** @return array<string, mixed>|null */
function nslCard(Product $product): ?array
{
    return collect(posProducts())->firstWhere('id', $product->id);
}

it('offers a product with no lot at its supplier price only while negative stock is allowed', function (): void {
    setTenantSettings(['pos_allow_negative_stock' => false]);
    expect(nslCard($this->product))->toMatchArray(['lot_count' => 0, 'front_lot' => null, 'price_min' => null]);

    setTenantSettings(['pos_allow_negative_stock' => true]);
    $card = nslCard($this->product);

    expect($card)->toMatchArray(['lot_count' => 1, 'price_min' => 250.0, 'price_max' => 250.0])
        ->and($card['front_lot'])->toMatchArray([
            'id' => null,
            'is_new' => true,
            'sale_price' => 250.0,
            'limit_price' => 230.0,
            'max_discount' => 20.0,
            'available_quantity' => 0.0,
        ]);
    // Looking is not selling: nothing is opened until a sale is.
    expect(StockBatch::where('product_id', $this->product->id)->exists())->toBeFalse();
});

it('sells a non-batch product with no lot into negative stock at its supplier price', function (): void {
    $result = nslSell($this->product, qty: 2);

    expect($result['ok'])->toBeTrue();

    $lot = StockBatch::where('product_id', $this->product->id)->sole();
    expect((float) $lot->available_quantity)->toBe(-2.0)
        ->and((float) $lot->received_quantity)->toBe(0.0)
        ->and((float) $lot->sale_price)->toBe(250.0)
        ->and((float) $lot->discount_limit_price)->toBe(230.0)
        ->and($lot->batch_cost)->toBeNull()
        ->and($lot->grn_id)->toBeNull()
        ->and((int) $lot->branch_id)->toBe($this->branch->id)
        ->and($lot->notes)->toContain('negative stock');
    expect((float) BranchStock::where('product_id', $this->product->id)->value('quantity'))->toBe(-2.0);

    $item = InvoiceItem::where('product_id', $this->product->id)->sole();
    expect((float) $item->unit_price)->toBe(250.0)
        ->and((int) $item->stock_batch_id)->toBe($lot->id);
});

it('sells a batch-tracked product with no lot into negative stock', function (): void {
    $product = nslProduct(batchTracked: true);
    nslPrice($product, $this->alpha, 90, 5);

    expect(nslCard($product)['front_lot'])->toMatchArray(['id' => null, 'is_new' => true, 'sale_price' => 90.0]);

    $result = nslSell($product, qty: 3, price: 90);

    expect($result['ok'])->toBeTrue();
    $lot = StockBatch::where('product_id', $product->id)->sole();
    expect((float) $lot->available_quantity)->toBe(-3.0)
        ->and((float) $lot->sale_price)->toBe(90.0);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(-3.0);
});

it('keeps selling from the lot the first sale opened', function (): void {
    expect(nslSell($this->product)['ok'])->toBeTrue();
    expect(nslSell($this->product, qty: 2)['ok'])->toBeTrue();

    $lot = StockBatch::where('product_id', $this->product->id)->sole();
    expect((float) $lot->available_quantity)->toBe(-3.0);
    expect((float) BranchStock::where('product_id', $this->product->id)->value('quantity'))->toBe(-3.0);

    // From now on the terminal shows the real lot.
    expect(nslCard($this->product)['front_lot'])->toMatchArray(['id' => $lot->id])
        ->and(nslCard($this->product)['front_lot'])->not->toHaveKey('is_new');
});

it('refuses a product with no lot while negative stock is not allowed', function (): void {
    setTenantSettings(['pos_allow_negative_stock' => false]);

    expect(nslSell($this->product)['ok'])->toBeFalse();
    expect(StockBatch::where('product_id', $this->product->id)->exists())->toBeFalse()
        ->and(BranchStock::where('product_id', $this->product->id)->exists())->toBeFalse();
});

it('refuses a product with no lot and no Selling Price in its supplier prices', function (): void {
    $product = nslProduct();
    nslPrice($product, $this->alpha, 0, 0);

    expect(nslCard($product)['front_lot'])->toBeNull();
    expect(nslSell($product)['ok'])->toBeFalse();
    expect(StockBatch::where('product_id', $product->id)->exists())->toBeFalse();
});

it('never opens a lot beside one an operator has parked', function (): void {
    StockBatch::create([
        'branch_id' => $this->branch->id,
        'product_id' => $this->product->id,
        'internal_batch_number' => 'NSL-PARKED-'.uniqid(),
        'received_quantity' => 0,
        'available_quantity' => 0,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 250,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE),
    ]);

    expect(nslCard($this->product)['front_lot'])->toBeNull();
    expect(nslSell($this->product)['ok'])->toBeFalse();
    expect(StockBatch::where('product_id', $this->product->id)->count())->toBe(1);
});

it('prices from the product\'s supplier price as it now stands', function (): void {
    ProductSupplier::where('product_id', $this->product->id)->sole()->update(['sale_price' => 260]);

    expect(nslCard($this->product)['front_lot']['sale_price'])->toBe(260.0);
    expect(nslSell($this->product, price: 260)['ok'])->toBeTrue();
    expect((float) StockBatch::where('product_id', $this->product->id)->sole()->sale_price)->toBe(260.0);
});

it('fills the opened lot of a non-batch product back up on its next receipt', function (): void {
    expect(nslSell($this->product, qty: 3)['ok'])->toBeTrue();
    $opened = StockBatch::where('product_id', $this->product->id)->sole();

    $received = app(BatchService::class)->upsertUnifiedFromGrn([
        'branch_id' => $this->branch->id,
        'product_id' => $this->product->id,
        'received_quantity' => 10,
        'batch_cost' => 180,
        'sale_price' => 270,
        'grn_item_id' => null,
        'grn_id' => null,
    ]);

    expect($received->id)->toBe($opened->id)
        ->and((float) $received->available_quantity)->toBe(7.0)
        ->and((float) $received->sale_price)->toBe(270.0);
});

it('saves a price edit to the lot the sale opens', function (): void {
    $result = nslSell($this->product, price: 240, line: ['price_override' => true]);

    expect($result['ok'])->toBeTrue();
    expect((float) StockBatch::where('product_id', $this->product->id)->sole()->sale_price)->toBe(240.0);
    expect((float) InvoiceItem::where('product_id', $this->product->id)->sole()->unit_price)->toBe(240.0);
});

it('holds a price edit to the opened lot\'s Cashier Discount Limit', function (): void {
    $result = nslSell($this->product, price: 200, line: ['price_override' => true]);

    expect($result)->toMatchArray(['ok' => false, 'reason' => CheckoutRejected::DISCOUNT_LIMIT, 'needs_code' => true]);
    // The refused sale opened nothing.
    expect(StockBatch::where('product_id', $this->product->id)->exists())->toBeFalse();
});

it('checks a discount code against a product with no lot without opening one', function (): void {
    $line = spLine($this->product, 1, 250, ['discount_type' => 'fixed', 'discount_value' => 40]);

    $result = spPos()->authorizeDiscount('0000', spPayload([$line], cash: 210));

    // 210 is below the limit of 230, so a code is needed, and this one is wrong.
    expect($result)->toMatchArray(['ok' => false, 'needs_code' => true]);
    expect(StockBatch::where('product_id', $this->product->id)->exists())->toBeFalse();
});

/** Puts a lot on file at the branch, with as much stock as asked. */
function nslLot(Product $product, ?float $salePrice, float $available, string $status = Status::BATCH_ACTIVE): StockBatch
{
    BranchStock::updateOrCreate(
        ['branch_id' => test()->branch->id, 'product_id' => $product->id],
        ['quantity' => $available],
    );

    return StockBatch::create([
        'branch_id' => test()->branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'NSL-'.uniqid(),
        'received_quantity' => max(0, $available),
        'available_quantity' => $available,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $salePrice,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, $status),
    ]);
}

it('shows the price of a product it may not sell, without offering a lot', function (bool $batchTracked, ?float $available): void {
    setTenantSettings(['pos_allow_negative_stock' => false]);
    $product = nslProduct($batchTracked);
    nslPrice($product, $this->alpha, 90);

    // With a lot on file its own price is the one shown, as while it had stock.
    if ($available !== null) {
        nslLot($product, 95, $available);
    }

    expect(nslCard($product))->toMatchArray([
        'list_price' => $available === null ? 90.0 : 95.0,
        'lot_count' => 0,
        'front_lot' => null,
        'price_min' => null,
    ]);
    expect(nslSell($product, price: 95)['ok'])->toBeFalse();
})->with([
    'never received' => [false, null],
    'never received, batch-tracked' => [true, null],
    'sold out' => [false, 0.0],
    'below zero' => [false, -4.0],
    'below zero, batch-tracked' => [true, -4.0],
]);

it('finds the price of a sold-out product by its barcode', function (): void {
    setTenantSettings(['pos_allow_negative_stock' => false]);
    $this->product->update(['barcode' => '4790000000017']);
    nslLot($this->product, 255, -1);

    expect(spPos()->lookupBarcode('4790000000017', $this->branch->id)['product'])
        ->toMatchArray(['id' => $this->product->id, 'list_price' => 255.0, 'lot_count' => 0]);
});

it('shows the price of the last active lot before a newer parked one', function (): void {
    setTenantSettings(['pos_allow_negative_stock' => false]);
    nslLot($this->product, 255, 0);
    nslLot($this->product, 300, 0, Status::BATCH_INACTIVE);

    expect(nslCard($this->product)['list_price'])->toBe(255.0);
});

it('sends no list price for a product that has a price to sell at', function (): void {
    nslLot($this->product, 255, 5);

    expect(nslCard($this->product))->toMatchArray(['price_min' => 255.0, 'list_price' => null]);
});

it('sells a product below zero at the price of its lot while negative stock is allowed', function (): void {
    nslLot($this->product, 255, -2);

    expect(nslCard($this->product))->toMatchArray(['price_min' => 255.0, 'lot_count' => 1]);
    expect(nslSell($this->product, price: 255)['ok'])->toBeTrue();
});

it('sells a product with no supplier at its own default Selling Price', function (): void {
    $product = nslProduct();
    $product->forceFill(['default_selling_price' => 120, 'max_discount' => 10, 'max_discount_type' => 'percentage'])->saveQuietly();
    expect(ProductSupplier::where('product_id', $product->id)->exists())->toBeFalse();

    expect(nslCard($product)['front_lot'])->toMatchArray(['is_new' => true, 'sale_price' => 120.0, 'limit_price' => 108.0]);
    expect(nslSell($product, price: 120)['ok'])->toBeTrue();
    expect((float) StockBatch::where('product_id', $product->id)->sole()->sale_price)->toBe(120.0);
});

it('shows what a product with no stock last cost', function (): void {
    // As VISVAM's VX200 is loaded: prices on the item master, no lot.
    $this->product->forceFill(['default_supplier_price' => 33.5])->saveQuietly();
    expect(nslCard($this->product)['front_lot']['cost_price'])->toBe(33.5);

    // Below zero, on the lot its first sale opened, which has no cost of its own.
    expect(nslSell($this->product)['ok'])->toBeTrue();
    expect(nslCard($this->product))->toMatchArray(['quantity' => -1.0])
        ->and(nslCard($this->product)['front_lot']['cost_price'])->toBe(33.5);

    // Not for sale at all: the cost is still there to look up.
    setTenantSettings(['pos_allow_negative_stock' => false]);
    expect(nslCard($this->product))->toMatchArray(['front_lot' => null, 'list_cost' => 33.5]);

    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    expect(nslCard($this->product)['list_cost'])->toBeNull();
});

it('takes the last cost from the last lot before the item master, and from the supplier row without either', function (): void {
    ProductSupplier::where('product_id', $this->product->id)->sole()->forceFill(['supplier_price' => 30])->saveQuietly();
    expect(nslCard($this->product)['front_lot']['cost_price'])->toBe(30.0);

    nslLot($this->product, 250, -2)->forceFill(['batch_cost' => 41])->saveQuietly();
    expect(nslCard($this->product)['front_lot']['cost_price'])->toBe(41.0);
});

it('keeps the cost of stock on hand unknown when nobody recorded it', function (bool $batchTracked): void {
    $product = nslProduct($batchTracked);
    $product->forceFill(['default_supplier_price' => 33.5])->saveQuietly();
    nslLot($product, 250, 5);

    expect(nslCard($product)['front_lot']['cost_price'])->toBeNull();
})->with(['one pool' => false, 'batch-tracked' => true]);

it('gives a batch-tracked lot below zero its last cost, on the card and in the lot list', function (): void {
    $product = nslProduct(batchTracked: true);
    $product->forceFill(['default_supplier_price' => 33.5])->saveQuietly();
    nslLot($product, 250, -2);

    expect(nslCard($product)['front_lot']['cost_price'])->toBe(33.5)
        ->and(spPos()->productLots($product->id, $this->branch->id)[0]['lots'][0]['cost_price'])->toBe(33.5);
});
