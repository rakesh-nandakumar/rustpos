<?php

namespace App\Services;

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Deterministic product SKU generation.
 *
 * Format: {MAIN_CAT}-{SUBCAT}-{SEQ:3}  e.g. GNJ-CFFC-001, JMC-GEN-012.
 * Requires $sub to have its mainCategory relation loaded.
 *
 * A main category with no subcategories yet is valid — products may be
 * created against it directly. Those fall back to a {MAIN_CAT}-GEN-{SEQ:3}
 * sequence scoped to that main category (sub_category_id null).
 */
class CategorySkuService
{
    public function next(?SubCategory $sub, ?MainCategory $main = null): string
    {
        return $sub !== null
            ? $this->nextForSubCategory($sub)
            : $this->nextForMainCategory($main);
    }

    /**
     * The SKU next() would issue now, without taking the category lock: for a
     * form to show. Another product may take it first, so it is only ever a
     * suggestion - never save it as issued.
     */
    public function preview(?SubCategory $sub, ?MainCategory $main = null): string
    {
        return $this->nextWithPrefix($sub !== null ? $this->prefixFor($sub) : $this->mainPrefixFor($main).'-GEN');
    }

    private function nextForSubCategory(SubCategory $sub): string
    {
        $prefix = $this->prefixFor($sub);

        return DB::transaction(function () use ($sub, $prefix) {
            DB::table('sub_categories')->where('id', $sub->id)->lockForUpdate()->first();

            return $this->nextWithPrefix($prefix);
        });
    }

    private function nextForMainCategory(?MainCategory $main): string
    {
        $prefix = $this->mainPrefixFor($main).'-GEN';

        return DB::transaction(function () use ($main, $prefix) {
            if ($main) {
                DB::table('main_categories')->where('id', $main->id)->lockForUpdate()->first();
            }

            return $this->nextWithPrefix($prefix);
        });
    }

    /**
     * Find the next SKU for the current tenant and category-code prefix.
     *
     * A product can be moved to another category after it is created, while
     * retaining its SKU. Scoping this lookup by its *current* category would
     * then overlook that SKU and could generate it again. The stable SKU
     * prefix is the sequence namespace, so inspect every matching prefix in
     * the tenant instead.
     */
    private function nextWithPrefix(string $prefix): string
    {
        $tenantId = app(CurrentContext::class)->tenantId();

        if ($tenantId === null) {
            throw new RuntimeException('Cannot generate a product SKU without an active tenant context.');
        }

        // Do the numeric comparison in PHP rather than sorting SKU strings:
        // lexicographic sorting makes e.g. `...-999` sort after `...-1000`
        // and would repeatedly issue `...-1000` once a category passes 999.
        $nextSeq = 1;

        foreach (DB::table('products')
            ->where('tenant_id', $tenantId)
            ->where('sku', 'like', $prefix.'-%')
            ->pluck('sku') as $sku) {
            if (preg_match('/-(\d+)$/', $sku, $matches)) {
                $nextSeq = max($nextSeq, ((int) $matches[1]) + 1);
            }
        }

        return $prefix.'-'.str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
    }

    private function prefixFor(SubCategory $sub): string
    {
        $mainCode = Str::upper(trim((string) ($sub->mainCategory?->sort_code ?? '')));

        $subCode = Str::upper(trim(preg_replace('/\s+/', '', (string) ($sub->sort_code ?? ''))));
        if ($subCode === '') {
            $subCode = substr(preg_replace('/[^A-Z]/i', '', Str::upper($sub->name)), 0, 5) ?: 'PROD';
        }

        return $mainCode !== '' ? "{$mainCode}-{$subCode}" : $subCode;
    }

    private function mainPrefixFor(?MainCategory $main): string
    {
        $code = Str::upper(trim((string) ($main?->sort_code ?? '')));
        if ($code === '' && $main !== null) {
            $code = substr(preg_replace('/[^A-Z]/i', '', Str::upper($main->name)), 0, 5);
        }

        return $code !== '' ? $code : 'PROD';
    }
}
