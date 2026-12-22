<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Scopes\BranchScope;
use App\Support\Pricing\PriceLevels;
use Illuminate\Support\Collection;

/**
 * The price levels of stock on the shelf: how far below its Selling Price a lot
 * may be sold, and by whom (see {@see PriceLevels}).
 *
 * Unless one was entered for the lot, the Minimum Selling Price is worked out
 * from what the goods cost and the product's markup NOW, never stored — correct
 * a cost or change the markup and it follows, with nothing to keep in step. An
 * entered minimum and the Cashier Discount Limit are stored on the lot, from the
 * GRN it arrived on.
 *
 * A unified (non-batch) product is one pool at each branch, so its cost is the
 * pool's weighted average, exactly as a sale of it will be costed
 * ({@see InvoiceCostService::unitCost()}).
 */
class DiscountLimits
{
    public function __construct(
        private readonly PriceSettings $settings,
        private readonly CostTracking $costs,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->discountLimitsEnabled();
    }

    public function levels(mixed $selling, mixed $cost, mixed $markup, mixed $limit, mixed $minimum = null): PriceLevels
    {
        // Entered costs: the Last Price alone (PriceSettings::lastPrices()) —
        // the one entered, or the Selling Price — and no floor below it.
        if (! $this->settings->costCalculated()) {
            return PriceLevels::resolve($selling, null, null, is_numeric($limit) ? $limit : $selling, 0.0);
        }

        return PriceLevels::resolve(
            $selling,
            $this->costs->enabled() ? $cost : null,
            $markup,
            $limit,
            $this->settings->cashierDiscountShare(),
            $minimum,
        );
    }

    public function forLot(StockBatch $lot): PriceLevels
    {
        return $this->forLots([$lot])[$lot->id];
    }

    /**
     * @param  iterable<StockBatch>  $lots
     * @return array<int, PriceLevels> by lot id
     */
    public function forLots(iterable $lots): array
    {
        $lots = collect($lots);

        // Entered costs: nothing to work out from what the goods cost.
        if (! $this->settings->costCalculated()) {
            return $lots->mapWithKeys(fn (object $lot): array => [
                $lot->id => $this->levels($lot->sale_price, null, null, $lot->discount_limit_price),
            ])->all();
        }

        $products = Product::withTrashed()
            ->whereKey($lots->pluck('product_id')->unique()->all())
            ->get(['id', 'is_batch_tracked', 'markup_percentage'])
            ->keyBy('id');

        $pooled = [];
        foreach ($lots->groupBy('branch_id') as $branchId => $group) {
            $ids = $group->pluck('product_id')->unique()
                ->reject(fn ($id): bool => (bool) $products->get($id)?->is_batch_tracked)
                ->values()->all();
            $pooled[(int) $branchId] = $this->poolCosts($ids, (int) $branchId);
        }

        $levels = [];
        foreach ($lots as $lot) {
            $product = $products->get($lot->product_id);
            $cost = $product?->is_batch_tracked
                ? $lot->batch_cost
                : ($pooled[(int) $lot->branch_id][(int) $lot->product_id] ?? null);

            $levels[$lot->id] = $this->levels($lot->sale_price, $cost, $product?->markup_percentage, $lot->discount_limit_price, $lot->min_sale_price);
        }

        return $levels;
    }

    /**
     * The Cashier Discount Limit a product is on the shelf with at a branch —
     * the lowest of its lots' — for stock put beside them that has none of its
     * own. Null when nothing there is governed.
     */
    public function shelfLimit(int $productId, int $branchId): ?float
    {
        // Entered costs: only a Last Price entered for the stock. None is each
        // lot's own Selling Price, which a new price replaces.
        if (! $this->settings->costCalculated()) {
            return $this->shelfLots($productId, $branchId)
                ->pluck('discount_limit_price')
                ->filter(fn (mixed $limit): bool => $limit !== null)
                ->map(fn (mixed $limit): float => (float) $limit)
                ->min();
        }

        return collect($this->forLots($this->shelfLots($productId, $branchId)))
            ->map(fn (PriceLevels $levels): ?float => $levels->limit)
            ->filter(fn (?float $limit): bool => $limit !== null)
            ->min();
    }

    /**
     * The Minimum Selling Price entered for a product's stock at a branch — the
     * lowest of its lots' — for stock put beside them, so that it is held to
     * the same floor. Null when none was entered.
     */
    public function shelfMinimum(int $productId, int $branchId): ?float
    {
        return $this->shelfLots($productId, $branchId)
            ->pluck('min_sale_price')
            ->filter(fn (mixed $minimum): bool => $minimum !== null)
            ->map(fn (mixed $minimum): float => (float) $minimum)
            ->min();
    }

    /**
     * The lots a product is on the shelf with at a branch: those with stock, or,
     * sold out, the one it was last on sale with.
     *
     * @return Collection<int, StockBatch>
     */
    private function shelfLots(int $productId, int $branchId): Collection
    {
        $lots = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->whereNotNull('sale_price')
            ->latest('id');

        $stocked = (clone $lots)->active()->where('available_quantity', '>', 0)->get();

        return $stocked->isNotEmpty() ? $stocked : $lots->limit(1)->get();
    }

    /**
     * The weighted average cost of each product's unified pool at a branch, by
     * product id. A pool holding any stock of unknown cost has no known cost.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, float|null>
     */
    public function poolCosts(array $productIds, int $branchId): array
    {
        if ($productIds === [] || ! $this->costs->enabled()) {
            return [];
        }

        // In chunks: a till catalogue can hold tens of thousands of products.
        return collect(array_chunk(array_values(array_unique($productIds)), 1000))
            ->flatMap(fn (array $chunk) => StockBatch::query()
                ->withoutGlobalScope(BranchScope::class)
                ->where('branch_id', $branchId)
                ->whereIn('product_id', $chunk)
                ->where('available_quantity', '>', 0)
                ->groupBy('product_id')
                ->selectRaw('product_id, SUM(available_quantity) AS quantity, SUM(available_quantity * batch_cost) AS value, SUM(CASE WHEN batch_cost IS NULL OR batch_cost < 0 THEN 1 ELSE 0 END) AS unknown')
                ->toBase()
                ->get())
            ->mapWithKeys(fn (object $row): array => [
                (int) $row->product_id => (int) $row->unknown > 0 || (float) $row->quantity <= 0
                    ? null
                    : (float) $row->value / (float) $row->quantity,
            ])
            ->all();
    }
}
