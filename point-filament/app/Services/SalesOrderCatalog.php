<?php

namespace App\Services;

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Scopes\BranchScope;

/**
 * The branch-priced product catalog the Sales Order form's picker runs on:
 * every active product, its stock at that branch, and the sellable lots it can
 * be quoted from.
 *
 * Lives here rather than inside the form field because the payload is fetched
 * on demand — the field renders an empty shell and the browser asks for the
 * catalog once per branch (see SalesOrderProductGrid and
 * InteractsWithSalesOrderCatalog). It used to be built during every render of
 * the form, which meant four catalog-wide queries and a full re-serialization
 * of the whole catalog on interactions that had nothing to do with it: opening
 * the customer dropdown, adding a payment row, typing in the note.
 */
class SalesOrderCatalog
{
    /**
     * Payloads already built during THIS request, keyed by branch + VAT state.
     *
     * The catalog is a pure function of (branch, VAT) within one request, and
     * the field and a lazy fetch can both ask for it in the same one.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $memo = [];

    /**
     * The catalog for a branch, or an empty list when there is no branch to
     * price against — the client then shows "pick a branch" rather than a grid
     * of unpriced cards.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forBranch(?int $branchId): array
    {
        if ($branchId === null) {
            return [];
        }

        $vatEnabled = app(VatSettings::class)->enabled();

        return $this->memo[$branchId.'|'.($vatEnabled ? 'vat' : 'novat')] ??= $this->build($branchId, $vatEnabled);
    }

    /**
     * One product by its exact barcode, in the same card shape forBranch()
     * returns — or null when nothing carries that code.
     *
     * This is the barcode-only path, and it is why it exists: `products` is
     * uniquely indexed on (tenant_id, barcode), so this is a single index
     * seek whose cost does not move whether the catalogue holds 200 products
     * or 200,000. It never loads, scans or serialises the catalogue.
     *
     * The client still matches an ordinary scan against the catalogue it
     * already holds — that costs no round-trip at all. This is the
     * authoritative fallback for the cases in-memory matching cannot answer:
     * a product created or re-barcoded at another till since this page
     * loaded, or a code the operator typed that simply is not on the grid.
     *
     * @return array<string, mixed>|null
     */
    public function findByBarcode(?int $branchId, string $code): ?array
    {
        $code = trim($code);

        if ($branchId === null || $code === '') {
            return null;
        }

        $rows = $this->build($branchId, app(VatSettings::class)->enabled(), $code);

        return $rows[0] ?? null;
    }

