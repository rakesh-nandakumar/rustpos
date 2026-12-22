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

it('creates Crystal mens formal shoes and opening stock once', function (): void {
    $migration = require database_path('migrations/tenant_data/crystal/2026_12_03_000004_import_crystal_mens_formal_shoes.php');
    $migration->up();
    $migration->up();

    $grn = DB::table('grns')->where('tenant_id', 15)->where('reference', 'CRYSTAL-MENS-FORMAL-SHOES-OPENING-01')->first();
    $lines = DB::table('grn_items')->where('tenant_id', 15)->where('grn_id', $grn->id);
    $productIds = (clone $lines)->select('product_id');
    $departmentId = DB::table('departments')->where('tenant_id', 15)->whereRaw('LOWER(name) = ?', ['mens'])->value('id');
    $mainCategoryId = DB::table('main_categories')
        ->where('tenant_id', 15)
        ->where('department_id', $departmentId)
        ->where('name', 'SHOES')
        ->value('id');
    $sample = DB::table('grn_items as gi')
        ->join('products as p', 'p.id', '=', 'gi.product_id')
        ->where('gi.tenant_id', 15)
        ->where('gi.grn_id', $grn->id)
        ->where('p.barcode', 'P66BL40')
        ->first(['p.name', 'gi.quantity', 'gi.unit_cost', 'gi.sale_price']);

    expect(DB::table('grns')->where('tenant_id', 15)->where('reference', 'CRYSTAL-MENS-FORMAL-SHOES-OPENING-01')->count())->toBe(1)
        ->and(DB::table('products')->where('tenant_id', 15)->count())->toBe(58)
        ->and($lines->count())->toBe(58)
        ->and((float) $lines->sum('quantity'))->toBe(62.0)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 15)->whereIn('product_id', $productIds)->sum('quantity'))->toBe(62.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 15)->whereIn('product_id', $productIds)->sum('available_quantity'))->toBe(62.0)
        ->and(DB::table('main_categories')->where('tenant_id', 15)->where('name', 'SHOES')->count())->toBe(1)
        ->and(DB::table('sub_categories')->where('tenant_id', 15)->where('main_category_id', $mainCategoryId)->where('name', 'FORMAL SHOES')->count())->toBe(1)
        ->and(DB::table('products')->where('tenant_id', 15)->where('barcode', 'P66BL40')->count())->toBe(1)
        ->and(DB::table('products')->where('tenant_id', 15)->whereIn('barcode', ['P66BL42', 'P68BL40'])->exists())->toBeFalse()
        ->and($sample->name)->toBe('RIDERFORMAL-P66BL-40')
        ->and((float) $sample->quantity)->toBe(1.0)
        ->and((float) $sample->unit_cost)->toBe(1850.0)
        ->and((float) $sample->sale_price)->toBe(3490.0)
        ->and(DB::table('products')->where('tenant_id', currentTestTenant()->id)->count())->toBe(0);
});
