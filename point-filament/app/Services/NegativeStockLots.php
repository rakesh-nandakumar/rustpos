<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Scopes\BranchScope;
use Illuminate\Support\Facades\DB;

/**
 * Lots for products that have never had one at a branch, so that a workspace
 * which sells into negative stock (Central → Tenant → POS → Allow negative
 * stock) can sell them as well.
 *
 * The lot, not the product, owns the selling price, and a product nobody has
 * received here has no lot. Its price then comes from the item master: the
 * Selling Price saved most recently in its supplier prices, or the product's own
 * default Selling Price when it has none there (a product with no supplier),
 * with the Cashier Discount Limit its Max. Cashier Discount leaves. The first sale opens
 * a lot at that price with nothing in it, and the sale takes it below zero.
 * Every later sale draws on that same lot, and the next GRN of a non-batch
 * product fills it back up ({@see BatchService::upsertUnifiedFromGrn()}).
 *
 * The cost is not known until the goods are received, so the lot has none.
 *
 * A product with any lot here at all (parked, unpriced, sold out) is left to
 * that lot: this never opens a second one beside it.
 */
class NegativeStockLots
{
    private const CHUNK = 1000;

    public function __construct(private readonly BatchService $batches) {}

    /**
     * Of these products, the ones with no lot of any kind at the branch.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, int>
     */
    public function productsWithoutLots(array $productIds, int $branchId): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));

        if ($productIds === []) {
            return [];
        }

        // The terminal's whole catalogue is asked about at once, which is too
        // many ids for one IN list; every product with a lot here is fewer rows.
        $stocked = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->when(count($productIds) <= self::CHUNK, fn ($query) => $query->whereIn('product_id', $productIds))
            ->distinct()
            ->pluck('product_id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();

        return array_values(array_filter($productIds, fn (int $id): bool => ! isset($stocked[$id])));
    }

    /**
     * The price each product would go on sale at with no lot, by product id:
     * its most recently saved supplier Selling Price above zero, else its own
     * default Selling Price, and the Cashier Discount Limit the Max. Cashier
     * Discount beside that price leaves (null when it has none). Products with
     * no such price are left out.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array{sale_price: float, discount_limit_price: float|null}>
     */
    public function prices(array $productIds): array
    {
        $prices = [];

        foreach (array_chunk(array_values(array_unique(array_map('intval', $productIds))), self::CHUNK) as $chunk) {
            $rows = ProductSupplier::query()
                ->whereIn('product_id', $chunk)
                ->whereNotNull('sale_price')
                ->where('sale_price', '>', 0)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->toBase()
                ->get(['product_id', 'sale_price', 'max_discount', 'max_discount_type']);

            $unpriced = array_values(array_diff($chunk, $rows->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all()));

            if ($unpriced !== []) {
                $rows = $rows->concat(Product::query()
                    ->whereIn('id', $unpriced)
                    ->where('default_selling_price', '>', 0)
                    ->toBase()
                    ->get(['id as product_id', 'default_selling_price as sale_price', 'max_discount', 'max_discount_type']));
            }

            foreach ($rows as $row) {
                $productId = (int) $row->product_id;

                if (isset($prices[$productId])) {
                    continue;
                }

                $salePrice = round((float) $row->sale_price, 2);
                $prices[$productId] = [
                    'sale_price' => $salePrice,
                    'discount_limit_price' => SupplierPricing::cashierLimit($salePrice, $row->max_discount, $row->max_discount_type ?: 'fixed'),
                ];
            }
        }

        return $prices;
    }

    /**
     * The lot a negative-stock sale of a product with no sellable lot draws on.
     *
     * Whatever lot the product already has here comes back first, for the
     * caller to judge as it judges any lot (a parked one still cannot be sold).
     * Otherwise a lot priced from the item master: opened and saved when
     * `$open` is set, inside the sale's transaction, or left unsaved for a
     * quote that must not change anything. Null when the product has neither a
     * lot nor a Selling Price.
     *
     * `$fallbackPrice`: the price to open at when there is no Selling Price
     * either (a quotation agreed one for the product; see PosCheckoutService).
     */
    public function lotFor(int $productId, int $branchId, bool $open, ?float $fallbackPrice = null): ?StockBatch
    {
        if (! $open) {
            return $this->existingLot($productId, $branchId, lock: false) ?? $this->draft($productId, $branchId, $fallbackPrice);
        }

        return DB::transaction(function () use ($productId, $branchId, $fallbackPrice): ?StockBatch {
            // Two tills ringing up the same never-received product at once must
            // not open two lots for it. The product row is the one row both are
            // sure to find, so it is the lock; the lot is then looked for with a
            // locking read, which sees a lot the other till has just committed.
            Product::query()->whereKey($productId)->lockForUpdate()->first();

            $existing = $this->existingLot($productId, $branchId, lock: true);

            if ($existing !== null) {
                return $existing;
            }

            $draft = $this->draft($productId, $branchId, $fallbackPrice);

            if ($draft === null) {
                return null;
            }

            return $this->batches->createFromGrn([
                'branch_id' => $branchId,
                'product_id' => $productId,
                'received_quantity' => 0,
                'batch_cost' => null,
                'sale_price' => (float) $draft->sale_price,
                'discount_limit_price' => $draft->discount_limit_price === null ? null : (float) $draft->discount_limit_price,
                'min_sale_price' => null,
                'grn_item_id' => null,
                'grn_id' => null,
                'notes' => $draft->notes,
            ]);
        });
    }

    private function existingLot(int $productId, int $branchId, bool $lock): ?StockBatch
    {
        $activeStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);

        return StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->orderByRaw('CASE WHEN status_id = ? THEN 0 ELSE 1 END', [$activeStatusId])
            ->orderByDesc('created_at')
            ->first();
    }

    /** The lot as it would be opened, unsaved. */
    private function draft(int $productId, int $branchId, ?float $fallbackPrice = null): ?StockBatch
    {
        $price = $this->prices([$productId])[$productId] ?? null;
        $notes = 'Opened by a sale with no stock on file (negative stock), priced from the item master.';

        if ($price === null && $fallbackPrice !== null && $fallbackPrice >= 0) {
            $price = ['sale_price' => round($fallbackPrice, 2), 'discount_limit_price' => null];
            $notes = 'Opened by a quotation sale with no stock or supplier price on file (negative stock), priced at the quoted price.';
        }

        if ($price === null) {
            return null;
        }

        return new StockBatch([
            'branch_id' => $branchId,
            'product_id' => $productId,
            'received_quantity' => 0,
            'available_quantity' => 0,
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'sale_price' => $price['sale_price'],
            'discount_limit_price' => $price['discount_limit_price'],
            'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
            'notes' => $notes,
        ]);
    }
}
