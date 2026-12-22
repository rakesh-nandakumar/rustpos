<?php

namespace App\Services\Ai;

use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Inventory\GrnItem;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\Status;
use App\Models\Purchasing\PurchaseOrderItem;
use App\Models\Purchasing\Supplier;
use App\Models\Sales\SalesOrderItem;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use App\Support\LotPricing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Vellix AI's order recommendation engine — the "Demand analysis →
 * Recommendation engine" stages of the pipeline described in
 * docs/vellix-ai-order-recommendations.md:
 *
 *     POS data → Demand analysis → Recommendation engine →
 *     Recommended lines → User review → Order
 *
 * A deterministic, fully explainable rules engine (no ML): for every
 * candidate product it reads current stock, sales velocity/trend (via
 * {@see DemandForecaster}), open incoming purchase orders, open committed
 * sales orders, soon-to-expire lots, the supplier's lead time and the
 * product's reorder level, then works out
 *
 *     recommended = max(0, target − available)
 *     target      = velocity × (lead time + order-cover days + safety-stock days)
 *
 * — raised to at least the reorder-level floor whenever one is set. Every
 * number that fed the recommendation is kept on the row and turned into
 * plain English by {@see RecommendationExplainer}, so a buyer never has to
 * take "the AI" on faith.
 *
 * Two modes ({@see self::MODE_AI} / {@see self::MODE_REORDER_LEVEL}), see
 * {@see recommend()}.
 */
class OrderRecommendationEngine
{
    /**
     * Velocity, trend, stock cover, lead time and reorder levels all feed
     * the quantity — always includes every product at or below its reorder
     * level, plus everything Vellix AI predicts will run short.
     */
    public const MODE_AI = 'ai';

    /**
     * Strictly products that have hit their reorder level. Quantities are
     * still Vellix AI-calculated (or the product's own fixed reorder
     * quantity, when set).
     */
    public const MODE_REORDER_LEVEL = 'reorder_level';

    private const CACHE_TTL_MINUTES = 5;

    public function __construct(
        private readonly DemandForecaster $forecaster,
        private readonly AiRecommendationSettings $settings,
        private readonly RecommendationExplainer $explainer,
    ) {}

    /**
     * @param  array{branch_id:int, supplier_id?:int|null, mode?:string, include_zero?:bool, fresh?:bool}  $request
     * @return array{meta: array<string, mixed>, recommendations: array<int, array<string, mixed>>}
     */
    public function recommend(array $request): array
    {
        $branchId = (int) $request['branch_id'];
        $supplierId = isset($request['supplier_id']) ? (int) $request['supplier_id'] : null;
        $mode = $request['mode'] ?? self::MODE_AI;
        $includeZero = (bool) ($request['include_zero'] ?? false);
        $fresh = (bool) ($request['fresh'] ?? false);

        $cacheKey = $this->cacheKey($branchId, $supplierId, $mode, $includeZero);

        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember(
            $cacheKey,
            now()->addMinutes(self::CACHE_TTL_MINUTES),
            fn () => $this->compute($branchId, $supplierId, $mode, $includeZero),
        );
    }

