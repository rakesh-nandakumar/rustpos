<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Lookups\UnitOfMeasure;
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
        'id' => 10,
        'name' => 'SHOE LALA',
        'slug' => 'shoe-lala',
        'status' => Tenant::STATUS_ACTIVE,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    app(TenantProvisioner::class)->provision(Tenant::query()->findOrFail(10), [
        'name' => 'Shoe Lala Owner',
        'email' => 'owner@shoe-lala.test',
    ]);
});

it('imports NICEY opening stock into Main Branch when other active branches exist', function (): void {
    $existingProductId = null;
    app(CurrentContext::class)->runForTenant(Tenant::query()->findOrFail(10), function (): void {
        Branch::query()->create(['name' => 'Second Branch', 'is_active' => true]);
    });
    app(CurrentContext::class)->runForTenant(Tenant::query()->findOrFail(10), function () use (&$existingProductId): void {
        $main = MainCategory::query()->firstOrCreate(
            ['name' => 'LADIES'],
            ['sort_code' => SortCodeGenerator::generate(MainCategory::class, 'LADIES', 'CAT'), 'is_active' => true, 'is_system' => false],
        );
        $sub = SubCategory::query()->firstOrCreate(
            ['main_category_id' => $main->id, 'name' => 'HEELS'],
            ['sort_code' => SortCodeGenerator::generate(SubCategory::class, 'HEELS', 'SUB'), 'is_active' => true],
        );
        $unit = UnitOfMeasure::findByCode(UnitOfMeasure::EACH);
        $product = Product::query()->create([
            'name' => 'Existing NICEY shoe',
            'sku' => 'OLD-P46BL37',
            'barcode' => 'P46BL37',
            'main_category_id' => $main->id,
            'sub_category_id' => $sub->id,
            'base_unit_id' => $unit->id,
            'is_active' => true,
            'vat_rate' => 0,
        ] + $unit->trackingDefaults());
        $existingProductId = $product->id;
    });

    $migration = require database_path('migrations/tenant_data/shoe-lala/2026_11_21_000001_import_nicey_ladies_heels_inventory.php');
    $migration->up();
    $migration->up();

    $mainBranchId = DB::table('warehouses')->where('tenant_id', 10)->where('name', 'Main Branch')->value('id');
    $grns = DB::table('grns')->where('tenant_id', 10)->where('reference', 'like', 'NICEY-HEELS-T10-OPENING-%');
    $grnIds = (clone $grns)->pluck('id');
    $existingProductLine = DB::table('grn_items')
        ->whereIn('grn_id', $grnIds)
        ->where('product_id', $existingProductId);

    expect($grns->count())->toBe(2)
        ->and(DB::table('grns')->whereIn('id', $grnIds)->where('branch_id', $mainBranchId)->count())->toBe(2)
        ->and(DB::table('grn_items')->whereIn('grn_id', $grnIds)->count())->toBe(96)
        ->and($existingProductLine->count())->toBe(1)
        ->and(DB::table('products')->where('tenant_id', 10)->count())->toBe(96)
        ->and((float) DB::table('grn_items')->whereIn('grn_id', $grnIds)->sum('quantity'))->toBe(159.0);
});
