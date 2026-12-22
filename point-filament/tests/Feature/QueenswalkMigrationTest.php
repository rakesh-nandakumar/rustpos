<?php

use App\Models\Central\Tenant;
use App\Services\CurrentContext;
use App\Services\Tenancy\TenantProvisioner;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\Artisan;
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
    $tenant = Tenant::query()->findOrFail(10);
    app(TenantProvisioner::class)->provision($tenant, [
        'name' => 'Shoe Lala Owner',
        'email' => 'owner@shoe-lala.test',
    ]);
});

it('imports Queenswalk heels once for SHOE LALA with matching products and stock', function (): void {
    $migration = require database_path('migrations/tenant_data/shoe-lala/2026_11_03_000004_import_queenswalk_heels_for_shoe_lala.php');
    $migration->up();
    $migration->up();

    $products = DB::table('products')->where('tenant_id', 10)->where('sku', 'like', 'QW-%');
    expect((clone $products)->count())->toBe(147)
        ->and((clone $products)->where('barcode', 'Z17035')->value('name'))->toBe('QW-Z-170-35-LTTO');

    $grns = DB::table('grns')->where('tenant_id', 10)->where('reference', 'like', 'QW-HEELS-T10-OPENING-%');
    $grnIds = (clone $grns)->pluck('id');
    expect($grnIds)->toHaveCount(2)
        ->and(DB::table('grn_items')->whereIn('grn_id', $grnIds)->count())->toBe(147)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 10)->sum('quantity'))->toBe(194.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 10)->sum('available_quantity'))->toBe(194.0)
        ->and(DB::table('stock_movements')->where('tenant_id', 10)->count())->toBe(147)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 10)->where('product_id', (clone $products)->where('barcode', 'Z17035')->value('id'))->value('sale_price'))->toBe(3290.0);

    app(CurrentContext::class)->runForTenant(currentTestTenant(), function (): void {
        expect(DB::table('products')->where('tenant_id', app(CurrentContext::class)->tenantId())->where('sku', 'like', 'QW-%')->count())->toBe(0);
    });
});

it('imports MM heels separately after Queenswalk without duplicating stock', function (): void {
    $migrationNames = [
        '2026_11_03_000004_import_queenswalk_heels_for_shoe_lala',
        '2026_11_03_000005_import_mm_heels_for_shoe_lala',
    ];
    DB::table('migrations')->whereIn('migration', $migrationNames)->delete();
    foreach ($migrationNames as $name) {
        expect(Artisan::call('migrate', ['--path' => "database/migrations/tenant_data/shoe-lala/{$name}.php", '--force' => true]))->toBe(0);
    }

    $mm = require database_path('migrations/tenant_data/shoe-lala/2026_11_03_000005_import_mm_heels_for_shoe_lala.php');
    $mm->up();

    $products = DB::table('products')->where('tenant_id', 10);
    $mmProducts = (clone $products)->where('sku', 'like', 'MM-%');
    $mmGrn = DB::table('grns')->where('tenant_id', 10)->where('reference', 'MM-HEELS-T10-OPENING-01')->first();

    expect((clone $mmProducts)->count())->toBe(63)
        ->and((clone $products)->count())->toBe(210)
        ->and($mmGrn)->not->toBeNull()
        ->and(DB::table('grn_items')->where('grn_id', $mmGrn->id)->count())->toBe(63)
        ->and((float) DB::table('grn_items')->where('grn_id', $mmGrn->id)->sum('quantity'))->toBe(81.0)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 10)->sum('quantity'))->toBe(275.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 10)->sum('available_quantity'))->toBe(275.0)
        ->and(DB::table('stock_movements')->where('tenant_id', 10)->count())->toBe(210)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 10)->where('product_id', (clone $mmProducts)->where('barcode', '132GO36')->value('id'))->value('sale_price'))->toBe(3790.0);
});

