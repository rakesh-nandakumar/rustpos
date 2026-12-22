<?php

use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\GrnResource\Pages\EditGrn;
use App\Filament\Resources\GrnResource\Pages\ViewGrn;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\AuditLog;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Catalog\ProductUnit;
use App\Models\Department;
use App\Models\Inventory\Grn;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\StockMovement;
use App\Services\CostBreakdown;
use App\Services\CurrentContext;
use App\Services\DiscountLimits;
use App\Services\GrnDiscountCalculator;
use App\Services\GrnService;
use App\Services\LotPricingService;
use App\Services\PriceSettings;
use App\Services\PurchaseOrderService;
use App\Services\SupplierPricing;
use App\Services\SupplierProducts;
use App\Support\Pricing\PriceLevels;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Supplier price lists, the calculated Cost Price (with free goods spread last)
 * and the price levels a receipt gives its stock.
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    // Entered costs are the default; everything here is calculated costs.
    setTenantSettings(['inventory_cost_price_mode' => 'calculated']);
    $this->department = Department::create(['name' => 'Pricing dept', 'is_active' => true]);
    $this->category = MainCategory::create(['name' => 'Pricing', 'sort_code' => 'SPR', 'department_id' => $this->department->id, 'is_active' => true]);
    $this->product = Product::create([
        'name' => 'Listed product', 'sku' => 'LISTED-1', 'main_category_id' => $this->category->id, 'department_id' => $this->department->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true, 'markup_percentage' => 20, 'is_active' => true,
    ]);
    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    $this->alpha = Supplier::create(['name' => 'Alpha Traders', 'status_id' => $active]);
    $this->beta = Supplier::create(['name' => 'Beta Imports', 'status_id' => $active]);
});

/** @param  array<string, mixed>  $line */
function pricedReceipt($test, array $line = [], array $header = []): Grn
{
    $grn = app(GrnService::class)->create(array_merge(['branch_id' => $test->branch->id], $header), [array_merge([
        'product_id' => $test->product->id, 'quantity' => 10, 'unit_cost' => 100, 'sale_price' => 150,
    ], $line)]);

    return app(GrnService::class)->confirm($grn, auth()->id())->fresh('items');
}

// ── The product's supplier and its prices ──────────────────────────────────

it('saves the product\'s one supplier without a price list on the form, and keeps its prices with the supplier', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->assertDontSee('Supplier prices')
        ->assertFormFieldDoesNotExist('supplier_prices')
        ->fillForm(['supplier_id' => $this->alpha->id])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($this->product->fresh()->supplier_id)->toBe($this->alpha->id)->and(ProductSupplier::count())->toBe(0);

    // Entered on the supplier's Products tab (or by a GRN); saving the product keeps them.
    app(SupplierPricing::class)->sync($this->product->fresh(), ['supplier_price' => '100.50', 'sale_price' => '150', 'max_discount' => '15', 'max_discount_type' => 'fixed']);
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();
    $row = $this->product->supplierPrice()->sole();
    expect($row->supplier_id)->toBe($this->alpha->id)
        ->and((float) $row->supplier_price)->toBe(100.5)
        ->and((float) $row->sale_price)->toBe(150.0)
        ->and((float) $row->max_discount)->toBe(15.0);
    expect(AuditLog::where('action', 'product.supplier_prices_updated')->count())->toBe(1);

    // Another supplier takes the prices along.
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['supplier_id' => $this->beta->id])
        ->call('save')
        ->assertHasNoFormErrors();
    expect(ProductSupplier::sole()->supplier_id)->toBe($this->beta->id)
        ->and((float) ProductSupplier::sole()->sale_price)->toBe(150.0);

    // No supplier, no supplier prices.
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['supplier_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($this->product->fresh()->supplier_id)->toBeNull()->and(ProductSupplier::count())->toBe(0);
});

it('works the cashier discount limit out from the selling price and the discount', function (): void {
    expect(SupplierPricing::cashierLimit(150, 15))->toBe(135.0)
        ->and(SupplierPricing::cashierLimit('150.00', '0'))->toBe(150.0)
        ->and(SupplierPricing::cashierLimit(99.99, 0.333))->toBe(99.66)
        ->and(SupplierPricing::cashierLimit(10, 50))->toBe(0.0)
        ->and(SupplierPricing::cashierLimit(150, 10, 'percentage'))->toBe(135.0)
        ->and(SupplierPricing::cashierLimit(99.99, 33.333, 'percentage'))->toBe(66.66)
        ->and(SupplierPricing::cashierLimit(150, null))->toBeNull()
        ->and(SupplierPricing::cashierLimit(null, 15))->toBeNull();
});

