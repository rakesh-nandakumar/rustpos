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

it('updates only Crystal DE LEATHERA barcodes to the three-letter colour format', function (): void {
    $import = require database_path('migrations/tenant_data/crystal/2026_12_03_000005_import_crystal_ladies_de_leathera.php');
    $import->up();

    $before = DB::table('products')->where('tenant_id', 15)->where('barcode', 'AZ00135-BLACK')->first();
    $update = require database_path('migrations/tenant_data/crystal/2026_12_03_000006_update_crystal_ladies_de_leathera_barcodes.php');
    $update->up();
    $update->up();

    $after = DB::table('products')->where('tenant_id', 15)->where('id', $before->id)->first();
    $example = DB::table('products')->where('tenant_id', 15)->where('barcode', 'QT05139SIL')->first();
    $source = json_decode(file_get_contents(database_path('data/crystal/crystal_ladies_de_leathera_inventory_20261203.json')), true, 512, JSON_THROW_ON_ERROR);
    $oldBarcodes = array_map(static function (array $entry): string {
        $colour = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($entry['colour'])));

        return trim($entry['barcode']).'-'.$colour;
    }, $source);
    $newBarcodes = array_map(static function (array $entry): string {
        $colour = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($entry['colour'])));

        return trim($entry['barcode']).substr($colour, 0, 3);
    }, $source);

    expect($after->barcode)->toBe('AZ00135BLA')
        ->and($after->name)->toBe($before->name)
        ->and($after->sku)->toBe($before->sku)
        ->and($after->updated_at)->toBe($before->updated_at)
        ->and($example->name)->toBe('DE LEATHERA-QT051-39 - Silver')
        ->and(DB::table('products')->where('tenant_id', 15)->whereIn('barcode', $oldBarcodes)->count())->toBe(0)
        ->and(DB::table('products')->where('tenant_id', 15)->whereIn('barcode', $newBarcodes)->count())->toBe(168)
        ->and(DB::table('products')->where('tenant_id', 15)->whereIn('barcode', $newBarcodes)->distinct('barcode')->count('barcode'))->toBe(168)
        ->and(DB::table('grns')->where('tenant_id', 15)->where('reference', 'like', 'CRYSTAL-LADIES-DE-LEATHERA-OPENING-%')->count())->toBe(3)
        ->and((float) DB::table('grn_items')->where('tenant_id', 15)->sum('quantity'))->toBe(211.0)
        ->and(DB::table('product_attributes as pa')
            ->join('products as p', 'p.id', '=', 'pa.product_id')
            ->where('p.tenant_id', 15)
            ->where('pa.key', 'Color')
            ->count())->toBe(168)
        ->and(DB::table('products')->where('tenant_id', currentTestTenant()->id)->count())->toBe(0);
});
