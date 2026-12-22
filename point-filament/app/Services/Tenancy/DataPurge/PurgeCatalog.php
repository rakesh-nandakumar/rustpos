<?php

namespace App\Services\Tenancy\DataPurge;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The operator-facing side of config/tenancy-purge.php: describes the
 * categories (with live counts and filter options) and turns whatever the
 * page submitted into a strict, canonical selection list.
 */
final class PurgeCatalog
{
    public function __construct(
        private readonly PurgeGraph $graph,
        private readonly TenantStateReconciler $reconciler,
    ) {}

    /**
     * @return list<array<string, mixed>> modules, each with its categories
     */
    public function describe(int $tenantId): array
    {
        $modules = [];
        $branches = null;

        foreach (config('tenancy-purge.modules') as $moduleKey => $moduleLabel) {
            $categories = [];

            foreach (config('tenancy-purge.categories') as $key => $category) {
                if ($category['module'] !== $moduleKey) {
                    continue;
                }

                $roots = [];
                foreach ($category['roots'] as $table) {
                    $query = DB::table($table)->where('tenant_id', $tenantId);

                    if (isset($category['keep'])) {
                        PurgeSeedScopes::apply($category['keep'], $table, $query, $tenantId);
                    }

                    $roots[] = [
                        'table' => $table,
                        'label' => $this->graph->label($table),
                        'count' => (int) $query->count(),
                    ];
                }

                $count = array_sum(array_column($roots, 'count'));

                if (in_array('zero_stock', $category['reconcile'] ?? [], true)) {
                    $count = $this->reconciler->stockOnHandCount($tenantId);
                }

                $filters = [];
                foreach ($category['filters'] as $spec) {
                    if ($spec['type'] === 'branch') {
                        $branches ??= $this->branchOptions($tenantId);
                    }

                    $filters[] = $this->describeFilter($spec, $tenantId, $branches ?? []);
                }

                $categories[] = [
                    'key' => $key,
                    'label' => $category['label'],
                    'description' => $category['description'],
                    'master' => (bool) ($category['master'] ?? false),
                    'quick_select' => (bool) ($category['quick_select'] ?? ! ($category['master'] ?? false)),
                    'count' => $count,
                    'roots' => $roots,
                    'filters' => $filters,
                ];
            }

            $modules[] = ['key' => $moduleKey, 'label' => $moduleLabel, 'categories' => $categories];
        }

        return $modules;
    }

    /**
     * Validates and canonicalises submitted selections. The result is stable
     * (sorted, no empty filters), so it can be fingerprinted and round-tripped
     * through a signed token.
     *
     * @return list<array{key: string, filters: array<string, mixed>}>
     *
     * @throws ValidationException
     */
    public function normalize(mixed $input, int $tenantId): array
    {
        if (! is_array($input) || $input === []) {
            throw self::invalid('selections', 'Select at least one data category.');
        }

        $seen = [];
        $selections = [];

        foreach ($input as $i => $item) {
            $key = is_array($item) ? ($item['key'] ?? null) : null;
            $category = is_string($key) ? config("tenancy-purge.categories.{$key}") : null;

            if ($category === null) {
                throw self::invalid("selections.{$i}.key", 'Unknown data category.');
            }

            if (isset($seen[$key])) {
                throw self::invalid("selections.{$i}.key", "\"{$category['label']}\" is selected twice.");
            }
            $seen[$key] = true;

            $specs = collect($category['filters'])->keyBy('key');
            $given = is_array($item['filters'] ?? null) ? $item['filters'] : [];
            $filters = [];

            foreach ($given as $filterKey => $value) {
                $spec = $specs->get($filterKey);

                if ($spec === null) {
                    throw self::invalid("selections.{$i}.filters", "\"{$filterKey}\" is not a filter of \"{$category['label']}\".");
                }

                $normalised = $this->normalizeFilter($spec, $value, $tenantId, "selections.{$i}.filters.{$filterKey}");

                if ($normalised !== null) {
                    $filters[$filterKey] = $normalised;
                }
            }

            ksort($filters);
            $selections[] = ['key' => $key, 'filters' => $filters];
        }

        usort($selections, fn (array $a, array $b): int => strcmp($a['key'], $b['key']));

        return $selections;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<array{id: int, name: string}>  $branches
     * @return array<string, mixed>
     */
    private function describeFilter(array $spec, int $tenantId, array $branches): array
    {
        $described = ['key' => $spec['key'], 'label' => $spec['label'], 'type' => $spec['type']];

        if ($spec['type'] === 'branch') {
            $described['options'] = $branches;
        }

        if ($spec['type'] === 'status') {
            $described['options'] = TenantStatuses::options($tenantId, $spec['context']);
        }

        return $described;
    }

    /**
     * Every branch of the tenant, inactive and deleted ones included — their
     * data is still there to purge.
     *
     * @return list<array{id: int, name: string}>
     */
    private function branchOptions(int $tenantId): array
    {
        return DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name', 'is_active', 'deleted_at'])
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'name' => $row->name.match (true) {
                    $row->deleted_at !== null => ' (deleted)',
                    ! $row->is_active => ' (inactive)',
                    default => '',
                },
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>|list<int>|null null when the filter is effectively empty
     */
    private function normalizeFilter(array $spec, mixed $value, int $tenantId, string $path): ?array
    {
        if (! is_array($value)) {
            throw self::invalid($path, 'Invalid filter value.');
        }

        if ($spec['type'] === 'branch' || $spec['type'] === 'status') {
            $ids = array_values(array_unique(array_map('intval', array_filter($value, 'is_numeric'))));
            sort($ids);

            if ($ids === []) {
                return null;
            }

            $known = $spec['type'] === 'branch'
                ? DB::table('warehouses')->where('tenant_id', $tenantId)->whereIn('id', $ids)->count()
                : DB::table('statuses')->where('tenant_id', $tenantId)->where('context', $spec['context'])->whereIn('id', $ids)->count();

            if ($known !== count($ids)) {
                throw self::invalid($path, 'Unknown option selected.');
            }

            return $ids;
        }

        $from = $this->parseDate($value['from'] ?? null, $path);
        $to = $this->parseDate($value['to'] ?? null, $path);

        if ($from === null && $to === null) {
            return null;
        }

        if ($from !== null && $to !== null && $from > $to) {
            throw self::invalid($path, 'The "from" date is after the "to" date.');
        }

        return ['from' => $from, 'to' => $to];
    }

    private function parseDate(mixed $value, string $path): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $parsed = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw self::invalid($path, 'Use the format YYYY-MM-DD.');
        }

        return $value;
    }

    private static function invalid(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }
}