it('asks for the supplier on the product, not in its opening stock, and receives the opening stock from it', function (): void {
    Livewire::test(CreateProduct::class)
        ->assertFormFieldExists('supplier_id')
        ->assertFormFieldDoesNotExist('opening_stock.supplier_id')
        ->fillForm([
            'name' => 'New listed product', 'department_id' => $this->department->id, 'main_category_id' => $this->category->id,
            'base_unit_id' => UnitOfMeasure::first()->id, 'supplier_id' => $this->alpha->id,
            'add_opening_stock' => true,
            'opening_stock' => ['branch_id' => $this->branch->id, 'items' => [['quantity' => 3, 'unit_cost' => 70, 'sale_price' => 110]]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'New listed product')->firstOrFail();
    expect($product->supplier_id)->toBe($this->alpha->id)
        ->and($product->supplierPrice()->exists())->toBeFalse()
        ->and(Grn::sole()->supplier_id)->toBe($this->alpha->id);
});

it('requires a max. cashier discount with a selling price, and refuses bad amounts', function (array $row, string $message): void {
    $row += ['max_discount_type' => 'fixed'];

    expect(implode(' ', app(SupplierPricing::class)->errors($row)))->toContain($message);
})->with([
    'a selling price with no discount' => [['sale_price' => '100', 'max_discount' => ''], 'Enter the Max. Cashier Discount'],
    'a discount with no selling price' => [['supplier_price' => '80', 'max_discount' => '10'], 'Enter the Selling Price'],
    'a discount above the selling price' => [['sale_price' => '100', 'max_discount' => '100.01'], 'cannot be more than the Selling Price'],
    'negative' => [['supplier_price' => '-1'], 'Supplier Price must be a number'],
    'not a number' => [['sale_price' => 'abc', 'max_discount' => '5'], 'Selling Price must be a number'],
]);

it('never gives a product a supplier from another workspace', function (): void {
    $tenant = currentTestTenant();
    testTenant();
    $foreign = Supplier::create(['name' => 'Foreign supplier', 'status_id' => $this->alpha->status_id]);
    app(CurrentContext::class)->setTenant($tenant);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['supplier_id' => $foreign->id])
        ->call('save')
        ->assertHasFormErrors(['supplier_id']);
    expect($this->product->fresh()->supplier_id)->toBeNull();

    expect(app(SupplierProducts::class)->assign($foreign, [$this->product->id], true))->toMatchArray(['added' => 0, 'moved' => 0])
        ->and($this->product->fresh()->supplier_id)->toBeNull();
});

it('leaves the supplier and its prices alone for someone who may not see suppliers', function (): void {
    $this->product->update(['supplier_id' => $this->alpha->id]);
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'supplier_price' => 100]);
    $user = userWithPermissions('isms_products.access', 'isms_products.edit');
    $user->warehouses()->attach($this->branch);
    $this->actingAs($user);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->assertDontSee('Alpha Traders')
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($this->product->fresh()->name)->toBe('Renamed')
        ->and($this->product->fresh()->supplier_id)->toBe($this->alpha->id)
        ->and(ProductSupplier::sole()->supplier_price)->toBe('100.00');
});

it('keeps and hides the Supplier Price while the workspace hides purchase costs', function (): void {
    $this->product->update(['supplier_id' => $this->alpha->id]);
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'supplier_price' => 100, 'sale_price' => 140, 'max_discount' => 10]);
    setTenantSettings(['cost_tracking_mode' => 'disabled']);

    app(SupplierPricing::class)->sync($this->product, ['supplier_price' => 1, 'sale_price' => 160, 'max_discount' => 10]);
    expect((float) ProductSupplier::sole()->supplier_price)->toBe(100.0)->and((float) ProductSupplier::sole()->sale_price)->toBe(160.0);

    // Not even in what the Prices form is filled with: the browser never receives it.
    expect(app(SupplierPricing::class)->formState($this->product->fresh()))->toBe([
        'supplier_price' => null, 'sale_price' => 160.0, 'max_discount' => 10.0, 'max_discount_type' => 'fixed',
    ]);
    app(SupplierPricing::class)->sync($this->product, ['sale_price' => '165', 'max_discount' => '10', 'max_discount_type' => 'fixed']);
    expect((float) ProductSupplier::sole()->supplier_price)->toBe(100.0)->and((float) ProductSupplier::sole()->sale_price)->toBe(165.0);
    expect(app(SupplierPricing::class)->prefill([$this->product->id], $this->alpha->id, $this->branch->id)[$this->product->id])
        ->toMatchArray(['unit_cost' => null, 'sale_price' => 165.0, 'discount_limit_price' => 155.0]);
});

it('turns a cashier limit already entered into the discount it stood for, and drops the default supplier', function (): void {
    // The two columns as the earlier migrations left them.
    Schema::table('product_suppliers', fn (Blueprint $table) => $table->decimal('discount_limit_price', 12, 2)->nullable());
    Schema::table('products', fn (Blueprint $table) => $table->unsignedBigInteger('default_supplier_id')->nullable());
    $other = Product::create(['name' => 'Odd limit', 'sku' => 'LISTED-2', 'main_category_id' => $this->category->id, 'base_unit_id' => UnitOfMeasure::first()->id]);
    $third = Product::create(['name' => 'No limit', 'sku' => 'LISTED-3', 'main_category_id' => $this->category->id, 'base_unit_id' => UnitOfMeasure::first()->id]);
    $limited = ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'sale_price' => 150]);
    $unlimited = ProductSupplier::create(['product_id' => $third->id, 'supplier_id' => $this->beta->id, 'sale_price' => 150]);
    $above = ProductSupplier::create(['product_id' => $other->id, 'supplier_id' => $this->alpha->id, 'sale_price' => 100]);
    DB::table('product_suppliers')->where('id', $limited->id)->update(['discount_limit_price' => 135.5]);
    DB::table('product_suppliers')->where('id', $above->id)->update(['discount_limit_price' => 120]);

    (require database_path('migrations/2026_11_27_130000_supplier_prices_with_max_cashier_discount.php'))->up();

    expect((float) $limited->fresh()->max_discount)->toBe(14.5)
        ->and($unlimited->fresh()->max_discount)->toBeNull()
        ->and($above->fresh()->max_discount)->toBeNull()
        ->and(Schema::hasColumn('product_suppliers', 'discount_limit_price'))->toBeFalse()
        ->and(Schema::hasColumn('products', 'default_supplier_id'))->toBeFalse();
});

