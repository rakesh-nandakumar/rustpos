<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A till sale the server refuses, with the reason as a code a screen can act on.
 *
 * It extends RuntimeException on purpose: every checkout caller already turns a
 * RuntimeException into `['ok' => false, 'errors' => [...]]`, so throwing this
 * from deep inside the checkout changes nothing for them — while the sale-sync
 * processor reads `reason` to file a refused instant sale under the right
 * heading for the manager who has to fix it.
 */
class CheckoutRejected extends RuntimeException
{
    /** Not enough stock at the branch (or in the lot) to cover the sale. */
    public const STOCK = 'stock';

    /** The lot is gone, inactive, unpriced, or not the next one to sell. */
    public const LOT = 'lot';

    /** A serial number on the sale is no longer available. */
    public const SERIAL = 'serial';

    /** The system prices the cart differently from the total the cashier quoted. */
    public const PRICE_CHANGED = 'price_changed';

    /** The till shift the sale belongs to is closed, or is not this branch's. */
    public const SESSION = 'session';

    /** The cashier was not allowed to do something the sale contains. */
    public const PERMISSION = 'permission';

    /** A POS unit price change needs a valid Price Change approval password. */
    public const PRICE_CHANGE_APPROVAL = 'price_change_approval';

    /** Cash back on an exchange needs approval, or its amount is no longer what was approved. */
    public const EXCHANGE_CASH_BACK = 'exchange_cash_back';

    /** The payload itself is malformed or breaks a rule (feature off, bad method...). */
    public const VALIDATION = 'validation';

    /** A voucher on the sale is no longer valid (used up, expired, used at another till). */
    public const VOUCHER = 'voucher';

    /** The customer no longer has the loyalty points the sale redeemed. */
    public const LOYALTY = 'loyalty';

    /** Credit notes / customer credit no longer cover what the receipt says they paid. */
    public const CREDIT = 'credit';

    /** The balance left on the customer's account would break their credit limit. */
    public const CREDIT_LIMIT = 'credit_limit';

    /** A manual discount or price goes below what the cashier (or anyone) may give. */
    public const DISCOUNT_LIMIT = 'discount_limit';

    /** Anything unclassified — the message says what happened. */
    public const OTHER = 'other';

    /**
     * @param  array<int, string>  $errors  every message, cashier-readable
     * @param  array<string, mixed>  $context  reason-specific facts (e.g. both totals)
     */
    public function __construct(
        public readonly array $errors,
        public readonly string $reason = self::OTHER,
        public readonly array $context = [],
    ) {
        parent::__construct($errors[0] ?? 'The sale could not be completed.');
    }

    public static function because(string $reason, string $message, array $context = []): self
    {
        return new self([$message], $reason, $context);
    }
}
