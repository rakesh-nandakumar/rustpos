<?php

use App\Filament\Resources\SupplierResource\Pages\EditSupplier;
use App\Filament\Resources\SupplierResource\Pages\ViewSupplier;
use App\Filament\Resources\SupplierResource\RelationManagers\ProductsRelationManager;
use App\Models\AuditLog;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Services\SupplierProducts;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * A supplier's products (Master Data → Suppliers → Products): each product
 * has at most one supplier, added, moved and taken off from the supplier.
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    setTenantSettings(['inventory_cost_price_mode' => 'calculated']);

    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    $this->alpha = Supplier::create(['name' => 'Alpha Traders', 'status_id' => $active]);
    $this->beta = Supplier::create(['name' => 'Beta Imports', 'status_id' => $active]);

    $this->grocery = Department::create(['name' => 'Grocery', 'is_active' => true]);
    $this->rice = MainCategory::create(['name' => 'Rice', 'sort_code' => 'RCE', 'department_id' => $this->grocery->id, 'is_active' => true]);
    $this->oil = MainCategory::create(['name' => 'Oil', 'sort_code' => 'OIL', 'department_id' => $this->grocery->id, 'is_active' => true]);
    $this->basmati = SubCategory::create(['main_category_id' => $this->rice->id, 'name' => 'Basmati', 'sort_code' => 'BAS', 'is_active' => true]);

    $this->product = fn (string $sku, MainCategory $main, ?SubCategory $sub = null, ?Supplier $supplier = null): Product => Product::create([
        'name' => "Item {$sku}", 'sku' => $sku, 'department_id' => $this->grocery->id, 'main_category_id' => $main->id,
        'sub_category_id' => $sub?->id, 'supplier_id' => $supplier?->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true,
    ]);
});

function supplierProductsTab(Supplier $supplier, string $page = EditSupplier::class)
{
    return Livewire::test(ProductsRelationManager::class, ['ownerRecord' => $supplier, 'pageClass' => $page]);
}

it('adds picked products and whole categories, leaving another supplier\'s products unless moved', function (): void {
    $basmati = ($this->product)('R-1', $this->rice, $this->basmati);
    $looseRice = ($this->product)('R-2', $this->rice);
    $betasRice = ($this->product)('R-3', $this->rice, null, $this->beta);
    $oil = ($this->product)('O-1', $this->oil);
    ProductSupplier::create(['product_id' => $betasRice->id, 'supplier_id' => $this->beta->id, 'supplier_price' => 90, 'sale_price' => 120, 'max_discount' => 5]);

    // Picked one by one: Beta's product is not taken without "move".
    supplierProductsTab($this->alpha)
        ->callTableAction('add_products', data: ['mode' => 'pick', 'product_ids' => [$basmati->id, $betasRice->id], 'move' => false])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Products added');
    expect($basmati->fresh()->supplier_id)->toBe($this->alpha->id)
        ->and($betasRice->fresh()->supplier_id)->toBe($this->beta->id);

    // A whole main category: what has no supplier yet comes, Beta's stays.
    supplierProductsTab($this->alpha)
        ->callTableAction('add_products', data: ['mode' => 'category', 'department_id' => $this->grocery->id, 'main_category_id' => $this->rice->id, 'move' => false])
        ->assertHasNoTableActionErrors();
    expect($looseRice->fresh()->supplier_id)->toBe($this->alpha->id)
        ->and($betasRice->fresh()->supplier_id)->toBe($this->beta->id)
        ->and($oil->fresh()->supplier_id)->toBeNull();

    // With "move", Beta's product comes too, with its prices.
    supplierProductsTab($this->alpha)
        ->callTableAction('add_products', data: ['mode' => 'category', 'department_id' => $this->grocery->id, 'main_category_id' => $this->rice->id, 'move' => true])
        ->assertHasNoTableActionErrors();
    expect($betasRice->fresh()->supplier_id)->toBe($this->alpha->id)
        ->and(ProductSupplier::where('product_id', $betasRice->id)->sole()->supplier_id)->toBe($this->alpha->id)
        ->and($oil->fresh()->supplier_id)->toBeNull()
        ->and(AuditLog::where('action', 'supplier.products_added')->count())->toBe(3);

    supplierProductsTab($this->alpha)->assertCanSeeTableRecords([$basmati, $looseRice, $betasRice])->assertCanNotSeeTableRecords([$oil]);
});

