<?php

namespace App\Services;

use App\Models\CancelledCart;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceSettlement;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Sales\Till;
use App\Models\Scopes\BranchScope;
use App\Support\ReasonOptions;
use App\Support\TillCash;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PosSessionService
{
    /**
     * Where the POS terminal remembers which till this device is working —
     * set by Pos::assignTill(), cleared when the shift closes.
     */
    public const DEVICE_TILL_SESSION_KEY = 'pos_till_id';

    public function __construct(private readonly CashMovementService $cashMovements) {}

    /**
     * The open session on a till, if any.
     *
     * Deliberately unscoped by branch: this lookup *establishes* the branch,
     * so it cannot be filtered by it without a circular dependency — the
     * scope would fall back to the first accessible branch and hide a
     * legitimately open session on a till in another branch. The till id is
     * itself the scoping key; access is checked where the till is chosen
     * (Pos::assignTill()).
     */
    public function openSessionForTill(int $tillId): ?PosSession
    {
        return PosSession::withoutGlobalScope(BranchScope::class)
            ->with(['till.branch', 'status', 'openedBy'])
            ->where('till_id', $tillId)
            ->inStatus(Status::SESSION_OPEN)
            ->latest()
            ->first();
    }

    /**
     * The open session behind the till this device is currently working on
     * — the "current active till" the cashier sees on the POS terminal — or
     * null when this device has no till selected or its till has no shift
     * open.
     */
    public function activeSessionForDevice(): ?PosSession
    {
        $tillId = session(self::DEVICE_TILL_SESSION_KEY);

        return $tillId ? $this->openSessionForTill((int) $tillId) : null;
    }

    /**
     * The till this device has connected — selected on the POS terminal
     * (Pos::assignTill()) — whether or not a shift is open on it yet. Null
     * when no till was ever picked, or the pick is stale (till deleted).
     */
    public function connectedTillForDevice(): ?Till
    {
        $tillId = session(self::DEVICE_TILL_SESSION_KEY);

        return $tillId
            ? Till::withoutGlobalScope(BranchScope::class)->with('branch')->find((int) $tillId)
            : null;
    }

    /**
     * What the order desk shows about this device's till before any payment
     * is attempted — the same facts requireDeviceSession() refuses on, as a
     * status line rather than an exception, so the operator sees "connect a
     * till" before filling in a payment, not after.
     *
     * `ready` is true only when a payment would be accepted right now (for
     * the given branch, when one is known). `message` is the one line to
     * show either way.
     *
     * @return array{ready: bool, till: ?string, branch: ?string, shift_open: bool, opened_by: ?string, expected_cash: ?float, message: string}
     */
    public function deviceTillStatus(?int $branchId = null): array
    {
        $till = $this->connectedTillForDevice();

        if (! $till) {
            return [
                'ready' => false,
                'till' => null,
                'branch' => null,
                'shift_open' => false,
                'opened_by' => null,
                'expected_cash' => null,
                'message' => 'No till connected on this device — payments on orders need a connected till with an open shift. Choose a till on the POS terminal first.',
            ];
        }

        $session = $this->openSessionForTill((int) $till->id);
        $base = [
            'till' => $till->name,
            'branch' => $till->branch?->name,
            'shift_open' => $session !== null,
            'opened_by' => $session?->openedBy?->name,
            'expected_cash' => $session ? $this->cashMovements->expectedBalance($session) : null,
        ];

        if (! $session) {
            return $base + [
                'ready' => false,
                'message' => "Till {$till->name} is connected but its shift is not open — open it on the POS terminal before recording a payment.",
            ];
        }

        if (! $session->isCashierOpen()) {
            return $base + [
                'ready' => false,
                'message' => "The cashier shift on {$till->name} is closed. Wait for the manager to close the till.",
            ];
        }

        if ($branchId !== null && (int) $till->branch_id !== $branchId) {
            return $base + [
                'ready' => false,
                'message' => "Till {$till->name} belongs to {$till->branch?->name}, not this order's branch — connect a till at the order's branch to record a payment.",
            ];
        }

        return $base + [
            'ready' => true,
            'message' => "Connected to till {$till->name}"
                .($till->branch ? " ({$till->branch->name})" : '')
                .' — cash payments go into this drawer.',
        ];
    }

    /**
     * The one session a payment taken on this device must be written against
     * — the open shift on the till connected to THIS device — or a refusal
     * that says exactly what to do about it.
     *
     * Deliberately no fallback to "whatever shift happens to be open at the
     * branch": the drawer a cashier keys cash into is the one in front of
     * them, and banking it against some other till's shift makes both
     * drawers fail to reconcile (one short, one over) with nothing in the
     * ledger to explain it. The same rule the POS terminal lives by — no
     * till, no sale — applied to the order desk. Cash entering a drawer no
     * session owns can never be counted at close, so an unconnected device
     * is refused outright rather than guessed for.
     *
     * @throws RuntimeException when no till is connected on this device, its
     *                          shift is not open, or it belongs to another branch
     */
    public function requireDeviceSession(int $branchId): PosSession
    {
        $till = $this->connectedTillForDevice();

        if (! $till) {
            throw new RuntimeException(
                'No till is connected on this device. Open the POS terminal, choose the till you are working '
                .'on and open its shift, then come back and record the payment.'
            );
        }

        if ((int) $till->branch_id !== $branchId) {
            throw new RuntimeException(
                "The till connected on this device ({$till->name}) belongs to {$till->branch?->name}, "
                .'not the branch this order was taken in. Connect a till at the order\'s branch first.'
            );
        }

        $session = $this->openSessionForTill((int) $till->id);

        if (! $session) {
            throw new RuntimeException(
                "Till {$till->name} is connected but has no shift open. Open its shift on the POS terminal "
                .'before recording a payment.'
            );
        }

        if (! $session->isCashierOpen()) {
            throw new RuntimeException('The cashier shift is closed. Wait for the manager to close the till.');
        }

        return $session;
    }

    public function lockCashierOpen(int $sessionId): PosSession
    {
        $session = PosSession::withoutGlobalScope(BranchScope::class)
            ->whereKey($sessionId)->lockForUpdate()->firstOrFail();

        if (! $session->isCashierOpen()) {
            throw new RuntimeException('The cashier shift is closed. Wait for the manager to close the till.');
        }

        return $session;
    }

    /**
     * Opens a session. The opening balance must match the till's previous
     * closing balance unless a reason is given: a till's cash carries forward
     * from one shift to the next, and any deviation (a top-up, a shortage
     * carried over, cash pulled for banking) needs to be auditable rather
     * than silently accepted.
     *
     * A business on a steady cash float (PosSettings::steadyCashFloat()) is
     * held to the till's previous *opening* balance instead: the takings leave
     * the drawer between shifts, so the closing balance says nothing about the
     * next opening, and the message must not name it.
     *
     * The reason comes from the preset till-variance dropdown (see
     * ReasonOptions::tillVariance()); "Other" additionally requires the
     * free-text detail. Both are combined into the stored opening_note so
     * older plain-text notes keep reading fine.
     */
    public function open(int $branchId, int $tillId, float $openingBalance, ?string $note = null, ?string $reason = null, ?bool $normalCashCarryForward = null): PosSession
    {
        return DB::transaction(function () use ($branchId, $tillId, $openingBalance, $note, $reason, $normalCashCarryForward) {
            $openId = Status::idOf(Status::CTX_POS_SESSION, Status::SESSION_OPEN);

            // Unscoped by branch for the same reason as openSessionForTill():
            // the till is the key, and this request may not have pinned the
            // branch context, so a scoped check could miss the open shift.
            $alreadyOpen = PosSession::withoutGlobalScope(BranchScope::class)
                ->where('till_id', $tillId)
                ->where('status_id', $openId)
                ->exists();
            if ($alreadyOpen) {
                throw new RuntimeException('This till already has an open session.');
            }

            $previousClosingBalance = $this->previousClosingBalance($tillId);
            $steadyFloat = app(PosSettings::class)->steadyCashFloat();
            $normalOnly = TillCash::normalOnly();
            $suggestedBalance = $steadyFloat
                ? $this->suggestedOpeningBalance($tillId)
                : ($normalOnly && ($previous = $this->previousClosedSession($tillId))
                    ? $this->cashMovements->normalClosingBalance($previous)
                    : $previousClosingBalance);

            // The float is counted in afresh, never the last shift's cash: no
            // archived-invoice cash is carried into this opening.
            if ($steadyFloat || $normalOnly) {
                $normalCashCarryForward = false;
            }

            $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
            $note = $note !== null && trim($note) !== '' ? trim($note) : null;

            if ($suggestedBalance !== null
                && round($openingBalance - $suggestedBalance, 2) !== 0.0
            ) {
                if ($reason === null && $note === null) {
                    throw new RuntimeException(match (true) {
                        $steadyFloat => 'This till was last opened with '.number_format($suggestedBalance, 2)
                            .'. Give a reason for opening it with a different amount.',
                        TillCash::normalOnly() => 'Provide a reason for the different opening balance.',
                        default => 'The opening balance must match the previous closing balance ('
                            .number_format($suggestedBalance, 2)
                            .') unless you provide a reason for the difference.',
                    });
                }

                if ($reason === ReasonOptions::OTHER && $note === null) {
                    throw new RuntimeException('Please describe the reason for the different opening balance.');
                }

                $note = ReasonOptions::combine(
                    $reason,
                    $note,
                    ReasonOptions::tillVariance()
                );
            } elseif ($reason !== null || $note !== null) {
                // No variance, but a reason/detail was still supplied —
                // keep it rather than silently dropping the operator's note.
                $note = ReasonOptions::combine(
                    $reason,
                    $note,
                    ReasonOptions::tillVariance()
                );
            }

            $session = PosSession::create([
                'branch_id' => $branchId,
                'till_id' => $tillId,
                'status_id' => $openId,
                'opening_balance' => $openingBalance,
                'normal_cash_carry_forward' => $normalCashCarryForward,
                'opening_note' => $note,
                'opened_at' => now(),
                'opened_by' => Auth::id(),
            ]);

            AuditLog::record('pos_session.opened', $session, [
                'opening_balance' => (string) $openingBalance,
                'previous_closing_balance' => $previousClosingBalance !== null ? (string) $previousClosingBalance : null,
                ...($steadyFloat ? ['suggested_opening_balance' => $suggestedBalance !== null ? (string) $suggestedBalance : null] : []),
                'opening_note' => $note,
            ]);

            return $session;
        });
    }

    /**
     * The counted closing balance of the till's most recently closed session
     * — the amount its next session's opening balance must carry forward.
     */
    public function previousClosingBalance(int $tillId): ?float
    {
        $session = $this->previousClosedSession($tillId);

        return $session !== null ? (float) $session->closing_balance : null;
    }

    /**
     * What the Open Till dialog suggests on a steady cash float
     * (PosSettings::steadyCashFloat()): the amount the till's last closed shift
     * was opened with. Null when the till has never been closed.
     */
    public function suggestedOpeningBalance(int $tillId): ?float
    {
        $session = $this->previousClosedSession($tillId);

        return $session !== null ? $this->steadyOpeningBalance($session) : null;
    }

    /**
     * The amount $session was opened with, as the signed-in user may see it. A
     * shift opened before the steady float was switched on may have carried
     * archived-invoice cash in; a TA user is shown it without that.
     */
    public function steadyOpeningBalance(PosSession $session): float
    {
        return TillCash::normalOnly()
            ? $this->cashMovements->normalOpeningBalance($session)
            : (float) $session->opening_balance;
    }

    public function previousClosedSession(int $tillId): ?PosSession
    {
        return PosSession::withoutGlobalScope(BranchScope::class)
            ->where('till_id', $tillId)
            ->inStatus(Status::SESSION_CLOSED)
            ->whereNotNull('closing_balance')
            ->latest('closed_at')
            ->orderByDesc('id')
            ->first();
    }

    public function close(PosSession $session, ?float $closingBalance, ?string $note = null, ?string $reason = null, bool $normalCount = false): PosSession
    {
        return DB::transaction(function () use ($session, $closingBalance, $note, $reason, $normalCount) {
            PosSession::withoutGlobalScope(BranchScope::class)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $session->refresh();
            if (! $session->isOpen()) {
                throw new RuntimeException('Session is not open.');
            }

            $expected = $this->cashMovements->expectedBalance($session);
            if ($normalCount && $closingBalance !== null) {
                $closingBalance = round($closingBalance + $expected - $this->cashMovements->normalExpectedBalance($session), 2);
            }
            $closingBalance ??= $expected;
            $variance = round($closingBalance - $expected, 2);
            $note = $this->closingNote($closingBalance, $expected, $note, $reason, TillCash::visibleTo());

            $session->update([
                'status_id' => Status::idOf(Status::CTX_POS_SESSION, Status::SESSION_CLOSED),
                'closing_balance' => $closingBalance,
                // Frozen as at close: recomputing later would drift if a
                // movement were ever backdated, and the whole point of a
                // reconciliation is that it records what was true at the time.
                'expected_balance' => $expected,
                'variance' => $variance,
                'close_note' => $note,
                'closed_at' => now(),
                'closed_by' => Auth::id(),
            ]);

            AuditLog::record('pos_session.closed', $session, [
                'closing_balance' => (string) $closingBalance,
                'expected_balance' => (string) $expected,
                'variance' => (string) $variance,
                'note' => $note,
            ]);

            return $session;
        });
    }

    public function closeCashier(PosSession $session, ?float $closingBalance, ?string $note = null, ?string $reason = null): PosSession
    {
        return DB::transaction(function () use ($session, $closingBalance, $note, $reason): PosSession {
            PosSession::withoutGlobalScope(BranchScope::class)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $session->refresh();
            if (! $session->isCashierOpen()) {
                throw new RuntimeException('The cashier shift is already closed.');
            }

            $pending = $this->syncSummary($session)['sync_pending'];
            if ($pending > 0) {
                throw new RuntimeException("{$pending} sale(s) from this shift are still being posted to the server. Wait a moment, then close the till again.");
            }

            $expected = $this->cashMovements->normalExpectedBalance($session);
            $closingBalance ??= $expected;
            $note = $this->closingNote($closingBalance, $expected, $note, $reason, TillCash::visibleTo() || TillCash::normalOnly());

            $session->update([
                'cashier_closed_at' => now(),
                'cashier_closed_by' => Auth::id(),
                'cashier_counted_balance' => $closingBalance,
                'cashier_expected_balance' => $expected,
                'cashier_close_note' => $note,
            ]);

            AuditLog::record('pos_session.cashier_closed', $session, [
                'counted_balance' => (string) $closingBalance,
                'expected_balance' => (string) $expected,
                'note' => $note,
            ]);

            // Fully close the till after cashier close
            return $this->close($session, $closingBalance, $note, $reason, normalCount: true);
        });
    }

    private function closingNote(float $counted, float $expected, ?string $note, ?string $reason, bool $showExpected): ?string
    {
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        $variance = round($counted - $expected, 2);

        if ($variance !== 0.0 && $reason === null && $note === null) {
            throw new RuntimeException($showExpected
                ? 'Counted cash ('.number_format($counted, 2).') does not match the expected balance ('
                    .number_format($expected, 2).'). Enter a reason for the '
                    .($variance > 0 ? 'overage' : 'shortage').' before closing.'
                : 'The counted cash does not match what the till expects. Choose a reason for the difference, then close the till.');
        }

        if ($variance !== 0.0 && $reason === ReasonOptions::OTHER && $note === null) {
            throw new RuntimeException('Please describe the reason for the cash variance.');
        }

        return $reason !== null || $note !== null
            ? ReasonOptions::combine($reason, $note, ReasonOptions::tillVariance())
            : null;
    }

    /**
     * The full reconciliation picture for a session: what the drawer was
     * supposed to hold versus what was counted, broken down by movement type.
     * The basis of the close dialog, the session history detail page, and the
     * end-of-shift Z-report.
     *
     * Manual cash-in/out lines ride along (reason + note + time + operator)
     * so the Z-report can print the itemised breakdown under each total —
     * sales cash and refunds stay as single totals by design.
     *
     * $sync is the syncSummary() the caller has just read for this session,
     * when it has one, so it is not queried a second time.
     *
     * @param  array{sync_pending: int, sync_issues: array<int, array<string, mixed>>}|null  $sync
     * @return array<string, mixed>
     */
    public function reconciliation(PosSession $session, ?array $sync = null, bool $normalInvoicesOnly = false): array
    {
        // Summed in the database, not loaded: every cash sale writes a
        // movement, so a busy shift has thousands, and this runs when the
        // close dialog opens and again for the Z-report. Only the manual
        // cash-ins and -outs are itemised, and those are a handful.
        $sums = $session->cashMovements()
            ->toBase()
            ->selectRaw('source, type, COUNT(*) as n, SUM(amount) as total')
            ->groupBy('source', 'type')
            ->get();
        $sum = fn (string $source, ?string $type = null): float => (float) $sums
            ->filter(fn ($row): bool => $row->source === $source && ($type === null || $row->type === $type))
            ->sum('total');

        $salesCash = $sum(CashMovement::SOURCE_SALE);
        $refunds = $sum(CashMovement::SOURCE_REFUND);
        $cashIns = $sum(CashMovement::SOURCE_MANUAL, CashMovement::IN);
        $cashOuts = $sum(CashMovement::SOURCE_MANUAL, CashMovement::OUT);
        // Cash paid to people cashing in vouchers (VoucherService::encash()).
        $voucherPayouts = $sum(CashMovement::SOURCE_VOUCHER, CashMovement::OUT);
        $movementCount = (int) $sums->sum('n');

        $manual = $session->cashMovements()
            ->where('source', CashMovement::SOURCE_MANUAL)
            ->whereIn('type', [CashMovement::IN, CashMovement::OUT])
            ->with(['reason:id,name', 'creator:id,name'])
            ->orderBy('created_at')
            ->get();
        $manualIns = $manual->where('type', CashMovement::IN)->values();
        $manualOuts = $manual->where('type', CashMovement::OUT)->values();

        $line = fn ($m): array => [
            'amount' => round((float) $m->amount, 2),
            'reason' => $m->reason?->name,
            'note' => $m->note,
            'at' => $m->created_at?->toIso8601String(),
            'time' => $m->created_at?->format('H:i'),
            'by' => $m->creator?->name,
        ];

        $expected = $session->expected_balance !== null
            ? (float) $session->expected_balance
            : $this->cashMovements->expectedBalance($session);

        $counted = $session->closing_balance !== null ? (float) $session->closing_balance : null;

        // The shift's sales, summed in one query (see above).
        $invoiceTotals = Invoice::query()
            ->where('pos_session_id', $session->id)
            ->whereNull('deleted_at')
            ->when($normalInvoicesOnly, fn ($query) => $query->where('is_ta_invoice', false))
            ->toBase()
            ->selectRaw('COALESCE(SUM(net_total), 0) as sales, COALESCE(SUM(paid_amount), 0) as paid, COALESCE(SUM(balance), 0) as balance')
            ->first();

        $totalSales = (float) ($invoiceTotals->sales ?? 0);
        $totalPaid = (float) ($invoiceTotals->paid ?? 0);
        $totalBalance = (float) ($invoiceTotals->balance ?? 0);

        // Extended close report data
        $invoiceItemTotals = DB::table('invoice_items as ii')
            ->join('invoices as i', 'i.id', '=', 'ii.invoice_id')
            ->where('i.pos_session_id', $session->id)
            ->whereNull('i.deleted_at')
            ->when($normalInvoicesOnly, fn ($query) => $query->where('i.is_ta_invoice', false))
            ->selectRaw('COALESCE(SUM(ii.gross_total), 0) as gross_sales, COALESCE(SUM(ii.discount_amount), 0) as item_discount, COALESCE(SUM(ii.loyalty_points), 0) as loyalty_points')
            ->first();

        $grossSales = (float) ($invoiceItemTotals->gross_sales ?? 0);
        $itemDiscount = (float) ($invoiceItemTotals->item_discount ?? 0);
        $loyaltyPoints = (float) ($invoiceItemTotals->loyalty_points ?? 0);

        $overallDiscount = Invoice::query()
            ->where('pos_session_id', $session->id)
            ->whereNull('deleted_at')
            ->when($normalInvoicesOnly, fn ($query) => $query->where('is_ta_invoice', false))
            ->sum('cart_discount_amount');

        // Advance sales from sales order payments
        $advanceSales = DB::table('sales_order_payments as sop')
            ->join('sales_orders as so', 'so.id', '=', 'sop.sales_order_id')
            ->where('sop.cash_movement_id', '!=', null)
            ->whereExists(function ($query) use ($session) {
                $query->select(DB::raw(1))
                    ->from('cash_movements as cm')
                    ->whereColumn('cm.id', 'sop.cash_movement_id')
                    ->where('cm.pos_session_id', $session->id);
            })
            ->sum('sop.amount');

        // Cancelled bills (from cancelled carts)
        $cancelledBills = CancelledCart::query()
            ->where('pos_session_id', $session->id)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(total_amount), 0) as amount')
            ->first();

        // Returned bills (from returns table using exchange_invoice_id)
        $returnedBills = DB::table('returns as r')
            ->join('invoices as i', 'i.id', '=', 'r.exchange_invoice_id')
            ->where('i.pos_session_id', $session->id)
            ->whereNull('i.deleted_at')
            ->when($normalInvoicesOnly, fn ($query) => $query->where('i.is_ta_invoice', false))
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(r.total), 0) as amount')
            ->first();

        // Onhold bills (all held sales for the branch, not just this session)
        $onholdBills = DB::table('held_sales as hs')
            ->where('hs.branch_id', $session->till?->branch_id)
            ->where('hs.status', 'held')
            ->selectRaw('COUNT(*) as count, COALESCE(SUM((SELECT COALESCE(SUM(hsi.quantity * hsi.unit_price), 0) FROM held_sale_items hsi WHERE hsi.held_sale_id = hs.id)), 0) as amount')
            ->first();

        // Cash bill count (number of invoices paid with cash)
        $cashBillCount = Invoice::query()
            ->where('pos_session_id', $session->id)
            ->whereNull('deleted_at')
            ->when($normalInvoicesOnly, fn ($query) => $query->where('is_ta_invoice', false))
            ->whereHas('settlements', fn ($q) => $q->whereHas('paymentMethod', fn ($pm) => $pm->where('code', 'cash')))
            ->count();

        // Every tender but cash (that is the cash movements above), one row
        // per method, summed in the database.
        $methodTotals = InvoiceSettlement::query()
            ->where('pos_session_id', $session->id)
            ->whereHas('paymentMethod', fn ($q) => $q->where('code', '!=', 'cash'))
            ->when($normalInvoicesOnly, fn ($query) => $query->whereHas('invoice', fn ($invoice) => $invoice->where('is_ta_invoice', false)))
            ->toBase()
            ->selectRaw('payment_method_id, SUM(amount) as total')
            ->groupBy('payment_method_id')
            ->get();
        $methodNames = PaymentMethod::query()
            ->whereKey($methodTotals->pluck('payment_method_id')->all())
            ->pluck('name', 'id');
        $paymentMethods = $methodTotals
            ->map(fn ($row): array => [
                'name' => $methodNames[$row->payment_method_id] ?? 'Unknown',
                'amount' => (float) $row->total,
            ])
            ->sortByDesc('amount')
            ->values();

        return [
            'opening_balance' => (float) $session->opening_balance,
            'sales_cash' => round($salesCash, 2),
            'cash_in' => round($cashIns, 2),
            'cash_out' => round($cashOuts, 2),
            'voucher_payouts' => round($voucherPayouts, 2),
            'refunds' => round($refunds, 2),
            'expected_balance' => round($expected, 2),
            'counted_balance' => $counted !== null ? round($counted, 2) : null,
            'variance' => $counted !== null ? round($counted - $expected, 2) : null,
            'movement_count' => $movementCount,
            'cash_in_lines' => $manualIns->map($line)->all(),
            'cash_out_lines' => $manualOuts->map($line)->all(),
            'total_sales' => round($totalSales, 2),
            'total_paid' => round($totalPaid, 2),
            'total_balance' => round($totalBalance, 2),
            'payment_methods' => $paymentMethods,
            // The shift's card takings, machine by machine — what each card
            // machine's settlement slip should show for this shift.
            'card_machines' => app(CardMachineService::class)->sessionBreakdown($session),
            ...$this->voucherSummary($session, $normalInvoicesOnly),
            ...($sync ?? $this->syncSummary($session)),
            // Extended close report data
            'gross_sales' => round($grossSales, 2),
            'item_discount' => round($itemDiscount, 2),
            'overall_discount' => round((float) $overallDiscount, 2),
            'loyalty_points' => round($loyaltyPoints, 2),
            'advance_sales' => round((float) $advanceSales, 2),
            'cancelled_bills_count' => (int) ($cancelledBills->count ?? 0),
            'cancelled_bills_amount' => round((float) ($cancelledBills->amount ?? 0), 2),
            'returned_bills_count' => (int) ($returnedBills->count ?? 0),
            'returned_bills_amount' => round((float) ($returnedBills->amount ?? 0), 2),
            'onhold_bills_count' => (int) ($onholdBills->count ?? 0),
            'onhold_bills_amount' => round((float) ($onholdBills->amount ?? 0), 2),
            'cash_bill_count' => $cashBillCount,
        ];
    }

    /**
     * Every voucher used on the shift, for the till report:
     *
     *  - `vouchers_applied`: each voucher redeemed on one of the shift's sales
     *    (code, type, invoice, amount taken off), oldest first. Reversed
     *    redemptions (the sale was deleted) and deleted invoices are left out.
     *  - `voucher_encashments`: each voucher cashed out at this till — its
     *    value, the commission kept and the cash paid from the drawer.
     *
     * @return array{vouchers_applied: array<int, array<string, mixed>>, vouchers_applied_total: float, voucher_encashments: array<int, array<string, mixed>>, voucher_encashed_value: float, voucher_commission: float}
     */
    public function voucherSummary(PosSession $session, bool $normalInvoicesOnly = false): array
    {
        $applied = DB::table('voucher_redemptions as r')
            ->join('invoices as i', 'i.id', '=', 'r.invoice_id')
            ->join('vouchers as v', 'v.id', '=', 'r.voucher_id')
            ->leftJoin('voucher_types as t', 't.id', '=', 'v.voucher_type_id')
            ->where('i.pos_session_id', $session->id)
            ->whereNull('i.deleted_at')
            ->where('r.is_reversed', false)
            ->when($normalInvoicesOnly, fn ($query) => $query->where('i.is_ta_invoice', false))
            ->orderBy('r.redeemed_at')
            ->orderBy('r.id')
            ->get(['v.code', 't.name as type', 'i.invoice_number', 'r.redeemed_amount', 'r.balance_after', 'r.redeemed_at'])
            ->map(fn ($row): array => [
                'code' => $row->code,
                'type' => $row->type,
                'invoice' => $row->invoice_number,
                'amount' => round((float) $row->redeemed_amount, 2),
                'balance_after' => $row->balance_after !== null ? round((float) $row->balance_after, 2) : null,
                'time' => $row->redeemed_at ? Carbon::parse($row->redeemed_at)->format('H:i') : null,
            ])
            ->all();

        $encashed = DB::table('voucher_encashments as e')
            ->join('vouchers as v', 'v.id', '=', 'e.voucher_id')
            ->leftJoin('voucher_types as t', 't.id', '=', 'v.voucher_type_id')
            ->where('e.pos_session_id', $session->id)
            ->orderBy('e.encashed_at')
            ->orderBy('e.id')
            ->get(['v.code', 't.name as type', 'e.face_value', 'e.commission_amount', 'e.payout_amount', 'e.holder_name', 'e.encashed_at'])
            ->map(fn ($row): array => [
                'code' => $row->code,
                'type' => $row->type,
                'face_value' => round((float) $row->face_value, 2),
                'commission' => round((float) $row->commission_amount, 2),
                'payout' => round((float) $row->payout_amount, 2),
                'holder' => $row->holder_name,
                'time' => $row->encashed_at ? Carbon::parse($row->encashed_at)->format('H:i') : null,
            ])
            ->all();

        return [
            'vouchers_applied' => $applied,
            'vouchers_applied_total' => round(array_sum(array_column($applied, 'amount')), 2),
            'voucher_encashments' => $encashed,
            'voucher_encashed_value' => round(array_sum(array_column($encashed, 'face_value')), 2),
            'voucher_commission' => round(array_sum(array_column($encashed, 'commission')), 2),
        ];
    }

    /**
     * Till sales belonging to this shift that the server holds but has not
     * turned into invoices.
     *
     * `sync_issues` are the ones a manager still has to deal with: the
     * customer left with the goods, so their cash is in the drawer with no
     * invoice behind it, and the count will not reconcile to the invoices
     * until the manager resolves them. `sync_pending` are still being posted.
     * The close dialog shows the first as a warning (closing stays allowed —
     * the sale is safe on the server) and blocks on the second.
     *
     * @return array{sync_pending: int, sync_issues: array<int, array<string, mixed>>}
     */
    public function syncSummary(PosSession $session): array
    {
        $rows = QueuedSale::withoutGlobalScope(BranchScope::class)
            ->where('pos_session_id', $session->id)
            ->whereIn('status', [QueuedSale::RECEIVED, QueuedSale::PROCESSING, QueuedSale::NEEDS_REVIEW])
            ->orderBy('sold_at')
            ->get(['id', 'reference', 'uuid', 'status', 'reason_code', 'error', 'expected_total', 'sold_at']);

        return [
            'sync_pending' => $rows->whereIn('status', [QueuedSale::RECEIVED, QueuedSale::PROCESSING])->count(),
            'sync_issues' => $rows->where('status', QueuedSale::NEEDS_REVIEW)->map(fn (QueuedSale $sale): array => [
                'id' => $sale->id,
                'reference' => $sale->reference ?: substr($sale->uuid, -8),
                'total' => (float) $sale->expected_total,
                'reason' => $sale->reason_code,
                'message' => $sale->error,
                'time' => $sale->sold_at?->format('H:i'),
            ])->values()->all(),
        ];
    }
}
