<?php

namespace App\Services\Pos;

use App\Models\Sales\PosSession;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Everything a till checkout needs to know that is not in the cart itself.
 *
 * The terminal page, the sale-sync endpoint and the manager's resolver all
 * post sales through PosCheckoutService; what differs between them is only
 * this — who is acting, which shift the sale belongs to, and (for a sale rung
 * up earlier) its idempotency id and quoted total.
 */
final class PosCheckoutContext
{
    public function __construct(
        /** The user whose permissions the sale is checked against. */
        public readonly User $user,
        public readonly int $branchId,
        public readonly ?PosSession $session = null,
        /** Set when this sale replaces a voided one (Exchange / Fix). */
        public readonly ?int $amendedFromInvoiceId = null,
        /** The client-made sale id. A second post with the same id returns the first invoice. */
        public readonly ?string $uuid = null,
        /** The till's own receipt number, printed on the receipt the customer was handed. */
        public readonly ?string $offlineReference = null,
        /** When the sale was actually rung up, if that was earlier than now. */
        public readonly ?CarbonInterface $soldAt = null,
        /** The total the cashier quoted; the sale is refused if the server prices it differently. */
        public readonly ?float $expectedNetTotal = null,
        public readonly ?ResolutionOverrides $overrides = null,
        /**
         * What the till recorded as left unpaid (0 = paid in full). A sale rung
         * up earlier is refused if the server would book a different balance —
         * e.g. a credit note that no longer covers what the receipt says it did.
         */
        public readonly ?float $expectedBalance = null,
    ) {}
}
