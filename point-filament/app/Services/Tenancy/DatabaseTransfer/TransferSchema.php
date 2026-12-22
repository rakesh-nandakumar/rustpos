<?php

namespace App\Services\Tenancy\DatabaseTransfer;

use App\Models\User;
use App\Services\Tenancy\TableTopology;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Reads actual constraints; clone config supplements relationships without database FKs. */
final class TransferSchema
{
    public array $tables = [];

    public array $references = [];

    public array $order = [];

    public function __construct()
    {
        $all = [];
        $engines = [];
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? new MySqlTransferMetadata : null;
        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            $engines[$table] = strtolower($tableInfo['engine'] ?? '');
            $columns = [];
            foreach ($mysql ? ($mysql->columns[$table] ?? []) : Schema::getColumns($table) as $column) {
                $columns[$column['name']] = ['nullable' => (bool) $column['nullable'], 'type' => $column['type']];
            }
            $fks = [];
            foreach ($mysql ? ($mysql->foreignKeys[$table] ?? []) : Schema::getForeignKeys($table) as $fk) {
                if ($fk['columns'] === ['tenant_id']) {
                    continue;
                }
                if (count($fk['columns']) !== 1 || $fk['foreign_columns'] !== ['id']) {
                    throw new TransferException("Unsupported relationship in {$table}; export requires a schema update.");
                }
                $fks[$fk['columns'][0]] = $fk['foreign_table'];
            }
            foreach (config('tenancy-purge.implicit_foreign_keys', []) + config('tenant-database.implicit_foreign_keys', []) as $key => $parent) {
                [$child, $column] = explode('.', $key);
                if ($child === $table && isset($columns[$column])) {
                    $fks[$column] = $parent;
                }
            }
            ksort($columns);
            ksort($fks);
            $unique = [];
            foreach ($mysql ? ($mysql->indexes[$table] ?? []) : Schema::getIndexes($table) as $index) {
                if ($index['unique']) {
                    $keyColumns = array_values(array_diff($index['columns'], ['tenant_id']));
                    if ($keyColumns !== []) {
                        $unique[] = ['columns' => $keyColumns, 'primary' => $index['primary']];
                    }
                }
            }
            $all[$table] = ['columns' => $columns, 'fks' => $fks, 'scoped' => isset($columns['tenant_id']), 'unique' => $unique];
        }
        foreach ($all as $table => $def) {
            if ($def['scoped'] && ! in_array($table, [...config('tenant-database.excluded'), ...config('tenant-database.references')], true)) {
                $this->tables[$table] = $def;
            }
        }
        // Include non-scoped business children/pivots, anchored to one owned parent.
        do {
            $added = false;
            foreach ($all as $table => $def) {
                if (isset($this->tables[$table]) || in_array($table, ['sessions', ...config('tenant-database.excluded'), ...config('tenant-database.references')], true)) {
                    continue;
                }
                foreach ($def['fks'] as $column => $parent) {
                    // Optional audit actors do not establish ownership (e.g. a
                    // permission override belongs to user_id, not granted_by).
                    if (! $def['columns'][$column]['nullable'] && isset($this->tables[$parent])) {
                        $this->tables[$table] = $def + ['anchor' => [$column, $parent]];
                        $added = true;
                        break;
                    }
                }
            }
        } while ($added);
        // Notifications inherit ownership through a morph, rather than a physical FK.
        if (isset($all['notifications'])) {
            $all['notifications']['fks']['notifiable_id'] = 'users';
            $this->tables['notifications'] = $all['notifications'] + ['anchor' => ['notifiable_id', 'users'], 'owner_type' => User::class];
        }
        foreach ($this->tables as $table => $def) {
            foreach ($def['fks'] as $parent) {
                if (! isset($this->tables[$parent])) {
                    $this->addReference($parent, $all);
                }
            }
        }
        ksort($this->tables);
        ksort($this->references);
        if ($mysql) {
            foreach ([...array_keys($this->tables), 'tenants', 'tenant_database_backups', 'sessions'] as $table) {
                if (($engines[$table] ?? '') !== 'innodb') {
                    throw new TransferException("{$table} must use InnoDB before atomic database transfers are available.");
                }
            }
        }
        $deps = [];
        foreach ($this->tables as $table => $def) {
            $deps[$table] = [];
            foreach ($def['fks'] as $column => $parent) {
                if (! $def['columns'][$column]['nullable']) {
                    $deps[$table][] = $parent;
                }
            }
        }
        $this->order = TableTopology::order($deps);
    }

    private function addReference(string $table, array $all): void
    {
        if (isset($this->references[$table])) {
            return;
        }
        if (! in_array($table, config('tenant-database.references'), true) || ! isset($all[$table])) {
            throw new TransferException("Unclassified shared relationship to {$table}; export refused to protect platform data.");
        }
        $this->references[$table] = $all[$table];
        foreach ($all[$table]['fks'] as $parent) {
            $this->addReference($parent, $all);
        }
    }

    public function owned(string $table, int $tenantId): Builder
    {
        $def = $this->tables[$table];
        $query = DB::table($table);
        if ($def['scoped']) {
            return $query->where('tenant_id', $tenantId);
        }
        [$column, $parent] = $def['anchor'];
        if (isset($def['owner_type'])) {
            $query->where('notifiable_type', (new $def['owner_type'])->getMorphClass());
        }

        return $query->whereIn($column, $this->owned($parent, $tenantId)->select('id'));
    }

    public function columns(string $table): array
    {
        return array_values(array_diff(array_keys(($this->tables[$table] ?? $this->references[$table])['columns']), ['tenant_id']));
    }

    public function integerKey(string $table): bool
    {
        return str_contains(($this->tables[$table] ?? $this->references[$table])['columns']['id']['type'] ?? '', 'int');
    }

    public function fingerprint(): string
    {
        // Progress tracking changes no business tables or archive grammar. Keep
        // existing SQL archives compatible when deploying its operational table.
        $migrations = DB::table('migrations')->where('migration', '!=', '2026_11_19_100000_create_tenant_database_exports_table')
            ->orderBy('migration')->pluck('migration')->all();

        return hash('sha256', json_encode([$this->tables, $this->references, config('tenant-database.polymorphic'), config('tenant-database.json_ids'), $migrations], JSON_THROW_ON_ERROR));
    }

    public static function externalName(string $table): string
    {
        return match ($table) {
            'tenant_settings' => 'business_settings',
            'tenant_permissions' => 'business_permissions',
            default => $table,
        };
    }
}
