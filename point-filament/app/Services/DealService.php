<?php

namespace App\Services;

use App\Models\Lookups\DiscountType;
use App\Models\Promotions\Deal;
use App\Support\Deals\DealCoverage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The item-level promotional engine ("Deals").
 *
 * A deal attaches a discount to individual products inside a cart whenever
 * the deal is live. This service is the single evaluation point: every
 * consumer — the POS catalog payload, the checkout credit estimate, the
 * held-sale summary, and the authoritative per-line repricing in
 * InvoiceService::create() — resolves "which deals are active right now and
 * for which products" through these methods, so the UI can never show a
 * discount the engine would not also apply. Which products a deal covers is
 * {@see DealCoverage}'s to say.
 */
class DealService
{
    /** Above this many products, a deal's whole list is read and looked up in memory. */
    private const LOOKUP_LIMIT = 500;

    /**
     * All deals live at a moment (now, unless one is given): switched on AND
     * inside their validity window. NULL starts_at = no lower bound, NULL
     * ends_at = no upper bound (the same convention as ProductBundle).
     *
     * @return Collection<int, Deal>
     */
    public function activeDeals(?DateTimeInterface $at = null): Collection
    {
        // Dates are kept in the workspace's own time.
        $at = CarbonImmutable::instance($at ?? now())->setTimezone(config('app.timezone'));

        return $this->runningBetween($at, $at)->with(['discountType', 'groups'])->orderBy('id')->get();
    }

    /**
     * The single active deal applying to each of the given product ids.
     *
     * Keyed by product id; when several live deals cover the same product the
     * lowest-id deal wins (deterministic, documented, never a coin flip).
     *
     * @param  array<int, int>  $productIds
     * @param  DateTimeInterface|null  $at  when the sale was rung up, for one posted later
     * @return array<int, Deal>
     */
    public function activeDealsForProducts(array $productIds, ?DateTimeInterface $at = null): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));

        if ($productIds === []) {
            return [];
        }

        $wanted = array_flip($productIds);
        $byProduct = [];

        foreach ($this->activeDeals($at) as $deal) {
            $ids = $deal->coverage()->covered()
                ->when(count($productIds) <= self::LOOKUP_LIMIT, fn (Builder $query) => $query->whereIntegerInRaw('products.id', $productIds))
                ->toBase()
                ->pluck('products.id');

            foreach ($ids as $id) {
                if (isset($wanted[(int) $id])) {
                    $byProduct[(int) $id] ??= $deal;
                }
            }
        }

        return $byProduct;
    }

    /**
     * The active deal for a single product, if any.
     */
    public function dealForProduct(int $productId): ?Deal
    {
        return $this->activeDealsForProducts([$productId])[$productId] ?? null;
    }

    /**
     * The deal as the terminal reads it off a product.
     *
     * @return array{id: int, name: string, discount_type: ?string, discount_value: float}
     */
    public function forTerminal(Deal $deal): array
    {
        return [
            'id' => (int) $deal->id,
            'name' => $deal->name,
            'discount_type' => $deal->discountType?->code,
            'discount_value' => (float) $deal->discount_value,
        ];
    }

    /**
     * Changes whenever what the tills should be charging may have: a deal
     * starts, ends, is switched, or is saved (DealResource touches it, as its
     * product groups are rows of their own).
     *
     * @param  Collection<int, Deal>  $deals  the active ones
     */
    public function version(Collection $deals): string
    {
        return sha1($deals->map(fn (Deal $deal): string => $deal->id.'@'.$deal->updated_at?->getTimestamp())->implode('|'));
    }

    /**
     * Which products each live deal is applied to, for a till that has the
     * catalogue already. A product in several is listed under the one that wins.
     *
     * @param  Collection<int, Deal>  $deals  the active ones, lowest id first
     * @return array<int, list<int>> by deal id
     */
    public function productIdsByDeal(Collection $deals): array
    {
        $taken = [];
        $byDeal = [];

        foreach ($deals as $deal) {
            $byDeal[(int) $deal->id] = [];

            foreach ($deal->coverage()->covered()->where('products.is_active', true)->toBase()->pluck('products.id') as $id) {
                if (! isset($taken[(int) $id])) {
                    $taken[(int) $id] = true;
                    $byDeal[(int) $deal->id][] = (int) $id;
                }
            }
        }

        return $byDeal;
    }

    /**
     * Other deals that are on at some point while a deal with these dates is.
     *
     * @return Collection<int, Deal>
     */
    public function overlapping(?CarbonInterface $startsAt, ?CarbonInterface $endsAt, ?int $exceptId = null): Collection
    {
        $from = $startsAt !== null && $startsAt->isFuture() ? $startsAt : now();

        return $this->runningBetween($from, $endsAt?->copy()->endOfDay())
            ->when($exceptId, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->with('groups')
            ->orderBy('id')
            ->get();
    }

    /**
     * Amount this deal takes off the given line. A fixed discount is a
     * per-unit amount (100 Rs. on a 2-unit line is 200 Rs. off, not 100) —
     * exactly the same convention as InvoiceService::computeLineDiscount().
     * The result is clamped to the line's gross total and rounded to 2 dp.
     */
    public function computeDiscount(Deal $deal, float $grossTotal, float $quantity): float
    {
        if ($grossTotal <= 0) {
            return 0.0;
        }

        $discount = $deal->discountType?->code === DiscountType::PERCENTAGE
            ? $grossTotal * ((float) $deal->discount_value / 100)
            : (float) $deal->discount_value * $quantity;

        return round(min(max($discount, 0), $grossTotal), 2);
    }

    /** Switched-on deals whose window touches this one; a null end is open. */
    private function runningBetween(DateTimeInterface $from, ?DateTimeInterface $until): Builder
    {
        return Deal::query()
            ->where('is_active', true)
            ->when($until, fn (Builder $query) => $query->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $until)))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $from));
    }
}
