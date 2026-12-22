<?php

namespace App\Services;

use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Scopes\BranchScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * All batch lifecycle operations go through this service.
 * Controllers and other services must never write to stock_batches directly.
 */
class BatchService
{
    private const RECONCILE_EPSILON = 0.0005;

    public function __construct(private readonly DocumentNumberService $numbers) {}

    /**
     * Create a new stock batch from a confirmed GRN line.
     *
     * Every confirmed GRN line creates a batch — the batch owns the selling
     * price, so a batch without one cannot be sold.
     *
     * @param  array{
     *     branch_id: int,
     *     product_id: int,
     *     manufacture_date: string|null,
     *     expiry_date: string|null,
     *     received_quantity: float,
     *     batch_cost: float|null,
     *     sale_price: float|null,
     *     discount_limit_price?: float|null,
     *     min_sale_price?: float|null,
     *     grn_item_id: int|null,
     *     grn_id: int|null,
     *     notes: string|null,
     * }  $data
     */
    public function createFromGrn(array $data): StockBatch
    {
        $activeStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);

        return StockBatch::create([
            'branch_id' => $data['branch_id'],
            'product_id' => $data['product_id'],
            'internal_batch_number' => $this->numbers->next('batch'),
            'manufacture_date' => $data['manufacture_date'] ?? null,
            'expiry_date' => $data['expiry_date'] ?? null,
            'received_quantity' => $data['received_quantity'],
            'available_quantity' => $data['received_quantity'],
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'batch_cost' => $data['batch_cost'] ?? null,
            'sale_price' => $data['sale_price'] ?? null,
            'discount_limit_price' => $data['discount_limit_price'] ?? null,
            'min_sale_price' => $data['min_sale_price'] ?? null,
            'grn_item_id' => $data['grn_item_id'] ?? null,
            'grn_id' => $data['grn_id'] ?? null,
            'status_id' => $activeStatusId,
            'notes' => $data['notes'] ?? null,
            'created_by' => Auth::id(),
        ]);
    }

    /**
     * Update an existing batch from GRN confirmation
     * Used when a draft GRN created a placeholder batch that needs to be updated with actual quantity
     */
    public function updateFromGrn(StockBatch $batch, array $data): StockBatch
    {
        $batch->update([
            'received_quantity' => $data['received_quantity'],
            'available_quantity' => $data['received_quantity'],
            'batch_cost' => $data['batch_cost'] ?? $batch->batch_cost,
            'sale_price' => $data['sale_price'] ?? $batch->sale_price,
            'discount_limit_price' => $data['discount_limit_price'] ?? $batch->discount_limit_price,
            'min_sale_price' => $data['min_sale_price'] ?? $batch->min_sale_price,
            'manufacture_date' => $data['manufacture_date'] ?? $batch->manufacture_date,
            'expiry_date' => $data['expiry_date'] ?? $batch->expiry_date,
            'notes' => $data['notes'] ?? null,
        ]);

        return $batch->fresh();
    }

    /**
     * FEFO/FIFO allocation: pick batches for an outgoing movement, in the
     * product's sell order (expiry-tracked → FEFO, otherwise FIFO).
     * Returns a list of [batch_id, quantity] pairs that together satisfy $qty.
     *
     * @return array<int, array{batch_id: int, batch: StockBatch, quantity: float}>
     */
    public function allocate(
        int $productId,
        int $branchId,
        float $quantity,
        ?bool $expiryTracked = null,
    ): array {
        $batches = StockBatch::query()
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->active()
            ->sellOrder($expiryTracked ?? $this->productTracksExpiry($productId))
            ->get();

        $allocations = [];
        $remaining = $quantity;

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $take = min((float) $batch->available_quantity, $remaining);

            if ($take > 0) {
                $allocations[] = [
                    'batch_id' => $batch->id,
                    'batch' => $batch,
                    'quantity' => $take,
                ];
                $remaining -= $take;
            }
        }

        return $allocations;
    }

    /**
     * Allocate from the combined pool of a non-batch-tracked product.
     *
     * Non-batch products can still have more than one physical lot: legacy
     * data may predate unified pools and a stock transfer can arrive alongside
     * stock already at the destination.  Those rows are receiving/audit
     * detail, not separate sellable balances.  Consume them FIFO so a POS
     * sale can use the branch's whole unified balance without letting any lot
     * go negative.
     *
     * @return array<int, array{batch_id: int, batch: StockBatch, quantity: float}>
     */
    public function allocateUnified(int $productId, int $branchId, float $quantity): array
    {
        $batches = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->active()
            ->where('available_quantity', '>', 0)
            ->orderBy('created_at')
            ->get();

        $allocations = [];
        $remaining = $quantity;

        foreach ($batches as $batch) {
            if ($remaining <= 0.0001) {
                break;
            }

            $take = min((float) $batch->available_quantity, $remaining);
            if ($take > 0) {
                $allocations[] = [
                    'batch_id' => $batch->id,
                    'batch' => $batch,
                    'quantity' => $take,
                ];
                $remaining -= $take;
            }
        }

        return $allocations;
    }

    /**
     * The sellable lots of a product at a branch, sell-order first: active
     * lots with stock and a price on file, with their receipt eagerly loaded
     * so a caller (POS lot picker, bundle pricing) never fires an N+1.
     *
     * Ordering follows the product's expiry switch — expiry-tracked products
     * FEFO (soonest expiry first), everything else FIFO (oldest receipt
     * first) — so the "next lot to sell" is always the first row. Pass
     * `$expiryTracked` when the caller already holds the product to skip the
     * lookup, and `$includeEmpty` when negative-stock sales may use priced lots
     * with no remaining quantity.
     *
     * @return Collection<int, StockBatch>
     */
    public function sellableFor(int $productId, int $branchId, ?bool $expiryTracked = null, bool $includeEmpty = false)
    {
        // The explicit branch filter below is the real constraint; BranchScope
        // would additionally restrict to the current context branch and break
        // legitimate cross-branch service calls (order conversion on another
        // branch, bundle expansion, POS pricing). Callers already validate the
        // branch they pass.
        return StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->active()
            ->when(! $includeEmpty, fn ($query) => $query->where('available_quantity', '>', 0))
            ->whereNotNull('sale_price')
            ->with('grn.supplier:id,name')
            ->sellOrder($expiryTracked ?? $this->productTracksExpiry($productId))
            ->get();
    }

    /**
     * The id of a product's next lot to sell at a branch — the FEFO-front lot
     * of an expiry-tracked product, the FIFO-front (oldest) lot otherwise.
     * Null when nothing sellable exists, unless `$includeEmpty` is set for a
     * tenant that permits negative-stock sales. This is the one lot a
     * barcode-driven sale may draw from without the override permission, and
     * the default the lot picker pre-selects.
     */
    public function frontLotId(int $productId, int $branchId, ?bool $expiryTracked = null, bool $includeEmpty = false): ?int
    {
        // Explicit branch is the real constraint — see sellableFor() above.
        // Without the bypass, a caller whose ambient CurrentContext branch
        // differs from $branchId gets BranchScope AND'd against it and
        // silently comes back empty, which reads here as "nothing to sell"
        // even though the branch actually has a front lot.
        return StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->active()
            ->when(! $includeEmpty, fn ($query) => $query->where('available_quantity', '>', 0))
            ->whereNotNull('sale_price')
            ->sellOrder($expiryTracked ?? $this->productTracksExpiry($productId))
            ->value('id');
    }

    /**
     * Sellable-price range per product at a branch, in one grouped query —
     * the POS grid's "Rs. 250" / "Rs. 250 – 280" cards never fire one query
     * per product.
     *
     * A null branch aggregates across the caller's accessible branches
     * (BranchScope stays active, mirroring Product::withStockFor(null)) —
     * used by reports in their All-branches mode. A given branch is an
     * explicit, caller-validated parameter (mirroring
     * Product::scopeWithStockFor()) and bypasses BranchScope rather than risk
     * AND-ing two conflicting branch filters when it differs from the acting
     * user's ambient CurrentContext branch.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array{price_min: float, price_max: float, lot_count: int}>
     */
    public function priceRangesFor(array $productIds, ?int $branchId): array
    {
        if ($productIds === []) {
            return [];
        }

        return StockBatch::query()
            ->when($branchId !== null, fn ($q) => $q->withoutGlobalScope(BranchScope::class))
            ->whereIn('product_id', $productIds)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->active()
            ->where('available_quantity', '>', 0)
            ->whereNotNull('sale_price')
            ->groupBy('product_id')
            ->selectRaw('product_id, MIN(sale_price) as price_min, MAX(sale_price) as price_max, COUNT(*) as lot_count')
            ->get()
            ->keyBy('product_id')
            ->map(fn ($row) => [
                'price_min' => (float) $row->price_min,
                'price_max' => (float) $row->price_max,
                'lot_count' => (int) $row->lot_count,
            ])
            ->all();
    }

    /**
     * Get cost price ranges for products (min/max cost across lots).
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array{cost_min: float, cost_max: float, lot_count: int}>
     */
    public function costRangesFor(array $productIds, ?int $branchId): array
    {
        if ($productIds === []) {
            return [];
        }

        return StockBatch::query()
            ->when($branchId !== null, fn ($q) => $q->withoutGlobalScope(BranchScope::class))
            ->whereIn('product_id', $productIds)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->active()
            ->where('available_quantity', '>', 0)
            ->whereNotNull('batch_cost')
            ->groupBy('product_id')
            ->selectRaw('product_id, MIN(batch_cost) as cost_min, MAX(batch_cost) as cost_max, COUNT(*) as lot_count')
            ->get()
            ->keyBy('product_id')
            ->map(fn ($row) => [
                'cost_min' => (float) $row->cost_min,
                'cost_max' => (float) $row->cost_max,
                'lot_count' => (int) $row->lot_count,
            ])
            ->all();
    }

    /**
     * Reserve stock from a batch (e.g., for a pending order).
     */
    public function reserve(StockBatch $batch, float $quantity): void
    {
        $batch->decrement('available_quantity', $quantity);
        $batch->increment('reserved_quantity', $quantity);
    }

    /**
     * Release reserved quantity back to available (e.g., order cancelled).
     */
    public function release(StockBatch $batch, float $quantity): void
    {
        $batch->decrement('reserved_quantity', $quantity);
        $batch->increment('available_quantity', $quantity);
    }

    /**
     * Consume available quantity (stock has left the batch permanently).
     */
    public function consume(StockBatch $batch, float $quantity): void
    {
        $this->normalizePoolCost($batch);
        $batch->decrement('available_quantity', $quantity);
    }

    /** Remove a cancelled receipt's acquisition value from a weighted pool. */
    public function reverseReceipt(StockBatch $batch, float $quantity, ?float $receiptTotal): void
    {
        $lots = StockBatch::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $batch->branch_id)->where('product_id', $batch->product_id)
            ->where('available_quantity', '>', 0)->lockForUpdate()->get();
        $available = (float) ($lots->firstWhere('id', $batch->id)?->available_quantity ?? 0);
        if ($available + 0.00001 < $quantity) {
            throw new \RuntimeException('This receipt cannot be deleted because some of its stock has already left the lot. Reverse those stock changes first.');
        }
        if ($this->productIsBatchTracked((int) $batch->product_id) || ! app(CostTracking::class)->enabled()) {
            $this->consume($batch, $quantity);

            return;
        }

        $held = (float) $lots->sum('available_quantity');
        $cost = app(InvoiceCostService::class)->unitCost($batch);
        $remaining = $held - $quantity;
        $value = $cost === null || $receiptTotal === null ? null : $held * $cost - $receiptTotal;
        if ($value !== null && ($value < -0.01 || ($remaining < 0.00001 && abs($value) > 0.01))) {
            throw new \RuntimeException('This receipt cannot be deleted because its cost has already been used by later stock changes. Reverse those changes first.');
        }

        $this->consume($batch, $quantity);
        if ($remaining > 0.00001) {
            $newCost = $value === null ? null : round(max(0, $value) / $remaining, 6);
            foreach ($lots as $lot) {
                $lot->update(['batch_cost' => $newCost]);
            }
        }
    }

    /**
     * Inverse of consume(): stock that left available at sale time is coming
     * back (non-damaged customer return, or an invoice-delete reversal).
     */
    public function restock(StockBatch $batch, float $quantity, ?float $originalUnitCost = null): void
    {
        if (! $this->productIsBatchTracked((int) $batch->product_id)) {
            $this->blendReceiptCost($batch, $quantity, $originalUnitCost);
        }
        $batch->increment('available_quantity', $quantity);
    }

    /**
     * Add newly seeded stock to an existing lot at its current price — used by
     * test/demo tooling (Master Control's "Seed Stock Units") to give a
     * product sellable stock without a real GRN receipt. Unlike restock()
     * (a return coming back), this stock is genuinely new, so
     * received_quantity grows along with available_quantity.
     */
    public function receiveMore(StockBatch $batch, float $quantity): void
    {
        $batch->increment('received_quantity', $quantity);
        $batch->increment('available_quantity', $quantity);
    }

    /**
     * A damage-flagged return: the unit already left `available_quantity` when
     * it was sold, so only `damaged_quantity` is incremented here — there is no
     * available balance left to decrement again.
     */
    public function markDamagedReturn(StockBatch $batch, float $quantity): void
    {
        $batch->increment('damaged_quantity', $quantity);
    }

    /** Inverse of markDamagedReturn(): the return that flagged this damage was deleted. */
    public function reverseDamagedReturn(StockBatch $batch, float $quantity): void
    {
        $batch->decrement('damaged_quantity', $quantity);
    }

    /**
     * The lot at `$branchId` that carries the same lineage as `$batch` — the
     * row transferPortion() would pour into (or has already created) when
     * moving stock there.
     *
     * Lineage is the receipt the goods arrived on (grn_item_id: one GRN line,
     * one consignment) plus the attributes a transfer copies verbatim —
     * expiry, price and status. It used to be keyed on the supplier's batch
     * number, which was optional and unvalidated: every lot that arrived
     * without one matched every other numberless lot of the same product.
     * grn_item_id is the identifier the receipt already guarantees.
     *
     * Status is part of the key so a deactivated (or expired, or recalled) lot
     * at the destination never silently absorbs a live transfer — the move
     * lands in a fresh lot instead.
     */
    public function findCounterpart(StockBatch $batch, int $branchId): ?StockBatch
    {
        // Non-batch products deliberately do not preserve a lot-for-lot
        // destination lineage: all active rows at a branch are one pool. This
        // also makes a transfer deletion return stock to that same pool rather
        // than fail to find a counterpart when the destination had stock first.
        if (! $this->productIsBatchTracked((int) $batch->product_id)) {
            return $this->unifiedBatchFor((int) $batch->product_id, $branchId);
        }

        return StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->where('product_id', $batch->product_id)
            ->where('grn_item_id', $batch->grn_item_id)
            ->when(
                $batch->expiry_date,
                fn ($q) => $q->whereDate('expiry_date', $batch->expiry_date),
                fn ($q) => $q->whereNull('expiry_date'),
            )
            ->where('sale_price', $batch->sale_price)
            ->where('status_id', $batch->status_id)
            ->first();
    }

    /**
     * Move a quantity of this batch to another branch. Finds or creates the
     * matching batch row at the destination (same product and batch
     * lineage — see findCounterpart()) and moves the quantity into it.
     */
    public function transferPortion(StockBatch $batch, float $quantity, int $toBranchId): StockBatch
    {
        if ($quantity > (float) $batch->available_quantity + 0.0001) {
            throw new \InvalidArgumentException("Cannot transfer {$quantity}: only {$batch->available_quantity} available in batch {$batch->internal_batch_number}.");
        }

        $this->normalizePoolCost($batch);
        $batch->refresh();
        $batch->decrement('available_quantity', $quantity);

        // A non-batch product has one sellable balance per branch. Its source
        // lot remains useful provenance for the transfer record, but the
        // arriving quantity must join the destination's unified pool rather
        // than create a competing lot which can cap POS at that lot's balance.
        if (! $this->productIsBatchTracked((int) $batch->product_id)) {
            $unifiedDestination = $this->unifiedBatchFor((int) $batch->product_id, $toBranchId);

            if ($unifiedDestination) {
                $this->blendReceiptCost($unifiedDestination, $quantity, $batch->batch_cost === null ? null : (float) $batch->batch_cost);
                $unifiedDestination->increment('available_quantity', $quantity);

                return $unifiedDestination->fresh();
            }
        }

        $destination = $this->findCounterpart($batch, $toBranchId);

        if ($destination) {
            $destination->increment('available_quantity', $quantity);

            return $destination->fresh();
        }

        return StockBatch::create([
            'branch_id' => $toBranchId,
            'product_id' => $batch->product_id,
            'internal_batch_number' => $this->numbers->next('batch'),
            'manufacture_date' => $batch->manufacture_date,
            'expiry_date' => $batch->expiry_date,
            'received_quantity' => $quantity,
            'available_quantity' => $quantity,
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'batch_cost' => $batch->batch_cost,
            'sale_price' => $batch->sale_price,
            'discount_limit_price' => $batch->discount_limit_price,
            'min_sale_price' => $batch->min_sale_price,
            // Provenance travels with the goods: the destination lot is the
            // same consignment, so findCounterpart() can pair the two again
            // (a second transfer of the same lot, or a deletion reversal).
            'grn_item_id' => $batch->grn_item_id,
            'grn_id' => $batch->grn_id,
            'status_id' => $batch->status_id,
            'notes' => "Transferred from batch {$batch->internal_batch_number}.",
            'created_by' => Auth::id(),
        ]);
    }

    /**
     * Set a batch's `available_quantity` to an absolute new value (stock count
     * correction). Returns the signed diff applied, for the caller to mirror
     * against `branch_stock` via StockMovementService.
     */
    public function adjust(StockBatch $batch, float $newAvailableQuantity): float
    {
        $this->normalizePoolCost($batch);
        $diff = $newAvailableQuantity - (float) $batch->available_quantity;
        $batch->update(['available_quantity' => $newAvailableQuantity, 'updated_by' => Auth::id()]);

        return $diff;
    }

    /**
     * Move quantity from available to damaged.
     */
    public function markDamaged(StockBatch $batch, float $quantity): void
    {
        $this->normalizePoolCost($batch);
        $batch->decrement('available_quantity', $quantity);
        $batch->increment('damaged_quantity', $quantity);
    }

    /**
     * Inverse of markDamaged(): a manual damage entry was deleted.
     */
    public function reverseDamage(StockBatch $batch, float $quantity): void
    {
        $batch->decrement('damaged_quantity', $quantity);
        $batch->increment('available_quantity', $quantity);
    }

    /**
     * Mark a batch as expired (sets status to 'expired').
     */
    public function markExpired(StockBatch $batch): void
    {
        $expiredStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_EXPIRED);
        $batch->update([
            'status_id' => $expiredStatusId,
            'updated_by' => Auth::id(),
        ]);
    }

    /**
     * Recall a batch (sets status to 'recalled', appends note).
     */
    public function recall(StockBatch $batch, string $reason): void
    {
        $recalledStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_RECALLED);
        $batch->update([
            'status_id' => $recalledStatusId,
            'notes' => trim(($batch->notes ?? '')."\n[RECALL] {$reason}"),
            'updated_by' => Auth::id(),
        ]);
    }

    /**
     * Park a lot: it keeps its stock and stays on the books, but drops out of
     * every list that offers lots — POS and sales-order pickers, transfers,
     * adjustments, write-offs, price ranges and FEFO allocation — because all
     * of those go through scopeActive() or scopeNotDeactivated().
     *
     * Quantities are deliberately untouched, exactly as recall() leaves them:
     * the units are still physically on the shelf and still counted in
     * branch_stock. Deactivation is a sellability flag, not a stock movement.
     */
    public function deactivate(StockBatch $batch, ?string $reason = null): void
    {
        $inactiveStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE);

        $batch->update([
            'status_id' => $inactiveStatusId,
            'notes' => $reason
                ? trim(($batch->notes ?? '')."\n[DEACTIVATED] {$reason}")
                : $batch->notes,
            'updated_by' => Auth::id(),
        ]);
    }

    /**
     * Put a parked lot back into circulation.
     *
     * A lot whose expiry has passed while it sat deactivated comes back as
     * 'expired', not 'active' — reactivation must not resurrect stock the
     * nightly flagExpiredBatches() sweep would immediately kill again (and it
     * only ever looks at active lots, so it would never revisit this one).
     */
    public function reactivate(StockBatch $batch): void
    {
        $expired = $batch->expiry_date !== null
            && $batch->expiry_date->lt(now()->startOfDay());

        $statusId = Status::idOf(
            Status::CTX_STOCK_BATCH,
            $expired ? Status::BATCH_EXPIRED : Status::BATCH_ACTIVE,
        );

        $batch->update([
            'status_id' => $statusId,
            'updated_by' => Auth::id(),
        ]);
    }

    /**
     * Flag all batches with expiry_date < today as 'expired'.
     * Called by the FlagExpiredBatches console command.
     *
     * @return int number of batches flagged
     */
    public function flagExpiredBatches(): int
    {
        $expiredStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_EXPIRED);
        $activeStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);

        if (! $expiredStatusId || ! $activeStatusId) {
            return 0;
        }

        return StockBatch::query()
            ->where('status_id', $activeStatusId)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<', now()->toDateString())
            ->update([
                'status_id' => $expiredStatusId,
                'updated_by' => null,
            ]);
    }

    /**
     * Reconcile the lot ledger against the branch_stock summary, per
     * (branch, product): the lots are the physical truth, branch_stock is the
     * derived counter that can drift (legacy movements, skipped pickers,
     * manual SQL). Called by the ReconcileBatches console command inside a
     * per-tenant sweep.
     *
     * With `$fix` enabled:
     *  - lot cover > 0: branch_stock.quantity is set to the lot sum.
     *  - on-hand > 0 but no sellable lot: an opening lot is created carrying
     *    NO price — per the lot-pricing contract a consignment without a
     *    price on file is unsellable, so reconciled orphans stay unsellable
     *    until a receipt prices them.
     *
     * @return array{drift: array<int,array{branch_id:int,product_id:int,product:string,on_hand:float,lot_cover:float,drift:float}>, fixed:int}
     */
    public function reconcileQuantities(bool $fix = false): array
    {
        $onHand = BranchStock::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('quantity', '!=', 0)
            ->get(['branch_id', 'product_id', 'quantity']);

        // Deactivated lots count toward cover even though they are unsellable:
        // the units are still on the shelf and still in branch_stock, so
        // leaving them out would read as missing stock and `--fix` would mint
        // a duplicate opening lot for quantity that already has a lot.
        $lotCover = StockBatch::query()
            ->where('available_quantity', '!=', 0)
            ->whereHas('status', fn ($q) => $q->whereIn('code', [Status::BATCH_ACTIVE, Status::BATCH_INACTIVE]))
            ->selectRaw('branch_id, product_id, SUM(available_quantity) AS cover')
            ->groupBy('branch_id', 'product_id')
            ->get();

        $products = Product::query()
            ->whereIn('id', collect($onHand)->pluck('product_id')->merge(collect($lotCover)->pluck('product_id'))->unique()->all())
            ->get(['id', 'name'])
            ->keyBy('id');

        $coverByKey = [];
        foreach ($lotCover as $row) {
            $coverByKey["{$row->branch_id}:{$row->product_id}"] = (float) $row->cover;
        }

        $onHandByKey = [];
        foreach ($onHand as $row) {
            $onHandByKey["{$row->branch_id}:{$row->product_id}"] = (float) $row->quantity;
        }

        $keys = collect(array_merge(array_keys($coverByKey), array_keys($onHandByKey)))->unique()->values()->all();

        $drift = [];
        foreach ($keys as $key) {
            $cover = $coverByKey[$key] ?? 0.0;
            $hand = $onHandByKey[$key] ?? 0.0;
            if (abs($hand - $cover) <= self::RECONCILE_EPSILON) {
                continue;
            }

            [$branchId, $productId] = array_map('intval', explode(':', $key));
            $drift[] = [
                'branch_id' => $branchId,
                'product_id' => $productId,
                'product' => $products[$productId]->name ?? "Product#{$productId}",
                'on_hand' => $hand,
                'lot_cover' => $cover,
                'drift' => $cover - $hand,
            ];
        }

        if (! $fix) {
            return ['drift' => $drift, 'fixed' => 0];
        }

        $fixed = 0;
        foreach ($drift as $row) {
            if ($row['lot_cover'] > 0) {
                BranchStock::query()
                    ->withoutGlobalScope(BranchScope::class)
                    ->updateOrCreate(
                        ['branch_id' => $row['branch_id'], 'product_id' => $row['product_id']],
                        ['quantity' => $row['lot_cover']],
                    );
                $fixed++;
            } elseif ($row['on_hand'] > 0) {
                $this->createOpeningLot($row['branch_id'], $row['product_id'], $row['on_hand']);
                $fixed++;
            }
        }

        return ['drift' => $drift, 'fixed' => $fixed];
    }

    /**
     * Whether a product is batch-tracked — used to bypass lot-level operations
     * for unified-pool products.
     */
    public function productIsBatchTracked(int $productId): bool
    {
        // Through the model, not ->value(): the column is the product's own, and
        // Master Control's locked mode is read over it (see Product::isBatchTracked()).
        return (bool) Product::find($productId)?->is_batch_tracked;
    }

    /**
     * Whether a product's lots sell FEFO (expiry-tracked) or FIFO. One tiny
     * lookup — callers that already hold the Product pass the flag instead.
     */
    private function productTracksExpiry(int $productId): bool
    {
        return (bool) Product::find($productId)?->is_expiry_tracked;
    }

    /**
     * Unified lot for a non-batch product at a branch — the single lot that
     * aggregates all receipts for the product at that branch. Batched products
     * must not use this; they keep per-receipt lots.
     */
    public function unifiedBatchFor(int $productId, int $branchId): ?StockBatch
    {
        return StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->active()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Upsert the unified lot for a non-batch GRN receipt: first receipt creates
     * one lot; subsequent receipts blend inventory cost by on-hand quantity.
     * Selling price still follows the latest GRN.
     *
     * @param  array{
     *     branch_id: int,
     *     product_id: int,
     *     received_quantity: float,
     *     batch_cost: float|null,
     *     sale_price: float|null,
     *     discount_limit_price?: float|null,
     *     min_sale_price?: float|null,
     *     grn_item_id: int|null,
     *     grn_id: int|null,
     * }  $data
     */
    public function upsertUnifiedFromGrn(array $data): StockBatch
    {
        $existing = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('product_id', $data['product_id'])
            ->where('branch_id', $data['branch_id'])
            ->active()
            ->lockForUpdate()
            ->first();

        if ($existing && app(CostTracking::class)->enabled()) {
            $this->blendReceiptCost($existing, (float) $data['received_quantity'], $data['batch_cost'] ?? null);
            $existing->increment('received_quantity', $data['received_quantity']);
            $existing->increment('available_quantity', $data['received_quantity']);
            $existing->update([
                'sale_price' => $data['sale_price'] ?? $existing->sale_price,
                // The limit belongs to the price it came with, so a receipt
                // that names a price brings its own limit - even none at all.
                // So does an entered minimum.
                'discount_limit_price' => isset($data['sale_price'])
                    ? ($data['discount_limit_price'] ?? null)
                    : $existing->discount_limit_price,
                'min_sale_price' => isset($data['sale_price'])
                    ? ($data['min_sale_price'] ?? null)
                    : $existing->min_sale_price,
                // Keep provenance to latest receipt for audit, but don't overwrite
                // earlier grn linkage that would hide history.
                'updated_by' => Auth::id(),
            ]);

            return $existing->fresh();
        }

        $activeStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);

        return StockBatch::create([
            'branch_id' => $data['branch_id'],
            'product_id' => $data['product_id'],
            'internal_batch_number' => $this->numbers->next('batch'),
            'manufacture_date' => null,
            'expiry_date' => null,
            'received_quantity' => $data['received_quantity'],
            'available_quantity' => $data['received_quantity'],
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'batch_cost' => $data['batch_cost'] ?? null,
            'sale_price' => $data['sale_price'] ?? null,
            'discount_limit_price' => $data['discount_limit_price'] ?? null,
            'min_sale_price' => $data['min_sale_price'] ?? null,
            'grn_item_id' => $data['grn_item_id'] ?? null,
            'grn_id' => $data['grn_id'] ?? null,
            'status_id' => $activeStatusId,
            'notes' => 'Unified pool — non-batch product',
            'created_by' => Auth::id(),
        ]);
    }

    /** Value removed from a unified pool always leaves at its weighted average. */
    private function normalizePoolCost(StockBatch $batch): void
    {
        if ($this->productIsBatchTracked((int) $batch->product_id) || ! app(CostTracking::class)->enabled()) {
            return;
        }
        $cost = app(InvoiceCostService::class)->unitCost($batch);
        foreach (StockBatch::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $batch->branch_id)->where('product_id', $batch->product_id)
            ->where('available_quantity', '>', 0)->lockForUpdate()->get() as $lot) {
            $lot->update(['batch_cost' => $cost]);
        }
        $batch->refresh();
    }

    private function blendReceiptCost(StockBatch $batch, float $quantity, ?float $cost): void
    {
        $held = max(0, (float) $batch->fresh()->available_quantity);
        $oldCost = $batch->fresh()->batch_cost;
        $average = $cost === null || ($held > 0 && $oldCost === null)
            ? null : (($held * (float) $oldCost + $quantity * $cost) / max(0.000001, $held + $quantity));
        $batch->update(['batch_cost' => $average]);
    }

    /**
     * Overwrite the selling price of a non-batch product's unified lot(s) —
     * the "Selling price" field on the product form.
     *
     * A non-batch product has no price column of its own: its price lives on
     * the unified lot every receipt upserts into
     * ({@see upsertUnifiedFromGrn()}), where the latest GRN always wins. This
     * is the manual counterpart of that same write — an operator correcting
     * the shelf price between receipts — and it is deliberately just as
     * transient: the next GRN overwrites it exactly as it would overwrite a
     * price an earlier GRN had set. Nothing here is sticky, and nothing marks
     * the price as hand-set.
     *
     * Batch-tracked products are refused. Their lots are priced per
     * consignment on the GRN line, so one product-wide price would flatten
     * precisely the distinction batch tracking exists to keep.
     *
     * Runs under the caller's ambient BranchScope on purpose: the lots
     * repriced are exactly the lots the operator can see listed on the form —
     * one per accessible branch for a unified-pool product.
     *
     * @return int the number of lots repriced
     */
    public function setUnifiedSalePrice(Product $product, float $price): int
    {
        if ($product->is_batch_tracked) {
            throw new \InvalidArgumentException(
                "Product {$product->name} is batch-tracked: its lots are priced per receipt on the GRN, not product-wide.",
            );
        }

        // Same floor the GRN line enforces — a lot with no usable price on
        // file is unsellable at the POS, so this edit must never create one.
        if ($price <= 0) {
            throw new \InvalidArgumentException('A selling price must be greater than zero — an unpriced lot is unsellable.');
        }

        $lots = $product->lots()->active()->get();

        foreach ($lots as $lot) {
            $lot->update(['sale_price' => $price, 'updated_by' => Auth::id()]);
        }

        return $lots->count();
    }

    /**
     * Same overwrite as {@see setUnifiedSalePrice()}, but for exactly one
     * branch's unified lot rather than every lot the caller's ambient
     * BranchScope can see.
     *
     * The barcode label form asks the operator for the branch a label is
     * printed against explicitly — the same rule its lot and serial pickers
     * already follow, never the acting user's ambient context branch — so the
     * price it can edit in the same breath has to follow that branch too,
     * not whatever the ambient context happens to be scoped to.
     *
     * Returns false (does nothing) when the price already matches, or when
     * the branch has no unified lot yet — nothing has been received there,
     * so there is no lot to reprice, same as an empty {@see setUnifiedSalePrice()}.
     */
    public function setUnifiedSalePriceForBranch(Product $product, int $branchId, float $price): bool
    {
        if ($product->is_batch_tracked) {
            throw new \InvalidArgumentException(
                "Product {$product->name} is batch-tracked: its lots are priced per receipt on the GRN, not product-wide.",
            );
        }

        if ($price <= 0) {
            throw new \InvalidArgumentException('A selling price must be greater than zero — an unpriced lot is unsellable.');
        }

        $lot = $this->unifiedBatchFor($product->id, $branchId);

        if (! $lot) {
            return false;
        }

        if ($lot->sale_price !== null && abs((float) $lot->sale_price - $price) < 0.005) {
            return false;
        }

        $lot->update(['sale_price' => $price, 'updated_by' => Auth::id()]);

        return true;
    }

    /**
     * Consume from the unified lot of a non-batch product — mirrors consume()
     * but finds the lot by (branch, product) instead of requiring a specific
     * StockBatch instance.
     */
    public function consumeUnified(int $productId, int $branchId, float $quantity): ?StockBatch
    {
        $batch = $this->unifiedBatchFor($productId, $branchId);
        if ($batch) {
            $batch->decrement('available_quantity', $quantity);
        }

        return $batch;
    }

    /**
     * Restock the unified lot (non-batch return or adjustment reversal).
     */
    public function restockUnified(int $productId, int $branchId, float $quantity): ?StockBatch
    {
        $batch = $this->unifiedBatchFor($productId, $branchId);
        if ($batch) {
            $batch->increment('available_quantity', $quantity);
        }

        return $batch;
    }

    /**
     * An opening lot for stock that sits on the books with no lot at all —
     * the counterpart of the backfill migration, for drift found after the
     * fact. Deliberately unpriced: selling it requires a later receipt to
     * name a price, exactly like any other consignment without one.
     */
    private function createOpeningLot(int $branchId, int $productId, float $quantity): void
    {
        $activeStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);
        $number = $this->numbers->next('batch');
        while (StockBatch::query()->where('internal_batch_number', $number)->exists()) {
            $number = $this->numbers->next('batch');
        }

        StockBatch::create([
            'branch_id' => $branchId,
            'product_id' => $productId,
            'internal_batch_number' => $number,
            'received_quantity' => $quantity,
            'available_quantity' => $quantity,
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'sale_price' => null,
            'batch_cost' => null,
            'status_id' => $activeStatusId,
            'notes' => 'Opening balance — reconciled by batches:reconcile (no lot on file)',
        ]);
    }
}
