<?php

namespace App\Services\Pos;

/**
 * What a manager may waive or choose when posting a sale the terminal rang up
 * earlier and the server refused (see QueuedSaleResolver).
 *
 * Empty by default: an ordinary checkout passes none, and every rule applies.
 * Each field lifts exactly one rule for exactly one sale, and the resolver
 * records which ones were used on the sale's audit trail.
 */
final class ResolutionOverrides
{
    /**
     * @param  bool  $allowAnyLot  sell from the lots chosen, even when a lot is not the
     *                             next one to sell (the front-lot rule is waived)
     * @param  array<int, int>  $lotByLine  cart line index => stock_batch id to sell that line from
     * @param  array<int, array<int, int>>  $serialsByLine  cart line index => product_serial ids
     * @param  bool  $honourReceiptTotal  the customer paid what the receipt said; make the
     *                                    invoice come to exactly that
     * @param  bool  $skipDiscountPermissions  the cashier rang up a discount they were not
     *                                         allowed to give; the manager approves it
     * @param  bool  $detachFromShift  the shift is closed, so post the sale without banking
     *                                 its cash into that drawer
     * @param  bool  $dropVouchers  the voucher is no longer valid; post without it (with
     *                              honourReceiptTotal, the customer still pays what they paid)
     * @param  bool  $dropPoints  the customer no longer has the points; post without
     *                            redeeming them (likewise honoured)
     * @param  bool  $leaveBalanceOnAccount  credit notes / credit no longer cover what the
     *                                       receipt says; leave the difference owing on the
     *                                       customer's account
     * @param  bool  $allowOverCreditLimit  the manager approves the customer going over
     *                                      their credit limit for this sale
     * @param  float|null  $honourGapLimit  with honourReceiptTotal: the most the receipt may
     *                                      fall short of the system's total, as a fraction of
     *                                      it, before the sale is refused again. Null (a
     *                                      manager's choice) honours any difference. A receipt
     *                                      that is the dearer of the two is always honoured.
     */
    public function __construct(
        public readonly bool $allowAnyLot = false,
        public readonly array $lotByLine = [],
        public readonly array $serialsByLine = [],
        public readonly bool $honourReceiptTotal = false,
        public readonly bool $skipDiscountPermissions = false,
        public readonly bool $detachFromShift = false,
        public readonly bool $dropVouchers = false,
        public readonly bool $dropPoints = false,
        public readonly bool $leaveBalanceOnAccount = false,
        public readonly bool $allowOverCreditLimit = false,
        public readonly ?float $honourGapLimit = null,
    ) {}

    /** Whether a receipt of `$expected` may be honoured against the system's `$server` total. */
    public function honoursGap(float $server, float $expected): bool
    {
        if (! $this->honourReceiptTotal) {
            return false;
        }

        if ($this->honourGapLimit === null || $expected >= $server) {
            return true;
        }

        return ($server - $expected) <= $this->honourGapLimit * $server + 0.005;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'allow_any_lot' => $this->allowAnyLot,
            'lot_by_line' => $this->lotByLine,
            'serials_by_line' => $this->serialsByLine,
            'honour_receipt_total' => $this->honourReceiptTotal,
            'skip_discount_permissions' => $this->skipDiscountPermissions,
            'detach_from_shift' => $this->detachFromShift,
            'drop_vouchers' => $this->dropVouchers,
            'drop_points' => $this->dropPoints,
            'leave_balance_on_account' => $this->leaveBalanceOnAccount,
            'allow_over_credit_limit' => $this->allowOverCreditLimit,
            'honour_gap_limit' => $this->honourGapLimit,
        ];
    }
}