    private function compute(int $branchId, ?int $supplierId, string $mode, bool $includeZero): array
    {
        $asOf = CarbonImmutable::now();
        $settings = $this->settings->forCurrentTenant();

        [$candidateIds, $supplierHistory] = $this->resolveCandidateProductIds($supplierId);

        $products = $candidateIds->isEmpty()
            ? collect()
            : Product::query()
                ->whereIn('id', $candidateIds)
                ->where('is_active', true)
                ->when($mode === self::MODE_REORDER_LEVEL, fn ($q) => $q->whereNotNull('reorder_level'))
                ->with('baseUnit:id,code,name,is_fractional')
                ->get();

        if ($products->isEmpty()) {
            return $this->emptyResult($mode, $settings, $supplierHistory);
        }

        $productIds = $products->pluck('id')->all();

        $supplier = $supplierId ? Supplier::query()->find($supplierId, ['id', 'name', 'lead_time_days']) : null;
        $leadTimes = $this->resolveLeadTimes($products, $supplier, $supplierHistory, (int) $settings['default_lead_time_days']);

        $onHand = $this->fetchOnHand($branchId, $productIds);
        $incoming = $this->fetchIncoming($branchId, $productIds);
        $committed = $this->fetchCommitted($branchId, $productIds);
        $demand = $this->forecaster->forecast($branchId, $productIds, $asOf);

        $maxLeadTime = $leadTimes === [] ? (int) $settings['default_lead_time_days']
            : max(array_column($leadTimes, 'lead_time_days'));
        $maxCutoff = $asOf->addDays($maxLeadTime + (int) $settings['order_cover_days']);
        $expiringBatches = $this->fetchExpiringBatches($branchId, $productIds, $maxCutoff);

        $primaryWindow = $this->nearestWindow((int) $settings['velocity_window_days']);

        $rows = collect();
        foreach ($products as $product) {
            $row = $this->buildRow(
                product: $product,
                mode: $mode,
                asOf: $asOf,
                settings: $settings,
                primaryWindow: $primaryWindow,
                leadTime: $leadTimes[$product->id] ?? ['supplier_id' => null, 'supplier_name' => null, 'lead_time_days' => (int) $settings['default_lead_time_days']],
                onHand: $onHand[$product->id] ?? 0.0,
                incoming: $incoming[$product->id] ?? 0.0,
                committed: $committed[$product->id] ?? 0.0,
                demand: $demand[$product->id] ?? null,
                expiringBatches: $expiringBatches->get($product->id, collect()),
                supplierHistory: $supplierId !== null ? (bool) $supplierHistory : true,
            );

            if ($row !== null) {
                $rows->push($row);
            }
        }

        $rows = $rows
            ->when(! $includeZero, fn (Collection $c) => $c->filter(fn (array $r): bool => $r['recommended_quantity'] > 0
                || in_array($r['signal'], [
                    RecommendationExplainer::SIGNAL_BELOW_REORDER_LEVEL,
                    RecommendationExplainer::SIGNAL_STOCKOUT,
                    RecommendationExplainer::SIGNAL_RUNS_OUT_BEFORE_DELIVERY,
                ], true)))
            ->sortBy([
                fn (array $a, array $b) => RecommendationExplainer::SIGNAL_PRIORITY[$a['signal']] <=> RecommendationExplainer::SIGNAL_PRIORITY[$b['signal']],
                fn (array $a, array $b) => ($a['days_of_cover'] ?? PHP_FLOAT_MAX) <=> ($b['days_of_cover'] ?? PHP_FLOAT_MAX),
            ])
            ->values();

        return [
            'meta' => [
                'mode' => $mode,
                'generated_at' => $asOf->toIso8601String(),
                'products_analysed' => $products->count(),
                'history_days' => $primaryWindow,
                'supplier_history' => $supplierId !== null ? $supplierHistory : null,
                'params' => [
                    'default_lead_time_days' => (int) $settings['default_lead_time_days'],
                    'safety_stock_days' => (int) $settings['safety_stock_days'],
                    'order_cover_days' => (int) $settings['order_cover_days'],
                    'velocity_window_days' => $primaryWindow,
                    'slow_moving_days' => (int) $settings['slow_moving_days'],
                ],
            ],
            'recommendations' => $rows->all(),
        ];
    }

    private function emptyResult(string $mode, array $settings, ?bool $supplierHistory): array
    {
        return [
            'meta' => [
                'mode' => $mode,
                'generated_at' => CarbonImmutable::now()->toIso8601String(),
                'products_analysed' => 0,
                'history_days' => $this->nearestWindow((int) $settings['velocity_window_days']),
                'supplier_history' => $supplierHistory,
                'params' => [
                    'default_lead_time_days' => (int) $settings['default_lead_time_days'],
                    'safety_stock_days' => (int) $settings['safety_stock_days'],
                    'order_cover_days' => (int) $settings['order_cover_days'],
                    'velocity_window_days' => $this->nearestWindow((int) $settings['velocity_window_days']),
                    'slow_moving_days' => (int) $settings['slow_moving_days'],
                ],
            ],
            'recommendations' => [],
        ];
    }