// ── Pre-filling a GRN ──────────────────────────────────────────────────────

it('pre-fills a GRN line from its supplier\'s prices, with the cashier limit their discount below the selling price', function (): void {
    $this->product->update(['supplier_id' => $this->alpha->id]);
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'supplier_price' => 100, 'sale_price' => 150, 'max_discount' => 15]);

    $page = Livewire::test(CreateGrn::class)->instance();
    $options = fn (?int $supplier): array => $page->grnProductOptions('', [$this->product->id], $this->branch->id, $supplier)[0];
    expect($options($this->alpha->id))->toMatchArray(['unit_cost' => 100.0, 'sale_price' => 150.0, 'discount_limit_price' => 135.0, 'max_discount' => 15.0, 'from_list' => true, 'markup_percentage' => 20.0]);
    expect($options($this->beta->id))->toMatchArray(['unit_cost' => null, 'sale_price' => null, 'max_discount' => null, 'from_list' => false]);
    expect($options(null))->toMatchArray(['unit_cost' => null, 'sale_price' => null, 'max_discount' => null, 'from_list' => false]);

    // The same on the server-side picker, and what is typed over it is what is saved.
    Livewire::test(CreateGrn::class)
        ->set('data.branch_id', $this->branch->id)
        ->set('data.supplier_id', $this->alpha->id)
        ->set('data.items', ['row' => ['product_id' => null, 'quantity' => 5]])
        ->set('data.items.row.product_id', $this->product->id)
        ->assertSet('data.items.row.unit_cost', 100.0)
        ->assertSet('data.items.row.sale_price', 150.0)
        ->assertSet('data.items.row.discount_limit_price', 135.0)
        ->set('data.items.row.unit_cost', 98)
        ->set('data.items.row.sale_price', 155)
        ->call('create')
        ->assertHasNoFormErrors();

    $item = Grn::sole()->items->sole();
    expect((float) $item->unit_cost)->toBe(98.0)->and((float) $item->sale_price)->toBe(155.0)->and((float) $item->discount_limit_price)->toBe(135.0);
    expect((float) ProductSupplier::where('supplier_id', $this->alpha->id)->sole()->supplier_price)->toBe(100.0);
});

it('refuses another supplier\'s product on a GRN, and takes products with no supplier from anyone', function (): void {
    $this->product->update(['supplier_id' => $this->alpha->id]);
    $free = Product::create(['name' => 'Anyone\'s', 'sku' => 'LISTED-FREE', 'main_category_id' => $this->category->id, 'department_id' => $this->department->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true]);

    expect(fn () => pricedReceipt($this, [], ['supplier_id' => $this->beta->id]))
        ->toThrow(ValidationException::class, '"Listed product" is bought from Alpha Traders, not Beta Imports.');
    expect(Grn::count())->toBe(0);

    pricedReceipt($this, [], ['supplier_id' => $this->alpha->id]);
    pricedReceipt($this, ['product_id' => $free->id], ['supplier_id' => $this->beta->id]);
    pricedReceipt($this, [], []);
    expect(Grn::count())->toBe(3);

    // A draft cannot be switched to another supplier with the product on it.
    $draft = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'supplier_id' => $this->alpha->id], [
        ['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 100, 'sale_price' => 150],
    ]);
    expect(fn () => app(GrnService::class)->updateDraft($draft, ['supplier_id' => $this->beta->id], [
        ['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 100, 'sale_price' => 150],
    ]))->toThrow(ValidationException::class, 'is bought from Alpha Traders');
});

it('falls back to what was last charged, never to a cost that discounts already lowered', function (): void {
    pricedReceipt($this, ['quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 120, 'sale_price' => 200, 'discount_limit_price' => 180], ['supplier_id' => $this->beta->id]);
    expect((float) StockBatch::sole()->batch_cost)->toBe(100.0);

    $prefill = fn (?int $supplier): array => app(SupplierPricing::class)->prefill([$this->product->id], $supplier, $this->branch->id)[$this->product->id];
    expect($prefill($this->alpha->id))->toMatchArray(['unit_cost' => 120.0, 'sale_price' => 200.0, 'discount_limit_price' => 180.0, 'max_discount' => null, 'from_list' => false]);

    // A confirmed receipt makes its prices the product's defaults, whoever it was from:
    // the next line starts at the newest one.
    pricedReceipt($this, ['unit_cost' => 70, 'sale_price' => 210], ['supplier_id' => $this->alpha->id]);
    pricedReceipt($this, ['unit_cost' => 130, 'sale_price' => 220], ['supplier_id' => $this->beta->id]);
    expect($prefill($this->alpha->id)['unit_cost'])->toBe(130.0)->and($prefill($this->beta->id)['unit_cost'])->toBe(130.0);

    // A Selling Price from the supplier brings its own limit with it, never the lot's.
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'sale_price' => 250, 'max_discount' => 20]);
    expect($prefill($this->alpha->id))->toMatchArray(['unit_cost' => 130.0, 'sale_price' => 250.0, 'discount_limit_price' => 230.0, 'max_discount' => 20.0, 'from_list' => true]);
});

