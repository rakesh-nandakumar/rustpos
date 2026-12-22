<?php

namespace App\Services\Pos;

use App\Exceptions\CheckoutRejected;
use App\Models\Sales\QueuedSale;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use Throwable;

/**
 * Posts, without asking a manager, the till sales the server refused only
 * because its books were out of step with what happened at the till.
 *
 * The customer already left with the goods and a receipt, so for these causes
 * there is nothing for a manager to decide, only to click:
 *
 *   no stock / short stock / no lot at the branch   the count was wrong: the
 *        missing quantity is added as an audited stock adjustment, then the
 *        sale posts (QueuedSaleResolver::fixStock)
 *   the lot sold from is gone                        sell from the next lot
 *   a price that moved since the till loaded         the invoice comes to the
 *        total the customer paid (within PRICE_GAP_LIMIT, see below)
 *
 * It does NOT touch anything that is a decision about money or trust, and
 * leaves those for a manager exactly as before: a discount beyond what the
 * cashier may give, a lot picked out of order where the business insists on
 * the next one (an override permission), a voucher / points / credit note that
 * no longer holds, a customer over their credit limit, a serial number gone, a
 * product or cashier switched off, a payment method switched off, a shift
 * already closed.
 *
 * A receipt BELOW the system's total is honoured only up to PRICE_GAP_LIMIT.
 * The server re-pricing a sale and comparing it with the receipt is the one
 * check that stops a till (or someone with the browser's developer tools)
 * posting any total it likes, so a big shortfall still goes to a manager.
 * A receipt ABOVE the system's total costs the business nothing, so it is
 * always honoured (the extra cash is noted for refund).
 *
 * Every sale posted here is recorded as automatic on its queue row and in the
 * audit log, with the stock adjustments it made.
 */
class QueuedSaleAutoResolver
{
    /** The most a receipt may fall short of the system's total and still be honoured automatically. */
    public const PRICE_GAP_LIMIT = 0.10;

    /** What the till was refused for that this class may fix. */
    private const FIXABLE_REASONS = [
        CheckoutRejected::STOCK,
        CheckoutRejected::LOT,
        CheckoutRejected::PRICE_CHANGED,
    ];

    /** Diagnoser issue codes on a product line that put the books, not a decision, out. */
    private const FIXABLE_PRODUCT_ISSUES = ['stock_short', 'lot_short', 'lot_gone', 'price_changed'];

    /** …and on a bundle line: its components' stock cannot be topped up from here. */
    private const FIXABLE_BUNDLE_ISSUES = ['price_changed'];

    public function __construct(
        private readonly QueuedSaleResolver $resolver,
        private readonly QueuedSaleDiagnoser $diagnoser,
        private readonly CurrentContext $context,
    ) {}

    /**
     * Tries every sale of this till shift still waiting for a manager. Returns
     * how many were posted.
     */
    public function settleSession(int $sessionId): int
    {
        $posted = 0;

        QueuedSale::withoutGlobalScope(BranchScope::class)
            ->where('pos_session_id', $sessionId)
            ->where('status', QueuedSale::NEEDS_REVIEW)
            ->orderBy('sold_at')
            ->get()
            ->each(function (QueuedSale $sale) use (&$posted): void {
                if ($this->attempt($sale)) {
                    $posted++;
                }
            });

        return $posted;
    }

    /**
     * Posts one waiting sale if its trouble is the kind fixed here. True when
     * it was posted; otherwise the sale is left as it was, for a manager.
     * Never throws.
     */
    public function attempt(QueuedSale $sale): bool
    {
        if (! config('pos.auto_resolve_sync_issues', true)
            || $sale->status !== QueuedSale::NEEDS_REVIEW
            || ! in_array($sale->reason_code, self::FIXABLE_REASONS, true)) {
            return false;
        }

        try {
            return (bool) $this->context->runForBranch((int) $sale->branch_id, function () use ($sale): bool {
                $diagnosis = $this->diagnoser->diagnose($sale);

                if (! $this->fixable($diagnosis)) {
                    return false;
                }

                $this->resolver->resolveAutomatically($sale, $this->choices($diagnosis));

                return true;
            });
        } catch (CheckoutRejected) {
            // Still not postable (a price gap too big to honour, a product
            // with nothing to price it by): the resolver put it back in the
            // queue with the reason, and a manager takes it from there.
            return false;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $diagnosis
     */
    private function fixable(array $diagnosis): bool
    {
        if ($diagnosis['sale_issues'] !== []) {
            return false;
        }

        foreach ($diagnosis['lines'] as $line) {
            $allowed = $line['kind'] === 'bundle' ? self::FIXABLE_BUNDLE_ISSUES : self::FIXABLE_PRODUCT_ISSUES;

            foreach ($line['issues'] as $issue) {
                if (! in_array($issue['code'], $allowed, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $diagnosis
     * @return array<string, mixed>
     */
    private function choices(array $diagnosis): array
    {
        $lots = [];

        foreach ($diagnosis['lines'] as $index => $line) {
            // The lot it was sold from is gone: sell from the next one. (When
            // nothing at all is left, fix_stock opens or tops up a lot.)
            if ($line['kind'] === 'product'
                && $line['front_lot_id'] !== null
                && collect($line['issues'])->contains('code', 'lot_gone')) {
                $lots[$index] = $line['front_lot_id'];
            }
        }

        return [
            'lots' => $lots,
            'fix_stock' => $diagnosis['shortfalls'] !== [],
            'honour_receipt_total' => true,
            'honour_gap_limit' => self::PRICE_GAP_LIMIT,
            'note' => 'Posted automatically: the server could not post this sale as the till rang it up ('
                .$this->causes($diagnosis).'). The customer had already left with the goods, so the books were put right to match the till.',
        ];
    }

    /**
     * @param  array<string, mixed>  $diagnosis
     */
    private function causes(array $diagnosis): string
    {
        $labels = [
            'stock_short' => 'not enough stock on the books',
            'lot_short' => 'not enough stock in the lot',
            'lot_gone' => 'the lot it was sold from was no longer available',
            'price_changed' => 'the price had moved since the till loaded',
        ];

        $codes = collect($diagnosis['lines'])->pluck('issues')->flatten(1)->pluck('code')->unique()->values();

        return $codes->isEmpty()
            ? 'the total the till quoted differed from the system\'s'
            : $codes->map(fn (string $code): string => $labels[$code] ?? $code)->implode(', ');
    }
}
