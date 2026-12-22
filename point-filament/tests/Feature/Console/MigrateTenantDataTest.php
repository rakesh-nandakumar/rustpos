<?php

use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Support\TenantDataMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Tenant data migrations live in database/migrations/tenant_data/<tenant>,
 * their files in database/data/<tenant>. `migrate` runs the schema only;
 * `migrate:tenant` (and GET /migrate/tenant/<tenant>) runs one tenant's.
 */
const MTD_CRYSTAL = [
    '2026_12_03_000001_import_crystal_kids_footwear',
    '2026_12_03_000002_import_crystal_mens_footwear',
    '2026_12_03_000003_import_crystal_mens_loafers',
    '2026_12_03_000004_import_crystal_mens_formal_shoes',
    '2026_12_03_000005_import_crystal_ladies_de_leathera',
    '2026_12_03_000006_update_crystal_ladies_de_leathera_barcodes',
];

it('keeps one folder of migrations and one of data per tenant', function (): void {
    expect(TenantDataMigrations::folders())->toBe(['crystal', 'diamond', 'shoe-lala', 'visvam-traders']);

    foreach (TenantDataMigrations::folders() as $folder) {
        expect(TenantDataMigrations::migrations($folder))->not->toBeEmpty();
    }

    expect(TenantDataMigrations::migrations('crystal'))->toBe(MTD_CRYSTAL)
        ->and(glob(database_path('data/*.json')))->toBe([])
        ->and(is_dir(database_path('visvams-data')))->toBeFalse();
});

it('reads every data file a tenant migration names from that tenant\'s data folder', function (): void {
    foreach (TenantDataMigrations::folders() as $folder) {
        foreach (glob(TenantDataMigrations::path($folder).'/*.php') as $migration) {
            preg_match_all("/database_path\\('data\\/([^']*)'/", file_get_contents($migration), $matches);

            foreach ($matches[1] as $relative) {
                expect($relative)->toStartWith($folder.'/');
            }
        }
    }

    // The JSON files the migrations read by name are all where they say.
    foreach (['crystal' => 4, 'diamond' => 1, 'shoe-lala' => 28, 'visvam-traders' => 2] as $folder => $count) {
        expect(glob(TenantDataMigrations::dataPath($folder).'/*.json'))->toHaveCount($count);
    }
});

it('leaves tenant data out of a normal migrate', function (): void {
    $ran = DB::table('migrations')->pluck('migration')->all();

    foreach (TenantDataMigrations::folders() as $folder) {
        expect(array_intersect(TenantDataMigrations::migrations($folder), $ran))->toBe([]);
    }

    expect($ran)->toContain('2026_11_17_120000_create_visvams_import_tables');
});

it('finds a tenant folder by its name, slug, id or business name', function (): void {
    expect(TenantDataMigrations::resolve('crystal'))->toBe('crystal')
        ->and(TenantDataMigrations::resolve('CRYSTAL'))->toBe('crystal')
        ->and(TenantDataMigrations::resolve('Shoe Lala'))->toBe('shoe-lala')
        ->and(TenantDataMigrations::resolve('visvam_traders'))->toBe('visvam-traders')
        ->and(TenantDataMigrations::resolve('nobody'))->toBeNull();

    $tenant = Tenant::create(['name' => 'VISVAM TRADERS', 'slug' => 'vt-main-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    expect(TenantDataMigrations::resolve((string) $tenant->id))->toBe('visvam-traders')
        ->and(TenantDataMigrations::resolve($tenant->slug))->toBe('visvam-traders');
});

it('runs only the named tenant\'s migrations, once', function (): void {
    expect(TenantDataMigrations::pending('crystal'))->toBe(MTD_CRYSTAL);

    expect(Artisan::call('migrate:tenant', ['tenant' => 'crystal', '--force' => true]))->toBe(0);

    $ran = DB::table('migrations')->pluck('migration')->all();
    expect(array_values(array_intersect(MTD_CRYSTAL, $ran)))->toBe(MTD_CRYSTAL)
        ->and(TenantDataMigrations::pending('crystal'))->toBe([])
        ->and(array_intersect(TenantDataMigrations::migrations('diamond'), $ran))->toBe([]);

    Artisan::call('migrate:tenant', ['tenant' => 'crystal', '--force' => true]);
    expect(Artisan::output())->toContain('Nothing to migrate');
});

it('counts a migration that ran before it moved into its tenant folder as run', function (): void {
    DB::table('migrations')->insert(['migration' => MTD_CRYSTAL[0], 'batch' => 1]);

    expect(TenantDataMigrations::pending('crystal'))->toBe(array_slice(MTD_CRYSTAL, 1));
});

it('lists the folders, and refuses one that does not exist', function (): void {
    expect(Artisan::call('migrate:tenant'))->toBe(0);
    expect(Artisan::output())->toContain('shoe-lala')->toContain('visvam-traders');

    expect(Artisan::call('migrate:tenant', ['tenant' => 'nobody']))->toBe(1);
});

it('reports status without running anything', function (): void {
    expect(Artisan::call('migrate:tenant', ['tenant' => 'diamond', '--status' => true]))->toBe(0);
    expect(Artisan::output())->toContain('2026_12_06_100000_import_diamond_v_auto_lanka_catalogue')
        ->and(TenantDataMigrations::pending('diamond'))->toHaveCount(3);
});

it('runs a tenant\'s migrations from /migrate/tenant for a landlord only', function (): void {
    $this->get(url('/migrate/tenant/crystal'))->assertRedirect();
    expect(TenantDataMigrations::pending('crystal'))->toHaveCount(6);

    $admin = CentralAdmin::create(['name' => 'Landlord', 'email' => 'landlord-'.uniqid().'@vellix.test', 'password' => bcrypt('password'), 'is_active' => true]);
    $this->actingAs($admin, 'central');

    $this->get(url('/migrate/tenant'))->assertOk()->assertSee('crystal');
    $this->get(url('/migrate/tenant/crystal?status=1'))->assertOk()->assertSee('Pending');
    expect(TenantDataMigrations::pending('crystal'))->toHaveCount(6);

    $this->get(url('/migrate/tenant/nobody'))->assertNotFound();

    $this->get(url('/migrate/tenant/crystal'))->assertOk()->assertSee('php artisan migrate:tenant crystal --force');
    expect(TenantDataMigrations::pending('crystal'))->toBe([]);
});