it('uses the order price on a purchase order and the supplier\'s prices for the rest', function (): void {
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'supplier_price' => 100, 'sale_price' => 150, 'max_discount' => 15]);
    $po = app(PurchaseOrderService::class)->create(['supplier_id' => $this->alpha->id, 'branch_id' => $this->branch->id], [
        ['product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 95],
    ]);
    app(PurchaseOrderService::class)->confirm($po, auth()->id());

    Livewire::test(CreateGrn::class)
        ->set('data.branch_id', $this->branch->id)
        ->set('data.supplier_id', $this->alpha->id)
        ->set('data.purchase_order_id', $po->id)
        ->assertSet('data.items.0.unit_cost', 95.0)
        ->assertSet('data.items.0.sale_price', 150.0)
        ->assertSet('data.items.0.discount_limit_price', 135.0);
});

// ── The calculated Cost Price ──────────────────────────────────────────────

it('spreads free goods only after every unit, line and bill discount', function (): void {
    $result = app(GrnDiscountCalculator::class)->calculate([[
        'quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 100, 'discounts' => [
            ['type' => 'fixed', 'scope' => 'unit', 'value' => 10], ['type' => 'percentage', 'scope' => 'line', 'value' => 10],
        ],
    ]], [['type' => 'fixed', 'value' => 90]]);

    // 10 x 100 = 1000, -100, -90, -90 = 720 owed; over 12 received = 60.
    expect($result['header']['net_total'])->toBe(720.0);
    expect($result['items'][0])->toMatchArray(['net_total' => 720.0, 'calculated_unit_cost' => 60.0, 'effective_unit_cost' => 60.0, 'cost_total' => 720.0]);
});

it('keeps each item to its own free goods, or shares the whole bill, as the receipt says', function (string $method, array $costs, array $units): void {
    $result = app(GrnDiscountCalculator::class)->calculate([
        ['quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 100],
        ['quantity' => 5, 'unit_cost' => 200],
        ['quantity' => 4, 'free_quantity' => 4, 'unit_cost' => 50],
    ], [['type' => 'fixed', 'value' => 200]], $method);

    expect($result['header']['net_total'])->toBe(1800.0)->and($result['header']['free_goods_allocation'])->toBe($method);
    // What the supplier is owed for each line never depends on the method.
    expect(array_column($result['items'], 'net_total'))->toBe([900.0, 900.0, 0.0]);
    expect(array_column($result['items'], 'cost_total'))->toBe($costs)
        ->and(array_column($result['items'], 'effective_unit_cost'))->toBe($units);
    expect(round(array_sum($costs), 2))->toBe(1800.0);
})->with([
    'same item' => ['item', [900.0, 900.0, 0.0], [75.0, 180.0, 0.0]],
    // Weights 1200 : 1000 : 200 of the 1800 owed.
    'whole bill' => ['bill', [900.0, 750.0, 150.0], [75.0, 150.0, 37.5]],
]);

it('values stock at the shared cost and owes the supplier only the bill', function (): void {
    $other = Product::create(['name' => 'Free gift', 'sku' => 'GIFT-1', 'main_category_id' => $this->category->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true]);
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'supplier_id' => $this->alpha->id, 'free_goods_allocation' => 'bill'], [
        ['product_id' => $this->product->id, 'quantity' => 8, 'unit_cost' => 100, 'sale_price' => 150],
        ['product_id' => $other->id, 'quantity' => 2, 'free_quantity' => 2, 'unit_cost' => 100, 'sale_price' => 150],
    ]);
    app(GrnService::class)->confirm($grn, auth()->id());

    expect(StockBatch::orderBy('id')->pluck('batch_cost')->map(fn ($cost): float => (float) $cost)->all())->toBe([80.0, 80.0]);
    expect((float) $this->alpha->fresh()->outstanding_balance)->toBe(800.0);
    expect(StockMovement::orderBy('id')->pluck('unit_cost')->map(fn ($cost): float => (float) $cost)->all())->toBe([80.0, 80.0]);

    // Taken back at what it put in, not at what each line was billed.
    app(GrnService::class)->delete($grn, auth()->id());
    expect((float) $this->alpha->fresh()->outstanding_balance)->toBe(0.0);
    $reversal = MovementType::idOf(MovementType::GRN_REVERSAL);
    expect(StockMovement::where('movement_type_id', $reversal)->pluck('unit_cost')->map(fn ($cost): float => (float) $cost)->all())->toBe([80.0, 80.0]);
});

