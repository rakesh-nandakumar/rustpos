<?php

namespace App\Services\Tenancy\DataPurge;

use App\Models\Lookups\Status;
use App\Models\Sales\QueuedSale;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Computes, without changing anything, exactly which rows a selection deletes.
 *
 * Starting from the rows the operator selected, it repeatedly follows the
 * purge graph until nothing new is found: dependents are pulled in, owning
 * documents are pulled in whole, and rows that must merely be unlinked are
 * recorded. Every row it touches is checked to belong to the target tenant —
 * one foreign row anywhere aborts the whole plan.
 */
final class PurgePlanner
{
    private const CHUNK = 1000;

    /** @var array<string, array<int, true>> */
    private array $ids = [];

    /** @var array<string, int> */
    private array $seeded = [];

    /** @var array<string, list<int>> */
    private array $pending = [];

    /** @var array<string, array<string, int>> table => "kind:fromTable" => rows */
    private array $reasons = [];

    public function __construct(
        private readonly PurgeGraph $graph,
        private readonly TenantStateReconciler $reconciler,
    ) {}

    /**
     * @param  list<array{key: string, filters: array<string, mixed>}>  $selections  from {@see PurgeCatalog::normalize()}
     */
    public function plan(int $tenantId, array $selections): PurgePlan
    {
        $violations = $this->graph->violations();

        if ($violations !== []) {
            throw new PurgeAbortedException(
                'The purge engine refuses to run: these foreign keys would change tables it must not touch — '.implode(', ', $violations).'.',
            );
        }

        $this->ids = $this->seeded = $this->pending = $this->reasons = [];

        $categories = [];
        $zeroStockBranches = false;

        foreach ($selections as $selection) {
            $category = config("tenancy-purge.categories.{$selection['key']}");
            $roots = [];

            foreach ($category['roots'] as $table) {
                $this->assertScope($table);

                $query = $this->seedQuery($table, $category, $selection['filters'], $tenantId);
                $rootIds = $query === null ? [] : $query
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                $roots[$table] = count($rootIds);
                $this->seed($table, $rootIds);
            }

            $categories[$selection['key']] = [
                'label' => $category['label'],
                'module' => $category['module'],
                'master' => (bool) ($category['master'] ?? false),
                'roots' => $roots,
                'total' => array_sum($roots),
            ];

            if (in_array('zero_stock', $category['reconcile'] ?? [], true)) {
                $zeroStockBranches = $selection['filters']['branch'] ?? null;
            }
        }

        $this->close($tenantId);

        $ids = $this->sortedIds();
        $this->assertNoOpenShifts($tenantId, $ids);

        $nullify = $this->collectNullifications($tenantId);
        $zeroStock = null;

        if ($zeroStockBranches !== false) {
            $targets = $this->reconciler->zeroStockTargets($tenantId, $zeroStockBranches, $ids);
            $rows = count($targets['stock_batches']) + count($targets['branch_stock']);

            foreach ($selections as $selection) {
                if (in_array('zero_stock', config("tenancy-purge.categories.{$selection['key']}.reconcile") ?? [], true)) {
                    $categories[$selection['key']]['total'] = $rows;
                }
            }

            if ($rows > 0) {
                $zeroStock = ['branches' => $zeroStockBranches, 'rows' => $rows, 'targets' => $targets];
            }
        }

        return new PurgePlan(
            tenantId: $tenantId,
            selections: $selections,
            categories: $categories,
            ids: $ids,
            seeded: $this->seeded,
            reasons: $this->reasonList(),
            nullify: $nullify,
            warnings: $this->warnings($tenantId, $ids),
            zeroStock: $zeroStock,
            fingerprint: $this->fingerprint($ids, $nullify, $zeroStock),
        );
    }

    /**
     * Everything that hangs off the given rows under the same rules as a purge.
     * A restore uses it to undo a document it could only restore in part.
     *
     * @param  array<string, list<int>>  $seeds  table => ids
     * @return array<string, list<int>> table => ids, including the seeds
     */
    public function closure(int $tenantId, array $seeds): array
    {
        $violations = $this->graph->violations();

        if ($violations !== []) {
            throw new PurgeAbortedException('The purge engine refuses to run: '.implode(', ', $violations).'.');
        }

        $this->ids = $this->seeded = $this->pending = $this->reasons = [];

        foreach ($seeds as $table => $ids) {
            $this->assertScope($table);
            $this->seed($table, array_map('intval', $ids));
        }

        $this->close($tenantId);

        return $this->sortedIds();
    }

