<?php

namespace App\Services\Ai;

/**
 * Turns one product's computed metrics into the "AI reasoning" a buyer
 * actually reads: a `signal` (drives sort order and the badge colour) and a
 * short list of plain-English `reasons`. Nothing here is guessed — every
 * sentence quotes a number {@see OrderRecommendationEngine} already computed.
 */
class RecommendationExplainer
{
    public const SIGNAL_BELOW_REORDER_LEVEL = 'below_reorder_level';

    public const SIGNAL_STOCKOUT = 'stockout';

    public const SIGNAL_RUNS_OUT_BEFORE_DELIVERY = 'runs_out_before_delivery';

    public const SIGNAL_TRENDING_UP = 'trending_up';

    public const SIGNAL_STEADY = 'steady';

    public const SIGNAL_SLOW_MOVING = 'slow_moving';

    public const SIGNAL_NO_HISTORY = 'no_history';

    /** Sort priority, most urgent first — lower sorts first. */
    public const SIGNAL_PRIORITY = [
        self::SIGNAL_BELOW_REORDER_LEVEL => 0,
        self::SIGNAL_STOCKOUT => 1,
        self::SIGNAL_RUNS_OUT_BEFORE_DELIVERY => 2,
        self::SIGNAL_TRENDING_UP => 3,
        self::SIGNAL_STEADY => 4,
        self::SIGNAL_NO_HISTORY => 5,
        self::SIGNAL_SLOW_MOVING => 6,
    ];

    public const SIGNAL_COLORS = [
        self::SIGNAL_BELOW_REORDER_LEVEL => 'danger',
        self::SIGNAL_STOCKOUT => 'danger',
        self::SIGNAL_RUNS_OUT_BEFORE_DELIVERY => 'warning',
        self::SIGNAL_TRENDING_UP => 'info',
        self::SIGNAL_STEADY => 'gray',
        self::SIGNAL_NO_HISTORY => 'gray',
        self::SIGNAL_SLOW_MOVING => 'gray',
    ];

    public const SIGNAL_LABELS = [
        self::SIGNAL_BELOW_REORDER_LEVEL => 'Below reorder level',
        self::SIGNAL_STOCKOUT => 'Out of stock',
        self::SIGNAL_RUNS_OUT_BEFORE_DELIVERY => 'Runs out before delivery',
        self::SIGNAL_TRENDING_UP => 'Trending up',
        self::SIGNAL_STEADY => 'Steady',
        self::SIGNAL_NO_HISTORY => 'No sales history',
        self::SIGNAL_SLOW_MOVING => 'Slow moving',
    ];

    /**
     * @param  array<string, mixed>  $metrics  the metrics bag OrderRecommendationEngine builds per product
     * @return array{signal: string, reasons: array<int, string>}
     */
    public function explain(array $metrics): array
    {
        $signal = $this->signal($metrics);

        return [
            'signal' => $signal,
            'reasons' => $this->reasons($metrics, $signal),
        ];
    }

    private function signal(array $metrics): string
    {
        if ($metrics['below_reorder_level']) {
            return self::SIGNAL_BELOW_REORDER_LEVEL;
        }

        if ($metrics['on_hand'] <= 0 && $metrics['velocity_per_day'] > 0) {
            return self::SIGNAL_STOCKOUT;
        }

        if ($metrics['velocity_per_day'] > 0
            && $metrics['days_of_cover'] !== null
            && $metrics['days_of_cover'] < $metrics['lead_time_days']) {
            return self::SIGNAL_RUNS_OUT_BEFORE_DELIVERY;
        }

        if ($metrics['trend'] === 'rising') {
            return self::SIGNAL_TRENDING_UP;
        }

        if ($metrics['velocity_per_day'] <= 0.0001) {
            return $metrics['is_slow_moving'] ? self::SIGNAL_SLOW_MOVING : self::SIGNAL_NO_HISTORY;
        }

        return self::SIGNAL_STEADY;
    }

