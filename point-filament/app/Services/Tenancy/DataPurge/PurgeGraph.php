<?php

namespace App\Services\Tenancy\DataPurge;

use App\Services\Tenancy\TableTopology;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

/**
 * The dependency graph between a tenant's tables, read from the live schema's
 * real foreign keys and adjusted by config/tenancy-purge.php.
 *
 * "Scope" tables are the tenant tables (they carry tenant_id) that are not
 * listed as protected, plus the `anchored` tables whose rows belong to the
 * tenant of a parent row — the only tables a purge may ever delete from.
 */
#[Singleton]
final class PurgeGraph
{
    public const CASCADE = 'cascade';

    public const NULLIFY = 'nullify';

    /** @var array{tables: array<string, array<string, bool>>, fks: array<string, list<array{column: string, parent: string, nullable: bool, on_delete: string}>>}|null */
    private ?array $schema = null;

    /** @var list<string>|null */
    private ?array $scopeTables = null;

    /** @var list<array{child: string, column: string, parent: string, policy: string, nullable: bool}>|null */
    private ?array $edges = null;

    /** @var array<string, list<array{child: string, column: string, parent: string, policy: string, nullable: bool}>> */
    private array $childrenIndex = [];

    /**
     * @return list<string> tables a purge may delete from (tenant tables minus protected, plus anchored)
     */
    public function scopeTables(): array
    {
        if ($this->scopeTables === null) {
            $protected = config('tenancy-purge.protected', []);

            $this->scopeTables = array_values(array_filter(
                array_keys($this->schema()['tables']),
                fn (string $table): bool => ! in_array($table, $protected, true),
            ));
        }

        return $this->scopeTables;
    }

    /**
     * @return list<string> every table carrying a tenant_id column
     */
    public function tenantTables(): array
    {
        return array_values(array_filter(
            array_keys($this->schema()['tables']),
            fn (string $table): bool => $this->hasTenantColumn($table),
        ));
    }

    public function isScope(string $table): bool
    {
        return in_array($table, $this->scopeTables(), true);
    }

    public function hasTenantColumn(string $table): bool
    {
        return isset($this->schema()['tables'][$table]['tenant_id']);
    }

    /**
     * @return array<string, bool> column => nullable, for a tenant (or anchored) table
     */
    public function columns(string $table): array
    {
        return $this->schema()['tables'][$table] ?? [];
    }

    /**
     * Every single-column FK of a table (to scope or non-scope parents alike),
     * without the tenant_id → tenants link, plus its implicit FKs.
     *
     * @return list<array{column: string, parent: string, nullable: bool, on_delete: string}>
     */
    public function foreignKeys(string $table): array
    {
        return $this->schema()['fks'][$table] ?? [];
    }

    /**
     * Narrows a query on `$table` to the rows of one tenant — through the
     * anchor's parent for a table that has no tenant_id of its own.
     */
    public function ownedBy(Builder $query, string $table, int $tenantId): Builder
    {
        if ($this->hasTenantColumn($table)) {
            return $query->where("{$table}.tenant_id", $tenantId);
        }

        [$column, $parent] = $this->anchor($table);

        return $query->whereIn("{$table}.{$column}", fn (Builder $sub) => $sub->select('id')->from($parent)->where('tenant_id', $tenantId));
    }

    /**
     * How many of the given rows do NOT belong to the tenant (no tenant at all
     * counts as foreign).
     *
     * @param  list<int>  $ids
     */
    public function foreignCount(string $table, array $ids, int $tenantId): int
    {
        if ($ids === []) {
            return 0;
        }

        $query = DB::table($table)->whereIn('id', $ids);

        if ($this->hasTenantColumn($table)) {
            return $query->where(fn (Builder $q) => $q->whereNull('tenant_id')->orWhere('tenant_id', '!=', $tenantId))->count();
        }

        [$column, $parent] = $this->anchor($table);

        return $query->whereNotIn($column, fn (Builder $sub) => $sub->select('id')->from($parent)->where('tenant_id', $tenantId))->count();
    }

