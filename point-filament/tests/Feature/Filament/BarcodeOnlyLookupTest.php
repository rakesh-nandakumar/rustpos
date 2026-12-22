<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\SalesOrderResource\Pages\CreateSalesOrder;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\SalesOrderCatalog;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The barcode-only lookup: one product resolved by its exact barcode, without
 * loading, scanning or serialising the catalogue.
 *
 * The point of these tests is the COST CURVE. `products` is uniquely indexed
 * on (tenant_id, barcode), so a lookup is an index seek whose query count and
 * row count do not move as the catalogue grows — which is exactly what the
 * full-catalogue payload cannot promise. A lookup that quietly started
 * building the whole catalogue again would still return the right product, so
 * correctness alone would not catch the regression; the query budget does.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function barcodeBranch(): Branch
{
    return Branch::create(['name' => 'Barcode Branch', 'is_active' => true]);
}

/** A product with a barcode and one priced, sellable lot at the branch. */
function barcodeProduct(Branch $branch, string $name, ?string $barcode, float $price = 100): Product
{
    static $seq = 0;
    $seq++;

    $main = MainCategory::firstOrCreate(['sort_code' => 'BC'], ['name' => 'Barcode', 'is_active' => true]);

    $product = Product::create([
        'name' => $name,
        'sku' => 'BC-'.$seq,
        'barcode' => $barcode,
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => false,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 10, unitCost: 50,
    );

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BC-B-'.$seq,
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $price,
        'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return $product;
}

function barcodeUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...$permissions);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

it('finds a product by its exact barcode', function (): void {
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Decoy One', '1111111111111');
    $wanted = barcodeProduct($branch, 'Lemon Puff 200g', '4791034017015', 250);
    barcodeProduct($branch, 'Decoy Two', '2222222222222');

    $hit = app(SalesOrderCatalog::class)->findByBarcode($branch->id, '4791034017015');

    expect($hit)->not->toBeNull();
    expect($hit['id'])->toBe($wanted->id);
    expect($hit['name'])->toBe('Lemon Puff 200g');
    expect($hit['price_min'])->toBe(250.0);
    expect($hit['lots'][0]['available'])->toBe(10.0);
});

it('returns the same card the full catalogue would have produced', function (): void {
    // The browser folds this row straight into the catalogue it already holds
    // and renders it with the ordinary card code, so any drift between the two
    // shapes shows up as a broken card rather than an error.
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Other', '9999999999999');
    barcodeProduct($branch, 'Wanted', '4791034017015', 250);

    $catalog = app(SalesOrderCatalog::class);

    $fromFull = collect($catalog->forBranch($branch->id))->firstWhere('barcode', '4791034017015');
    $fromLookup = $catalog->findByBarcode($branch->id, '4791034017015');

    expect($fromLookup)->toBe($fromFull);
});

it('returns null for an unknown barcode, a blank code or no branch', function (): void {
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Only Product', '4791034017015');

    $catalog = app(SalesOrderCatalog::class);

    expect($catalog->findByBarcode($branch->id, 'no-such-code'))->toBeNull();
    expect($catalog->findByBarcode($branch->id, '  '))->toBeNull();
    expect($catalog->findByBarcode(null, '4791034017015'))->toBeNull();
});

it('never matches a SKU — a barcode lookup means a barcode', function (): void {
    $branch = barcodeBranch();
    $product = barcodeProduct($branch, 'Sku Only', null);

    expect($product->sku)->not->toBeNull();
    expect(app(SalesOrderCatalog::class)->findByBarcode($branch->id, $product->sku))->toBeNull();
});

it('skips an inactive product, exactly as the catalogue does', function (): void {
    $branch = barcodeBranch();
    $product = barcodeProduct($branch, 'Discontinued', '4791034017015');
    $product->update(['is_active' => false]);

    expect(app(SalesOrderCatalog::class)->findByBarcode($branch->id, '4791034017015'))->toBeNull();
});