    /**
     * @param  string|null  $barcode  restricts the build to the single product
     *                                carrying this exact barcode
     * @return array<int, array<string, mixed>>
     */
    private function build(int $branchId, bool $vatEnabled, ?string $barcode = null): array
    {
        // Only the columns the payload below actually reads. `products.*` on a
        // wide catalog table is a lot of bytes to haul across the wire and
        // hydrate several hundred times over, for fields nothing here looks at.
        // image_url is needed raw: Product::resolveStoredImage() turns the
        // stored path into something a browser can load.
        //
        // toBase() rather than get(): this returns plain rows instead of
        // hydrating one Eloquent model per product, which on an 8,000-line
        // catalogue was ~470ms of pure object construction for attributes only
        // read once. Global scopes still apply — Builder::toBase() runs
        // applyScopes() first — so tenant isolation is unchanged.
        $products = Product::where('is_active', true)
            ->when($barcode !== null, fn ($q) => $q->where('barcode', $barcode))
            ->select([
                'id', 'name', 'sku', 'barcode', 'image_url', 'vat_rate',
                'is_batch_tracked', 'is_expiry_tracked',
                'main_category_id', 'sub_category_id', 'base_unit_id',
            ])
            ->withStockFor($branchId)
            ->orderBy('name')
            ->toBase()
            ->get();

        if ($products->isEmpty()) {
            return [];
        }

        // Plain rows skip the model's tracking overlay (Master Control's locked mode).
        app(ProductTrackingSettings::class)->overlay($products);

        // Three tiny lookup tables beat eager loading: a tenant has a dozen
        // categories and a handful of units, so fetching them whole and
        // indexing by id costs three trivial queries and no per-product
        // relation hydration at all.
        [$mainNames, $subNames, $units] = $this->lookups();

        $ids = $products->pluck('id')->map(fn ($id) => (int) $id)->all();

        // One query for every lot in the branch, grouped in memory — the picker
        // never goes N+1.
        $lotsByProduct = $this->lotsByProduct($ids, $branchId);

        $catalog = [];

        foreach ($products as $p) {
            $productLots = $lotsByProduct[(int) $p->id] ?? [];

            $isBatchTracked = (bool) $p->is_batch_tracked;

            // The card's price range and lot count, over the lots that are
            // actually sellable right now. This used to be a second, grouped
            // query (BatchService::priceRangesFor) against the very same rows,
            // with the very same filters, that $lotsByProduct has already
            // fetched — one catalog-wide GROUP BY per render for numbers a
            // single pass over data already in memory gives.
            $sellable = [];
            $priceMin = null;
            $priceMax = null;

            foreach ($productLots as $lot) {
                if ($lot['available'] <= 0) {
                    continue;
                }

                $sellable[] = $lot;

                if ($priceMin === null || $lot['price'] < $priceMin) {
                    $priceMin = $lot['price'];
                }

                if ($priceMax === null || $lot['price'] > $priceMax) {
                    $priceMax = $lot['price'];
                }
            }

            $lotCount = count($sellable);

            /*
             * Sales Orders may quote products that currently have no stock —
             * a sales order is a promise about the future, not a shelf check
             * (see class docblock). When nothing is available right now but the
             * product has been priced before, expose ONE virtual quotation lot
             * instead of blocking the line entirely:
             *
             * - id = null, batch = null, available = 0, is_quote_only = true
             * - price = the most recently received price on file
             *
             * The browser must never submit a real StockBatch id for this case
             * — SalesOrderService::quoteLot() resolves a null batch_id itself
             * rather than trusting one from the client.
             */
            $this->sortLots($sellable, $isBatchTracked, (bool) $p->is_expiry_tracked);

            $lotsPayload = [];

            foreach ($sellable as $lot) {
                unset($lot['_created'], $lot['_expiry']);
                $lotsPayload[] = $lot;
            }

            if ($lotsPayload === [] && $productLots !== []) {
                // The most recent receipt, not the sell order — there is no
                // stock to sell FEFO/FIFO from, so this is "what did we last
                // charge", not "which lot ships first". The same rule
                // BatchService::unifiedBatchFor() uses for a non-tracked
                // product's price of record.
                $quoteLot = $productLots[0];

                foreach ($productLots as $lot) {
                    if ($lot['_created'] > $quoteLot['_created']) {
                        $quoteLot = $lot;
                    }
                }

                $lotsPayload = [[
                    'id' => null,
                    'batch' => null,
                    'price' => $quoteLot['price'],
                    'cost' => $quoteLot['cost'],
                    'expiry' => null,
                    'available' => 0.0,
                    'is_quote_only' => true,
                ]];
            }

            $unit = $units[(int) $p->base_unit_id] ?? null;

            $catalog[] = [
                'id' => (int) $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                // The manufacturer's own barcode, when one is on file — a scan
                // is matched against this first, then falls back to sku. See
                // handleScan() in the terminal/grid views.
                'barcode' => $p->barcode,
                // Batch tracking OFF: batches are an internal receiving detail,
                // not a selling concern — the "price" is a single figure (the
                // front lot above — the latest GRN/batch price, whether or not
                // it's the quote-only fallback), never a min–max range across
                // every receipt the product has had.
                'price_min' => $isBatchTracked ? $priceMin : ($lotsPayload[0]['price'] ?? $priceMin),
                'price_max' => $isBatchTracked ? $priceMax : ($lotsPayload[0]['price'] ?? $priceMax),
                'lot_count' => $lotCount,
                'is_batch_tracked' => $isBatchTracked,
                // Sell order first (FEFO for expiry-tracked products, FIFO
                // otherwise — matching the default SalesOrderService::quoteLot
                // quotes when batch_id is absent) when batch tracking is ON;
                // most-recent-receipt first when it is OFF, so `lots[0]` is
                // always the single lot the unified pool prices and sells from
                // — see sortLots(). Falls back to the quote-only lot above when
                // nothing is currently available.
                'lots' => $lotsPayload,
                // See Pos::productsPayload() — while VAT is off, the browser
                // never even sees a rate.
                'vat_rate' => $vatEnabled ? (float) $p->vat_rate : 0.0,
                // See Pos::productsPayload() — the column is a path, not a URL.
                'image_url' => Product::resolveStoredImage($p->image_url),
                'main_category' => $mainNames[(int) $p->main_category_id] ?? null,
                'sub_category' => $subNames[(int) $p->sub_category_id] ?? null,
                'quantity' => (float) ($p->stock ?? 0),
                'base_unit' => $unit,
            ];
        }

        return $catalog;
    }