it('posts all five additional inventory files once with separate receipts', function (): void {
    $additional = require database_path('migrations/tenant_data/shoe-lala/2026_11_03_000006_import_additional_shoe_lala_inventory.php');
    $embedded = (new ReflectionClass($additional))->getReflectionConstant('ITEMS')->getValue();
    foreach ($embedded as $file => $rows) {
        $source = json_decode(file_get_contents(database_path('data/shoe-lala/'.$file)), true, 512, JSON_THROW_ON_ERROR);
        $expected = array_map(static fn (array $row): array => [
            $row['item_name'], $row['barcode'], $row['quantity'], $row['purchase_price'], $row['selling_price'],
        ], $source['inventory']);
        expect($rows)->toBe($expected);
    }

    $migrationNames = [
        '2026_11_03_000004_import_queenswalk_heels_for_shoe_lala',
        '2026_11_03_000005_import_mm_heels_for_shoe_lala',
        '2026_11_03_000006_import_additional_shoe_lala_inventory',
    ];
    DB::table('migrations')->whereIn('migration', $migrationNames)->delete();
    foreach ($migrationNames as $name) {
        expect(Artisan::call('migrate', ['--path' => "database/migrations/tenant_data/shoe-lala/{$name}.php", '--force' => true]))->toBe(0);
    }

    $additional->up();

    $expectedReceipts = [
        'LH2-T10-OPENING' => [72, 73, 1],
        'CBOX-T10-OPENING' => [12, 12, 1],
        'DIND-T10-OPENING' => [54, 58, 1],
        'CIND-T10-OPENING' => [85, 89, 2],
        'LH1-T10-OPENING' => [22, 25, 1],
    ];
    foreach ($expectedReceipts as $reference => [$rows, $units, $grnCount]) {
        $grnIds = DB::table('grns')->where('tenant_id', 10)->where('reference', 'like', $reference.'-%')->pluck('id');
        expect($grnIds)->toHaveCount($grnCount)
            ->and(DB::table('grn_items')->where('tenant_id', 10)->whereIn('grn_id', $grnIds)->count())->toBe($rows)
            ->and((float) DB::table('grn_items')->where('tenant_id', 10)->whereIn('grn_id', $grnIds)->sum('quantity'))->toBe((float) $units);
    }

    expect(DB::table('products')->where('tenant_id', 10)->count())->toBe(455)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 10)->sum('quantity'))->toBe(532.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 10)->sum('available_quantity'))->toBe(532.0)
        ->and(DB::table('stock_movements')->where('tenant_id', 10)->count())->toBe(455)
        ->and(DB::table('products')->where('tenant_id', 10)->where('barcode', 'NCA100137')->value('sku'))->toBe('NCA1-NCA1001-37-LCKT')
        ->and(DB::table('products')->where('tenant_id', 10)->where('barcode', 'NCA100137')->value('name'))->toBe('NCA1 - NCA1001 - 37 - LCKT')
        ->and(DB::table('products')->where('tenant_id', 10)->where('barcode', 'CBOXW35')->exists())->toBeTrue()
        ->and(DB::table('products')->where('tenant_id', 10)->where('barcode', 'KDIND0017')->exists())->toBeTrue()
        ->and(DB::table('products')->where('tenant_id', 10)->where('barcode', 'CIND0018')->exists())->toBeTrue()
        ->and(DB::table('products')->where('tenant_id', 10)->where('barcode', 'FC00137')->exists())->toBeTrue()
        ->and(DB::table('main_categories')->where('tenant_id', 10)->where('name', 'KIDS')->exists())->toBeTrue()
        ->and(DB::table('sub_categories')->where('tenant_id', 10)->where('name', 'DECKS')->exists())->toBeTrue()
        ->and(DB::table('sub_categories')->where('tenant_id', 10)->where('name', 'Court Shoes')->exists())->toBeTrue();
});

it('imports ladies heels inventory 3 once from embedded source rows', function (): void {
    $name = '2026_11_03_000007_import_ladies_heels_inventory_3_for_shoe_lala';
    $migration = require database_path("migrations/tenant_data/shoe-lala/{$name}.php");
    $embedded = (new ReflectionClass($migration))->getReflectionConstant('ITEMS')->getValue();
    $source = json_decode(file_get_contents(database_path('data/shoe-lala/ladies_heels_inventory_3.json')), true, 512, JSON_THROW_ON_ERROR);
    $expected = array_map(static fn (array $row): array => [
        $row['item_name'], $row['barcode'], $row['quantity'], $row['purchase_price'], $row['selling_price'],
    ], $source['inventory']);
    expect($embedded)->toBe($expected);

    $allMigrations = [
        '2026_11_03_000004_import_queenswalk_heels_for_shoe_lala',
        '2026_11_03_000005_import_mm_heels_for_shoe_lala',
        '2026_11_03_000006_import_additional_shoe_lala_inventory',
        $name,
    ];
    DB::table('migrations')->whereIn('migration', $allMigrations)->delete();
    foreach ($allMigrations as $pending) {
        expect(Artisan::call('migrate', ['--path' => "database/migrations/tenant_data/shoe-lala/{$pending}.php", '--force' => true]))->toBe(0);
    }
    $migration->up();

    $grn = DB::table('grns')->where('tenant_id', 10)->where('reference', 'LH3-T10-OPENING-01')->first();
    expect($grn)->not->toBeNull()
        ->and(DB::table('grn_items')->where('tenant_id', 10)->where('grn_id', $grn->id)->count())->toBe(30)
        ->and((float) DB::table('grn_items')->where('tenant_id', 10)->where('grn_id', $grn->id)->sum('quantity'))->toBe(35.0)
        ->and(DB::table('products')->where('tenant_id', 10)->count())->toBe(485)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 10)->sum('quantity'))->toBe(567.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 10)->sum('available_quantity'))->toBe(567.0)
        ->and(DB::table('stock_movements')->where('tenant_id', 10)->count())->toBe(485)
        ->and(DB::table('products')->where('tenant_id', 10)->where('barcode', 'LC0016')->value('name'))->toBe('LC001 - LC001 - 6 - ALLT')
        ->and(DB::table('products')->where('tenant_id', 10)->where('barcode', 'LC0016')->value('sku'))->toBe('LC001-LC001-6-ALLT');
});

