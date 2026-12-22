<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Purchasing\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which products are bought from which supplier, many at a time (Master Data
 * → Suppliers → Products). Each product has at most one supplier
 * (products.supplier_id); the same goods from another supplier are another
 * product. A product's supplier prices go with it to a new supplier, and go
 * when it is left with none - as when one product is saved
 * ({@see Product::booted()}), but without loading every product.
 */
final class SupplierProducts
{
    private const CHUNK = 1000;

    /**
     * Products of this workspace that are not deleted, filed under the given
     * department / main category / sub category (the most specific given wins).
     */
    public function inCategory(?int $departmentId, ?int $mainCategoryId, ?int $subCategoryId): Builder
    {
        return Product::query()
            ->when($subCategoryId, fn (Builder $q, int $id) => $q->where('sub_category_id', $id))
            ->when(! $subCategoryId && $mainCategoryId, fn (Builder $q) => $q->where('main_category_id', $mainCategoryId))
            ->when(! $subCategoryId && ! $mainCategoryId && $departmentId, fn (Builder $q) => $q->where('department_id', $departmentId))
            ->when(! $subCategoryId && ! $mainCategoryId && ! $departmentId, fn (Builder $q) => $q->whereRaw('1 = 0'));
    }

    /**
     * Makes these products the supplier's. Products of another supplier move
     * only when $move is true; otherwise they are left where they are.
     *
     * @param  array<int, int|string>  $productIds
     * @return array{added: int, moved: int, skipped: int}
     */
    public function assign(Supplier $supplier, array $productIds, bool $move): array
    {
        $ids = self::ids($productIds);
        $counts = ['added' => 0, 'moved' => 0, 'skipped' => 0];

        if ($ids === []) {
            return $counts;
        }

        DB::transaction(function () use ($supplier, $ids, $move, &$counts): void {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                // Products of the supplier's own workspace only, not deleted.
                $current = Product::query()->where('tenant_id', $supplier->tenant_id)->whereKey($chunk)->pluck('supplier_id', 'id');

                $free = $current->filter(fn (mixed $supplierId): bool => $supplierId === null)->keys()->all();
                $others = $current->filter(fn (mixed $supplierId): bool => $supplierId !== null && (int) $supplierId !== (int) $supplier->id)->keys()->all();
                $taking = $move ? [...$free, ...$others] : $free;

                if ($taking !== []) {
                    Product::query()->whereKey($taking)->update(['supplier_id' => $supplier->id]);
                    ProductSupplier::withoutGlobalScopes()->whereIn('product_id', $taking)->update(['supplier_id' => $supplier->id]);
                }

                $counts['added'] += count($free);
                $counts['moved'] += $move ? count($others) : 0;
                $counts['skipped'] += $move ? 0 : count($others);
            }
        });

        if ($counts['added'] + $counts['moved'] > 0) {
            $this->audit('supplier.products_added', $supplier, $ids, $counts);
        }

        return $counts;
    }

    /**
     * Takes these products off the supplier: they stay, with no supplier and
     * no supplier prices.
     *
     * @param  array<int, int|string>  $productIds
     */
    public function remove(Supplier $supplier, array $productIds): int
    {
        $ids = self::ids($productIds);
        $removed = 0;

        DB::transaction(function () use ($supplier, $ids, &$removed): void {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $mine = Product::withTrashed()->where('tenant_id', $supplier->tenant_id)->whereKey($chunk)->where('supplier_id', $supplier->id)->pluck('id')->all();

                if ($mine !== []) {
                    Product::withTrashed()->whereKey($mine)->update(['supplier_id' => null]);
                    ProductSupplier::withoutGlobalScopes()->whereIn('product_id', $mine)->delete();
                    $removed += count($mine);
                }
            }
        });

        if ($removed > 0) {
            $this->audit('supplier.products_removed', $supplier, $ids, ['removed' => $removed]);
        }

        return $removed;
    }

    /**
     * @param  array<int, int>  $productIds
     * @param  array<string, int>  $counts
     */
    private function audit(string $action, Supplier $supplier, array $productIds, array $counts): void
    {
        AuditLog::record($action, $supplier, [
            'name' => $supplier->name,
            ...$counts,
            'products' => Product::withTrashed()->whereKey(array_slice($productIds, 0, 50))->orderBy('sku')->pluck('sku')->all(),
        ]);
    }

    /** @return array<int, int> */
    private static function ids(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $ids[(int) $value] = (int) $value;
            }
        }

        return array_values($ids);
    }
}
