<?php

namespace App\Services\Ai;

use DateTimeInterface;

/**
 * The one seam in the order recommendation pipeline meant to be replaced.
 * {@see RuleBasedDemandForecaster} — weighted sales velocity off the
 * stock_movements ledger — is the only implementation today and is exactly
 * what the user-facing copy describes ("analyses your sales history... to
 * recommend what to order"). A future machine-learning demand model can be
 * bound to this interface instead (see docs/vellix-ai-order-recommendations.md)
 * without OrderRecommendationEngine, or anything in the UI, changing at all.
 */
interface DemandForecaster
{
    /**
     * One signal per requested product that had any stock-movement history
     * at this branch. A product with no history at all is simply absent
     * from the result — callers treat that as zero velocity.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array{
     *     sold_7: float,
     *     sold_30: float,
     *     sold_90: float,
     *     last_sold_at: ?DateTimeInterface,
     *     first_seen_at: ?DateTimeInterface,
     * }>
     */
    public function forecast(int $branchId, array $productIds, DateTimeInterface $asOf): array;
}