    /**
     * @return array{0: Collection<int, int>, 1: ?bool} candidate product ids, and (when a supplier was
     *                                                    given) whether real purchase history was found for it
     */
    private function resolveCandidateProductIds(?int $supplierId): array
    {
        if ($supplierId === null) {
            $ids = Product::query()->where('is_active', true)->pluck('id');

            return [$ids, null];
        }

        // A product has one supplier: the supplier's own products, and those
        // with no supplier that were bought or ordered from it. Another
        // supplier's product is ordered from that supplier.
        $own = Product::query()->where('is_active', true)->where('supplier_id', $supplierId)->pluck('id');

        $unassigned = fn ($query) => $query->whereIn('product_id', Product::query()->whereNull('supplier_id')->select('id'));

        $fromGrn = GrnItem::query()
            ->whereHas('grn', fn ($q) => $q->withoutGlobalScope(BranchScope::class)
                ->where('supplier_id', $supplierId)
                ->where('grn_status_id', GrnStatus::CONFIRMED))
            ->where($unassigned)
            ->distinct()
            ->pluck('product_id');

        $fromPo = PurchaseOrderItem::query()
            ->whereHas('purchaseOrder', fn ($q) => $q->withoutGlobalScope(BranchScope::class)
                ->where('supplier_id', $supplierId))
            ->where($unassigned)
            ->distinct()
            ->pluck('product_id');

        $withHistory = $own->merge($fromGrn)->merge($fromPo)->unique()->values();

        if ($withHistory->isNotEmpty()) {
            return [$withHistory, true];
        }

        // Nothing of its own and no purchase history yet — fall back to every
        // active product no other supplier has, so the modal is never simply
        // empty for a new supplier relationship; the UI tells the buyer why.
        $ids = Product::query()->where('is_active', true)->whereNull('supplier_id')->pluck('id');

        return [$ids, false];
    }

    /**
     * @param  array<int, int>  $productIds
     * @return array<int, float>
     */
    private function fetchOnHand(int $branchId, array $productIds): array
    {
        return BranchStock::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->whereIn('product_id', $productIds)
            ->pluck('quantity', 'product_id')
            ->map(fn ($qty) => (float) $qty)
            ->all();
    }

    /**
     * Open PO lines (confirmed/sent/partial — i.e. still on the way) at this
     * branch, not yet fully received.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, float>
     */
    private function fetchIncoming(int $branchId, array $productIds): array
    {
        return PurchaseOrderItem::query()
            ->whereIn('product_id', $productIds)
            ->whereHas('purchaseOrder', fn ($q) => $q->withoutGlobalScope(BranchScope::class)
                ->where('branch_id', $branchId)
                ->whereHas('status', fn ($q2) => $q2->whereIn('code', [
                    Status::PO_CONFIRMED, Status::PO_SENT, Status::PO_PARTIAL,
                ])))
            ->selectRaw('product_id, SUM(ordered_quantity - received_quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id')
            ->map(fn ($qty) => max(0.0, (float) $qty))
            ->all();
    }

    /**
     * Open sales-order lines (not cancelled, not yet converted) at this
     * branch — stock already promised to a customer.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, float>
     */
    private function fetchCommitted(int $branchId, array $productIds): array
    {
        return SalesOrderItem::query()
            ->whereIn('product_id', $productIds)
            ->whereHas('salesOrder', fn ($q) => $q->withoutGlobalScope(BranchScope::class)
                ->where('branch_id', $branchId)
                ->open())
            ->selectRaw('product_id, SUM(quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id')
            ->map(fn ($qty) => max(0.0, (float) $qty))
            ->all();
    }

    /**
     * Raw active-lot rows (not pre-summed) expiring on or before $maxCutoff,
     * so each product can later be netted against its OWN lead-time cutoff
     * (which varies per supplier in hub mode) without a query per product.
     *
     * @param  array<int, int>  $productIds
     * @return Collection<int, Collection<int, array{expiry_date: CarbonImmutable, quantity: float}>> keyed by product_id
     */
    private function fetchExpiringBatches(int $branchId, array $productIds, CarbonImmutable $maxCutoff): Collection
    {
        return StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->whereIn('product_id', $productIds)
            ->active()
            ->expiringBefore($maxCutoff->toDateString())
            ->where('available_quantity', '>', 0)
            ->get(['product_id', 'expiry_date', 'available_quantity'])
            ->map(fn (StockBatch $b) => [
                'product_id' => (int) $b->product_id,
                'expiry_date' => CarbonImmutable::parse($b->expiry_date),
                'quantity' => (float) $b->available_quantity,
            ])
            ->groupBy('product_id');
    }

    private function sumExpiringWithinCutoff(Collection $batches, CarbonImmutable $cutoff): float
    {
        return (float) $batches
            ->filter(fn (array $b) => $b['expiry_date']->lessThanOrEqualTo($cutoff))
            ->sum('quantity');
    }

