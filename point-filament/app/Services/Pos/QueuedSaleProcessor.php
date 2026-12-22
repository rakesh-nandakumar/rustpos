<?php

namespace App\Services\Pos;

use App\Exceptions\CheckoutRejected;
use App\Exceptions\CreditLimitExceededException;
use App\Exceptions\InsufficientStockException;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\CurrentContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Receives the sales a terminal rang up earlier and turns them into invoices.
 *
 * Two steps, deliberately separate:
 *
 *   receive()  stores the sale exactly as sent and commits. From that moment
 *              the sale cannot be lost — the terminal may forget it.
 *   process()  tries to post it through the same PosCheckoutService a waiting
 *              cashier uses. If the server refuses (another till sold the last
 *              unit, a price moved, a serial went), the sale is parked as
 *              `needs_review` with the reason and a manager is told. It is
 *              never discarded and never retried into a duplicate.
 *
 * Neither step ever runs inside a transaction of its own: the row has to
 * survive a failed post, so its state is written outside the checkout's
 * transaction, which rolls back alone.
 */
class QueuedSaleProcessor
{
    /** A sale stuck "processing" longer than this is assumed abandoned and re-queued. */
    public const STALE_AFTER_SECONDS = 120;

    /** After this many attempts that never finished, a sale goes to a manager instead of being re-queued. */
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly PosCheckoutService $checkout,
        private readonly CurrentContext $context,
        private readonly QueuedSaleAlert $alert,
    ) {}

    /**
     * Stores the sale. Idempotent on its uuid: sending the same sale again
     * returns the row already held.
     *
     * @param  array<string, mixed>  $data  uuid, reference, branch_id, till_id, pos_session_id,
     *                                      sold_at, payload, snapshot, expected_total
     */
    public function receive(array $data, User $submitter): QueuedSale
    {
        $uuid = (string) $data['uuid'];

        try {
            return QueuedSale::firstOrCreate(['uuid' => $uuid], [
                'reference' => $data['reference'] ?? null,
                'branch_id' => $data['branch_id'],
                'till_id' => $data['till_id'] ?? null,
                'pos_session_id' => $data['pos_session_id'] ?? null,
                'user_id' => $submitter->id,
                'sold_at' => $data['sold_at'],
                'received_at' => now(),
                'payload' => $data['payload'],
                'snapshot' => $data['snapshot'] ?? null,
                'expected_total' => $data['expected_total'] ?? null,
                'status' => QueuedSale::RECEIVED,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Two requests carrying the same sale raced; the other one stored
            // it. That row is this sale.
            return QueuedSale::where('uuid', $uuid)->firstOrFail();
        }
    }

    /**
     * Tries to post a received sale. Returns the row in whatever state it
     * ends up in; it never throws for a sale-level failure.
     */
    public function process(QueuedSale $sale): QueuedSale
    {
        if (! $this->claim($sale)) {
            return $sale->refresh();
        }

        $sale->refresh();

        $cashier = User::find($sale->user_id);

        if (! $cashier || ! $cashier->isActive()) {
            return $this->needsReview($sale, CheckoutRejected::PERMISSION, 'The cashier who rang up this sale can no longer sign in.');
        }

        return $this->actingAs($cashier, fn (): QueuedSale => $this->post($sale, $cashier));
    }

    /**
     * Runs `$work` as `$user` and puts the previous user back afterwards.
     *
     * A queued sale is posted as the cashier who rang it up — by the scheduler
     * (nobody signed in) or by a manager resolving it — so that permissions,
     * stock movements, cash movements and the invoice's created_by all say what
     * happened at the till.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function actingAs(User $user, callable $work): mixed
    {
        $guard = Auth::guard('web');
        $previous = $guard->user();

        $guard->setUser($user);

        try {
            return $work();
        } finally {
            if ($previous) {
                $guard->setUser($previous);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
    }

    /** Puts a sale the server refused back in the queue, for another attempt. */
    public function requeue(QueuedSale $sale): QueuedSale
    {
        $sale->update(['status' => QueuedSale::RECEIVED, 'error' => null]);

        return $this->process($sale->refresh());
    }

    /**
     * Sales stuck part-way (a request died between "stored" and "posted"),
     * made ready to be picked up again.
     *
     * A crash or a database fault is worth another try, so a stale sale goes
     * back in the queue. But one whose attempts keep dying — not refused, just
     * never finished — must not loop in silence: after MAX_ATTEMPTS it is
     * handed to a manager, with a notification, like any other sale the server
     * cannot post.
     *
     * $sessionId limits it to one till shift: closing a till only needs its
     * own sales released, and the scheduled worker handles the rest.
     */
    public function releaseStale(?int $sessionId = null): int
    {
        $stale = fn () => QueuedSale::withoutGlobalScope(BranchScope::class)
            ->when($sessionId !== null, fn ($q) => $q->where('pos_session_id', $sessionId))
            ->where('status', QueuedSale::PROCESSING)
            ->where('updated_at', '<', now()->subSeconds(self::STALE_AFTER_SECONDS));

        foreach ($stale()->where('attempts', '>=', self::MAX_ATTEMPTS)->get() as $sale) {
            $this->needsReview(
                $sale,
                CheckoutRejected::OTHER,
                'The server failed '.$sale->attempts.' times while posting this sale, so it has stopped trying. The sale is safe; try it again, or post it from here.',
                notify: true,
            );
        }

        return $stale()->where('attempts', '<', self::MAX_ATTEMPTS)->update(['status' => QueuedSale::RECEIVED]);
    }

    /**
     * Takes the sale for this worker. False when someone else already has it
     * or it is no longer waiting — idempotency on the uuid keeps the invoice
     * single even if this ever raced.
     */
    private function claim(QueuedSale $sale): bool
    {
        return QueuedSale::withoutGlobalScope(BranchScope::class)
            ->whereKey($sale->id)
            ->where('status', QueuedSale::RECEIVED)
            ->update([
                'status' => QueuedSale::PROCESSING,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]) === 1;
    }

    private function post(QueuedSale $sale, User $cashier): QueuedSale
    {
        $branchId = (int) $sale->branch_id;

        if (! $this->context->canAccessBranch($branchId)) {
            return $this->needsReview($sale, CheckoutRejected::PERMISSION, 'The cashier no longer has access to the branch this sale was made at.');
        }

        $this->context->setBranch($branchId);

        $session = $sale->pos_session_id
            ? PosSession::withoutGlobalScope(BranchScope::class)->with('status')->find($sale->pos_session_id)
            : null;

        if (! $session || (int) $session->branch_id !== $branchId) {
            return $this->needsReview($sale, CheckoutRejected::SESSION, 'The till shift this sale belongs to could not be found.');
        }

        if (! $session->isCashierOpen()) {
            return $this->needsReview($sale, CheckoutRejected::SESSION, 'The till shift was closed before this sale reached the server, so its cash is outside the counted drawer.');
        }

        // The terminal only ever offers a cashier the tills they may use, and
        // banks a sale into the shift of the till it is connected to. A sale
        // naming anyone else's shift is wrong, not merely unusual: its cash
        // would land in a drawer that is not theirs.
        $usable = PosSession::withoutGlobalScope(BranchScope::class)->whereKey($session->id);
        $this->context->restrictToAccessibleTills($usable, 'pos_sessions.till_id');

        if (! $usable->exists()) {
            return $this->needsReview($sale, CheckoutRejected::PERMISSION, 'The cashier does not have access to the till this sale was rung up on.');
        }

        // A walk-in sale can only ever be fully paid. A terminal that claims
        // otherwise is wrong, and posting it would leave a balance due on an
        // invoice that nobody owes — a manager decides instead. (A customer's
        // sale may leave a balance on their account; the balance the till
        // recorded is checked when it posts.)
        if (! $this->coversExpectedTotal($sale)) {
            return $this->needsReview($sale, CheckoutRejected::VALIDATION, 'This sale was sent as fully paid, but its payments do not cover its total.');
        }

        try {
            $invoice = $this->checkout->checkout($sale->payload, $this->context($sale, $cashier, $session));
        } catch (CheckoutRejected $e) {
            return $this->needsReview($sale, $e->reason, implode(' ', $e->errors));
        } catch (InsufficientStockException $e) {
            return $this->needsReview($sale, CheckoutRejected::STOCK, $e->getMessage());
        } catch (CreditLimitExceededException $e) {
            return $this->needsReview($sale, CheckoutRejected::CREDIT_LIMIT, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->needsReview($sale, $this->classify($e), $e->getMessage());
        }

        $sale->update([
            'status' => QueuedSale::POSTED,
            'invoice_id' => $invoice->id,
            'reason_code' => null,
            'error' => null,
        ]);

        return $sale;
    }

    /**
     * The checkout context for a sale rung up earlier: posted as the cashier,
     * into its shift, under its own id, at the total and balance the customer
     * was given on the receipt.
     */
    public function context(QueuedSale $sale, User $cashier, ?PosSession $session, ?ResolutionOverrides $overrides = null): PosCheckoutContext
    {
        $expectedBalance = $sale->payload['expected_balance'] ?? null;

        return new PosCheckoutContext(
            user: $cashier,
            branchId: (int) $sale->branch_id,
            session: $session,
            uuid: $sale->uuid,
            offlineReference: $sale->reference,
            soldAt: $sale->sold_at,
            expectedNetTotal: $sale->expected_total !== null ? (float) $sale->expected_total : null,
            overrides: $overrides,
            expectedBalance: is_numeric($expectedBalance) ? (float) $expectedBalance : null,
        );
    }

    /**
     * Whether the tender the terminal recorded adds up to the total it quoted
     * (to the cent per line, like the price check). Only a walk-in sale has to
     * be paid in full; a customer's may leave a balance on their account.
     */
    private function coversExpectedTotal(QueuedSale $sale): bool
    {
        if ($sale->expected_total === null || ! empty($sale->payload['customer_id'])) {
            return true;
        }

        $paid = array_sum(array_map(
            fn (array $payment): float => (float) ($payment['amount'] ?? 0),
            $sale->payload['payments'] ?? [],
        ));

        $lines = max(1, count($sale->payload['items'] ?? []));

        return $paid + (0.01 * $lines) >= (float) $sale->expected_total;
    }

    private function needsReview(QueuedSale $sale, string $reason, string $message, ?bool $notify = null): QueuedSale
    {
        $sale->update([
            'status' => QueuedSale::NEEDS_REVIEW,
            'reason_code' => $reason,
            'error' => $message,
        ]);

        // A refusal that only means the books were out of step with the till
        // (stock, a lot, a price that moved) is put right here and now, with
        // no manager paged: the customer has long left, and there is nothing
        // for them to decide. Resolved lazily: the resolver itself needs this
        // processor.
        if (app(QueuedSaleAutoResolver::class)->attempt($sale)) {
            return $sale->refresh();
        }

        // Tell the managers the first time only: a manager retrying a sale
        // they are already looking at does not need to be paged about it again.
        if ($notify ?? $sale->attempts <= 1) {
            $this->alert->raise($sale);
        }

        return $sale;
    }

    /** A best guess at the heading for an exception the checkout did not classify. */
    private function classify(Throwable $e): string
    {
        $message = strtolower($e->getMessage());

        return match (true) {
            str_contains($message, 'voucher') => CheckoutRejected::VOUCHER,
            str_contains($message, 'loyalty'), str_contains($message, 'points') => CheckoutRejected::LOYALTY,
            str_contains($message, 'credit note') => CheckoutRejected::CREDIT,
            str_contains($message, 'serial') => CheckoutRejected::SERIAL,
            str_contains($message, 'lot'), str_contains($message, 'sellable'), str_contains($message, 'batch') => CheckoutRejected::LOT,
            str_contains($message, 'stock') => CheckoutRejected::STOCK,
            default => CheckoutRejected::OTHER,
        };
    }
}
