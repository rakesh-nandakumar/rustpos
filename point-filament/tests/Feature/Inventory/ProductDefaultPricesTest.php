<?php

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Department;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\SupplierPricing;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The product master's default prices: Supplier Price, Final Selling Price and
 * Maximum Discount. A new GRN line starts from them, a confirmed GRN moves the
 * first two on, and the discount is only ever changed on the product.
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    setTenantSettings(['inventory_cost_price_mode' => 'calculated']);
    $this->department = Department::create(['name' => 'Defaults dept', 'is_active' => true]);
    $this->category = MainCategory::create(['name' => 'Defaults', 'sort_code' => 'DFL', 'department_id' => $this->department->id, 'is_active' => true]);
    $this->supplier = Supplier::create(['name' => 'Alpha Traders', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $this->product = Product::create([
        'name' => 'Defaulted product', 'sku' => 'DEF-1', 'main_category_id' => $this->category->id, 'department_id' => $this->department->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true, 'markup_percentage' => 20, 'is_active' => true,
    ]);
});

function defaultsPrefill($test, ?int $supplierId = null): array
{
    return app(SupplierPricing::class)->prefill([$test->product->id], $supplierId, $test->branch->id)[$test->product->id];
}

function confirmedLine($test, array $line): void
{
    $grn = app(GrnService::class)->create(['branch_id' => $test->branch->id], [array_merge(['product_id' => $test->product->id, 'quantity' => 10], $line)]);
    app(GrnService::class)->confirm($grn, auth()->id());
}

it('saves the default prices from the product form and shows them again', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->assertFormFieldExists('default_supplier_price')
        ->assertFormFieldExists('default_selling_price')
        ->assertFormFieldExists('max_discount')
        ->assertFormFieldExists('max_discount_type')
        ->fillForm(['default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 10, 'max_discount_type' => 'percentage'])
        ->call('save')
        ->assertHasNoFormErrors();

    $product = $this->product->fresh();
    expect((float) $product->default_supplier_price)->toBe(80.0)
        ->and((float) $product->default_selling_price)->toBe(100.0)
        ->and((float) $product->max_discount)->toBe(10.0)
        ->and($product->max_discount_type)->toBe('percentage');

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->assertFormSet(['default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 10, 'max_discount_type' => 'percentage']);
});

it('offers the default prices on a new product too', function (): void {
    Livewire::test(CreateProduct::class)
        ->assertFormFieldExists('default_supplier_price')
        ->assertFormFieldExists('default_selling_price')
        ->assertFormFieldExists('max_discount');
});

it('counts a blank max. discount as none, and refuses amounts that cannot be taken off', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['default_selling_price' => 100, 'max_discount' => null])
        ->call('save')
        ->assertHasNoFormErrors();
    expect((float) $this->product->fresh()->max_discount)->toBe(0.0);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['default_selling_price' => 100, 'max_discount' => 150, 'max_discount_type' => 'fixed'])
        ->call('save')
        ->assertHasFormErrors(['max_discount']);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['default_selling_price' => 100, 'max_discount' => 101, 'max_discount_type' => 'percentage'])
        ->call('save')
        ->assertHasFormErrors(['max_discount']);
});

it('works the Final Selling Price out from the Supplier Price and markup until it is typed over', function (): void {
    $form = Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['default_supplier_price' => null, 'default_selling_price' => null]);

    $form->set('data.default_supplier_price', 100)->assertFormSet(['default_selling_price' => 120.0]);
    $form->set('data.default_supplier_price', 110)->assertFormSet(['default_selling_price' => 132.0]);
    $form->set('data.markup_percentage', 50)->assertFormSet(['default_selling_price' => 165.0]);

    // Typed over: it stays as typed.
    $form->set('data.default_selling_price', 200)->set('data.default_supplier_price', 120)->assertFormSet(['default_selling_price' => 200]);
});

it('places the section below Pricing & lots and above Replenishment', function (): void {
    foreach ([EditProduct::class => ['record' => $this->product->id], CreateProduct::class => []] as $page => $parameters) {
        Livewire::test($page, $parameters)
            ->assertSeeInOrder(['Pricing & lots', 'Default prices for GRN', 'Replenishment & ']);
    }
});

