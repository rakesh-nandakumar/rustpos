<?php

namespace App\Services;

use App\Models\Lookups\DiscountType;
use App\Models\Lookups\Status;
use App\Support\Deals\DealCoverage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a deal would do to the price of each product it covers, set against what
 * the product costs: the list on the deal form.
 *
 * The lot owns the price, and a deal applies at every branch, so a product is
 * judged on all the lots the tills sell it from, and by the worst of them:
 * below cost on one lot is below cost. Priced as the POS prices it (each lot of
 * a batch-tracked product; otherwise the newest price against the average cost
 * of the branch's stock). A product with nothing in stock goes by the prices on
 * the product: there the cost is the Supplier Price, before any discount.
 *
 * Worked out in the database: a deal can cover the whole catalogue.
 */
class DealPriceCheck
{
    public const ALL = 'all';

    public const BELOW_COST = 'below';

    public const EXEMPT = 'exempt';

    /** Less than half a cent is rounding, not a loss. */
    private const TOLERANCE = 0.004;

    /** @param  array<int, int>  $exemptIds */
    public function __construct(
        private readonly DealCoverage $coverage,
        private readonly array $exemptIds,
        private readonly ?string $discountType,
        private readonly float $discountValue,
        private readonly bool $withCosts,
    ) {}

    /** @return array{matched: int, covered: int, exempt: int, below: int, unknown: int} */
    public function counts(): array
    {
        $exempt = $this->isExempt();

        $row = DB::query()->fromSub($this->products(), 'p')->selectRaw(
            "COUNT(*) AS matched, SUM({$exempt}) AS exempt, "
            ."SUM(CASE WHEN {$exempt} = 0 AND p.is_below = 1 THEN 1 ELSE 0 END) AS below, "
            ."SUM(CASE WHEN {$exempt} = 0 AND p.price IS NOT NULL AND p.cost IS NULL THEN 1 ELSE 0 END) AS unknown_cost",
        )->first();

        return [
            'matched' => (int) $row->matched,
            'covered' => (int) $row->matched - (int) $row->exempt,
            'exempt' => (int) $row->exempt,
            'below' => (int) $row->below,
            'unknown' => $this->withCosts ? (int) $row->unknown_cost : 0,
        ];
    }

    /** @return Collection<int, object> */
    public function rows(string $show, string $search, int $page, int $perPage): Collection
    {
        $exempt = array_flip($this->exemptIds);

        return $this->listed($show, $search)
            ->orderBy('p.name')
            ->orderBy('p.id')
            ->forPage($page, $perPage)
            ->get()
            ->each(function (object $row) use ($exempt): void {
                $row->is_exempt = isset($exempt[(int) $row->id]);
            });
    }

    public function count(string $show, string $search): int
    {
        return $this->listed($show, $search)->count();
    }

    /** @return list<int> */
    public function ids(string $show, string $search): array
    {
        return $this->listed($show, $search)->pluck('p.id')->map(fn ($id): int => (int) $id)->all();
    }

    private function listed(string $show, string $search): QueryBuilder
    {
        $search = trim($search);

        return DB::query()->fromSub($this->products(), 'p')
            ->when($show === self::EXEMPT, fn (QueryBuilder $query) => $query->whereIntegerInRaw('p.id', $this->exemptIds))
            ->when($show === self::BELOW_COST, fn (QueryBuilder $query) => $query->where('p.is_below', 1)->whereIntegerNotInRaw('p.id', $this->exemptIds))
            ->when($search !== '', fn (QueryBuilder $query) => $query->where(fn (QueryBuilder $any) => $any
                ->where('p.name', 'like', "%{$search}%")
                ->orWhere('p.sku', 'like', "%{$search}%")
                ->orWhere('p.barcode', 'like', "%{$search}%")));
    }

    private function isExempt(): string
    {
        $ids = implode(',', array_map('intval', $this->exemptIds));

        return $ids === '' ? '0' : "CASE WHEN p.id IN ({$ids}) THEN 1 ELSE 0 END";
    }

    private function products(): Builder
    {
        $price = 'COALESCE(list.sale_price, products.default_selling_price)';
        $cost = $this->withCosts ? 'COALESCE(list.supplier_price, products.default_supplier_price)' : 'NULL';

        return $this->coverage->matched()
            ->where('products.is_active', true)
            ->leftJoinSub($this->lots(), 'lots', 'lots.product_id', '=', 'products.id')
            ->leftJoin('product_suppliers as list', fn ($join) => $join
                ->on('list.product_id', '=', 'products.id')
                ->on('list.supplier_id', '=', 'products.supplier_id')
                ->on('list.tenant_id', '=', 'products.tenant_id'))
            ->select(['products.id', 'products.name', 'products.sku', 'products.barcode'])
            ->selectRaw('CASE WHEN lots.product_id IS NULL THEN 0 ELSE 1 END AS in_stock')
            ->selectRaw("CASE WHEN lots.product_id IS NULL THEN {$price} ELSE lots.price END AS price")
            ->selectRaw("CASE WHEN lots.product_id IS NULL THEN {$price} ELSE lots.price_max END AS price_max")
            ->selectRaw("CASE WHEN lots.product_id IS NULL THEN {$this->deal($price)} ELSE lots.deal_price END AS deal_price")
            ->selectRaw("CASE WHEN lots.product_id IS NULL THEN {$this->deal($price)} ELSE lots.deal_price_max END AS deal_price_max")
            ->selectRaw("CASE WHEN lots.product_id IS NULL THEN {$cost} ELSE lots.cost END AS cost")
            ->selectRaw("CASE WHEN lots.product_id IS NULL THEN {$this->deal($price)} - {$cost} ELSE lots.margin END AS margin")
            ->selectRaw("CASE WHEN lots.product_id IS NULL THEN {$this->below($price, $cost)} ELSE lots.is_below END AS is_below");
    }

    /** One row per product in stock, over every branch. */
    private function lots(): QueryBuilder
    {
        $pool = 'OVER (PARTITION BY b.product_id, b.branch_id)';
        // As the workspace reads it: Master Control's locked mode over the column.
        $batchTracked = app(ProductTrackingSettings::class)->sqlFlag('owner.is_batch_tracked', 'is_batch_tracked');
        $cost = $this->withCosts
            ? "CASE WHEN {$batchTracked} = 1 THEN CASE WHEN b.batch_cost >= 0 THEN b.batch_cost END "
                ."WHEN SUM(CASE WHEN b.batch_cost IS NULL OR b.batch_cost < 0 THEN 1 ELSE 0 END) {$pool} = 0 "
                ."THEN SUM(b.available_quantity * b.batch_cost) {$pool} * 1.0 / SUM(b.available_quantity) {$pool} END"
            : 'NULL';

        $lots = DB::table('stock_batches as b')
            ->join('products as owner', 'owner.id', '=', 'b.product_id')
            ->where('b.tenant_id', app(CurrentContext::class)->tenantId())
            ->whereNull('b.deleted_at')
            ->where('b.status_id', Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE))
            ->where('b.available_quantity', '>', 0)
            ->select(['b.product_id', 'b.sale_price'])
            ->selectRaw("{$batchTracked} AS is_batch_tracked")
            ->selectRaw("{$cost} AS cost")
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY b.product_id, b.branch_id ORDER BY CASE WHEN b.sale_price IS NULL THEN 1 ELSE 0 END, b.created_at DESC, b.id DESC) AS newest');

        return DB::query()->fromSub($lots, 'l')
            ->whereNotNull('l.sale_price')
            ->where(fn (QueryBuilder $query) => $query->where('l.is_batch_tracked', 1)->orWhere('l.newest', 1))
            ->groupBy('l.product_id')
            ->select('l.product_id')
            ->selectRaw('MIN(l.sale_price) AS price, MAX(l.sale_price) AS price_max')
            ->selectRaw("MIN({$this->deal('l.sale_price')}) AS deal_price, MAX({$this->deal('l.sale_price')}) AS deal_price_max")
            ->selectRaw('MAX(l.cost) AS cost')
            ->selectRaw("MIN({$this->deal('l.sale_price')} - l.cost) AS margin")
            ->selectRaw("MAX({$this->below('l.sale_price', 'l.cost')}) AS is_below");
    }

    /** The price after the deal, as DealService::computeDiscount() works it out. */
    private function deal(string $price): string
    {
        if ($this->discountType === DiscountType::PERCENTAGE) {
            return sprintf('ROUND(%s * %.6F, 2)', $price, max(0, 1 - $this->discountValue / 100));
        }

        return sprintf('CASE WHEN %1$s > %2$.2F THEN ROUND(%1$s - %2$.2F, 2) WHEN %1$s IS NULL THEN NULL ELSE 0 END', $price, $this->discountValue);
    }

    /** 1 when the deal sells it for less than it costs, or for nothing. */
    private function below(string $price, string $cost): string
    {
        // No discount entered yet: there is no deal to warn about.
        if ($this->discountValue <= 0) {
            return '0';
        }

        return sprintf('CASE WHEN %2$s > 0 AND (%1$s <= 0 OR %3$s - (%1$s) > %4$.3F) THEN 1 ELSE 0 END', $this->deal($price), $price, $cost, self::TOLERANCE);
    }
}
