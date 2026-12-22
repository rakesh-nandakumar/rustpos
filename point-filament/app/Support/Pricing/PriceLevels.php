<?php

namespace App\Support\Pricing;

/**
 * The price levels of one unit of stock, highest first:
 *
 *   Selling Price           what the customer is asked for.
 *   Cashier Discount Limit  the lowest price a cashier may give on their own.
 *   Minimum Selling Price   cost price + the product's markup, or the price
 *                           entered for it. The lowest price anyone may sell
 *                           at, and only with a discount authorization code.
 *
 * Always ordered minimum <= limit <= selling once resolved, whatever was typed:
 * a limit entered below a cost that has since risen, or above a price that has
 * since dropped, is held inside the two. A product with no markup counts as 0%,
 * so its minimum is its Cost Price. A level that cannot be worked out (no cost
 * on file, nothing entered) is null, and a price with neither a minimum nor a
 * limit is not governed at all.
 *
 * resources/js/grn-editor.js previews these same rules while a GRN is being
 * entered; tests/JavaScript/grn-editor.test.mjs holds the two together.
 */
final class PriceLevels
{
    /** Share of the room between selling and minimum a cashier has by default. */
    public const DEFAULT_CASHIER_SHARE = 50.0;

    public function __construct(
        public readonly ?float $selling,
        public readonly ?float $limit,
        public readonly ?float $minimum,
    ) {}

    /**
     * Cost price + markup. No markup set counts as 0%: the minimum is then the
     * cost itself. Null only when the cost is unknown: there is no floor to hold.
     */
    public static function minimumPrice(mixed $cost, mixed $markup): ?float
    {
        if (! is_numeric($cost) || (float) $cost < 0) {
            return null;
        }

        return round((float) $cost * (1 + self::markup($markup) / 100), 2);
    }

    /** The markup percentage to work with: none set (blank) is 0. */
    public static function markup(mixed $markup): float
    {
        return is_numeric($markup) ? (float) $markup : 0.0;
    }

    /**
     * @param  mixed  $selling  Selling Price
     * @param  mixed  $cost  Cost Price, in the same unit as the selling price
     * @param  mixed  $markup  the product's markup percentage
     * @param  mixed  $limit  the Cashier Discount Limit entered for it, if any
     * @param  float  $cashierShare  percentage of the room between selling and minimum a
     *                               cashier may give when no limit was entered
     * @param  mixed  $minimum  the Minimum Selling Price entered for it, if any: in place
     *                          of cost + markup, known cost or not
     */
    public static function resolve(mixed $selling, mixed $cost, mixed $markup, mixed $limit, float $cashierShare, mixed $minimum = null): self
    {
        $minimum = is_numeric($minimum) && (float) $minimum >= 0
            ? round((float) $minimum, 2)
            : self::minimumPrice($cost, $markup);
        $limit = is_numeric($limit) ? (float) $limit : null;

        if (! is_numeric($selling)) {
            return new self(null, $limit, $minimum);
        }

        $selling = (float) $selling;

        // Priced below cost + markup already: there is nothing left to give away.
        $floor = $minimum === null ? null : min($minimum, $selling);

        if ($limit === null && $floor !== null) {
            $share = min(100.0, max(0.0, $cashierShare));
            $limit = round($selling - ($selling - $floor) * $share / 100, 2);
        }

        if ($limit !== null) {
            $limit = round(min($selling, max($limit, $floor ?? 0.0)), 2);
        }

        return new self(round($selling, 2), $limit, $floor);
    }

    /** Whether discounting this price is restricted at all. */
    public function governed(): bool
    {
        return $this->limit !== null;
    }
}
