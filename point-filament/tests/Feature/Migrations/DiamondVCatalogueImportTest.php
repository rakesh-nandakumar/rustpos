<?php

use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Services\CurrentContext;
use App\Services\Tenancy\TenantProvisioner;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;

/**
 * 2026_12_06_100000: Diamond V Auto Lanka's product catalogue from their old
 * system - categories, suppliers and products - and nothing else.
 */
function diamondVTenant(string $name = 'Diamond V Auto Lanka (Pvt) Ltd'): Tenant
{
    app(MenuSeeder::class)->run();
    app(PermissionsAndRolesSeeder::class)->run();
    DB::table('tenants')->insert(['id' => 16, 'name' => $name, 'slug' => 'diamond-v', 'status' => Tenant::STATUS_ACTIVE,
        'created_at' => now(), 'updated_at' => now()]);
    $tenant = Tenant::query()->findOrFail(16);
    app(TenantProvisioner::class)->provision($tenant, ['name' => 'Diamond V Owner', 'email' => 'owner@diamond-v.test']);

    return $tenant;
}

function diamondVMigration(): object
{
    return require database_path('migrations/tenant_data/diamond/2026_12_06_100000_import_diamond_v_auto_lanka_catalogue.php');
}

it('brings in Diamond V\'s categories, suppliers and products, and no stock', function (): void {
    $ambient = currentTestTenant()->id;
    diamondVTenant();

    diamondVMigration()->up();

    $products = fn () => DB::table('products')->where('tenant_id', 16);
    $department = DB::table('departments')->where('tenant_id', 16)->where('name', 'General')->sole();
    $mains = DB::table('main_categories')->where('tenant_id', 16)->where('is_system', false)->orderBy('id')->get()->keyBy('sort_code');
    expect($mains->keys()->all())->toBe(['GNJ', 'JMC', 'OE', 'PRIMA'])
        ->and($mains->pluck('name')->all())->toBe(['GNJ', 'JMC', 'OE', 'PRIMAKE EXIM'])
        ->and($mains->pluck('department_id')->unique()->all())->toBe([$department->id])
        ->and($mains['GNJ']->description)->toBe('GNJ Auto Parts')
        ->and(DB::table('sub_categories')->where('tenant_id', 16)->whereIn('main_category_id', DB::table('main_categories')->where('is_system', false)->select('id'))->count())->toBe(55)
        ->and(DB::table('sub_categories')->where('tenant_id', 16)->where('sort_code', 'GEN')->pluck('main_category_id')->sort()->values()->all())
        ->toBe([$mains['JMC']->id, $mains['OE']->id])
        ->and(DB::table('suppliers')->where('tenant_id', 16)->orderBy('name')->pluck('name')->all())
        ->toBe(['GNJ Auto Parts', 'JMC Auto Parts', 'OE Auto Parts', 'PRIMAKE EXIM'])
        ->and($products()->count())->toBe(387)
        ->and($products()->where('is_active', true)->count())->toBe(387)
        ->and($products()->where('name', 'gdfddg')->exists())->toBeFalse()
        ->and($products()->whereNull('barcode')->exists())->toBeFalse();

    // An OE part keeps its part number as its barcode; a GNJ part is scanned by its SKU.
    $oe = $products()->where('sku', 'OE-GEN-001')->sole();
    expect($oe)->toMatchObject(['name' => 'ASSY BRAKE PEDAL WITH PAD FL', 'barcode' => '24151256', 'main_category_id' => $mains['OE']->id,
        'department_id' => $department->id])
        ->and(DB::table('sub_categories')->where('id', $oe->sub_category_id)->value('name'))->toBe('General')
        ->and($products()->where('sku', 'GNJ-CFFC-001')->value('barcode'))->toBe('GNJ-CFFC-001')
        ->and(DB::table('sub_categories')->where('id', $products()->where('sku', 'GNJ-CFFC-001')->value('sub_category_id'))->value('name'))
        ->toBe('COLD FORGED FLANGE CUP')
        ->and($products()->where('sku', 'GNJ-IMPORT-9E14B522C83E35F3')->value('sub_category_id'))->toBeNull()
        ->and($products()->where('sku', 'GNJ-WH-006')->value('name'))->toBe('WIRING HARNESS - 2 - STROKE FRONT (9 - PIN COUPLER 108)');

    $green = $products()->where('sku', 'PRIMA-BAJAJ-077')->value('id');
    expect(DB::table('product_attributes')->where('product_id', $green)->where('key', 'Color')->value('value'))->toBe('Green')
        ->and(DB::table('product_attributes')->whereIn('product_id', $products()->pluck('id'))->count())->toBe(5);

    // Catalogue only: no stock, receipts or sales, and nothing outside Diamond V.
    expect(DB::table('grns')->where('tenant_id', 16)->exists())->toBeFalse()
        ->and(DB::table('stock_batches')->where('tenant_id', 16)->exists())->toBeFalse()
        ->and(DB::table('branch_stock')->where('tenant_id', 16)->exists())->toBeFalse()
        ->and(DB::table('customers')->where('tenant_id', 16)->exists())->toBeFalse()
        ->and(DB::table('products')->where('tenant_id', $ambient)->exists())->toBeFalse()
        ->and(app(CurrentContext::class)->tenantId())->toBe($ambient);
});