it('starts a receipt at the workspace choice and keeps the choice it was saved with', function (): void {
    setTenantSettings(['inventory_free_goods_allocation' => 'bill']);
    Livewire::test(CreateGrn::class)->assertFormSet(['free_goods_allocation' => 'bill'])->fillForm([
        'branch_id' => $this->branch->id,
        'items' => [
            ['product_id' => $this->product->id, 'quantity' => 10, 'free_quantity' => 2, 'unit_cost' => 100, 'sale_price' => 150],
        ],
    ])->call('create')->assertHasNoFormErrors();

    $grn = Grn::sole();
    expect($grn->free_goods_allocation)->toBe('bill');
    setTenantSettings(['inventory_free_goods_allocation' => 'item']);
    Livewire::test(EditGrn::class, ['record' => $grn->id])->assertFormSet(['free_goods_allocation' => 'bill'])->call('save')->assertHasNoFormErrors();
    app(GrnService::class)->confirm($grn->fresh(), auth()->id());
    expect($grn->fresh()->free_goods_allocation)->toBe('bill');
});

// ── No typed Cost Price ────────────────────────────────────────────────────

it('never takes a cost typed over the calculated one', function (): void {
    $item = pricedReceipt($this, ['cost_override' => 60])->items->sole();
    expect($item->cost_override)->toBeNull()->and((float) $item->stockBatch->batch_cost)->toBe(100.0);
    Livewire::test(CreateGrn::class)->assertFormFieldDoesNotExist('items.row.cost_override');
});

// ── Entered costs: everything as it was before ─────────────────────────────

