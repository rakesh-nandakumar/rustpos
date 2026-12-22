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
            'name' => 'Ladies',
            'sort_code' => 'LADIES',
            'is_active' => true,
        ]);
    });
});

it('creates separate Crystal DE LEATHERA colour products with opening stock once', function (): void {
    $migration = require database_path('migrations/tenant_data/crystal/2026_12_03_000005_import_crystal_ladies_de_leathera.php');
    $migration->up();
    $migration->up();

    $references = ['CRYSTAL-LADIES-DE-LEATHERA-OPENING-01', 'CRYSTAL-LADIES-DE-LEATHERA-OPENING-02', 'CRYSTAL-LADIES-DE-LEATHERA-OPENING-03'];
    $grns = DB::table('grns')->where('tenant_id', 15)->whereIn('reference', $references);
    $lines = DB::table('grn_items')->where('tenant_id', 15)->whereIn('grn_id', $grns->select('id'));
    $productIds = (clone $lines)->select('product_id');
    $departmentId = DB::table('departments')->where('tenant_id', 15)->whereRaw('LOWER(name) = ?', ['ladies'])->value('id');
    $mainCategoryId = DB::table('main_categories')
        ->where('tenant_id', 15)
        ->where('department_id', $departmentId)
        ->where('name', 'HEELS')
        ->value('id');
    $samples = DB::table('grn_items as gi')
        ->join('products as p', 'p.id', '=', 'gi.product_id')
        ->where('gi.tenant_id', 15)
        ->whereIn('gi.grn_id', $grns->select('id'))
        ->whereIn('p.barcode', ['AZ00135-BLACK', 'AZ00135-ROSEGOLD'])
        ->orderBy('p.barcode')
        ->get(['p.name', 'p.barcode', 'gi.quantity', 'gi.unit_cost', 'gi.sale_price'])
        ->keyBy('barcode');
    $attributes = DB::table('product_attributes as pa')
        ->join('products as p', 'p.id', '=', 'pa.product_id')
        ->whereIn('p.barcode', ['AZ00135-BLACK', 'AZ00135-ROSEGOLD'])
        ->orderBy('p.barcode')
        ->orderBy('pa.key')
        ->get(['p.barcode', 'pa.key', 'pa.value'])
        ->groupBy('barcode');

    expect($grns->count())->toBe(3)
        ->and(DB::table('products')->where('tenant_id', 15)->count())->toBe(168)
        ->and($lines->count())->toBe(168)
        ->and((float) $lines->sum('quantity'))->toBe(211.0)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 15)->whereIn('product_id', $productIds)->sum('quantity'))->toBe(211.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 15)->whereIn('product_id', $productIds)->sum('available_quantity'))->toBe(211.0)
        ->and(DB::table('main_categories')->where('tenant_id', 15)->where('name', 'HEELS')->count())->toBe(1)
        ->and(DB::table('sub_categories')->where('tenant_id', 15)->where('main_category_id', $mainCategoryId)->whereIn('name', ['GENERAL', 'GLASS'])->count())->toBe(2)
        ->and($samples->count())->toBe(2)
        ->and($samples['AZ00135-BLACK']->name)->toBe('DE LEATHERA-AZ001-35 - Black')
        ->and((float) $samples['AZ00135-BLACK']->quantity)->toBe(1.0)
        ->and((float) $samples['AZ00135-BLACK']->unit_cost)->toBe(1550.0)
        ->and((float) $samples['AZ00135-BLACK']->sale_price)->toBe(2990.0)
        ->and($samples['AZ00135-ROSEGOLD']->name)->toBe('DE LEATHERA-AZ001-35 - Rose Gold')
        ->and((float) $samples['AZ00135-ROSEGOLD']->quantity)->toBe(3.0)
        ->and($attributes['AZ00135-BLACK']->pluck('value', 'key')->all())->toBe(['Color' => 'Black', 'Heel' => '010'])
        ->and($attributes['AZ00135-ROSEGOLD']->pluck('value', 'key')->all())->toBe(['Color' => 'Rose Gold', 'Heel' => '010'])
        ->and(DB::table('products')->where('tenant_id', 15)->where('barcode', 'AZ00135')->exists())->toBeFalse()
        ->and(DB::table('products')->where('tenant_id', currentTestTenant()->id)->count())->toBe(0);
});