it('picks a category at the most specific level given, and nothing with none', function (): void {
    $basmati = ($this->product)('R-1', $this->rice, $this->basmati);
    $looseRice = ($this->product)('R-2', $this->rice);
    $oil = ($this->product)('O-1', $this->oil);
    $products = app(SupplierProducts::class);

    expect($products->inCategory($this->grocery->id, $this->rice->id, $this->basmati->id)->pluck('id')->all())->toBe([$basmati->id])
        ->and($products->inCategory($this->grocery->id, $this->rice->id, null)->pluck('id')->sort()->values()->all())->toBe([$basmati->id, $looseRice->id])
        ->and($products->inCategory($this->grocery->id, null, null)->count())->toBe(3)
        ->and($products->inCategory(null, null, null)->count())->toBe(0)
        ->and($oil->fresh()->supplier_id)->toBeNull();
});

it('moves a product to another supplier and takes products off, prices going with them', function (): void {
    $moving = ($this->product)('M-1', $this->rice, null, $this->alpha);
    $leaving = ($this->product)('M-2', $this->rice, null, $this->alpha);
    $bulkA = ($this->product)('M-3', $this->rice, null, $this->alpha);
    $bulkB = ($this->product)('M-4', $this->rice, null, $this->alpha);
    foreach ([$moving, $leaving, $bulkA] as $product) {
        ProductSupplier::create(['product_id' => $product->id, 'supplier_id' => $this->alpha->id, 'sale_price' => 100, 'max_discount' => 0]);
    }

    supplierProductsTab($this->alpha)
        ->callTableAction('move', $moving, data: ['supplier_id' => $this->beta->id])
        ->assertHasNoTableActionErrors()
        ->assertNotified('1 product moved to Beta Imports');
    expect($moving->fresh()->supplier_id)->toBe($this->beta->id)
        ->and(ProductSupplier::where('product_id', $moving->id)->sole()->supplier_id)->toBe($this->beta->id);

    supplierProductsTab($this->alpha)->callTableAction('remove', $leaving);
    expect($leaving->fresh())->not->toBeNull()
        ->and($leaving->fresh()->supplier_id)->toBeNull()
        ->and(ProductSupplier::where('product_id', $leaving->id)->exists())->toBeFalse();

    supplierProductsTab($this->alpha)->callTableBulkAction('remove_selected', [$bulkA, $bulkB]);
    expect(Product::whereKey([$bulkA->id, $bulkB->id])->whereNull('supplier_id')->count())->toBe(2)
        ->and(ProductSupplier::where('product_id', $bulkA->id)->exists())->toBeFalse()
        ->and($this->alpha->products()->count())->toBe(0)
        ->and(AuditLog::where('action', 'supplier.products_removed')->count())->toBe(2);
});

it('edits a product\'s supplier prices from the supplier, refusing a limit above the price', function (): void {
    $product = ($this->product)('P-1', $this->rice, null, $this->alpha);

    supplierProductsTab($this->alpha)
        ->callTableAction('edit_prices', $product, data: ['supplier_price' => 80, 'sale_price' => 120, 'max_discount' => 10, 'max_discount_type' => 'fixed'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Supplier prices saved');
    $row = ProductSupplier::where('product_id', $product->id)->sole();
    expect($row->supplier_id)->toBe($this->alpha->id)
        ->and((float) $row->supplier_price)->toBe(80.0)
        ->and((float) $row->sale_price)->toBe(120.0)
        ->and((float) $row->max_discount)->toBe(10.0);

    supplierProductsTab($this->alpha)
        ->callTableAction('edit_prices', $product, data: ['supplier_price' => 80, 'sale_price' => 100, 'max_discount' => 150, 'max_discount_type' => 'fixed'])
        ->assertNotified('Prices not saved');
    expect((float) $row->fresh()->sale_price)->toBe(120.0)
        ->and((float) $row->fresh()->max_discount)->toBe(10.0);
});

it('shows the supplier\'s products read-only on the View page', function (): void {
    $product = ($this->product)('V-1', $this->rice, null, $this->alpha);

    supplierProductsTab($this->alpha, ViewSupplier::class)
        ->assertCanSeeTableRecords([$product])
        ->assertTableActionHidden('add_products')
        ->assertTableActionHidden('move', $product)
        ->assertTableActionHidden('remove', $product)
        ->assertTableActionHidden('edit_prices', $product);
});
