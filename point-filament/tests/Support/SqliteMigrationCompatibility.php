<?php

namespace Tests\Support;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationEvent;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;

/**
 * Lets the suite's SQLite database run a few shipped migrations that were only
 * ever exercised on MySQL. Shipped migrations are not edited (they would not
 * re-run where they already have), so what SQLite needs is done around them.
 */
final class SqliteMigrationCompatibility
{
    public static function install(Application $app): void
    {
        if ($app['config']->get('database.default') !== 'sqlite') {
            return;
        }

        $events = $app->make(Dispatcher::class);
        $events->listen(MigrationStarted::class, fn (MigrationStarted $event) => self::before(self::name($event)));
        $events->listen(MigrationEnded::class, fn (MigrationEnded $event) => self::after(self::name($event)));
    }

    private static function before(string $migration): void
    {
        match ($migration) {
            // SQLite will not drop a column that an index still covers.
            '2026_11_25_000001_remove_test_instance_module' => self::dropTenantParentIndex(),
            // Adding a foreign key rebuilds the table, and SQLite then refuses
            // the rename because a reporting view reads it.
            '2026_11_25_135655_add_department_id_to_main_categories_table',
            '2026_11_25_180051_add_department_id_to_sub_categories_table' => DB::statement('PRAGMA legacy_alter_table=ON'),
            // UPDATE ... JOIN is MySQL syntax.
            '2026_11_25_180110_backfill_department_id_to_sub_categories' => self::translateDepartmentBackfill(),
            // SET FOREIGN_KEY_CHECKS and ALTER ... MODIFY are MySQL only.
            '2026_12_17_105838_make_from_branch_id_nullable_raw' => self::skipMysqlOnlyStatements(),
            default => null,
        };
    }

    private static function skipMysqlOnlyStatements(): void
    {
        DB::connection()->beforeExecuting(function (string &$query): void {
            if (str_starts_with($query, 'SET FOREIGN_KEY_CHECKS') || str_starts_with($query, 'ALTER TABLE stock_transfers MODIFY')) {
                $query = 'SELECT 1';
            }
        });
    }

    private static function after(string $migration): void
    {
        match ($migration) {
            '2026_11_25_135655_add_department_id_to_main_categories_table',
            '2026_11_25_180051_add_department_id_to_sub_categories_table' => DB::statement('PRAGMA legacy_alter_table=OFF'),
            default => null,
        };
    }

    private static function dropTenantParentIndex(): void
    {
        if (Schema::hasIndex('tenants', 'tenants_parent_tenant_id_index')) {
            Schema::table('tenants', fn (Blueprint $table) => $table->dropIndex('tenants_parent_tenant_id_index'));
        }
    }

    private static function translateDepartmentBackfill(): void
    {
        DB::connection()->beforeExecuting(function (string &$query, array &$bindings, Connection $connection): void {
            if (str_contains($query, 'UPDATE sub_categories sc') && str_contains($query, 'LEFT JOIN main_categories mc')) {
                $query = 'UPDATE sub_categories SET department_id = (SELECT mc.department_id FROM main_categories mc WHERE mc.id = sub_categories.main_category_id) WHERE department_id IS NULL';
            }
        });
    }

    private static function name(MigrationEvent $event): string
    {
        return basename((string) (new ReflectionClass($event->migration))->getFileName(), '.php');
    }
}
