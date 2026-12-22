<?php

namespace App\Services;

use App\Models\Catalog\ProductSupplier;
use App\Models\Inventory\StockBatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The discount the till takes off an item as soon as it is rung up: the
 * product's Max. Cashier Discount (Item Master → Supplier prices) for the
 * supplier the lot was received from.
 *
 * A cashier may give less on their own. Giving more takes the price below the
 * Cashier Discount Limit, which needs an approval password or an authorization
 * code (Pos\DiscountLimitCheck), so the amount is never more than the room down
 * to the lot's limit: ringing an item up never needs a password by itself.
 *
 * A lot with no receipt of its own (made at the till, or opening stock) takes
 * the product's discount only when one supplier has one. Nothing applies while
 * the workspace's tills are not held to discount limits.
 *
 * Always a fixed amount off each unit: a percentage is worked out on the lot's
 * Selling Price.
 */
class CashierMaxDiscount
{
    public function __construct(private readonly DiscountLimits $limits) {}

    /**
     * Prepares the lookups for a set of lot rows (each with id, product_id,
     * grn_id and sale_price) and returns what takes the discount off one of
     * them, given that lot's Cashier Discount Limit.
     *
     * @param  iterable<int, object>  $lots
     * @return \Closure(object, ?float): ?float
     */
    public function resolver(iterable $lots): \Closure
    {
        $lots = collect($lots);

        // Supplier price lists are calculated costs' own: with entered costs a
        // Last Price is a limit only, nothing is taken off by itself.
        if (! $this->limits->enabled() || ! app(PriceSettings::class)->costCalculated() || $lots->isEmpty()) {
            return fn (object $lot, ?float $limit): ?float => null;
        }

        $rules = ProductSupplier::query()
            ->whereIn('product_id', $lots->pluck('product_id')->unique()->values()->all())
            ->whereNotNull('sale_price')
            ->where('max_discount', '>', 0)
            ->get(['product_id', 'supplier_id', 'max_discount', 'max_discount_type'])
            ->groupBy('product_id');

        if ($rules->isEmpty()) {
            return fn (object $lot, ?float $limit): ?float => null;
        }

        // The lots come from this workspace, so their receipts do too.
        $grnIds = $lots->pluck('grn_id')->filter()->unique()->values()->all();
        $suppliers = $grnIds === [] ? collect() : DB::table('grns')->whereIn('id', $grnIds)->pluck('supplier_id', 'id');

        return function (object $lot, ?float $limit) use ($rules, $suppliers): ?float {
            /** @var Collection<int, ProductSupplier> $productRules */
            $productRules = $rules->get((int) $lot->product_id) ?? collect();
            $supplierId = $lot->grn_id ? ($suppliers[(int) $lot->grn_id] ?? null) : null;

            $rule = $supplierId !== null
                ? $productRules->firstWhere('supplier_id', (int) $supplierId)
                : ($productRules->count() === 1 ? $productRules->first() : null);

            return $rule === null ? null : self::amount($rule, (float) $lot->sale_price, $limit);
        };
    }

    /**
     * By lot id, for lots already loaded. Lots with none are left out.
     *
     * @param  iterable<int, StockBatch>  $lots
     * @return array<int, float>
     */
    public function forLots(iterable $lots): array
    {
        $lots = collect($lots);
        $resolve = $this->resolver($lots);
        $levels = $this->limits->enabled() ? $this->limits->forLots($lots) : [];

        return $lots
            ->mapWithKeys(fn (StockBatch $lot): array => [$lot->id => $resolve($lot, ($levels[$lot->id] ?? null)?->limit)])
            ->filter(fn (?float $amount): bool => $amount !== null)
            ->all();
    }

    /** The amount off each unit, kept inside the room down to the limit. */
    private static function amount(ProductSupplier $rule, float $selling, ?float $limit): ?float
    {
        if ($selling <= 0) {
            return null;
        }

        $value = (float) $rule->max_discount;
        $amount = $rule->max_discount_type === 'percentage' ? $selling * $value / 100 : $value;
        $room = $limit === null ? $selling : $selling - $limit;
        $amount = round(min($amount, $room), 2);

        return $amount > 0 ? $amount : null;
    }
}
