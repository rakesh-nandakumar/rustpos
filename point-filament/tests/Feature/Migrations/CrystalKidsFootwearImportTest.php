<?php

use App\Models\Central\Tenant;
use App\Models\Department as TenantDepartment;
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
        TenantDepartment::query()->create([
            'name' => 'KIDS',
            'sort_code' => 'KIDS',
            'is_active' => true,
        ]);
    });
});

it('creates Crystal kids categories, products, and opening stock once', function (): void {
    $migration = require database_path('migrations/tenant_data/crystal/2026_12_03_000001_import_crystal_kids_footwear.php');
    $migration->up();
    $migration->up();

    $grn = DB::table('grns')->where('tenant_id', 15)->where('reference', 'CRYSTAL-KIDS-FOOTWEAR-OPENING-01')->first();
    $products = DB::table('products')->where('tenant_id', 15);
    $departmentId = DB::table('departments')->where('tenant_id', 15)->where('name', 'KIDS')->value('id');
    $mainCategories = DB::table('main_categories')->where('tenant_id', 15)->where('department_id', $departmentId);
    $lines = DB::table('grn_items')->where('tenant_id', 15)->where('grn_id', $grn->id);
    $stock = DB::table('branch_stock')->where('tenant_id', 15);
    $batch = DB::table('grn_items as gi')
        ->join('products as p', 'p.id', '=', 'gi.product_id')
        ->where('gi.tenant_id', 15)
        ->where('gi.grn_id', $grn->id)
        ->where('p.barcode', 'BLB3103')
        ->first(['p.name', 'gi.quantity', 'gi.unit_cost', 'gi.sale_price']);

    expect($grn)->not->toBeNull()
        ->and($products->count())->toBe(32)
        ->and((clone $mainCategories)->whereIn('name', ['BOYS', 'BABY'])->count())->toBe(2)
        ->and(DB::table('sub_categories')->where('tenant_id', 15)->whereIn('main_category_id', (clone $mainCategories)->whereIn('name', ['BOYS', 'BABY'])->pluck('id'))->count())->toBe(4)
        ->and($lines->count())->toBe(32)
        ->and((float) $lines->sum('quantity'))->toBe(47.0)
        ->and((float) $stock->sum('quantity'))->toBe(47.0)
        ->and((clone $products)->where('barcode', 'LBOYBL')->value('name'))->toBe('INDIANLF-LBOYBL')
        ->and((clone $products)->where('barcode', 'BLB3103')->value('name'))->toBe('BOOT(3-10)-BLB310-3')
        ->and((float) $batch->quantity)->toBe(1.0)
        ->and((float) $batch->unit_cost)->toBe(2000.0)
        ->and((float) $batch->sale_price)->toBe(3990.0)
        ->and(DB::table('products')->where('tenant_id', currentTestTenant()->id)->count())->toBe(0);
});
