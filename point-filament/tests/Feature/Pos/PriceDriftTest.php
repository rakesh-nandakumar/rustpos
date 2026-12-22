<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Exceptions\CheckoutRejected;
use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\Status;
use App\Models\Promotions\Deal;
use App\Models\Sales\HeldSale;
use App\Models\Sales\Invoice;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * The till prices a cart from what it read when its page loaded; the server
 * sells at the lot price and the deals of the moment. Where the two differ the
 * sale is refused as a price change that brings the current prices with it, so
 * the till can put its bill right, and never as an "overpayment".
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $this->branch = testBranch();
    $this->actingAs(spCashier($this->branch, 'pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount', 'pos.edit_price'));
    $this->shift = spOpenShift($this->branch);
});

function pdDeal(Product $product, float $percent): Deal
{
    $deal = Deal::create([
        'name' => 'Christmas',
        'discount_type_id' => DiscountType::where('code', DiscountType::PERCENTAGE)->value('id'),
        'discount_value' => $percent,
        'is_active' => true,
    ]);
    $deal->products()->attach($product->id);

    return $deal;
}

function pdLot(Branch $branch, Product $product, float $price, string $createdAt): StockBatch
{
    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-PD-'.uniqid(),
        'received_quantity' => 5, 'available_quantity' => 5, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
        'sale_price' => $price, 'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::whereKey($lot->id)->update(['created_at' => $createdAt]);

    return $lot;
}

it('refuses a sale at an old price as a price change, with the current one', function (): void {
    $product = spStockedProduct($this->branch, price: 100);
    $line = spLine($product, qty: 2, price: 100);
    StockBatch::where('product_id', $product->id)->update(['sale_price' => 90]);

    $result = spPos()->completeCheckout(spPayload([$line], cash: 200), null, 200);

    expect($result)->toMatchArray(['ok' => false, 'reason' => CheckoutRejected::PRICE_CHANGED])
        ->and($result['errors'][0])->not->toContain('Overpayment')
        ->and($result['prices']['lines'][0])->toMatchArray(['product_id' => $product->id, 'price' => 90.0, 'deal' => null, 'batch_id' => $line['batch_id']])
        ->and(Invoice::count())->toBe(0);

    $again = spPos()->completeCheckout(spPayload([['price' => 90] + $line], cash: 180), null, 180);

    expect($again['ok'])->toBeTrue()->and((float) Invoice::sole()->balance)->toBe(0.0);
});

it('sends the deal the till did not know about', function (): void {
    $product = spStockedProduct($this->branch, price: 100);
    $deal = pdDeal($product, 25);

    $result = spPos()->completeCheckout(spPayload([spLine($product, qty: 2, price: 100)], cash: 200), null, 200);

    expect($result['reason'])->toBe(CheckoutRejected::PRICE_CHANGED)
        ->and($result['prices']['lines'][0]['price'])->toBe(100.0)
        ->and($result['prices']['lines'][0]['deal'])->toMatchArray(['id' => $deal->id, 'discount_type' => 'percentage', 'discount_value' => 25.0]);
});

it('refuses a sale the till priced too low instead of leaving the customer owing', function (): void {
    $product = spStockedProduct($this->branch, price: 100);
    $line = spLine($product, price: 100);
    StockBatch::where('product_id', $product->id)->update(['sale_price' => 120]);

    $result = spPos()->completeCheckout(spPayload([$line], cash: 100), null, 100);

    expect($result['reason'])->toBe(CheckoutRejected::PRICE_CHANGED)
        ->and($result['prices']['lines'][0]['price'])->toBe(120.0);
});

it('books a price edit on one line and tells the till about the other line it moves', function (): void {
    $product = spStockedProduct($this->branch, price: 100);
    $edited = spLine($product, price: 80, overrides: ['price_override' => true]);
    $other = spLine($product, price: 100);

    $result = spPos()->completeCheckout(spPayload([$edited, $other], cash: 180), null, 180);

    expect($result['reason'])->toBe(CheckoutRejected::PRICE_CHANGED)
        ->and(array_column($result['prices']['lines'], 'price'))->toBe([80.0, 80.0])
        // Refused, so the edit itself was not saved either.
        ->and((float) StockBatch::where('product_id', $product->id)->value('sale_price'))->toBe(100.0);

    expect(spPos()->completeCheckout(spPayload([$edited, ['price' => 80] + $other], cash: 160), null, 160)['ok'])->toBeTrue();
});

it('sells a pooled product at the price the till shows when its lots were made in the same second', function (): void {
    $product = spStockedProduct($this->branch, price: 100);
    $product->update(['is_batch_tracked' => false]);
    $at = now()->toDateTimeString();
    StockBatch::where('product_id', $product->id)->update(['created_at' => $at]);
    pdLot($this->branch, $product, 130, $at);

    $branchId = $this->branch->id;
    $front = (fn (): array => $this->sellableLotsByProduct([$product->id], $branchId))
        ->call(spPos())[$product->id]['front'];
    $shown = $front['sale_price'];

    $result = spPos()->completeCheckout(spPayload([spLine($product, price: $shown, overrides: ['batch_id' => $front['id']])], cash: $shown), null, $shown);

    expect($shown)->toBe(130.0)->and($result['ok'])->toBeTrue();
});

it('brings a held sale back at the current price, but keeps a price the cashier typed', function (): void {
    $product = spStockedProduct($this->branch, price: 100);
    $typed = spStockedProduct($this->branch, price: 50);
    $pos = spPos();
    expect($pos->holdSale(spPayload([
        spLine($product, price: 100),
        spLine($typed, price: 45, overrides: ['price_override' => true]),
    ], cash: 0.01))['ok'])->toBeTrue();

    StockBatch::where('product_id', $product->id)->update(['sale_price' => 90]);
    StockBatch::where('product_id', $typed->id)->update(['sale_price' => 60]);

    $items = $pos->resumeSale(HeldSale::sole()->id)['payload']['items'];

    expect(array_column($items, 'unit_price'))->toBe([90.0, 45.0]);
});

it('sells at a price typed for this sale only and leaves the batch price alone', function (): void {
    $product = spStockedProduct($this->branch, price: 100);
    $line = spLine($product, price: 80, overrides: ['price_override' => true, 'price_sale_only' => true]);

    $result = spPos()->completeCheckout(spPayload([$line], cash: 80), null, 80);

    expect($result['ok'])->toBeTrue()
        ->and((float) Invoice::sole()->net_total)->toBe(80.0)
        ->and((float) StockBatch::where('product_id', $product->id)->value('sale_price'))->toBe(100.0);
});

it('still saves a price edit to the batch when it is not for this sale only', function (): void {
    $product = spStockedProduct($this->branch, price: 100);
    $line = spLine($product, price: 80, overrides: ['price_override' => true]);

    expect(spPos()->completeCheckout(spPayload([$line], cash: 80), null, 80)['ok'])->toBeTrue()
        ->and((float) StockBatch::where('product_id', $product->id)->value('sale_price'))->toBe(80.0);
});