    /**
     * The rows a category selects directly, or null when an active filter
     * does not apply to this root (it then loses only dependent rows).
     *
     * @param  array<string, mixed>  $category
     * @param  array<string, mixed>  $filters
     */
    private function seedQuery(string $table, array $category, array $filters, int $tenantId): ?Builder
    {
        if (! $this->graph->hasTenantColumn($table)) {
            throw new LogicException("Purge category root {$table} has no tenant_id.");
        }

        $query = DB::table($table)->where('tenant_id', $tenantId);

        if (isset($category['keep'])) {
            PurgeSeedScopes::apply($category['keep'], $table, $query, $tenantId);
        }

        foreach ($category['filters'] as $spec) {
            $value = $filters[$spec['key']] ?? null;

            if ($value === null) {
                continue;
            }

            $column = is_array($spec['column']) && ! array_is_list($spec['column'])
                ? ($spec['column'][$table] ?? null)
                : $spec['column'];

            if ($column === false) {
                return null;
            }

            if ($column === null) {
                throw new LogicException("Filter \"{$spec['key']}\" of a purge category has no column for {$table}.");
            }

            $columns = (array) $column;

            match ($spec['type']) {
                'branch', 'status' => $query->where(function (Builder $q) use ($columns, $value): void {
                    foreach ($columns as $c) {
                        $q->orWhereIn($c, $value);
                    }
                }),
                default => $query
                    ->when($value['from'], fn (Builder $q, string $from) => $q->whereDate($columns[0], '>=', $from))
                    ->when($value['to'], fn (Builder $q, string $to) => $q->whereDate($columns[0], '<=', $to)),
            };
        }

        return $query;
    }

    /**
     * @param  list<int>  $ids
     */
    private function seed(string $table, array $ids): void
    {
        $new = array_values(array_filter($ids, fn (int $id): bool => ! isset($this->ids[$table][$id])));

        foreach ($new as $id) {
            $this->ids[$table][$id] = true;
        }

        if ($new !== []) {
            $this->pending[$table] = array_merge($this->pending[$table] ?? [], $new);
            $this->seeded[$table] = ($this->seeded[$table] ?? 0) + count($new);
        }
    }

    /**
     * Follows the graph to a fixed point.
     */
    private function close(int $tenantId): void
    {
        while ($this->pending !== []) {
            $table = array_key_first($this->pending);
            $batch = $this->pending[$table];
            unset($this->pending[$table]);

            foreach (array_chunk($batch, self::CHUNK) as $chunk) {
                foreach ($this->graph->childrenOf($table) as $edge) {
                    if ($edge['policy'] !== PurgeGraph::CASCADE) {
                        continue;
                    }

                    $childIds = DB::table($edge['child'])->whereIn($edge['column'], $chunk)->pluck('id')->all();
                    $this->claim($edge['child'], $childIds, 'cascade', $table, $tenantId);
                }

                foreach ($this->graph->looseEdgesFrom($table) as $loose) {
                    if ($loose['policy'] !== PurgeGraph::CASCADE) {
                        continue;
                    }

                    $childIds = DB::table($loose['child'])
                        ->where($loose['type_column'], $loose['type_value'])
                        ->whereIn($loose['id_column'], $chunk)
                        ->pluck('id')
                        ->all();
                    $this->claim($loose['child'], $childIds, 'cascade', $table, $tenantId);
                }

                foreach ($this->graph->ownersOf($table) as $owner) {
                    $parentIds = DB::table($table)
                        ->whereIn('id', $chunk)
                        ->whereNotNull($owner['column'])
                        ->distinct()
                        ->pluck($owner['column'])
                        ->all();
                    $this->claim($owner['parent'], $parentIds, 'owner', $table, $tenantId);
                }
            }
        }
    }

