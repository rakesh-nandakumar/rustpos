<?php

namespace App\Services\Tenancy\DatabaseTransfer;

use App\Models\Central\Tenant;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Master Control → tenant → "Migrate to test server".
 *
 * Replaces ONE tenant's data on the test server (config:
 * database.connections.test_instance) with a copy of that tenant's live data.
 * Nothing else on the test server is touched: its other tenants, its users,
 * its platform settings, permissions, Master Control admins and its schema
 * all stay exactly as they are.
 *
 *  - The tenant is matched on the test server by its slug (its address). If
 *    it is not there yet it is created; if it is, its `tenants` row is
 *    updated from live and keeps its test-server id.
 *  - The tenant's business rows on the test server are deleted and live's are
 *    inserted: the same definition of "a business's data" and the same code
 *    path as "Import database" ({@see TransferSchema},
 *    {@see TenantDatabaseService::replace()}). The rows get new IDs on the
 *    test server, so they can never overwrite or collide with another tenant's.
 *  - Everything on the test server happens in one transaction: if any step
 *    fails, the test server is left exactly as it was.
 *
 * Live is only ever read, inside one REPEATABLE READ transaction, so the copy
 * is a consistent snapshot even while the business keeps trading.
 *
 * The test server's database must already have this app's tables (run
 * "php artisan migrate" there) and must not be behind live: a table or column
 * live has but the test server does not is refused rather than silently dropped.
 * Newer tables and columns on the test server are fine.
 *
 * Only offered on the live instance: when the default connection IS the test
 * database (i.e. this code runs on the test server), {@see available()} is false.
 */
final class TestServerMigrationService
{
    public const CONNECTION = 'test_instance';

    /** The confirm button stays locked this long; the server enforces it too. */
    public const CONFIRM_SECONDS = 5;

    /** The button is shown only on the live instance, with a separate test database configured. */
    public function available(): bool
    {
        $test = config('database.connections.'.self::CONNECTION);
        if (! is_array($test) || blank($test['database'] ?? null)) {
            return false;
        }

        return ! $this->sameDatabase(config('database.connections.'.config('database.default')) ?? [], $test);
    }

    public function testDatabaseName(): string
    {
        return (string) config('database.connections.'.self::CONNECTION.'.database');
    }