    /**
     * Parent → child relationships between scope tables, with what a purge does
     * to the child when the parent goes.
     *
     * @return list<array{child: string, column: string, parent: string, policy: string, nullable: bool}>
     */
    public function edges(): array
    {
        if ($this->edges === null) {
            $this->edges = [];
            $overrides = config('tenancy-purge.edge_overrides', []);

            foreach ($this->scopeTables() as $child) {
                foreach ($this->foreignKeys($child) as $fk) {
                    if (! $this->isScope($fk['parent'])) {
                        continue;
                    }

                    $override = $overrides["{$child}.{$fk['column']}"] ?? null;

                    if ($override === self::NULLIFY && ! $fk['nullable']) {
                        throw new LogicException("Edge override {$child}.{$fk['column']} asks to nullify a NOT NULL column.");
                    }

                    $policy = $override ?? ($fk['on_delete'] === 'set null' ? self::NULLIFY : self::CASCADE);

                    $edge = [
                        'child' => $child,
                        'column' => $fk['column'],
                        'parent' => $fk['parent'],
                        'policy' => $policy,
                        'nullable' => $fk['nullable'],
                    ];

                    $this->edges[] = $edge;
                    $this->childrenIndex[$fk['parent']][] = $edge;
                }
            }
        }

        return $this->edges;
    }

    /**
     * @return list<array{child: string, column: string, parent: string, policy: string, nullable: bool}>
     */
    public function childrenOf(string $parent): array
    {
        $this->edges();

        return $this->childrenIndex[$parent] ?? [];
    }

    /**
     * What purging an FK's parent does to the child column, or null when the
     * parent is not a scope table.
     */
    public function policyFor(string $child, string $column): ?string
    {
        foreach ($this->edges() as $edge) {
            if ($edge['child'] === $child && $edge['column'] === $column) {
                return $edge['policy'];
            }
        }

        return null;
    }

    /**
     * Owner promotions: a row of `child` pulled into a purge drags the row its
     * `column` points at along.
     *
     * @return list<array{child: string, column: string, parent: string}>
     */
    public function ownersOf(string $child): array
    {
        $owners = [];

        foreach (config('tenancy-purge.owners', []) as $owner) {
            if ($owner['child'] !== $child) {
                continue;
            }

            foreach ($this->foreignKeys($child) as $fk) {
                if ($fk['column'] === $owner['column']) {
                    $owners[] = ['child' => $child, 'column' => $fk['column'], 'parent' => $fk['parent']];
                }
            }
        }

        return $owners;
    }

    /**
     * @return list<array{child: string, type_column: string, id_column: string, type_value: string, parent: string, policy: string}>
     */
    public function looseEdgesFrom(string $parent): array
    {
        $edges = [];

        foreach (config('tenancy-purge.loose_edges', []) as $loose) {
            foreach ($loose['targets'] as $typeValue => $table) {
                if ($table === $parent) {
                    $edges[] = [
                        'child' => $loose['child'],
                        'type_column' => $loose['type_column'],
                        'id_column' => $loose['id_column'],
                        'type_value' => (string) $typeValue,
                        'parent' => $table,
                        'policy' => $loose['policy'],
                    ];
                }
            }
        }

        return $edges;
    }

    /**
     * Children before parents, following only edges that force a delete order.
     *
     * @return list<string>
     */
    public function deletionOrder(): array
    {
        $deps = array_fill_keys($this->scopeTables(), []);

        foreach ($this->edges() as $edge) {
            if ($edge['policy'] === self::CASCADE) {
                $deps[$edge['parent']][] = $edge['child'];
            }
        }

        return TableTopology::order($deps);
    }

    /**
     * Parents before children for re-inserting rows: a NOT NULL or
     * ownership FK always has its parent first. Nullable "unlink" FKs may
     * point forward and are deferred by the restore.
     *
     * @return list<string>
     */
    public function insertOrder(): array
    {
        $deps = array_fill_keys($this->scopeTables(), []);

        foreach ($this->edges() as $edge) {
            if ($edge['policy'] === self::CASCADE || ! $edge['nullable']) {
                $deps[$edge['child']][] = $edge['parent'];
            }
        }

        return TableTopology::order($deps);
    }

    /**
     * Places where a purge would silently touch a table it must not: a
     * protected or untenanted table holding an FK into a scope table.
     *
     * @return list<string>
     */
    public function violations(): array
    {
        $violations = [];

        foreach ($this->schema()['fks'] as $child => $fks) {
            if ($this->isScope($child)) {
                continue;
            }

            foreach ($fks as $fk) {
                if ($this->isScope($fk['parent'])) {
                    $violations[] = "{$child}.{$fk['column']} → {$fk['parent']}";
                }
            }
        }

        return $violations;
    }

