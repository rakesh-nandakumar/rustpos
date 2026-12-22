<?php

namespace App\Services\Tenancy\DataPurge;

use App\Models\Catalog\MainCategory;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * Named exclusions a category applies to the rows it selects (its `keep` key
 * in config/tenancy-purge.php) — rows the app cannot run without. Kept in code
 * because a closure cannot live in a cacheable config file.
 */
final class PurgeSeedScopes
{
    public static function apply(string $scope, string $table, Builder $query, int $tenantId): Builder
    {
        return match ($scope) {
            'system_categories' => self::outsideSystemCategories($table, $query, $tenantId),
            default => throw new LogicException("Unknown purge seed scope \"{$scope}\"."),
        };
    }

    /**
     * Keeps the system categories ({@see MainCategory::SYSTEM_PACKAGING} — the
     * POS depends on it existing) with their sub categories and products.
     */
    private static function outsideSystemCategories(string $table, Builder $query, int $tenantId): Builder
    {
        $systemIds = fn (Builder $sub) => $sub->select('id')->from('main_categories')->where('tenant_id', $tenantId)->where('is_system', true);

        return match ($table) {
            'main_categories' => $query->where('is_system', false),
            'sub_categories' => $query->whereNotIn('main_category_id', $systemIds),
            'products' => $query->where(fn (Builder $q) => $q->whereNull('main_category_id')->orWhereNotIn('main_category_id', $systemIds)),
            default => $query,
        };
    }
}