    /**
     * @param  list<int|string>  $ids
     */
    private function claim(string $table, array $ids, string $kind, string $from, int $tenantId): void
    {
        if ($ids === []) {
            return;
        }

        $this->assertScope($table);

        $new = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id): bool => ! isset($this->ids[$table][$id]),
        )));

        if ($new === []) {
            return;
        }

        $this->assertOwnRows($table, $new, $tenantId);

        foreach ($new as $id) {
            $this->ids[$table][$id] = true;
        }

        $this->pending[$table] = array_merge($this->pending[$table] ?? [], $new);

        $key = "{$kind}:{$from}";
        $this->reasons[$table][$key] = ($this->reasons[$table][$key] ?? 0) + count($new);
    }

    /**
     * Rows that survive the purge but point at a purged row must be unlinked.
     *
     * @return list<array{table: string, column: string, loose: bool, rows: array<int, mixed>}>
     */
    private function collectNullifications(int $tenantId): array
    {
        $entries = [];

        foreach ($this->graph->edges() as $edge) {
            if ($edge['policy'] !== PurgeGraph::NULLIFY || empty($this->ids[$edge['parent']])) {
                continue;
            }

            $rows = [];

            foreach (array_chunk(array_keys($this->ids[$edge['parent']]), self::CHUNK) as $chunk) {
                $found = DB::table($edge['child'])
                    ->whereIn($edge['column'], $chunk)
                    ->get(['id', $edge['column']]);

                $kept = [];

                foreach ($found as $row) {
                    $id = (int) $row->id;

                    if (isset($this->ids[$edge['child']][$id])) {
                        continue;
                    }

                    $kept[] = $id;
                    $rows[$id] = (int) $row->{$edge['column']};
                }

                $this->assertOwnRows($edge['child'], $kept, $tenantId);
            }

            if ($rows !== []) {
                $entries["{$edge['child']}.{$edge['column']}"] = [
                    'table' => $edge['child'],
                    'column' => $edge['column'],
                    'loose' => false,
                    'rows' => $rows,
                ];
            }
        }

        foreach (config('tenancy-purge.loose_edges', []) as $loose) {
            if ($loose['policy'] !== PurgeGraph::NULLIFY) {
                continue;
            }

            foreach ($loose['targets'] as $typeValue => $parent) {
                if (empty($this->ids[$parent])) {
                    continue;
                }

                foreach (array_chunk(array_keys($this->ids[$parent]), self::CHUNK) as $chunk) {
                    $found = DB::table($loose['child'])
                        ->where($loose['type_column'], (string) $typeValue)
                        ->whereIn($loose['id_column'], $chunk)
                        ->get(['id', $loose['type_column'], $loose['id_column']]);

                    $kept = [];

                    foreach ($found as $row) {
                        $id = (int) $row->id;

                        if (isset($this->ids[$loose['child']][$id])) {
                            continue;
                        }

                        $kept[] = $id;

                        foreach ([$loose['type_column'] => $row->{$loose['type_column']}, $loose['id_column'] => (int) $row->{$loose['id_column']}] as $column => $old) {
                            $entries["{$loose['child']}.{$column}"] ??= [
                                'table' => $loose['child'],
                                'column' => $column,
                                'loose' => true,
                                'rows' => [],
                            ];
                            $entries["{$loose['child']}.{$column}"]['rows'][$id] = $old;
                        }
                    }

                    $this->assertOwnRows($loose['child'], $kept, $tenantId);
                }
            }
        }

        return array_values($entries);
    }

    /**
     * @param  array<string, list<int>>  $ids
     * @return list<string>
     */
    private function warnings(int $tenantId, array $ids): array
    {
        $warnings = [];

        foreach (config('tenancy-purge.detached_warnings', []) as $rule) {
            $rows = $ids[$rule['table']] ?? [];

            if ($rows === []) {
                continue;
            }

            $keptParents = [];
            $affectedRows = 0;

            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $parents = DB::table($rule['table'])->whereIn('id', $chunk)->whereNotNull($rule['column'])->pluck($rule['column']);

                foreach ($parents as $parent) {
                    if (! isset($this->ids[$rule['parent']][(int) $parent])) {
                        $keptParents[(int) $parent] = true;
                        $affectedRows++;
                    }
                }
            }

            if ($affectedRows > 0) {
                $warnings[] = strtr($rule['message'], [
                    ':rows' => number_format($affectedRows),
                    ':parents' => number_format(count($keptParents)),
                ]);
            }
        }

        foreach ($this->liveActivityWarnings($tenantId, $ids) as $warning) {
            $warnings[] = $warning;
        }

        return $warnings;
    }

    /**
     * Warn when the purge removes records that are in use right now.
     *
     * @param  array<string, list<int>>  $ids
     * @return list<string>
     */
    private function liveActivityWarnings(int $tenantId, array $ids): array
    {
        $warnings = [];

        $unsynced = 0;
        foreach (array_chunk($ids['queued_sales'] ?? [], self::CHUNK) as $chunk) {
            $unsynced += DB::table('queued_sales')
                ->whereIn('id', $chunk)
                ->whereIn('status', [QueuedSale::RECEIVED, QueuedSale::PROCESSING, QueuedSale::NEEDS_REVIEW])
                ->count();
        }

        if ($unsynced > 0) {
            $warnings[] = "{$unsynced} till sale(s) still waiting to be synced or reviewed will be deleted — they will never become invoices.";
        }

        $openShifts = $this->openShifts($tenantId, $ids['pos_sessions'] ?? [], liveBranchesOnly: false);

        if ($openShifts > 0) {
            $warnings[] = "{$openShifts} till shift(s) left open on an inactive or deleted branch will be deleted.";
        }

        $openOrders = 0;
        $openStatuses = TenantStatuses::ids($tenantId, Status::CTX_SALES_ORDER, [
            Status::SO_DRAFT, Status::SO_CONFIRMED, Status::SO_IN_PROGRESS, Status::SO_READY,
        ]);

        foreach (array_chunk($openStatuses === [] ? [] : ($ids['sales_orders'] ?? []), self::CHUNK) as $chunk) {
            $openOrders += DB::table('sales_orders')->whereIn('id', $chunk)->whereIn('status_id', $openStatuses)->count();
        }

        if ($openOrders > 0) {
            $warnings[] = "{$openOrders} sales order(s) that are still open will be deleted.";
        }

        return $warnings;
    }

    /**
     * A shift must never disappear from under a cashier: an open shift on a
     * live branch refuses the whole purge. One left open on an inactive or
     * deleted branch can never be closed from the POS, so it only warns.
     *
     * @param  array<string, list<int>>  $ids
     */
    private function assertNoOpenShifts(int $tenantId, array $ids): void
    {
        $open = $this->openShifts($tenantId, $ids['pos_sessions'] ?? [], liveBranchesOnly: true);

        if ($open > 0) {
            throw new PurgeAbortedException($open === 1
                ? 'There is 1 open till shift in this selection — close it before deleting till shifts. Nothing was changed.'
                : "There are {$open} open till shifts in this selection — close them before deleting till shifts. Nothing was changed.");
        }
    }

    /**
     * @param  list<int>  $sessionIds
     */
    private function openShifts(int $tenantId, array $sessionIds, bool $liveBranchesOnly): int
    {
        $openStatus = TenantStatuses::id($tenantId, Status::CTX_POS_SESSION, Status::SESSION_OPEN);

        if ($sessionIds === [] || $openStatus === null) {
            return 0;
        }

        $count = 0;

        foreach (array_chunk($sessionIds, self::CHUNK) as $chunk) {
            $count += DB::table('pos_sessions')
                ->leftJoin('warehouses', 'warehouses.id', '=', 'pos_sessions.branch_id')
                ->whereIn('pos_sessions.id', $chunk)
                ->where('pos_sessions.status_id', $openStatus)
                ->where(function (Builder $q) use ($liveBranchesOnly): void {
                    $live = fn (Builder $w) => $w->where('warehouses.is_active', true)->whereNull('warehouses.deleted_at');

                    $liveBranchesOnly ? $q->where($live) : $q->whereNot($live);
                })
                ->count();
        }

        return $count;
    }

    /**
     * @return array<string, list<int>>
     */
    private function sortedIds(): array
    {
        $sorted = [];

        foreach ($this->ids as $table => $set) {
            $list = array_keys($set);
            sort($list);
            $sorted[$table] = $list;
        }

        ksort($sorted);

        return $sorted;
    }

    /**
     * @return array<string, list<array{kind: string, table: string, count: int}>>
     */
    private function reasonList(): array
    {
        $list = [];

        foreach ($this->reasons as $table => $reasons) {
            foreach ($reasons as $key => $count) {
                [$kind, $from] = explode(':', $key, 2);
                $list[$table][] = ['kind' => $kind, 'table' => $from, 'count' => $count];
            }
        }

        return $list;
    }

    /**
     * @param  array<string, list<int>>  $ids
     * @param  list<array{table: string, column: string, loose: bool, rows: array<int, mixed>}>  $nullify
     * @param  array<string, mixed>|null  $zeroStock
     */
    private function fingerprint(array $ids, array $nullify, ?array $zeroStock): string
    {
        $hash = hash_init('sha256');

        foreach ($ids as $table => $list) {
            hash_update($hash, $table.':'.implode(',', $list).';');
        }

        foreach ($nullify as $entry) {
            hash_update($hash, "n:{$entry['table']}.{$entry['column']}:".implode(',', array_keys($entry['rows'])).';');
        }

        foreach ($zeroStock['targets'] ?? [] as $table => $list) {
            hash_update($hash, "z:{$table}:".implode(',', $list).';');
        }

        return hash_final($hash);
    }

    private function assertScope(string $table): void
    {
        if (! $this->graph->isScope($table)) {
            throw new PurgeAbortedException(sprintf(
                '"%s" is protected data and can never be purged, but this selection would reach it. Nothing was changed.',
                $this->graph->label($table),
            ));
        }
    }

    /**
     * @param  list<int>  $ids
     */
    private function assertOwnRows(string $table, array $ids, int $tenantId): void
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $foreign = $this->graph->foreignCount($table, $chunk, $tenantId);

            if ($foreign > 0) {
                throw new PurgeAbortedException(sprintf(
                    '%d "%s" row(s) linked to this tenant\'s data belong to another tenant (or to no tenant). The purge was refused so that no other tenant is affected. Nothing was changed.',
                    $foreign,
                    $this->graph->label($table),
                ));
            }
        }
    }
}