    /**
     * Per-product supplier + lead time. When a supplier was given, every
     * product shares it. Otherwise (hub mode) each product's suggested
     * supplier is its own (products.supplier_id), else whoever most recently
     * supplied it via a confirmed GRN —
     * plain Eloquent + PHP grouping rather than a per-DB window function, so
     * this reads the same on MySQL and SQLite; bounded by the active-product
     * count and cached for 5 minutes, not a hot path.
     *
     * @return array<int, array{supplier_id: ?int, supplier_name: ?string, lead_time_days: int}>
     */
    private function resolveLeadTimes(Collection $products, ?Supplier $supplier, ?bool $supplierHistory, int $defaultLeadTime): array
    {
        if ($supplier !== null) {
            $leadTime = $supplier->lead_time_days !== null ? (int) $supplier->lead_time_days : $defaultLeadTime;
            $entry = ['supplier_id' => $supplier->id, 'supplier_name' => $supplier->name, 'lead_time_days' => $leadTime];

            return $products->mapWithKeys(fn (Product $p) => [$p->id => $entry])->all();
        }

        $productIds = $products->pluck('id')->all();

        // The product's own supplier first; else whoever last supplied it.
        $ownSuppliers = Supplier::query()
            ->whereKey($products->pluck('supplier_id')->filter()->unique()->values()->all())
            ->get(['id', 'name', 'lead_time_days'])
            ->keyBy('id');
        $supplierOf = $products->pluck('supplier_id', 'id');

        $latestGrnItemPerProduct = GrnItem::query()
            ->whereIn('product_id', $productIds)
            ->whereHas('grn', fn ($q) => $q->withoutGlobalScope(BranchScope::class)
                ->where('grn_status_id', GrnStatus::CONFIRMED)
                ->whereNotNull('supplier_id'))
            ->with(['grn' => fn ($q) => $q->withoutGlobalScope(BranchScope::class)->select(['id', 'supplier_id', 'confirmed_at', 'created_at']),
                'grn.supplier:id,name,lead_time_days'])
            ->get(['id', 'product_id', 'grn_id'])
            ->groupBy('product_id')
            ->map(fn (Collection $items) => $items->sortByDesc(
                fn (GrnItem $i) => $i->grn?->confirmed_at ?? $i->grn?->created_at
            )->first());

        $result = [];
        foreach ($productIds as $id) {
            $latest = $latestGrnItemPerProduct->get($id);
            $productSupplier = $ownSuppliers->get((int) ($supplierOf[$id] ?? 0)) ?? $latest?->grn?->supplier;

            $result[$id] = [
                'supplier_id' => $productSupplier?->id,
                'supplier_name' => $productSupplier?->name,
                'lead_time_days' => $productSupplier?->lead_time_days !== null ? (int) $productSupplier->lead_time_days : $defaultLeadTime,
            ];
        }

        return $result;
    }

    /**
     * Picks whichever of the forecaster's fixed 7/30/90-day windows is
     * closest to the tenant's configured "how much sales history to lean
     * on" preference — used to choose what gets reported as "Avg/day" and
     * compared against lead time. The recommended-quantity math itself
     * always blends all three windows (short/medium/long) for robustness
     * regardless of this setting.
     */
    private function nearestWindow(int $configured): int
    {
        return match (true) {
            $configured <= 15 => 7,
            $configured <= 60 => 30,
            default => 90,
        };
    }

