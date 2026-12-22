<?php

use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Lookups\GrnStatus;
use App\Services\BatchService;
use App\Services\CurrentContext;
use App\Services\Tenancy\TenantProvisioner;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;

function provisionDiamondImportTenant(string $slug = 'diamond'): Tenant
{
    app(MenuSeeder::class)->run();
    app(PermissionsAndRolesSeeder::class)->run();
    DB::table('tenants')->insert([
        'id' => 16, 'name' => 'Diamond', 'slug' => $slug, 'status' => Tenant::STATUS_ACTIVE,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $tenant = Tenant::query()->findOrFail(16);
    app(TenantProvisioner::class)->provision($tenant, ['name' => 'Owner', 'email' => 'diamond@example.test']);
    DB::table('warehouses')->where('tenant_id', 16)->where('name', 'Main Branch')->update(['name' => 'Guruthalawa Branch']);

    return $tenant;
}

function mubarakImportMigration(): object
{
    return require database_path('migrations/tenant_data/diamond/2026_12_05_000001_import_mubarak_invoice_opening_stock.php');
}

it('skips an absent tenant', function (): void {
    mubarakImportMigration()->up();

    expect(DB::table('stock_movements')->where('reference_number', 'MUBARAK-INVOICES-20261205-OPENING')->count())->toBe(0);
});

it('imports invoice quantities as confirmed GRNs with selling prices and unknown costs once', function (): void {
    $tenant = provisionDiamondImportTenant();
    app(CurrentContext::class)->runForTenant($tenant, fn () => Branch::create(['name' => 'Main Branch', 'is_active' => true]));
    $migration = mubarakImportMigration();
    $migration->up();
    $migration->up();

    $branchId = DB::table('warehouses')->where('tenant_id', 16)->where('name', 'Guruthalawa Branch')->value('id');
    $products = DB::table('products')->where('tenant_id', 16);
    $lots = DB::table('stock_batches')->where('tenant_id', 16);
    $grns = DB::table('grns')->where('tenant_id', 16)->whereIn('reference', [
        'MUBARAK-INVOICES-20261205-OPENING-131', 'MUBARAK-INVOICES-20261205-OPENING-132',
    ]);
    $grnIds = (clone $grns)->pluck('id');
    $lines = DB::table('grn_items')->where('tenant_id', 16)->whereIn('grn_id', $grnIds);
    $movements = DB::table('stock_movements')->where('tenant_id', 16)
        ->where('reference_type', Grn::class)->whereIn('reference_id', $grnIds);
    $first = DB::table('products as p')->join('stock_batches as b', 'b.product_id', '=', 'p.id')
        ->where('p.tenant_id', 16)->where('b.tenant_id', 16)->where('p.sku', 'PRIMA-BAJAJ-013')
        ->first(['p.id', 'p.name', 'p.barcode', 'b.id as lot_id', 'b.available_quantity', 'b.batch_cost', 'b.sale_price', 'b.branch_id', 'b.grn_id']);
    $other = DB::table('products as p')->join('stock_batches as b', 'b.product_id', '=', 'p.id')
        ->where('p.tenant_id', 16)->where('b.tenant_id', 16)->where('p.sku', 'PRIMA-BAJAJ-015')
        ->first(['b.available_quantity', 'b.batch_cost', 'b.sale_price']);

    expect($products->count())->toBe(76)
        ->and($lots->count())->toBe(76)
        ->and((clone $lots)->whereNull('batch_cost')->count())->toBe(76)
        ->and($grns->count())->toBe(2)
        ->and((clone $grns)->where('grn_status_id', GrnStatus::CONFIRMED)->where('branch_id', $branchId)->whereNull('supplier_id')->count())->toBe(2)
        ->and($lines->count())->toBe(76)
        ->and((clone $lines)->whereNull('unit_cost')->whereNull('batch_cost')->count())->toBe(76)
        ->and((float) (clone $lines)->selectRaw('SUM(quantity * sale_price) as valuation')->value('valuation'))->toBe(7939150.0)
        ->and($movements->count())->toBe(76)
        ->and((clone $movements)->whereNull('unit_cost')->where('branch_id', $branchId)->count())->toBe(76)
        ->and((float) $movements->sum('quantity_change'))->toBe(1509.0)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 16)->sum('quantity'))->toBe(1509.0)
        ->and(DB::table('branch_stock')->where('tenant_id', 16)->where('branch_id', '!=', $branchId)->count())->toBe(0)
        ->and(DB::table('products')->where('tenant_id', currentTestTenant()->id)->count())->toBe(0)
        ->and($first->name)->toBe('FRONT FLOOR NEW MODEL AB12')
        ->and($first->barcode)->toBeNull()
        ->and((float) $first->available_quantity)->toBe(104.0)
        ->and($first->batch_cost)->toBeNull()
        ->and((float) $first->sale_price)->toBe(5000.0)
        ->and((int) $first->branch_id)->toBe((int) $branchId)
        ->and($first->grn_id)->not->toBeNull()
        ->and((float) $other->available_quantity)->toBe(45.0)
        ->and($other->batch_cost)->toBeNull()
        ->and((float) $other->sale_price)->toBe(3200.0);

    app(CurrentContext::class)->runForTenant($tenant, function () use ($first, $branchId): void {
        expect(app(BatchService::class)->sellableFor((int) $first->id, (int) $branchId))->toHaveCount(1);
    });
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'cannot be rolled back');
});