it('leaves the defaults a product already has alone when it is saved from the form', function (): void {
    $this->product->update(['default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 10, 'max_discount_type' => 'percentage']);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['name' => 'Renamed once'])
        ->call('save')
        ->assertHasNoFormErrors();

    $product = $this->product->fresh();
    expect($product->name)->toBe('Renamed once')
        ->and((float) $product->default_supplier_price)->toBe(80.0)
        ->and((float) $product->default_selling_price)->toBe(100.0)
        ->and((float) $product->max_discount)->toBe(10.0)
        ->and($product->max_discount_type)->toBe('percentage');
});

it('writes the defaults to the supplier\'s prices, which the till takes the discount from, and only when they change', function (): void {
    $this->product->update(['supplier_id' => $this->supplier->id]);
    expect(ProductSupplier::count())->toBe(0);

    $this->product->update(['default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 10, 'max_discount_type' => 'percentage']);
    $row = ProductSupplier::sole();
    expect($row->supplier_id)->toBe($this->supplier->id)
        ->and((float) $row->supplier_price)->toBe(80.0)
        ->and((float) $row->sale_price)->toBe(100.0)
        ->and((float) $row->max_discount)->toBe(10.0)
        ->and($row->max_discount_type)->toBe('percentage');

    // A change on the supplier's own tab shows on the product too.
    app(SupplierPricing::class)->sync($this->product->fresh(), ['supplier_price' => 85, 'sale_price' => 110, 'max_discount' => 5, 'max_discount_type' => 'fixed']);
    $product = $this->product->fresh();
    expect((float) $product->default_supplier_price)->toBe(85.0)
        ->and((float) $product->default_selling_price)->toBe(110.0)
        ->and((float) $product->max_discount)->toBe(5.0)
        ->and($product->max_discount_type)->toBe('fixed');

    // Saving something else leaves the supplier's row alone.
    $before = ProductSupplier::sole()->updated_at;
    $this->travel(5)->minutes();
    $this->product->fresh()->update(['name' => 'Renamed']);
    expect(ProductSupplier::sole()->updated_at->equalTo($before))->toBeTrue();
});

it('starts a GRN line from the product\'s default prices, with or without a supplier', function (): void {
    // Whatever the last receipt says, the product's own come first.
    confirmedLine($this, ['unit_cost' => 70, 'sale_price' => 90]);
    $this->product->fresh()->update(['default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 10, 'max_discount_type' => 'percentage']);

    foreach ([null, $this->supplier->id] as $supplierId) {
        expect(defaultsPrefill($this, $supplierId))->toMatchArray([
            'unit_cost' => 80.0, 'sale_price' => 100.0, 'discount_limit_price' => 90.0,
            'max_discount' => 10.0, 'max_discount_type' => 'percentage', 'from_list' => true,
        ]);
    }

    $this->product->fresh()->update(['max_discount_type' => 'fixed', 'max_discount' => 15]);
    expect(defaultsPrefill($this))->toMatchArray(['discount_limit_price' => 85.0, 'max_discount' => 15.0, 'max_discount_type' => 'fixed']);
});

it('keeps falling back to the supplier\'s prices and the last receipt for a product with no defaults', function (): void {
    $this->product->update(['supplier_id' => $this->supplier->id]);
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->supplier->id, 'supplier_price' => 60, 'sale_price' => 90, 'max_discount' => 9, 'max_discount_type' => 'fixed']);

    expect(defaultsPrefill($this, $this->supplier->id))->toMatchArray(['unit_cost' => 60.0, 'sale_price' => 90.0, 'discount_limit_price' => 81.0]);
});

it('makes a confirmed GRN\'s Supplier Price and selling price the defaults of the next one, and never its discount', function (): void {
    $this->product->update(['default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 10, 'max_discount_type' => 'percentage']);

    confirmedLine($this, ['unit_cost' => 90, 'sale_price' => 120]);

    $product = $this->product->fresh();
    expect((float) $product->default_supplier_price)->toBe(90.0)
        ->and((float) $product->default_selling_price)->toBe(120.0)
        ->and((float) $product->max_discount)->toBe(10.0)
        ->and($product->max_discount_type)->toBe('percentage');

    // The next line starts there, with the same discount off the new price.
    expect(defaultsPrefill($this))->toMatchArray(['unit_cost' => 90.0, 'sale_price' => 120.0, 'discount_limit_price' => 108.0]);

    // The lot of that receipt carries the limit entered on its line, not the product's discount.
    expect(StockBatch::where('product_id', $this->product->id)->latest('id')->first()->sale_price)->toEqual(120);
});

it('also updates the supplier\'s prices when a confirmed GRN moves the defaults', function (): void {
    $this->product->update(['supplier_id' => $this->supplier->id, 'default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 10, 'max_discount_type' => 'fixed']);

    confirmedLine($this, ['unit_cost' => 95, 'sale_price' => 130]);

    $row = ProductSupplier::sole();
    expect((float) $row->supplier_price)->toBe(95.0)
        ->and((float) $row->sale_price)->toBe(130.0)
        ->and((float) $row->max_discount)->toBe(10.0);
});

it('does not touch the defaults of a draft GRN, or of workspaces that enter their costs', function (): void {
    $this->product->update(['default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 10]);

    app(GrnService::class)->create(['branch_id' => $this->branch->id], [['product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 90, 'sale_price' => 120]]);
    expect((float) $this->product->fresh()->default_selling_price)->toBe(100.0);

    setTenantSettings(['inventory_cost_price_mode' => 'entered']);
    confirmedLine($this, ['unit_cost' => 90, 'sale_price' => 120]);
    expect((float) $this->product->fresh()->default_selling_price)->toBe(100.0)
        ->and((float) $this->product->fresh()->default_supplier_price)->toBe(80.0);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->assertFormFieldIsHidden('default_selling_price');
});

it('keeps the Supplier Price out while the workspace hides purchase costs', function (): void {
    setTenantSettings(['cost_tracking_mode' => 'disabled']);

    $this->product->update(['default_supplier_price' => 80, 'default_selling_price' => 100, 'max_discount' => 0]);
    expect($this->product->fresh()->default_supplier_price)->toBeNull()
        ->and((float) $this->product->fresh()->default_selling_price)->toBe(100.0);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertFormFieldIsHidden('default_supplier_price');
});

it('fills the existing products\' defaults from their supplier prices, receipts and lots, over nothing already set', function (): void {
    $priced = $this->product;
    $priced->update(['supplier_id' => $this->supplier->id]);
    ProductSupplier::create(['product_id' => $priced->id, 'supplier_id' => $this->supplier->id, 'supplier_price' => 60, 'sale_price' => 90, 'max_discount' => 9, 'max_discount_type' => 'percentage']);

    $unit = UnitOfMeasure::first()->id;
    $make = fn (string $sku): Product => Product::create(['name' => $sku, 'sku' => $sku, 'main_category_id' => $this->category->id, 'department_id' => $this->department->id, 'base_unit_id' => $unit, 'is_active' => true]);
    $received = $make('REC-1');
    $kept = $make('KEPT-1');
    $none = $make('NONE-1');

    // Received once, on a confirmed GRN: its charge and selling price, and the limit its lot was given.
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id], [['product_id' => $received->id, 'quantity' => 4, 'unit_cost' => 40, 'sale_price' => 70, 'discount_limit_price' => 63]]);
    app(GrnService::class)->confirm($grn, auth()->id());
    $kept->update(['default_supplier_price' => 1, 'default_selling_price' => 2, 'max_discount' => 0.5, 'max_discount_type' => 'fixed']);

    Product::query()->whereIn('id', [$priced->id, $received->id, $none->id])->update([
        'default_supplier_price' => null, 'default_selling_price' => null, 'max_discount' => null, 'max_discount_type' => 'fixed',
    ]);

    (require database_path('migrations/2026_12_12_000001_add_default_pricing_to_products.php'))->up();

    $priced = $priced->fresh();
    expect((float) $priced->default_supplier_price)->toBe(60.0)
        ->and((float) $priced->default_selling_price)->toBe(90.0)
        ->and((float) $priced->max_discount)->toBe(9.0)
        ->and($priced->max_discount_type)->toBe('percentage');

    $received = $received->fresh();
    expect((float) $received->default_supplier_price)->toBe(40.0)
        ->and((float) $received->default_selling_price)->toBe(70.0)
        ->and((float) $received->max_discount)->toBe(7.0)
        ->and($received->max_discount_type)->toBe('fixed');

    $kept = $kept->fresh();
    expect((float) $kept->default_supplier_price)->toBe(1.0)->and((float) $kept->default_selling_price)->toBe(2.0)->and((float) $kept->max_discount)->toBe(0.5);

    $none = $none->fresh();
    expect($none->default_supplier_price)->toBeNull()->and($none->default_selling_price)->toBeNull()->and($none->max_discount)->toBeNull();
});

it('leaves a product with no configured discount on the lot\'s limit, and never starts a supplier row from a GRN', function (): void {
    $this->product->update(['supplier_id' => $this->supplier->id]);

    // Received with its own limit: the defaults follow the prices, the discount was never set.
    confirmedLine($this, ['unit_cost' => 100, 'sale_price' => 200, 'discount_limit_price' => 180]);

    $product = $this->product->fresh();
    expect((float) $product->default_selling_price)->toBe(200.0)
        ->and($product->max_discount)->toBeNull()
        ->and(ProductSupplier::count())->toBe(0);
    expect(defaultsPrefill($this, $this->supplier->id))
        ->toMatchArray(['unit_cost' => 100.0, 'sale_price' => 200.0, 'discount_limit_price' => 180.0, 'max_discount' => null, 'from_list' => false]);
});

it('keeps a configured discount, and the supplier\'s row discount, when a GRN moves the prices', function (): void {
    $this->product->update(['supplier_id' => $this->supplier->id]);
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->supplier->id, 'sale_price' => 100, 'max_discount' => 9, 'max_discount_type' => 'percentage']);

    // The row predates the defaults (no master discount): a GRN must not zero it.
    confirmedLine($this, ['unit_cost' => 60, 'sale_price' => 110]);

    $row = ProductSupplier::sole();
    expect((float) $row->sale_price)->toBe(110.0)
        ->and((float) $row->max_discount)->toBe(9.0)
        ->and($row->max_discount_type)->toBe('percentage');
});