it('imports six more SHOE LALA files with compact uppercase names and shared kids stock', function (): void {
    $name = '2026_11_04_000001_import_six_shoe_lala_inventory_files';
    $migration = require database_path("migrations/tenant_data/shoe-lala/{$name}.php");
    $embedded = (new ReflectionClass($migration))->getReflectionConstant('ITEMS')->getValue();
    foreach ($embedded as $file => $rows) {
        $source = json_decode(file_get_contents(database_path('data/shoe-lala/'.$file)), true, 512, JSON_THROW_ON_ERROR);
        $expected = array_map(static fn (array $row): array => [
            $row['item_name'], $row['barcode'], $row['quantity'], $row['purchase_price'], $row['selling_price'],
        ], $source['inventory']);
        expect($rows)->toBe($expected);
    }

    $allMigrations = [
        '2026_11_03_000004_import_queenswalk_heels_for_shoe_lala',
        '2026_11_03_000005_import_mm_heels_for_shoe_lala',
        '2026_11_03_000006_import_additional_shoe_lala_inventory',
        '2026_11_03_000007_import_ladies_heels_inventory_3_for_shoe_lala',
        $name,
    ];
    DB::table('migrations')->whereIn('migration', $allMigrations)->delete();
    foreach ($allMigrations as $pending) {
        expect(Artisan::call('migrate', ['--path' => "database/migrations/tenant_data/shoe-lala/{$pending}.php", '--force' => true]))->toBe(0);
    }
    $migration->up();

    foreach ([
        'NICEY-T10-OPENING' => [48, 80],
        'GKITO-T10-OPENING' => [44, 60],
        'GCHAP-T10-OPENING' => [35, 42],
        'AERO-T10-OPENING' => [6, 6],
        'KBOYS-T10-OPENING' => [40, 43],
        'KGIRLS-T10-OPENING' => [37, 37],
    ] as $reference => [$rows, $units]) {
        $ids = DB::table('grns')->where('tenant_id', 10)->where('reference', 'like', $reference.'-%')->pluck('id');
        expect($ids)->toHaveCount(1)
            ->and(DB::table('grn_items')->where('tenant_id', 10)->whereIn('grn_id', $ids)->count())->toBe($rows)
            ->and((float) DB::table('grn_items')->where('tenant_id', 10)->whereIn('grn_id', $ids)->sum('quantity'))->toBe((float) $units);
    }

    $products = DB::table('products')->where('tenant_id', 10);
    expect((clone $products)->count())->toBe(684)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 10)->sum('quantity'))->toBe(835.0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 10)->sum('available_quantity'))->toBe(835.0)
        ->and(DB::table('stock_movements')->where('tenant_id', 10)->count())->toBe(695)
        ->and((clone $products)->where('barcode', 'P20BR36')->value('name'))->toBe('NICEY-P20BR-36-BCTT-BR')
        ->and((clone $products)->where('barcode', 'KS2002W1')->count())->toBe(1)
        ->and((float) DB::table('branch_stock')->where('tenant_id', 10)->where('product_id', (clone $products)->where('barcode', 'KS2002W1')->value('id'))->sum('quantity'))->toBe(2.0)
        ->and((clone $products)->where('name', 'like', '% %')->count())->toBeGreaterThan(0);

    $newProductNames = (clone $products)->whereIn('barcode', array_column(array_merge(...array_values($embedded)), 1))->pluck('name');
    foreach ($newProductNames as $productName) {
        expect($productName)->toBe(strtoupper($productName))->not->toContain(' ');
    }
});