it('shows the receipt screens as they were before when costs are entered', function (): void {
    Livewire::test(CreateGrn::class)->assertSee('Supplier Price')->assertSee('Min. Price')->assertSee('Cashier Limit')
        ->assertSee('Cashier Discount Limit')->assertSee('Free goods spread');

    setTenantSettings(['inventory_cost_price_mode' => PriceSettings::COST_ENTERED]);
    Livewire::test(CreateGrn::class)
        ->assertSee('Cost Price')->assertSee('Line Total')->assertSee('Price per charged unit, before supplier discounts')
        ->assertDontSee('Supplier Price')->assertDontSee('Min. Price')->assertDontSee('Cashier Limit')->assertDontSee('Cashier Discount Limit')
        ->assertDontSee('Free goods spread')
        ->assertFormSet(['free_goods_allocation' => 'item']);

    $grn = pricedReceipt($this, ['quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 120]);
    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee('Purchase cost and supplier discounts')->assertSee('Net cost per received unit')
        ->assertDontSee('How the Cost Price is calculated')->assertDontSee('Minimum Selling Price')->assertDontSee('Cashier Discount Limit');
});

it('fills a line in from the last lot, as before, when costs are entered', function (): void {
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'supplier_price' => 90, 'sale_price' => 170, 'max_discount' => 10]);
    pricedReceipt($this, ['quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 120, 'sale_price' => 200], ['supplier_id' => $this->beta->id]);
    setTenantSettings(['inventory_cost_price_mode' => PriceSettings::COST_ENTERED]);

    expect(app(SupplierPricing::class)->prefill([$this->product->id], $this->alpha->id, $this->branch->id)[$this->product->id])
        ->toBe(['unit_cost' => 100.0, 'sale_price' => 200.0, 'discount_limit_price' => null, 'max_discount' => null, 'max_discount_type' => null, 'min_sale_price' => null, 'from_list' => false]);
});

it('keeps free goods on their own item and gives no price levels when costs are entered', function (): void {
    setTenantSettings(['inventory_cost_price_mode' => PriceSettings::COST_ENTERED, 'inventory_free_goods_allocation' => 'bill']);
    expect(app(PriceSettings::class)->freeGoodsAllocation())->toBe('item');

    $grn = pricedReceipt($this, ['quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 120, 'discount_limit_price' => 140], ['free_goods_allocation' => 'bill']);
    $item = $grn->items->sole();

    expect($grn->free_goods_allocation)->toBe('item')
        ->and((float) $item->effective_unit_cost)->toBe(100.0)
        ->and($item->discount_limit_price)->toBeNull()->and($item->min_sale_price)->toBeNull()->and($item->markup_percentage)->toBeNull()
        ->and((float) $item->stockBatch->batch_cost)->toBe(100.0)->and($item->stockBatch->discount_limit_price)->toBeNull();

    // A limit above the price is not even looked at: it is not taken.
    expect(pricedReceipt($this, ['sale_price' => 150, 'discount_limit_price' => 999])->items->sole()->discount_limit_price)->toBeNull();
});

it('leaves supplier price lists and price levels off the product when costs are entered', function (): void {
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'supplier_price' => 90]);
    pricedReceipt($this, ['unit_cost' => 100, 'sale_price' => 150]);
    setTenantSettings(['inventory_cost_price_mode' => PriceSettings::COST_ENTERED]);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->assertDontSee('Supplier prices')->assertDontSee('aria-label="Selling Price"', false)->assertDontSee('Cashier Discount Limit')
        ->assertDontSee('Min. Selling Price')->assertDontSee('How the Cost Price is calculated')
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->product->fresh()->name)->toBe('Renamed')->and((float) ProductSupplier::sole()->supplier_price)->toBe(90.0);
});

it('turns the short-lived "can be changed" choice into calculated costs', function (): void {
    setTenantSettings(['inventory_cost_price_mode' => 'editable']);
    (require database_path('migrations/2026_11_26_000006_replace_editable_cost_price_mode.php'))->up();

    expect(currentTestTenant()->settingsRow()->value('inventory_cost_price_mode'))->toBe('calculated');
});

it('puts every business on entered costs, and starts new ones there', function (): void {
    (require database_path('migrations/2026_11_26_000007_default_to_entered_cost_price.php'))->up();
    expect(currentTestTenant()->settingsRow()->value('inventory_cost_price_mode'))->toBe('entered');

    testTenant();
    expect(app(PriceSettings::class)->costCalculated())->toBeFalse();
    expect(PriceSettings::costMode(null))->toBe('entered')->and(PriceSettings::costMode('editable'))->toBe('entered')
        ->and(PriceSettings::costMode('calculated'))->toBe('calculated');
});

// ── Price levels ───────────────────────────────────────────────────────────

it('orders the levels whatever was entered', function (array $in, ?float $limit, ?float $minimum): void {
    $levels = PriceLevels::resolve(...$in);
    expect($levels->limit)->toBe($limit)->and($levels->minimum)->toBe($minimum)->and($levels->governed())->toBe($limit !== null);
})->with([
    'half the room by default' => [[150, 100, 20, null, 50.0], 135.0, 120.0],
    'none of it' => [[150, 100, 20, null, 0.0], 150.0, 120.0],
    'all of it' => [[150, 100, 20, null, 100.0], 120.0, 120.0],
    'the entered limit' => [[150, 100, 20, 128, 50.0], 128.0, 120.0],
    'a limit below the minimum' => [[150, 100, 20, 90, 50.0], 120.0, 120.0],
    'a limit above the price' => [[150, 100, 20, 400, 50.0], 150.0, 120.0],
    'a price below cost + markup' => [[110, 100, 20, null, 50.0], 110.0, 110.0],
    // No markup set counts as 0%: the minimum is the cost.
    'no markup, no limit' => [[150, 100, null, null, 50.0], 125.0, 100.0],
    'a blank markup' => [[150, 100, '', null, 50.0], 125.0, 100.0],
    'no cost, no limit' => [[150, null, 20, null, 50.0], null, null],
    'no cost nor markup, no limit' => [[150, null, null, null, 50.0], null, null],
    'no markup, a limit' => [[150, 100, null, 140, 50.0], 140.0, 100.0],
    'no markup, a limit below the cost' => [[150, 100, null, 90, 50.0], 100.0, 100.0],
    'no cost nor markup, a limit' => [[150, null, null, 140, 50.0], 140.0, null],
    'zero markup is the cost' => [[150, 100, 0, null, 50.0], 125.0, 100.0],
]);

it('records the levels on the receipt and gives the lot its limit', function (): void {
    $item = pricedReceipt($this, ['quantity' => 12, 'free_quantity' => 2, 'discount_limit_price' => 130])->items->sole();

    // 1000 over 12 = 83.333333, + 20%.
    expect((float) $item->markup_percentage)->toBe(20.0)->and((float) $item->min_sale_price)->toBe(100.0)
        ->and((float) $item->discount_limit_price)->toBe(130.0)->and((float) $item->stockBatch->discount_limit_price)->toBe(130.0);
});

it('works the minimum out per base unit when the goods come in another unit', function (): void {
    $box = UnitOfMeasure::create(['code' => 'PRBOX', 'name' => 'Price box']);
    ProductUnit::create(['product_id' => $this->product->id, 'unit_id' => $box->id, 'conversion_factor' => 12]);
    $item = pricedReceipt($this, ['quantity' => 1, 'unit_id' => $box->id, 'unit_cost' => 120, 'sale_price' => 20])->items->sole();
    expect((float) $item->min_sale_price)->toBe(12.0)->and((float) $item->stockBatch->batch_cost)->toBe(10.0);
    expect(app(CostBreakdown::class)->forItem($item)['cost'])->toBe(10.0);
});

it('brings a new limit with each price of a unified pool, even none', function (): void {
    $this->product->update(['is_batch_tracked' => false]);
    pricedReceipt($this, ['discount_limit_price' => 130]);
    expect((float) StockBatch::sole()->discount_limit_price)->toBe(130.0);
    pricedReceipt($this, ['sale_price' => 180]);
    expect(StockBatch::sole()->discount_limit_price)->toBeNull()->and((float) StockBatch::sole()->sale_price)->toBe(180.0);
});

it('refuses a cashier limit above the selling price', function (): void {
    expect(fn () => pricedReceipt($this, ['discount_limit_price' => 150.01]))->toThrow(ValidationException::class, 'cannot be above the selling price');
    Livewire::test(CreateGrn::class)->fillForm([
        'branch_id' => $this->branch->id,
        'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 150, 'discount_limit_price' => 151]],
    ])->call('create')->assertHasFormErrors(['items']);
    expect(Grn::count())->toBe(0);
});

it('takes a minimum entered on the line, with no markup, and gives it to the lot', function (): void {
    $this->product->update(['markup_percentage' => null]);
    $item = pricedReceipt($this, ['min_sale_price' => 125, 'discount_limit_price' => 140])->items->sole();

    expect((float) $item->min_sale_price)->toBe(125.0)->and($item->min_sale_price_entered)->toBeTrue()
        ->and((float) $item->stockBatch->min_sale_price)->toBe(125.0);
    $levels = app(DiscountLimits::class)->forLot($item->stockBatch);
    expect($levels->minimum)->toBe(125.0)->and($levels->limit)->toBe(140.0);

    // No limit entered: the usual share of the room down to the entered minimum.
    $lot = pricedReceipt($this, ['min_sale_price' => 130])->items->sole()->stockBatch;
    expect(app(DiscountLimits::class)->forLot($lot)->limit)->toBe(140.0);
    expect(app(CostBreakdown::class)->forItem($lot->grnItem)['minimum_entered'])->toBeTrue();
});

it('lets an entered minimum stand in for cost + markup', function (): void {
    // Cost 100 + 20% would be 120: the entered 110 is the floor instead.
    $item = pricedReceipt($this, ['sale_price' => 115, 'min_sale_price' => 110])->items->sole();
    expect((float) $item->min_sale_price)->toBe(110.0)->and(app(DiscountLimits::class)->forLot($item->stockBatch)->minimum)->toBe(110.0);

    // Left blank, the line keeps cost + markup, and so does the lot.
    $item = pricedReceipt($this)->items->sole();
    expect((float) $item->min_sale_price)->toBe(120.0)->and($item->min_sale_price_entered)->toBeFalse()
        ->and($item->stockBatch->min_sale_price)->toBeNull();
});

it('refuses prices that are not in order: minimum, then cashier limit, then selling price', function (array $line, string $message): void {
    expect(fn () => pricedReceipt($this, $line))->toThrow(ValidationException::class, $message);
    expect(StockBatch::count())->toBe(0);
})->with([
    'an entered minimum above the selling price' => [['min_sale_price' => 151], 'the minimum selling price cannot be above the selling price'],
    'a limit below the entered minimum' => [['min_sale_price' => 130, 'discount_limit_price' => 125], 'the cashier discount limit cannot be below the minimum selling price'],
    'a selling price below cost + markup' => [['sale_price' => 110], 'the selling price of 110.00 is below the minimum selling price of 120.00 (Cost Price + 20% markup)'],
    'a limit below cost + markup' => [['discount_limit_price' => 115], 'the cashier discount limit of 115.00 is below the minimum selling price of 120.00'],
    'a minimum that is not a price' => [['min_sale_price' => -1], 'the minimum selling price must be a valid amount'],
]);

it('holds goods with no markup to their cost price, as 0% markup', function (): void {
    $this->product->update(['markup_percentage' => null]);

    expect(fn () => pricedReceipt($this, ['sale_price' => 99]))
        ->toThrow(ValidationException::class, 'the selling price of 99.00 is below the minimum selling price of 100.00 (the Cost Price: the product has no markup)');
    expect(StockBatch::count())->toBe(0);

    // At the cost, or with a lower minimum entered, it is accepted.
    $levels = app(DiscountLimits::class)->levels(150, 100, null, null);
    expect($levels->minimum)->toBe(100.0)->and($levels->limit)->toBe(125.0)
        ->and(PriceLevels::minimumPrice(80, null))->toBe(80.0)
        ->and(PriceLevels::minimumPrice(null, null))->toBeNull();
});

it('shows prices out of order on the receipt form, and saves an entered minimum to edit again', function (): void {
    $line = ['product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 150];
    Livewire::test(CreateGrn::class)->fillForm(['branch_id' => $this->branch->id, 'items' => [[...$line, 'sale_price' => 110]]])
        ->call('create')->assertHasFormErrors(['items']);
    Livewire::test(CreateGrn::class)->fillForm(['branch_id' => $this->branch->id, 'items' => [[...$line, 'min_sale_price' => 160]]])
        ->call('create')->assertHasFormErrors(['items']);
    expect(Grn::count())->toBe(0);

    Livewire::test(CreateGrn::class)->fillForm(['branch_id' => $this->branch->id, 'items' => [[...$line, 'min_sale_price' => 105]]])
        ->call('create')->assertHasNoFormErrors();
    $grn = Grn::sole();
    expect((float) $grn->items->sole()->min_sale_price)->toBe(105.0)->and($grn->items->sole()->min_sale_price_entered)->toBeTrue();
    $edit = Livewire::test(EditGrn::class, ['record' => $grn->id]);
    expect(collect($edit->get('data.items'))->first()['min_sale_price'])->toEqual(105.0);

    // A minimum worked out from the cost is not offered as one entered.
    $grn->items->sole()->update(['min_sale_price' => 120, 'min_sale_price_entered' => false]);
    expect(collect(Livewire::test(EditGrn::class, ['record' => $grn->id])->get('data.items'))->first()['min_sale_price'])->toBeNull();
});

it('edits a lot minimum, held below its price and under its limit', function (): void {
    $lot = pricedReceipt($this, ['discount_limit_price' => 130])->items->sole()->stockBatch;
    Livewire::test(EditProduct::class, ['record' => $this->product->id])->call('updateLotPricing', $lot->id, '100', '150', '130', '125')->assertHasNoErrors();
    expect((float) $lot->fresh()->min_sale_price)->toBe(125.0);
    app(LotPricingService::class)->update($lot, 100, 150);
    expect((float) $lot->fresh()->min_sale_price)->toBe(125.0);
    expect(fn () => app(LotPricingService::class)->update($lot, 100, 150, minimum: 151))->toThrow(ValidationException::class, 'cannot be above the selling price');
    expect(fn () => app(LotPricingService::class)->update($lot, 100, 150, discountLimit: 120))->toThrow(ValidationException::class, 'cannot be below the minimum selling price');
    app(LotPricingService::class)->update($lot, 100, 150, minimum: '');
    expect($lot->fresh()->min_sale_price)->toBeNull()->and(app(DiscountLimits::class)->forLot($lot->fresh())->minimum)->toBe(120.0);
});

it('brings an entered minimum with each price of a unified pool, and pre-fills it from the lot', function (): void {
    $this->product->update(['is_batch_tracked' => false]);
    pricedReceipt($this, ['min_sale_price' => 125]);
    expect((float) StockBatch::sole()->min_sale_price)->toBe(125.0);
    expect(app(SupplierPricing::class)->prefill([$this->product->id], null, $this->branch->id)[$this->product->id])->toMatchArray(['sale_price' => 150.0, 'min_sale_price' => 125.0]);
    pricedReceipt($this, ['sale_price' => 180]);
    expect(StockBatch::sole()->min_sale_price)->toBeNull();
});

it('edits a lot limit from the product and the stock batch, and leaves it when not asked to', function (): void {
    $lot = pricedReceipt($this, ['discount_limit_price' => 130])->items->sole()->stockBatch;
    Livewire::test(EditProduct::class, ['record' => $this->product->id])->call('updateLotPricing', $lot->id, '100', '150', '140')->assertHasNoErrors();
    expect((float) $lot->fresh()->discount_limit_price)->toBe(140.0);
    app(LotPricingService::class)->update($lot, 100, 160);
    expect((float) $lot->fresh()->discount_limit_price)->toBe(140.0);
    app(LotPricingService::class)->update($lot, 100, 160, discountLimit: '');
    expect($lot->fresh()->discount_limit_price)->toBeNull();
    expect(fn () => app(LotPricingService::class)->update($lot, 100, 160, discountLimit: 161))->toThrow(ValidationException::class);
});

// ── The breakdown ──────────────────────────────────────────────────────────

it('shows how the cost price was calculated on the receipt and on the product', function (): void {
    $grn = pricedReceipt($this, [
        'quantity' => 12, 'free_quantity' => 2, 'discount_limit_price' => 130, 'discounts' => [
            ['label' => 'Promotion', 'type' => 'fixed', 'scope' => 'unit', 'value' => 10],
            ['label' => 'Season', 'type' => 'percentage', 'scope' => 'line', 'value' => 10],
        ],
    ], ['supplier_id' => $this->alpha->id, 'discounts' => [['label' => 'Cash payment', 'type' => 'fixed', 'value' => 90]]]);

    $breakdown = app(CostBreakdown::class)->forItem($grn->items->sole());
    expect(array_column($breakdown['steps'], 'label'))->toBe(['Supplier Price', 'Unit discount', 'Line discount', 'Bill discounts', 'Net price', 'Free goods', 'Cost Price'])
        ->and(array_column($breakdown['steps'], 'line'))->toBe([1000.0, -100.0, -90.0, -90.0, 720.0, 0.0, 720.0])
        ->and($breakdown['steps'][5]['unit'])->toBe(-12.0)
        ->and($breakdown)->toMatchArray(['cost' => 60.0, 'markup' => 20.0, 'minimum' => 72.0, 'limit' => 130.0, 'selling' => 150.0, 'margin' => 90.0, 'margin_percent' => 60.0]);

    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertOk()
        ->assertSee('How the Cost Price is calculated')->assertSee('Promotion')->assertSee('Cash payment')->assertSee('Minimum Selling Price');
    Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertOk()
        ->assertSee($grn->grn_number)->assertSee('Cash payment')->assertSee('Cost Price Rs. 60.00');
});

it('hides the breakdown with every other cost when costs are hidden', function (): void {
    $grn = pricedReceipt($this, ['unit_cost' => 77]);
    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertOk()->assertDontSee('How the Cost Price is calculated')->assertDontSee('77.00');
    Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertOk()->assertDontSee('How the Cost Price is calculated')->assertDontSee('77.00');
});

it('still shows receipts made before costs were broken down', function (): void {
    $grn = pricedReceipt($this);
    $grn->items->sole()->update(['calculated_unit_cost' => null, 'cost_total' => null, 'markup_percentage' => null, 'min_sale_price' => null]);
    $grn->forceFill(['free_goods_allocation' => null])->save();
    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertOk()->assertSee('How the Cost Price is calculated');
    app(GrnService::class)->delete($grn->fresh(), auth()->id());
    expect((float) StockBatch::sole()->available_quantity)->toBe(0.0);
});