it('brings products already there in line instead of adding them twice, and leaves deleted ones deleted', function (): void {
    $tenant = diamondVTenant();
    app(CurrentContext::class)->runForTenant($tenant, function (): void {
        $other = Department::query()->create(['name' => 'Spare parts', 'sort_code' => 'SPARE', 'is_active' => true]);
        $existing = Product::query()->create(['name' => 'Old name', 'sku' => 'OE-GEN-002', 'barcode' => 'OLD-CODE', 'department_id' => $other->id]);
        Product::query()->create(['name' => 'Dropped', 'sku' => 'OE-GEN-003'])->delete();
        expect($existing->exists)->toBeTrue();
    });

    diamondVMigration()->up();
    diamondVMigration()->up();

    $products = fn () => DB::table('products')->where('tenant_id', 16);
    expect($products()->whereNull('deleted_at')->count())->toBe(386)
        ->and($products()->where('sku', 'OE-GEN-002')->count())->toBe(1)
        ->and($products()->where('sku', 'OE-GEN-002')->sole())->toMatchObject(['name' => 'SWITCH REV LIGHT 4S P', 'barcode' => 'BA201033'])
        ->and($products()->where('sku', 'OE-GEN-003')->sole()->deleted_at)->not->toBeNull()
        ->and(DB::table('main_categories')->where('tenant_id', 16)->where('is_system', false)->count())->toBe(4)
        ->and(DB::table('sub_categories')->where('tenant_id', 16)->whereIn('main_category_id', DB::table('main_categories')->where('is_system', false)->select('id'))->count())->toBe(55)
        ->and(DB::table('suppliers')->where('tenant_id', 16)->count())->toBe(4)
        ->and(DB::table('product_attributes')->whereIn('product_id', $products()->pluck('id'))->count())->toBe(5);
});

it('refuses a barcode another product already carries, writing nothing', function (): void {
    $tenant = diamondVTenant();
    app(CurrentContext::class)->runForTenant($tenant, fn () => Product::query()->create(['name' => 'Counter item', 'sku' => 'LOCAL-1', 'barcode' => '24151256']));

    expect(fn () => diamondVMigration()->up())->toThrow(RuntimeException::class, 'Barcode 24151256 of OE-GEN-001')
        ->and(DB::table('products')->where('tenant_id', 16)->count())->toBe(1)
        ->and(DB::table('main_categories')->where('tenant_id', 16)->where('is_system', false)->exists())->toBeFalse()
        ->and(DB::table('suppliers')->where('tenant_id', 16)->exists())->toBeFalse();
});

it('does nothing where there is no tenant 16, and refuses one that is not Diamond V', function (): void {
    diamondVMigration()->up();
    expect(DB::table('products')->count())->toBe(0);

    diamondVTenant('Another Business');
    expect(fn () => diamondVMigration()->up())->toThrow(RuntimeException::class, 'not Diamond V Auto Lanka (PVT) LTD')
        ->and(DB::table('products')->where('tenant_id', 16)->exists())->toBeFalse();
});

it('gives each product its catalogue\'s supplier where products have a supplier of their own', function (): void {
    diamondVTenant();
    DB::statement('ALTER TABLE products ADD COLUMN supplier_id INTEGER NULL');

    diamondVMigration()->up();

    $supplierOf = fn (string $sku): ?string => DB::table('suppliers')
        ->where('id', DB::table('products')->where('tenant_id', 16)->where('sku', $sku)->value('supplier_id'))->value('name');
    expect($supplierOf('GNJ-CFFC-001'))->toBe('GNJ Auto Parts')
        ->and($supplierOf('OE-GEN-001'))->toBe('OE Auto Parts')
        ->and($supplierOf('PRIMA-BAJAJ-077'))->toBe('PRIMAKE EXIM')
        ->and(DB::table('products')->where('tenant_id', 16)->whereNull('supplier_id')->exists())->toBeFalse();
});

it('files the Mubarak invoice products under their catalogue, keeping their stock', function (): void {
    diamondVTenant('Diamond');
    DB::table('tenants')->where('id', 16)->update(['slug' => 'diamond']);
    DB::table('warehouses')->where('tenant_id', 16)->where('name', 'Main Branch')->update(['name' => 'Guruthalawa Branch']);
    (require database_path('migrations/tenant_data/diamond/2026_12_05_000001_import_mubarak_invoice_opening_stock.php'))->up();
    $stock = fn (): array => DB::table('stock_batches')->where('tenant_id', 16)->orderBy('id')
        ->get(['product_id', 'available_quantity', 'sale_price'])->map(fn ($lot): array => (array) $lot)->all();
    $before = $stock();
    $imported = DB::table('products')->where('tenant_id', 16)->pluck('id', 'sku');
    expect($imported)->toHaveCount(76);

    diamondVMigration()->up();

    $products = fn () => DB::table('products')->where('tenant_id', 16);
    $prima = DB::table('main_categories')->where('tenant_id', 16)->where('name', 'PRIMAKE EXIM')->value('id');
    $front = $products()->where('sku', 'PRIMA-BAJAJ-013')->sole();
    expect($products()->count())->toBe(387)
        ->and($products()->whereIn('id', $imported)->where('main_category_id', $prima)->count())->toBe(76)
        ->and($front->id)->toBe($imported['PRIMA-BAJAJ-013'])
        ->and($front->barcode)->toBe('PRIMA-BAJAJ-013')
        ->and(DB::table('sub_categories')->where('id', $front->sub_category_id)->value('name'))->toBe('BAJAJ')
        ->and(DB::table('sub_categories')->where('id', $products()->where('sku', 'PRIMA-APEBO-004')->value('sub_category_id'))->value('name'))
        ->toBe('APE BODY PARTS')
        ->and($products()->whereNull('barcode')->exists())->toBeFalse()
        ->and($stock())->toBe($before);
});
