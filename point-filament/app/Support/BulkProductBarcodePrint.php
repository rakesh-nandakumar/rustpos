<?php

namespace App\Support;

use App\Filament\Resources\ProductResource;
use App\Http\Controllers\BarcodeLabelPrintController;
use App\Models\Catalog\Product;
use Illuminate\Database\Eloquent\Builder;

/** Plans a print run from every matching table row, including other pages. */
final class BulkProductBarcodePrint
{
    public const MAX_TOTAL_LABELS = 2000;

    /**
     * @return array{ids: array<int, int>, counts: array<int, int>, products: int, labels: int, error: ?string}
     */
    public static function plan(Builder $filteredQuery, string $mode, int $fixedCopies = 1): array
    {
        $empty = ['ids' => [], 'counts' => [], 'products' => 0, 'labels' => 0, 'error' => null];

        if (! in_array($mode, ['one', 'fixed', 'stock'], true)) {
            return [...$empty, 'error' => 'Choose how many labels to print.'];
        }

        if ($mode === 'fixed' && ($fixedCopies < 1 || $fixedCopies > BarcodeLabelPrintController::MAX_COPIES)) {
            return [...$empty, 'error' => 'Copies per product must be between 1 and '.BarcodeLabelPrintController::MAX_COPIES.'.'];
        }

        // The table query contains its current searches and filters. Exclude
        // deleted and barcode-less rows, just as individual printing does.
        $ids = (clone $filteredQuery)
            ->whereNull('products.deleted_at')
            ->where(function (Builder $query): void {
                $query->whereNotNull('products.barcode')->where('products.barcode', '<>', '')
                    ->orWhere(function (Builder $skuQuery): void {
                        $skuQuery->whereNotNull('products.sku')->where('products.sku', '<>', '');
                    });
            })
            ->reorder()
            ->limit(BarcodeLabelPrintController::MAX_LABELS + 1)
            ->pluck('products.id');

        if ($ids->count() > BarcodeLabelPrintController::MAX_LABELS) {
            return [...$empty, 'error' => 'More than '.BarcodeLabelPrintController::MAX_LABELS.' products match. Narrow the filters before printing.'];
        }

        if ($ids->isEmpty()) {
            return [...$empty, 'error' => 'No printable products match the current filters.'];
        }

        $products = ProductResource::getEloquentQuery()
            ->whereKey($ids)
            ->withStockFor(null)
            ->orderBy('name')
            ->get();

        $counts = [];
        $printIds = [];

        foreach ($products as $product) {
            if (! $product instanceof Product || ! ProductPrintLabel::isPrintable($product)) {
                continue;
            }

            $copies = match ($mode) {
                'one' => 1,
                'fixed' => $fixedCopies,
                'stock' => (int) floor(max(0, (float) $product->stock)),
            };

            if ($copies === 0) {
                continue;
            }

            if ($copies > BarcodeLabelPrintController::MAX_COPIES) {
                return [...$empty, 'error' => "{$product->name} needs {$copies} labels, above the per-product limit of ".BarcodeLabelPrintController::MAX_COPIES.'. Narrow the run or use a fixed count.'];
            }

            $printIds[] = (int) $product->getKey();
            $counts[] = $copies;
        }

        if ($printIds === []) {
            return [...$empty, 'error' => $mode === 'stock'
                ? 'Matching products have no whole units in active stock.'
                : 'No printable products match the current filters.'];
        }

        $total = array_sum($counts);

        if ($total > self::MAX_TOTAL_LABELS) {
            return [...$empty, 'error' => "This run would print {$total} labels, above the ".self::MAX_TOTAL_LABELS.'-label limit. Narrow the filters or lower the fixed count.'];
        }

        return ['ids' => $printIds, 'counts' => $counts, 'products' => count($printIds), 'labels' => $total, 'error' => null];
    }
}