    /**
     * @return array{tables: int, rows: int}
     *
     * @throws TransferException
     */
    public function migrate(Tenant $tenant): array
    {
        if (! $this->available()) {
            throw new TransferException('Migrating to the test server is only available on the live instance.');
        }

        $live = DB::connection();
        if (! in_array($live->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new TransferException('Migrating to the test server needs MySQL.');
        }

        try {
            $test = DB::connection(self::CONNECTION);
            $test->getPdo();
        } catch (Throwable $e) {
            report($e);
            throw new TransferException('Cannot connect to the test database ('.$this->testDatabaseName().'). Check the T_DB_* settings in .env.', previous: $e);
        }

        // Settings can alias (localhost vs 127.0.0.1, a socket…). Ask the servers themselves.
        $identity = fn (Connection $c): string => json_encode((array) $c->selectOne('select @@hostname as host, @@port as port, database() as db'));
        if ($identity($live) === $identity($test)) {
            throw new TransferException('The test connection points at the live database. Nothing was changed.');
        }

        return app(TenantDatabaseService::class)->withTenantLock(
            $tenant,
            fn (): array => $this->run($live, $test, $tenant),
            maintenance: false,
        );
    }

    /** @return array{tables: int, rows: int} */
    private function run(Connection $live, Connection $test, Tenant $tenant): array
    {
        $transfer = app(TenantDatabaseService::class);
        $default = DB::getDefaultConnection();

        try {
            // 1. Read live: one consistent snapshot, no locks, nothing written.
            $liveSchema = new TransferSchema;
            [$tenantRow, $rows] = $live->transaction(function () use ($live, $liveSchema, $transfer, $tenant): array {
                $row = (array) $live->table('tenants')->where('id', $tenant->id)->first();
                if ($row === []) {
                    throw new TransferException('This tenant no longer exists on live.');
                }

                return [$row, $transfer->snapshot($liveSchema, $tenant)];
            });

            // 2. Write the test server. The transfer code works on the default
            //    connection, so point it at the test database for this step only.
            DB::setDefaultConnection(self::CONNECTION);
            $testSchema = new TransferSchema;
            [$insertSchema, $rows] = $this->align($liveSchema, $testSchema, $rows);

            $inserted = 0;
            $test->transaction(function () use ($test, $testSchema, $insertSchema, $transfer, $tenantRow, $rows, &$inserted, &$destination, &$oldUsers): void {
                $destination = $this->destinationTenant($test, $tenantRow);
                $oldUsers = isset($testSchema->tables['users']) ? $testSchema->owned('users', $destination->id)->pluck('id')->all() : [];
                $inserted = $transfer->replace($insertSchema, $destination, $rows, $testSchema);
            });
        } catch (Throwable $e) {
            report($e);
            throw new TransferException('Nothing was changed on the test server or on live. '.($e instanceof TransferException ? $e->getMessage() : 'Check the server log for details.'), previous: $e);
        } finally {
            DB::setDefaultConnection($default);
        }

        $this->forgetTestServerCaches($test, (int) $destination->id, $oldUsers);

        return ['tables' => count($insertSchema->tables), 'rows' => $inserted];
    }

    /**
     * Fit live's rows to the test server's tables. Returns the schema to insert
     * with (the test server's, narrowed to the columns live has) and the rows,
     * with an empty list for every test-server table live does not have.
     *
     * Refuses when the test server lacks a table or column that holds live
     * data: that data would otherwise be silently left behind.
     *
     * @return array{0: TransferSchema, 1: array<string, list<array<string, mixed>>>}
     */
    private function align(TransferSchema $live, TransferSchema $test, array $rows): array
    {
        $missing = [];
        foreach (['tables', 'references'] as $kind) {
            foreach ($live->{$kind} as $table => $def) {
                if (($rows[$table] ?? []) === []) {
                    continue;
                }
                if (! isset($test->{$kind}[$table])) {
                    $missing[] = $table;

                    continue;
                }
                foreach (array_diff(array_keys($def['columns']), array_keys($test->{$kind}[$table]['columns'])) as $column) {
                    $missing[] = "{$table}.{$column}";
                }
            }
        }
        if ($missing !== []) {
            $shown = array_slice($missing, 0, 8);
            throw new TransferException(sprintf(
                'The test server\'s database is behind live (it has no %s%s). Deploy the same code to the test server and run "php artisan migrate" there, then try again.',
                implode(', ', $shown),
                count($missing) > count($shown) ? ' and '.(count($missing) - count($shown)).' more' : '',
            ));
        }

        $insert = clone $test;
        $aligned = [];
        foreach (['tables', 'references'] as $kind) {
            foreach ($test->{$kind} as $table => $def) {
                if (! isset($live->{$kind}[$table])) {
                    $aligned[$table] = [];

                    continue;
                }
                $aligned[$table] = $rows[$table] ?? [];
                // Columns only the test server has are left to their defaults.
                $keep = array_intersect_key($def['columns'], $live->{$kind}[$table]['columns']);
                if (isset($def['anchor']) && ! isset($keep[$def['anchor'][0]]) && $aligned[$table] !== []) {
                    throw new TransferException("{$table} belongs to a business differently on live and on the test server. Deploy the same code to both, then try again.");
                }
                $def['columns'] = $keep;
                $def['fks'] = array_intersect_key($def['fks'], $keep);
                $insert->{$kind}[$table] = $def;
            }
        }

        return [$insert, $aligned];
    }

    /**
     * The tenant's row on the test server, found by slug: updated from live if
     * it is there (keeping its test-server id), created if it is not.
     */
    private function destinationTenant(Connection $test, array $liveRow): Tenant
    {
        $columns = array_flip(array_map(fn ($c) => $c->name, $test->select(
            'select column_name as name from information_schema.columns where table_schema = ? and table_name = ?',
            [$test->getDatabaseName(), 'tenants'],
        )));
        if ($columns === []) {
            throw new TransferException('The test server\'s database has no tenants table. Run "php artisan migrate" on the test server first.');
        }
        $values = array_intersect_key($liveRow, $columns);
        unset($values['id']);

        $id = $test->table('tenants')->where('slug', $liveRow['slug'])->lockForUpdate()->value('id');
        if ($id !== null) {
            $test->table('tenants')->where('id', $id)->update($values);
        } elseif (! $test->table('tenants')->where('id', $liveRow['id'])->exists()) {
            // Keep live's id when it is free, so both servers agree.
            $test->table('tenants')->insert(['id' => $liveRow['id']] + $values);
            $id = $liveRow['id'];
        } else {
            $id = $test->table('tenants')->insertGetId($values);
        }

        return (new Tenant)->forceFill(['id' => (int) $id]);
    }

    /**
     * The test server caches this tenant's settings, entitlements and its
     * users' permissions. When that cache is the database store in the test
     * database, drop those entries so the test server reads the new data at
     * once. Best effort: with any other store they expire on their own.
     *
     * @param  list<int|string>  $userIds  the tenant's users on the test server before the copy
     */
    private function forgetTestServerCaches(Connection $test, int $tenantId, array $userIds): void
    {
        $table = config('cache.stores.database.table', 'cache');
        try {
            if (! $test->getSchemaBuilder()->hasTable($table)) {
                return;
            }
            $patterns = ["%tenant:{$tenantId}:settings", "%tenant:{$tenantId}:entitlements", "%ai_recommendations:{$tenantId}:%"];
            foreach ($userIds as $userId) {
                $patterns[] = "%user:{$userId}:permissions";
                $patterns[] = "%user:{$userId}:full_admin";
            }
            foreach (array_chunk($patterns, 200) as $chunk) {
                $test->table($table)->where(function ($q) use ($chunk): void {
                    foreach ($chunk as $pattern) {
                        $q->orWhere('key', 'like', $pattern);
                    }
                })->delete();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function sameDatabase(array $a, array $b): bool
    {
        $host = fn (array $c): string => in_array($h = strtolower(trim((string) ($c['host'] ?? ''))), ['localhost', '::1', ''], true) ? '127.0.0.1' : $h;

        return strcasecmp((string) ($a['database'] ?? ''), (string) ($b['database'] ?? '')) === 0
            && $host($a) === $host($b)
            && (string) ($a['port'] ?? '3306') === (string) ($b['port'] ?? '3306');
    }
}