    /**
     * name-by-id maps for the two category levels, and the unit payload by id.
     *
     * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, array<string, mixed>>}
     */
    private function lookups(): array
    {
        $units = [];

        foreach (UnitOfMeasure::query()->toBase()->get(['id', 'code', 'name', 'is_fractional']) as $u) {
            $units[(int) $u->id] = [
                'code' => $u->code,
                'name' => $u->name,
                'is_fractional' => (bool) $u->is_fractional,
            ];
        }

        return [
            MainCategory::query()->toBase()->pluck('name', 'id')->all(),
            SubCategory::query()->toBase()->pluck('name', 'id')->all(),
            $units,
        ];
    }

    /**
     * Every sellable lot at the branch, already in payload shape, bucketed by
     * product id.
     *
     * `_created` and `_expiry` are sort keys, stripped before the lot reaches
     * the browser. Carrying them as plain integers is what lets sortLots()
     * order with usort instead of a Collection sortBy per product.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function lotsByProduct(array $productIds, int $branchId): array
    {
        $rows = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->whereIn('product_id', $productIds)
            ->where('branch_id', $branchId)
            ->active()
            ->whereNotNull('sale_price')
            ->toBase()
            ->get([
                'id',
                'product_id',
                'internal_batch_number',
                'sale_price',
                'batch_cost',
                'expiry_date',
                'available_quantity',
                'created_at',
            ]);

        $byProduct = [];

        foreach ($rows as $row) {
            $expiry = $row->expiry_date !== null ? substr((string) $row->expiry_date, 0, 10) : null;

            $byProduct[(int) $row->product_id][] = [
                'id' => (int) $row->id,
                'batch' => $row->internal_batch_number,
                'price' => (float) $row->sale_price,
                'cost' => $row->batch_cost !== null ? (float) $row->batch_cost : null,
                'expiry' => $expiry,
                'available' => (float) $row->available_quantity,
                'is_quote_only' => false,
                '_created' => strtotime((string) $row->created_at) ?: 0,
                '_expiry' => $expiry !== null ? (strtotime($expiry) ?: 0) : null,
            ];
        }

        return $byProduct;
    }

    /**
     * Order a product's lots in place, in its sell order.
     *
     * Batch tracking ON: FEFO when the product is expiry-tracked (soonest
     * expiry first, legacy no-date lots last), FIFO (oldest receipt first)
     * otherwise — so the grid's default lot matches the lot
     * SalesOrderService::quoteLot would quote with no explicit batch_id.
     *
     * Batch tracking OFF: newest receipt first. BatchService::upsertUnifiedFromGrn
     * keeps a single running lot per (product, branch) and overwrites its price
     * on every GRN, so in the ordinary case there is exactly one row here; the
     * newest-first order is what makes `lots[0]` the "latest GRN price" lot
     * SalesOrderService::quoteLot's unified-pool branch (BatchService::unifiedBatchFor)
     * quotes from even for legacy data with more than one stray row.
     *
     * @param  array<int, array<string, mixed>>  $lots
     */
    private function sortLots(array &$lots, bool $batchTracked, bool $expiryTracked): void
    {
        // The overwhelmingly common case on a real catalogue: one lot per
        // product. Sorting it is pure overhead.
        if (count($lots) < 2) {
            return;
        }

        if (! $batchTracked) {
            usort($lots, fn (array $a, array $b): int => [$b['_created'], $b['id']] <=> [$a['_created'], $a['id']]);

            return;
        }

        if ($expiryTracked) {
            usort($lots, fn (array $a, array $b): int => [
                $a['_expiry'] === null ? 1 : 0,
                $a['_expiry'] ?? PHP_INT_MAX,
                $a['_created'],
            ] <=> [
                $b['_expiry'] === null ? 1 : 0,
                $b['_expiry'] ?? PHP_INT_MAX,
                $b['_created'],
            ]);

            return;
        }

        usort($lots, fn (array $a, array $b): int => $a['_created'] <=> $b['_created']);
    }
}