    private function buildRow(
        Product $product,
        string $mode,
        CarbonImmutable $asOf,
        array $settings,
        int $primaryWindow,
        array $leadTime,
        float $onHand,
        float $incoming,
        float $committed,
        ?array $demand,
        Collection $expiringBatches,
        bool $supplierHistory,
    ): ?array {
        $leadTimeDays = (int) $leadTime['lead_time_days'];
        $cutoff = $asOf->addDays($leadTimeDays + (int) $settings['order_cover_days']);
        $expiring = $this->sumExpiringWithinCutoff($expiringBatches, $cutoff);

        $firstSeenAt = $demand['first_seen_at'] ?? null;
        $daysSinceFirstSeen = $firstSeenAt ? max(1, (int) $firstSeenAt->diffInDays($asOf)) : null;

        $v7 = $daysSinceFirstSeen === null ? 0.0 : ($demand['sold_7'] ?? 0.0) / min(7, $daysSinceFirstSeen);
        $v30 = $daysSinceFirstSeen === null ? 0.0 : ($demand['sold_30'] ?? 0.0) / min(30, $daysSinceFirstSeen);
        $v90 = $daysSinceFirstSeen === null ? 0.0 : ($demand['sold_90'] ?? 0.0) / min(90, $daysSinceFirstSeen);

        $velocity = 0.5 * $v7 + 0.3 * $v30 + 0.2 * $v90;
        $reportedVelocity = match ($primaryWindow) {
            7 => $v7,
            90 => $v90,
            default => $v30,
        };

        $trend = 'steady';
        if ($v30 > 0.0001) {
            $ratio = $v7 / $v30;
            $trend = $ratio >= 1.2 ? 'rising' : ($ratio <= 0.8 ? 'falling' : 'steady');
        } elseif ($v7 > 0.0001) {
            $trend = 'rising';
        }

        $available = $onHand - $expiring - $committed + $incoming;
        $daysOfCover = $velocity > 0.0001 ? $available / $velocity : null;

        $reorderLevel = $product->reorder_level !== null ? (float) $product->reorder_level : null;
        $reorderQuantity = $product->reorder_quantity !== null ? (float) $product->reorder_quantity : null;
        $belowReorderLevel = $reorderLevel !== null && ($onHand + $incoming) <= $reorderLevel;

        if ($mode === self::MODE_REORDER_LEVEL && ! $belowReorderLevel) {
            return null;
        }

        $lastSoldAt = $demand['last_sold_at'] ?? null;
        $isSlowMoving = $velocity <= 0.0001
            && ! $belowReorderLevel
            && ($lastSoldAt === null || $lastSoldAt->diffInDays($asOf) > (int) $settings['slow_moving_days']);

        if ($mode === self::MODE_REORDER_LEVEL && $reorderQuantity !== null) {
            // The product's own fixed reorder quantity is a direct
            // instruction from the merchant ("always order a case of 24
            // once we hit the reorder level") — used as-is, not blended
            // with velocity or netted against available stock.
            $recommended = $reorderQuantity;
            $target = $reorderQuantity;
        } else {
            $target = $velocity * ($leadTimeDays + (int) $settings['order_cover_days'] + (int) $settings['safety_stock_days']);

            if ($reorderLevel !== null) {
                $floor = $velocity > 0.0001
                    ? $reorderLevel + $velocity * $leadTimeDays
                    : 2 * $reorderLevel;
                $target = max($target, $floor);
            }

            $recommended = max(0.0, $target - $available);
        }

        if ($isSlowMoving) {
            $recommended = 0.0;
        }

        $isFractional = (bool) ($product->baseUnit?->is_fractional ?? false);
        $recommended = $isFractional ? round($recommended, 2) : ceil($recommended);

        $metrics = [
            'on_hand' => $onHand,
            'incoming' => $incoming,
            'committed' => $committed,
            'expiring' => $expiring,
            'available' => $available,
            'velocity_per_day' => $reportedVelocity,
            'velocity_window_days' => $primaryWindow,
            'trend' => $trend,
            'days_of_cover' => $daysOfCover,
            'lead_time_days' => $leadTimeDays,
            'order_cover_days' => (int) $settings['order_cover_days'],
            'safety_stock_days' => (int) $settings['safety_stock_days'],
            'reorder_level' => $reorderLevel,
            'reorder_quantity' => $reorderQuantity,
            'below_reorder_level' => $belowReorderLevel,
            'target_quantity' => $target,
            'recommended_quantity' => $recommended,
            'is_slow_moving' => $isSlowMoving,
            'last_sold_at' => $lastSoldAt,
        ];

        $explanation = $this->explainer->explain($metrics);

        return array_merge($metrics, [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'unit_id' => $product->base_unit_id,
            'unit_label' => $product->baseUnit?->code,
            'is_fractional_unit' => $isFractional,
            'unit_cost' => LotPricing::latest($product->id, null)['unit_cost'],
            'signal' => $explanation['signal'],
            'reasons' => $explanation['reasons'],
            'supplier_id' => $leadTime['supplier_id'],
            'supplier_name' => $leadTime['supplier_name'],
            'supplier_history' => $supplierHistory,
        ]);
    }

    private function cacheKey(int $branchId, ?int $supplierId, string $mode, bool $includeZero): string
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        $settingsHash = md5(json_encode($this->settings->forCurrentTenant()));

        return sprintf(
            'ai_recommendations:%s:%s:%s:%s:%s:%s',
            $tenantId,
            $branchId,
            $supplierId ?? 'all',
            $mode,
            $includeZero ? '1' : '0',
            $settingsHash,
        );
    }
}
