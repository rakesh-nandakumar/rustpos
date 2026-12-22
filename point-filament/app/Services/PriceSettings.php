<?php

namespace App\Services;

use App\Models\Central\TenantSetting;

/**
 * Typed read access to how this workspace arrives at its prices — the part of
 * the landlord's settings (Master Control → Inventory and → POS) that purchase
 * costs, GRNs and the till all read. Safe for a tenant with no settings row:
 * the defaults on {@see TenantSetting} apply.
 */
class PriceSettings
{
    /**
     * The Cost Price is worked out from the supplier's bill, with everything
     * that comes with it: supplier price lists, the cost breakdown, the free
     * goods choice, the price levels and the till's discount limits.
     */
    public const COST_CALCULATED = 'calculated';

    /**
     * The cost is entered on the GRN, as it always was: none of the above, and
     * the GRN screens as they were before them.
     */
    public const COST_ENTERED = 'entered';

    /** Turns any stored value into one of the two modes: entered unless calculated was chosen. */
    public static function costMode(mixed $mode): string
    {
        return $mode === self::COST_CALCULATED ? self::COST_CALCULATED : self::COST_ENTERED;
    }

    /** Whether this workspace works with calculated costs (see COST_CALCULATED). */
    public function costCalculated(): bool
    {
        return self::costMode($this->row()?->inventory_cost_price_mode ?? TenantSetting::INVENTORY_DEFAULTS['cost_price_mode']) === self::COST_CALCULATED;
    }

    /** How a new GRN spreads the saving from free goods, until it says otherwise. */
    public function freeGoodsAllocation(): string
    {
        // Entered costs keep each item's free goods on that item, as before.
        if (! $this->costCalculated()) {
            return GrnDiscountCalculator::FREE_GOODS_ITEM;
        }

        return GrnDiscountCalculator::freeGoodsMethod(
            $this->row()?->inventory_free_goods_allocation ?? TenantSetting::INVENTORY_DEFAULTS['free_goods_allocation'],
        );
    }

    /**
     * Whether the till holds manual discounts and price changes to the Cashier
     * Discount Limit (and, with calculated costs, the Minimum Selling Price).
     *
     * With entered costs only where the business uses approval passwords
     * (Master Control → POS): going below the limit — the goods' Last Price
     * (lastPrices()) — is what a password approves, so a business without
     * them sells as it always did.
     */
    public function discountLimitsEnabled(): bool
    {
        return (bool) ($this->row()?->pos_discount_limits_enabled ?? TenantSetting::POS_DEFAULTS['discount_limits_enabled'])
            && ($this->costCalculated() || app(PosSettings::class)->approvalPasswordsEnabled());
    }

    /**
     * Whether goods carry a Last Price: entered costs held to discount limits.
     *
     * The Last Price is the Cashier Discount Limit (stock_batches.discount_limit_price)
     * under the name the business knows it by: the lowest a cashier may sell at
     * on their own. Entered as a price or as the Max. Cashier Discount off the
     * Selling Price (Selling − Last Price), only the price is kept. None entered
     * is the Selling Price itself, and nothing is worked out from the cost: there
     * is no Minimum Selling Price.
     */
    public function lastPrices(): bool
    {
        return ! $this->costCalculated() && $this->discountLimitsEnabled();
    }

    /**
     * How much of the room between the Selling Price and the Minimum Selling
     * Price a cashier may give on their own, where no Cashier Discount Limit
     * was entered for the goods (0 = none of it, 100 = all of it).
     */
    public function cashierDiscountShare(): float
    {
        return TenantSetting::cashierShare($this->row()?->pos_cashier_discount_share);
    }

    private function row(): ?TenantSetting
    {
        return app(CurrentContext::class)->tenant()?->settingsRow;
    }
}
