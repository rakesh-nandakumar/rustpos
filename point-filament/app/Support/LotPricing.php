<?php

namespace App\Support;

use App\Models\Inventory\StockBatch;
use App\Models\Scopes\BranchScope;

/**
 * The price/cost a product most recently carried on its lots at a branch —
 * originally GrnResource::latestLotPricing(), extracted here so
 * App\Services\Ai\OrderRecommendationEngine can seed a recommended line's
 * unit cost the same way a GRN line seeds its purchase price. Blank when the
 * product has never been received at that branch.
 *
 * $branchId is treated as a caller-validated business parameter (a form's
 * own branch picker, or — for the AI engine — the branch a recommendation
 * run was scoped to) rather than the acting user's ambient session branch,
 * so BranchScope is bypassed in favour of an explicit filter — the same
 * convention {@see \App\Models\Catalog\Product::scopeWithStockFor()} uses.
 */
final class LotPricing
{
    /**
     * @return array{unit_cost: float|null, sale_price: float|null}
     */
    public static function latest(int $productId, ?int $branchId = null): array
    {
        $lot = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('product_id', $productId)
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->active()
            ->orderByDesc('created_at')
            ->first();

        return [
            'unit_cost' => $lot?->batch_cost !== null ? (float) $lot->batch_cost : null,
            'sale_price' => $lot?->sale_price !== null ? (float) $lot->sale_price : null,
        ];
    }

    private function __construct() {}
}