it('costs the same number of queries however large the catalogue is', function (): void {
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Target', '4791034017015');

    $catalog = app(SalesOrderCatalog::class);

    $countQueries = function (callable $work): int {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $work();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    // Warm first: VatSettings memoises its tenant_settings read, so the very
    // first lookup in a request costs one query more than every later one.
    // That is a caching detail, not the cost curve under test.
    $catalog->findByBarcode($branch->id, '4791034017015');

    $small = $countQueries(fn () => app(SalesOrderCatalog::class)->findByBarcode($branch->id, '4791034017015'));

    for ($i = 0; $i < 60; $i++) {
        barcodeProduct($branch, 'Filler '.$i, '8'.str_pad((string) $i, 12, '0', STR_PAD_LEFT));
    }

    $large = $countQueries(fn () => app(SalesOrderCatalog::class)->findByBarcode($branch->id, '4791034017015'));

    // Fixed cost: the product seek plus the handful of tiny lookup tables.
    // Nothing here may scale with the number of products.
    expect($large)->toBe($small);
    expect($large)->toBeLessThanOrEqual(8);

    // And it still resolves the one product, not the 61 now in the catalogue.
    $hit = $catalog->findByBarcode($branch->id, '4791034017015');
    expect($hit['name'])->toBe('Target');
});

it('exposes the lookup to the sales order terminal, gated on the module permission', function (): void {
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Scanned Item', '4791034017015', 175);

    $user = barcodeUser($branch, 'isms_sales_orders.access', 'isms_sales_orders.create');
    $this->actingAs($user);

    $result = Livewire::test(CreateSalesOrder::class)
        ->call('lookupBarcode', '4791034017015', $branch->id)
        ->effects['returns'][0] ?? null;

    expect($result['ok'])->toBeTrue();
    expect($result['product']['name'])->toBe('Scanned Item');
    // Loose compare: the Livewire round-trip serialises 175.0 to JSON, which
    // comes back as an int.
    expect($result['product']['price_min'])->toEqual(175.0);
});

it('tells the sales order terminal when no branch is chosen', function (): void {
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Scanned Item', '4791034017015');

    $this->actingAs(barcodeUser($branch, 'isms_sales_orders.access', 'isms_sales_orders.create'));

    $result = Livewire::test(CreateSalesOrder::class)
        ->call('lookupBarcode', '4791034017015', null)
        ->effects['returns'][0] ?? null;

    expect($result['ok'])->toBeFalse();
    expect($result['product'])->toBeNull();
    expect($result['message'])->toContain('branch');
});

it('keeps an unpermitted user off the sales order terminal entirely', function (): void {
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Scanned Item', '4791034017015');

    $this->actingAs(barcodeUser($branch, 'dashboard.access'));

    // Filament refuses the page mount before any of its methods are
    // reachable, and answers 404 rather than 403 so an unpermitted user is
    // not told the page exists.
    Livewire::test(CreateSalesOrder::class)
        ->call('lookupBarcode', '4791034017015', $branch->id)
        ->assertStatus(404);
});

it('refuses the lookup itself without the module permission', function (): void {
    // The guard inside the method, tested on its own: page-level authorization
    // already keeps this user off the terminal, so this is the backstop for a
    // hand-crafted Livewire call that skips the page entirely.
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Scanned Item', '4791034017015');

    $this->actingAs(barcodeUser($branch, 'dashboard.access'));

    expect(fn () => (new CreateSalesOrder)->lookupBarcode('4791034017015', $branch->id))
        ->toThrow(HttpException::class);
});

it('exposes the lookup to the POS terminal, gated on pos.access', function (): void {
    $branch = barcodeBranch();
    barcodeProduct($branch, 'Till Item', '4791034017015', 320);

    $this->actingAs(barcodeUser($branch, 'pos.access', 'pos.checkout'));

    $result = Livewire::test(Pos::class)
        ->call('lookupBarcode', '4791034017015', $branch->id)
        ->effects['returns'][0] ?? null;

    expect($result['ok'])->toBeTrue();
    expect($result['product']['name'])->toBe('Till Item');
    expect($result['product']['front_lot'])->not->toBeNull();
    expect($result['product']['front_lot']['sale_price'])->toEqual(320.0);
});

it('returns no product for a blank code rather than the whole catalogue', function (): void {
    // A guard worth having a test for: the builder takes an optional barcode,
    // and passing an empty one through would quietly mean "no filter".
    $branch = barcodeBranch();
    barcodeProduct($branch, 'One', '1111111111111');
    barcodeProduct($branch, 'Two', '2222222222222');

    $this->actingAs(barcodeUser($branch, 'pos.access'));

    $result = Livewire::test(Pos::class)
        ->call('lookupBarcode', '   ', $branch->id)
        ->effects['returns'][0] ?? null;

    expect($result['ok'])->toBeTrue();
    expect($result['product'])->toBeNull();
});
