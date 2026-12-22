<?php

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Services\CurrentContext;
use App\Services\Tenancy\TenantProvisioner;
use App\Support\SortCodeGenerator;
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
        $department = Department::query()->create([
            'name' => 'Mens',
            'sort_code' => 'MENS',
            'is_active' => true,
        ]);
        $shoes = MainCategory::query()->create([
            'department_id' => $department->id,
            'name' => 'SHOES',
            'sort_code' => 'SHOES',
            'is_active' => true,
            'is_system' => false,
        ]);
        foreach (['DECKS', 'LOAFERS', 'PUMPS'] as $name) {
            SubCategory::query()->create([
                'department_id' => $department->id,
                'main_category_id' => $shoes->id,
                'name' => $name,
                'sort_code' => SortCodeGenerator::generate(SubCategory::class, $name, 'SUB'),
                'is_active' => true,
            ]);
        }
        $boots = MainCategory::query()->create([
            'department_id' => $department->id,
            'name' => 'BOOTS',
            'sort_code' => 'BOOTS',
            'is_active' => true,
            'is_system' => false,
        ]);
        $boots->delete();
    });
});

it('creates Crystal mens footwear and opening stock once, adding missing boot categories', function (): void {
    $migration = require database_path('migrations/tenant_data/crystal/2026_12_03_000002_import_crystal_mens_footwear.php');
    $migration->up();
    $migration->up();

    $departmentId = DB::table('departments')->where('tenant_id', 15)->whereRaw('LOWER(name) = ?', ['mens'])->value('id');
    $mainCategories = DB::table('main_categories')->where('tenant_id', 15)->where('department_id', $departmentId);
    $bootsId = (clone $mainCategories)->where('name', 'BOOTS')->value('id');
    $grns = DB::table('grns')->where('tenant_id', 15)->where('reference', 'like', 'CRYSTAL-MENS-FOOTWEAR-OPENING-%');
    $grnIds = (clone $grns)->pluck('id');
    $lines = DB::table('grn_items')->where('tenant_id', 15)->whereIn('grn_id', $grnIds);
    $productIds = (clone $lines)->select('product_id');
    $sample = DB::table('grn_items as gi')
        ->join('products as p', 'p.id', '=', 'gi.product_id')
        ->where('gi.tenant_id', 15)
        ->whereIn('gi.grn_id', $grnIds)
        ->where('p.barcode', 'DBFA140')
        ->first(['p.name', 'gi.quantity', 'gi.unit_cost', 'gi.sale_price']);

    expect($grns->count())->toBe(2)
        ->and(DB::table('grn_items')->where('tenant_id', 15)->where('grn_id', $grnIds[0])->count())->toBe(75)
        ->and(DB::table('grn_items')->where('tenant_id', 15)->where('grn_id', $grnIds[1])->count())->toBe(54)
        ->and(DB::table('products')->where('tenant_id', 15)->count())->toBe(129)
        ->and((float) $lines->sum('quantity'))->toBe(208.0)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 15)->whereIn('product_id', $productIds)->sum('quantity'))->toBe(208.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 15)->whereIn('product_id', $productIds)->sum('available_quantity'))->toBe(208.0)
        ->and((clone $mainCategories)->where('name', 'BOOTS')->whereNull('deleted_at')->count())->toBe(1)
        ->and(DB::table('sub_categories')->where('tenant_id', 15)->where('main_category_id', $bootsId)->whereIn('name', ['HALF ANKEL BOOTS', 'FULL ANKEL BOOTS'])->count())->toBe(2)
        ->and(DB::table('products')->where('tenant_id', 15)->where('barcode', 'PR0017')->value('name'))->toBe('PRADA-PR001-7')
        ->and(DB::table('products')->where('tenant_id', 15)->where('barcode', 'LBXBU')->value('name'))->toBe('LIBERTY-LBXBU')
        ->and($sample->name)->toBe('RIDER-DBFA1-40')
        ->and((float) $sample->quantity)->toBe(2.0)
        ->and((float) $sample->unit_cost)->toBe(2900.0)
        ->and((float) $sample->sale_price)->toBe(5990.0)
        ->and(DB::table('products')->where('tenant_id', currentTestTenant()->id)->count())->toBe(0);
});
