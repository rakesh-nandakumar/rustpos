<?php

namespace App\Support;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Support\Services\RelationshipJoiner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Ranked product search for every server-side product picker.
 *
 * The `barcode` column carries both physical barcodes and the short codes
 * operators type by hand (a legacy production convention this app must keep
 * intact), so a typed or scanned code has to beat a coincidental product-name
 * substring match. This helper makes that a query-time concern only — no
 * stored data is read differently, moved or migrated:
 *
 *   tier 0  identifier equals the query   (barcode, then sku — the scan path)
 *   tier 1  product name equals the query
 *   tier 2  identifier starts with the query
 *   tier 3  product name starts with the query
 *   tier 4  identifier contains the query
 *   tier 5  product name contains the query
 *
 * When an exact identifier match exists, the picker returns that product alone
 * — a scanned or hand-typed code lands on exactly one row ("exact match
 * filters to that product"). Otherwise the full ranked list is returned, so
 * ordinary name-based searching keeps working exactly as before.
 */
class ProductSearch
{
    /**
     * The options array a searchable Select returns: ranked by match quality,
     * with an exact identifier match (barcode or SKU) as the single result.
     *
     * @param  array<int, string>  $columns  columns searched (title attribute + identifiers)
     */
    public static function optionsFor(
        Builder $query,
        string $search,
        string $titleAttribute = 'name',
        array $columns = ['name', 'sku', 'barcode'],
        string $keyName = 'id',
        int $limit = 50,
    ): array {
        $search = trim($search);

        if ($search === '') {
            return $query->limit($limit)->pluck($titleAttribute, $keyName)->toArray();
        }

        $identifiers = array_values(array_diff($columns, [$titleAttribute]));

        if ($identifiers !== []) {
            $exact = (clone $query)
                ->where(function (Builder $inner) use ($query, $identifiers, $search): void {
                    foreach ($identifiers as $i => $column) {
                        $i === 0
                            ? $inner->where(static::qualified($query, $column), $search)
                            : $inner->orWhere(static::qualified($query, $column), $search);
                    }
                })
                ->limit($limit)
                ->pluck($titleAttribute, $keyName);

            if ($exact->isNotEmpty()) {
                return $exact->toArray();
            }
        }

        return static::applyRankedSearch($query, $search, $titleAttribute, $columns)
            ->orderBy(static::qualified($query, $titleAttribute))
            ->limit($limit)
            ->pluck($titleAttribute, $keyName)
            ->toArray();
    }

    /**
     * The options a relationship-bound Select returns, in the same shape
     * Filament's own relationship search produces (so option labels and the
     * selected-value label still resolve through the relationship), but
     * ranked. Replicates {@see Select::getSearchResultsFromRelationship()}
     * minus the parts no caller of this app uses (ignoreRecord,
     * optionLabelFromRecord), so the query is built from the same public
     * component APIs.
     *
     * @param  array<int, string>  $columns
     */
    public static function relationshipOptions(
        Select $component,
        ?string $search,
        string $titleAttribute = 'name',
        array $columns = ['name', 'sku', 'barcode'],
        ?Closure $modifyQueryUsing = null,
    ): array {
        if (blank($search)) {
            return $component->getSearchResultsFromRelationship($search);
        }

        $relationship = Relation::noConstraints(fn () => $component->getRelationship());

        $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

        if ($modifyQueryUsing) {
            $relationshipQuery = $component->evaluate($modifyQueryUsing, [
                'query' => $relationshipQuery,
                'search' => $search,
            ]) ?? $relationshipQuery;
        }

        return static::optionsFor(
            $relationshipQuery,
            $search,
            $titleAttribute,
            $columns,
            $component->getQualifiedRelatedKeyNameForRelationship($relationship),
            $component->getOptionsLimit(),
        );
    }

    /**
     * The LIKE where-group plus the ranked ordering, in one call — for the
     * stand-alone (non-relationship) select search, where this app owns the
     * whole query.
     *
     * @param  array<int, string>  $columns
     */
    public static function applyRankedSearch(
        Builder $query,
        string $search,
        string $titleAttribute = 'name',
        array $columns = ['name', 'sku', 'barcode'],
    ): Builder {
        $search = trim($search);

        if ($search === '') {
            return $query;
        }

        $query->where(function (Builder $inner) use ($query, $columns, $search): void {
            foreach ($columns as $i => $column) {
                $i === 0
                    ? $inner->where(static::qualified($query, $column), 'like', "%{$search}%")
                    : $inner->orWhere(static::qualified($query, $column), 'like', "%{$search}%");
            }
        });

        return static::applyRankedOrder($query, $search, $titleAttribute, $columns);
    }

    /**
     * Ranked ordering only — for a relationship select, where Filament applies
     * its own LIKE where-group afterwards and this supplies the ORDER BY it
     * then keeps.
     *
     * @param  array<int, string>  $columns
     */
    public static function applyRankedOrder(
        Builder $query,
        string $search,
        string $titleAttribute = 'name',
        array $columns = ['name', 'sku', 'barcode'],
    ): Builder {
        $search = trim($search);

        if ($search === '') {
            return $query;
        }

        $identifiers = array_values(array_diff($columns, [$titleAttribute]));
        $name = static::qualified($query, $titleAttribute);

        $cases = [];
        $bindings = [];

        if ($identifiers !== []) {
            $equalities = array_map(
                fn (string $column): string => static::qualified($query, $column).' = ?',
                $identifiers,
            );
            $cases[] = 'WHEN '.implode(' OR ', $equalities).' THEN 0';
            $bindings = array_merge($bindings, array_fill(0, count($identifiers), $search));
        }

        $cases[] = "WHEN {$name} = ? THEN 1";
        $bindings[] = $search;

        if ($identifiers !== []) {
            $prefixes = array_map(
                fn (string $column): string => static::qualified($query, $column).' LIKE ?',
                $identifiers,
            );
            $cases[] = 'WHEN '.implode(' OR ', $prefixes).' THEN 2';
            $bindings = array_merge($bindings, array_fill(0, count($identifiers), $search.'%'));
        }

        $cases[] = "WHEN {$name} LIKE ? THEN 3";
        $bindings[] = $search.'%';

        if ($identifiers !== []) {
            $contains = array_map(
                fn (string $column): string => static::qualified($query, $column).' LIKE ?',
                $identifiers,
            );
            $cases[] = 'WHEN '.implode(' OR ', $contains).' THEN 4';
            $bindings = array_merge($bindings, array_fill(0, count($identifiers), '%'.$search.'%'));
        }

        $cases[] = "WHEN {$name} LIKE ? THEN 5";
        $bindings[] = '%'.$search.'%';

        return $query->orderByRaw('CASE '.implode(' ', $cases).' ELSE 6 END', $bindings);
    }

    private static function qualified(Builder $query, string $column): string
    {
        return str_contains($column, '.') ? $column : $query->getModel()->getTable().'.'.$column;
    }
}
