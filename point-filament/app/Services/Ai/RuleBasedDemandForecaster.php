<?php

namespace App\Services\Ai;

use App\Models\Lookups\MovementType;
use App\Models\Scopes\BranchScope;
use App\Models\StockMovement;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The default (and, today, only) {@see DemandForecaster}: sales velocity
 * read straight off the stock_movements ledger — the same append-only,
 * branch-scoped Bin Card every other stock figure in this app is built on
 * (see StockMovementService's docblock). `sale` movements plus
 * `invoice_reversal` (a voided/deleted invoice undoing its sale) are summed
 * per product over the 7/30/90-day windows ending at $asOf; both carry a
 * signed quantity_change (negative for a sale, positive for its reversal),
 * so `-quantity_change` nets correctly to "units genuinely sold" either way.
 * Returns are deliberately excluded, the same scope
 * TopSellingProductsBarChart's "top selling products" figure uses.
 *
 * One query for however many candidate products are passed in — no
 * per-product loop — grouped by product_id with conditional SUMs, which
 * reads identically on MySQL (production) and SQLite (the test suite).
 *
 * $branchId is a caller-validated business parameter (the PO form's own
 * branch picker, or the AI Recommendations hub's branch filter) that may
 * legitimately differ from the acting user's ambient session branch, so
 * BranchScope is bypassed in favour of an explicit filter — the same
 * convention {@see \App\Models\Catalog\Product::scopeWithStockFor()} uses.
 */
class RuleBasedDemandForecaster implements DemandForecaster
{
    public function forecast(int $branchId, array $productIds, DateTimeInterface $asOf): array
    {
        if ($productIds === []) {
            return [];
        }

        $now = CarbonImmutable::instance($asOf);
        $saleTypeIds = array_values(array_filter([
            MovementType::idOf(MovementType::SALE),
            MovementType::idOf(MovementType::INVOICE_REVERSAL),
        ]));

        if ($saleTypeIds === []) {
            return [];
        }

        $from7 = $now->subDays(7);
        $from30 = $now->subDays(30);
        $from90 = $now->subDays(90);

        $rows = StockMovement::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->whereIn('product_id', $productIds)
            ->selectRaw(
                'product_id,
                 SUM(CASE WHEN movement_type_id IN ('.implode(',', $saleTypeIds).') AND created_at >= ? THEN -quantity_change ELSE 0 END) AS sold_7,
                 SUM(CASE WHEN movement_type_id IN ('.implode(',', $saleTypeIds).') AND created_at >= ? THEN -quantity_change ELSE 0 END) AS sold_30,
                 SUM(CASE WHEN movement_type_id IN ('.implode(',', $saleTypeIds).') AND created_at >= ? THEN -quantity_change ELSE 0 END) AS sold_90,
                 MAX(CASE WHEN movement_type_id = ? THEN created_at ELSE NULL END) AS last_sold_at,
                 MIN(created_at) AS first_seen_at',
                [
                    $from7->toDateTimeString(), $from30->toDateTimeString(), $from90->toDateTimeString(),
                    MovementType::idOf(MovementType::SALE),
                ]
            )
            ->groupBy('product_id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->product_id] = [
                'sold_7' => max(0.0, (float) $row->sold_7),
                'sold_30' => max(0.0, (float) $row->sold_30),
                'sold_90' => max(0.0, (float) $row->sold_90),
                'last_sold_at' => $row->last_sold_at ? CarbonImmutable::parse($row->last_sold_at) : null,
                'first_seen_at' => $row->first_seen_at ? CarbonImmutable::parse($row->first_seen_at) : null,
            ];
        }

        return $result;
    }
}