it('refuses another workspace at tenant 16', function (): void {
    $tenant = provisionDiamondImportTenant('another-workspace');
    $tenant->update(['name' => 'Another workspace']);

    expect(fn () => mubarakImportMigration()->up())->toThrow(RuntimeException::class, 'not the confirmed diamond workspace');
    expect(DB::table('products')->where('tenant_id', 16)->count())->toBe(0);
});

it('rolls back without overwriting an existing product code', function (): void {
    $tenant = provisionDiamondImportTenant();
    app(CurrentContext::class)->runForTenant($tenant, function (): void {
        Product::create(['name' => 'Existing item', 'sku' => 'PRIMA-BAJAJ-013', 'is_active' => true]);
    });

    expect(fn () => mubarakImportMigration()->up())->toThrow(RuntimeException::class, 'already contains an invoice item code');
    expect(DB::table('products')->where('tenant_id', 16)->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('tenant_id', 16)->count())->toBe(0);
});

it('rolls back when tenant policy requires missing serial or expiry details', function (): void {
    $tenant = provisionDiamondImportTenant();
    $tenant->settingsRow()->updateOrCreate([], ['inventory_tracking_mode' => 'batch_expiry_serial']);
    $tenant->unsetRelation('settingsRow');

    expect(fn () => mubarakImportMigration()->up())->toThrow(RuntimeException::class, 'serial numbers or expiry dates');
    expect(DB::table('products')->where('tenant_id', 16)->count())->toBe(0)
        ->and(DB::table('stock_batches')->where('tenant_id', 16)->count())->toBe(0)
        ->and(DB::table('stock_movements')->where('tenant_id', 16)->count())->toBe(0)
        ->and(DB::table('departments')->where('tenant_id', 16)->where('name', 'General')->count())->toBe(0);
});

it('refuses to import into a different branch', function (): void {
    provisionDiamondImportTenant();
    DB::table('warehouses')->where('tenant_id', 16)->update(['name' => 'Main Branch']);

    expect(fn () => mubarakImportMigration()->up())->toThrow(RuntimeException::class, 'Guruthalawa Branch');
    expect(DB::table('products')->where('tenant_id', 16)->count())->toBe(0)
        ->and(DB::table('grns')->where('tenant_id', 16)->count())->toBe(0);
});

it('refuses to post blank costs when tenant policy requires costs', function (): void {
    $tenant = provisionDiamondImportTenant();
    $tenant->settingsRow()->updateOrCreate([], ['cost_tracking_mode' => 'required']);

    expect(fn () => mubarakImportMigration()->up())->toThrow(RuntimeException::class, 'requires receipt costs');
    expect(DB::table('products')->where('tenant_id', 16)->count())->toBe(0)
        ->and(DB::table('grns')->where('tenant_id', 16)->count())->toBe(0);
});

it('posts priced GRNs when cost tracking is disabled', function (): void {
    $tenant = provisionDiamondImportTenant();
    $tenant->settingsRow()->updateOrCreate([], ['cost_tracking_mode' => 'disabled']);

    mubarakImportMigration()->up();

    expect(DB::table('grns')->where('tenant_id', 16)->count())->toBe(2)
        ->and(DB::table('stock_batches')->where('tenant_id', 16)->whereNull('batch_cost')->whereNotNull('sale_price')->count())->toBe(76);
});
