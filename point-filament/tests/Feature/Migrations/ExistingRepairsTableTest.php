<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function withRepairsMigrationDatabase(Closure $test): void
{
    $defaultConnection = config('database.default');
    config([
        'database.default' => 'repairs_migration_test',
        'database.connections.repairs_migration_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
    ]);
    DB::purge('repairs_migration_test');

    try {
        foreach (['invoices', 'invoice_items', 'customers', 'warehouses', 'statuses', 'users'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
        }
        $test();
    } finally {
        DB::disconnect('repairs_migration_test');
        DB::purge('repairs_migration_test');
        config([
            'database.default' => $defaultConnection,
            'database.connections.repairs_migration_test' => null,
        ]);
    }
}

it('accepts a compatible existing repairs table and preserves its records', function (): void {
    withRepairsMigrationDatabase(function (): void {
        $migration = require database_path('migrations/2026_12_02_100001_create_repairs_table.php');
        $migration->up();
        DB::table('statuses')->insert(['id' => 1]);
        DB::table('repairs')->insert([
            'tenant_id' => 1, 'repair_number' => 'R-1', 'invoice_number' => 'INV-1',
            'product_name' => 'Shoes', 'status_id' => 1, 'received_at' => now(),
        ]);

        $exitCode = Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_02_100001_create_repairs_table.php',
            '--force' => true,
        ]);
        expect($exitCode)->toBe(0)
            ->and(DB::table('migrations')->where('migration', '2026_12_02_100001_create_repairs_table')->count())->toBe(1)
            ->and(DB::table('repairs')->where('repair_number', 'R-1')->count())->toBe(1)
            ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'contains repair records')
            ->and(DB::table('repairs')->where('repair_number', 'R-1')->count())->toBe(1);
    });
});

it('refuses an incomplete existing repairs table instead of marking it as complete', function (): void {
    withRepairsMigrationDatabase(function (): void {
        Schema::create('repairs', function (Blueprint $table): void {
            $table->id();
            $table->string('repair_number');
        });
        DB::table('repairs')->insert(['repair_number' => 'R-1']);
        $migration = require database_path('migrations/2026_12_02_100001_create_repairs_table.php');

        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'missing column tenant_id')
            ->and(DB::table('repairs')->where('repair_number', 'R-1')->count())->toBe(1);
    });
});

it('refuses a repairs table missing the tenant-specific unique constraint', function (): void {
    withRepairsMigrationDatabase(function (): void {
        $migration = require database_path('migrations/2026_12_02_100001_create_repairs_table.php');
        $migration->up();
        Schema::table('repairs', fn (Blueprint $table) => $table->dropUnique('repairs_tenant_id_repair_number_unique'));

        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'missing index tenant_id, repair_number');
    });
});