    /**
     * @return array<int, string>
     */
    private function reasons(array $m, string $signal): array
    {
        $reasons = [];

        if ($signal === self::SIGNAL_NO_HISTORY) {
            $reasons[] = 'No sales recorded yet at this branch — nothing for Vellix AI to base a recommendation on.';

            return $reasons;
        }

        if ($signal === self::SIGNAL_SLOW_MOVING) {
            $lastSold = $m['last_sold_at'] ?? null;
            $reasons[] = $lastSold
                ? sprintf('No sales since %s — Vellix AI does not recommend reordering this.', $lastSold->format('j M Y'))
                : 'No recorded sales — Vellix AI does not recommend reordering this.';

            return $reasons;
        }

        if ($m['velocity_per_day'] > 0) {
            $trendPhrase = match ($m['trend']) {
                'rising' => sprintf(', trending up over the last 7 days'),
                'falling' => sprintf(', trending down over the last 7 days'),
                default => '',
            };

            $reasons[] = sprintf(
                'Sells ~%s/day (Vellix AI %d-day velocity)%s.',
                rtrim(rtrim(number_format($m['velocity_per_day'], 2), '0'), '.'),
                $m['velocity_window_days'],
                $trendPhrase,
            );
        }

        if ($m['below_reorder_level']) {
            $reasons[] = sprintf(
                '%s on hand (plus %s incoming) is at or below the reorder level of %s.',
                $this->trimNumber($m['on_hand']),
                $this->trimNumber($m['incoming']),
                $this->trimNumber((float) $m['reorder_level']),
            );
        } elseif ($signal === self::SIGNAL_RUNS_OUT_BEFORE_DELIVERY) {
            $reasons[] = sprintf(
                '%s available is %s day(s) of cover — less than the supplier\'s %d-day lead time.',
                $this->trimNumber($m['available']),
                $this->trimNumber((float) $m['days_of_cover']),
                $m['lead_time_days'],
            );
        } elseif ($signal === self::SIGNAL_STOCKOUT) {
            $reasons[] = 'Currently out of stock at this branch.';
        }

        if ($m['incoming'] > 0) {
            $reasons[] = sprintf(
                '%s unit(s) already incoming on open purchase orders have been deducted from this recommendation.',
                $this->trimNumber($m['incoming']),
            );
        }

        if ($m['expiring'] > 0) {
            $reasons[] = sprintf(
                '%s unit(s) expire before they would sell and were excluded from available stock.',
                $this->trimNumber($m['expiring']),
            );
        }

        if ($m['recommended_quantity'] > 0 && $m['velocity_per_day'] > 0) {
            $reasons[] = sprintf(
                'Target covers the %d-day lead time + %d-day order cover + %d-day safety stock.',
                $m['lead_time_days'],
                $m['order_cover_days'],
                $m['safety_stock_days'],
            );
        }

        if ($reasons === []) {
            $reasons[] = 'Stock cover looks healthy — no order needed right now.';
        }

        return $reasons;
    }

    private function trimNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.') ?: '0';
    }

    /**
     * The shape persisted to purchase_order_items.ai_reason — a signal, the
     * reasons, and the metrics that produced them, so a later review can see
     * exactly why Vellix AI recommended what it did.
     *
     * @param  array<string, mixed>  $row  one row from OrderRecommendationEngine::recommend()['recommendations']
     * @return array<string, mixed>
     */
    public static function toStoredReason(array $row): array
    {
        return [
            'signal' => $row['signal'],
            'reasons' => $row['reasons'],
            'metrics' => [
                'on_hand' => $row['on_hand'],
                'incoming' => $row['incoming'],
                'committed' => $row['committed'],
                'expiring' => $row['expiring'],
                'velocity' => $row['velocity_per_day'],
                'velocity_window_days' => $row['velocity_window_days'],
                'days_of_cover' => $row['days_of_cover'],
                'lead_time_days' => $row['lead_time_days'],
                'reorder_level' => $row['reorder_level'],
                'target' => $row['target_quantity'],
            ],
        ];
    }
}