    public function label(string $table): string
    {
        return config("tenancy-purge.labels.{$table}")
            ?? Str::of($table)->replace('_', ' ')->ucfirst()->toString();
    }

    /**
     * @return array{0: string, 1: string} [anchor column, parent table]
     */
    private function anchor(string $table): array
    {
        $column = config("tenancy-purge.anchored.{$table}");

        if ($column === null) {
            throw new LogicException("{$table} has neither a tenant_id nor an anchor in config/tenancy-purge.php.");
        }

        foreach ($this->foreignKeys($table) as $fk) {
            if ($fk['column'] === $column && $this->hasTenantColumn($fk['parent'])) {
                return [$column, $fk['parent']];
            }
        }

        throw new LogicException("The anchor {$table}.{$column} is not an FK to a tenant table.");
    }

    /**
     * @return array{tables: array<string, array<string, bool>>, fks: array<string, list<array{column: string, parent: string, nullable: bool, on_delete: string}>>}
     */
    private function schema(): array
    {
        if ($this->schema === null) {
            $schema = Cache::remember($this->schemaCacheKey(), 3600, fn (): array => $this->introspect());

            $this->schema = $this->withConfiguredLinks($schema);
        }

        return $this->schema;
    }

    /**
     * Introspection costs hundreds of catalog queries on MySQL, so it is cached
     * against the migration state — a schema change always adds a migration.
     */
    private function schemaCacheKey(): string
    {
        $state = DB::table('migrations')->selectRaw('count(*) as n, max(id) as last')->first();

        return sprintf('tenancy-purge:schema:v1:%s:%d:%d', DB::getDriverName(), $state->n ?? 0, $state->last ?? 0);
    }

    /**
     * Every table's columns and FKs, as the database reports them.
     *
     * @return array{columns: array<string, array<string, bool>>, fks: array<string, list<array{column: string, parent: string, nullable: bool, on_delete: string}>>}
     */
    private function introspect(): array
    {
        $columns = [];
        $fks = [];

        foreach (Schema::getTables() as $table) {
            $name = $table['name'];

            foreach (Schema::getColumns($name) as $column) {
                $columns[$name][$column['name']] = (bool) $column['nullable'];
            }
        }

        foreach ($columns as $name => $tableColumns) {
            foreach (Schema::getForeignKeys($name) as $fk) {
                if (count($fk['columns']) !== 1 || $fk['columns'][0] === 'tenant_id') {
                    continue;
                }

                $column = $fk['columns'][0];

                $fks[$name][] = [
                    'column' => $column,
                    'parent' => $fk['foreign_table'],
                    'nullable' => $tableColumns[$column] ?? false,
                    'on_delete' => strtolower((string) $fk['on_delete']),
                ];
            }
        }

        return ['columns' => $columns, 'fks' => $fks];
    }

    /**
     * Picks the tenant and anchored tables out of the introspected schema and
     * adds the implicit FKs. Done after the cache so a config change applies
     * without a migration.
     *
     * @param  array{columns: array<string, array<string, bool>>, fks: array<string, list<array{column: string, parent: string, nullable: bool, on_delete: string}>>}  $schema
     * @return array{tables: array<string, array<string, bool>>, fks: array<string, list<array{column: string, parent: string, nullable: bool, on_delete: string}>>}
     */
    private function withConfiguredLinks(array $schema): array
    {
        $anchored = config('tenancy-purge.anchored', []);
        $tables = [];

        foreach ($schema['columns'] as $name => $columns) {
            if (isset($columns['tenant_id']) || isset($anchored[$name])) {
                $tables[$name] = $columns;
            }
        }

        $fks = $schema['fks'];

        foreach (config('tenancy-purge.implicit_foreign_keys', []) as $key => $parent) {
            [$child, $column] = explode('.', $key, 2);

            if (! isset($schema['columns'][$child][$column], $schema['columns'][$parent])) {
                continue;
            }

            $nullable = $schema['columns'][$child][$column];

            $fks[$child][] = [
                'column' => $column,
                'parent' => $parent,
                'nullable' => $nullable,
                'on_delete' => $nullable ? 'set null' : 'cascade',
            ];
        }

        return ['tables' => $tables, 'fks' => $fks];
    }
}
