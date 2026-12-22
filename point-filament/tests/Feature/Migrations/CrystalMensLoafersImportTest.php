<?php

use App\Models\Central\Tenant;
use App\Models\Department;
use App\Services\CurrentContext;
use App\Services\Tenancy\TenantProvisioner;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    app(MenuSeeder::class)->run();
    app(PermissionsAndRolesSeeder::class)->run();
    DB::table('tenants')->insert([
        'id' => 15,
        'name' => 'Crystal',
        'slug' => 'crystal',
        'status' => Tenant::STATUS_ACTIVE,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $tenant = Tenant::query()->findOrFail(15);
    app(TenantProvisioner::class)->provision($tenant, [
        'name' => 'Crystal Owner',
        'email' => 'owner@crystal.test',
    ]);
    app(CurrentContext::class)->runForTenant($tenant, function (): void {
        Department::query()->create([
            'name' => 'Mens',
            'sort_code' => 'MENS',
            'is_active' => true,
        ]);
    });
});

it('creates Crystal mens loafers and sandals with opening stock once', function (): void {
    $migration = require database_path('migrations/tenant_data/crystal/2026_12_03_000003_import_crystal_mens_loafers.php');
    $migration->up();
    $migration->up();

    $grn = DB::table('grns')->where('tenant_id', 15)->where('reference', 'CRYSTAL-MENS-LOAFERS-OPENING-01')->first();
    $lines = DB::table('grn_items')->where('tenant_id', 15)->where('grn_id', $grn->id);
    $productIds = (clone $lines)->select('product_id');
    $departmentId = DB::table('departments')->where('tenant_id', 15)->whereRaw('LOWER(name) = ?', ['mens'])->value('id');
    $mainCategories = DB::table('main_categories')->where('tenant_id', 15)->where('department_id', $departmentId);
    $sample = DB::table('grn_items as gi')
        ->join('products as p', 'p.id', '=', 'gi.product_id')
        ->where('gi.tenant_id', 15)
        ->where('gi.grn_id', $grn->id)
        ->where('p.barcode', 'HSCBS42')
        ->first(['p.name', 'gi.quantity', 'gi.unit_cost', 'gi.sale_price']);

    expect(DB::table('grns')->where('tenant_id', 15)->where('reference', 'CRYSTAL-MENS-LOAFERS-OPENING-01')->count())->toBe(1)
        ->and(DB::table('products')->where('tenant_id', 15)->count())->toBe(52)
        ->and($lines->count())->toBe(52)
        ->and((float) $lines->sum('quantity'))->toBe(85.0)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 15)->whereIn('product_id', $productIds)->sum('quantity'))->toBe(85.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 15)->whereIn('product_id', $productIds)->sum('available_quantity'))->toBe(85.0)
        ->and((clone $mainCategories)->whereIn('name', ['SHOES', 'SANDLES'])->count())->toBe(2)
        ->and(DB::table('sub_categories')->where('tenant_id', 15)->whereIn('main_category_id', (clone $mainCategories)->whereIn('name', ['SHOES', 'SANDLES'])->pluck('id'))->count())->toBe(3)
        ->and(DB::table('products')->where('tenant_id', 15)->where('barcode', 'ILTAN')->value('name'))->toBe('INDIAN-ILTAN')
        ->and(DB::table('products')->where('tenant_id', 15)->where('barcode', 'HSBLS41')->exists())->toBeFalse()
        ->and($sample->name)->toBe('RIDER-HSCBS-42')
        ->and((float) $sample->quantity)->toBe(2.0)
        ->and((float) $sample->unit_cost)->toBe(2450.0)
        ->and((float) $sample->sale_price)->toBe(4290.0)
        ->and(DB::table('products')->where('tenant_id', currentTestTenant()->id)->count())->toBe(0);
});
