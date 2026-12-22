<?php

namespace App\Services;

use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\SalesOrder;
use App\Models\Scopes\BranchScope;
use App\Support\TillCash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Every cash movement gets its own ledger row — the till balance is always
 * derived from this ledger (opening balance + in - out - refunds), never
 * hand-updated on a `balance` column.
 */
class CashMovementService
{
    /**
     * A manual cash withdrawal (paid-out) from the till drawer. Requires a
     * reason — the real audit trail, not just a free-text note. The drawer can
     * never go negative: a withdrawal that exceeds what is actually expected
     * in the till is refused up front.
     */
    public function withdraw(PosSession $session, float $amount, int $reasonId, ?string $note): CashMovement
    {
        if (! $session->isOpen()) {
            throw new RuntimeException('Cannot withdraw cash: the till session is not open.');
        }

        if ($amount <= 0) {
            throw new RuntimeException('Withdrawal amount must be greater than zero.');
        }

        $available = $this->expectedBalance($session);
        if ($amount > $available) {
            // Without pos.view_till_cash the drawer balance is not named (TillCash).
            throw new RuntimeException(TillCash::visibleTo()
                ? 'Cannot withdraw more than the available till balance of '.number_format($available, 2).'.'
                : 'That is more than the till holds. Check the amount.'
            );
        }

        return DB::transaction(function () use ($session, $amount, $reasonId, $note) {
            $session = app(PosSessionService::class)->lockCashierOpen((int) $session->id);
            $available = $this->expectedBalance($session);
            if ($amount > $available) {
                throw new RuntimeException(TillCash::visibleTo()
                    ? 'Cannot withdraw more than the available till balance of '.number_format($available, 2).'.'
                    : 'That is more than the till holds. Check the amount.');
            }
            $movement = CashMovement::create([
                'pos_session_id' => $session->id,
                'type' => CashMovement::OUT,
                'source' => CashMovement::SOURCE_MANUAL,
                'amount' => $amount,
                'reason_id' => $reasonId,
                'note' => $note,
                'created_by' => Auth::id(),
                'created_at' => now(),
            ]);

            AuditLog::record('cash_movement.withdrawn', $movement, [
                'till_session_id' => $session->id,
                'amount' => (string) $amount,
                'reason' => $movement->reason?->name,
            ]);

            return $movement;
        });
    }

    /**
     * A manual cash-in (pay-in) to the till drawer — a float top-up, or petty
     * cash being returned. The reason is optional here, unlike a withdrawal:
     * money arriving in the drawer is far less sensitive than money leaving it.
     */
    public function cashIn(PosSession $session, float $amount, ?string $note, ?int $reasonId = null): CashMovement
    {
        if (! $session->isOpen()) {
            throw new RuntimeException('Cannot add cash: the till session is not open.');
        }

        if ($amount <= 0) {
            throw new RuntimeException('Cash-in amount must be greater than zero.');
        }

        return DB::transaction(function () use ($session, $amount, $note, $reasonId) {
            app(PosSessionService::class)->lockCashierOpen((int) $session->id);
            $movement = CashMovement::create([
                'pos_session_id' => $session->id,
                'type' => CashMovement::IN,
                'source' => CashMovement::SOURCE_MANUAL,
                'amount' => $amount,
                'reason_id' => $reasonId,
                'note' => $note,
                'created_by' => Auth::id(),
                'created_at' => now(),
            ]);

            AuditLog::record('cash_movement.cash_in', $movement, [
                'till_session_id' => $session->id,
                'amount' => (string) $amount,
                'reason' => $movement->reason?->name,
            ]);

            return $movement;
        });
    }

    /**
     * Records the cash portion of a completed sale — called automatically
     * from InvoiceService::create(), never user-facing. Only the amount
     * actually settled in cash enters the till; card/bank/cheque splits
     * never touch this ledger.
     */
    public function recordSaleCash(Invoice $invoice, float $cashAmount): void
    {
        if ($cashAmount <= 0.001 || ! $invoice->pos_session_id) {
            return;
        }

        CashMovement::create([
            'pos_session_id' => $invoice->pos_session_id,
            'type' => CashMovement::IN,
            'source' => CashMovement::SOURCE_SALE,
            'invoice_id' => $invoice->id,
            'amount' => round($cashAmount, 2),
            'note' => "Sale {$invoice->invoice_number}",
            'created_by' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    /** Remove the cash-in posted for an invoice being reversed. */
    public function removeReversedInvoiceCash(Invoice $invoice): void
    {
        CashMovement::query()
            ->where('source', CashMovement::SOURCE_SALE)
            ->where(function ($query) use ($invoice): void {
                $query->where('invoice_id', $invoice->id)
                    ->orWhere(function ($legacy) use ($invoice): void {
                        $legacy->whereNull('invoice_id')
                            ->where('pos_session_id', $invoice->pos_session_id)
                            ->where('note', 'Sale '.$invoice->invoice_number);
                    });
            })
            ->delete();
    }

    /**
     * Records a cash advance taken against a sales order — called from
     * SalesOrderService the moment the advance is recorded, never at
     * conversion. The money is physically in the drawer from that moment, so
     * that is when the till has to know about it; conversion later replays
     * the advance into the invoice's own books (PaymentService) but must not
     * re-enter it here. Filed under the `sale` source so it lands on the
     * shift's "sales cash" line alongside POS takings, which is what it is.
     */
    public function recordOrderCash(SalesOrder $order, PosSession $session, float $cashAmount, ?string $note = null): CashMovement
    {
        if (! $session->isOpen()) {
            throw new RuntimeException('Cannot bank cash: the till session is not open.');
        }

        if ($cashAmount <= 0.001) {
            throw new RuntimeException('Cash amount must be greater than zero.');
        }

        return CashMovement::create([
            'pos_session_id' => $session->id,
            'type' => CashMovement::IN,
            'source' => CashMovement::SOURCE_SALE,
            'amount' => round($cashAmount, 2),
            'note' => $note ?? "Order {$order->order_number} advance",
            'created_by' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    /**
     * The cash of an advance removed from an order leaving the drawer again
     * — called from SalesOrderService when an advance is taken off an order
     * after the shift that took it has already closed, so the original row
     * can no longer simply be deleted. A refund-type row on the session that
     * is open NOW, so the shift the money actually left reconciles.
     */
    public function recordOrderCashReversal(SalesOrder $order, PosSession $session, float $cashAmount): CashMovement
    {
        if (! $session->isOpen()) {
            throw new RuntimeException('Cannot return cash: the till session is not open.');
        }

        return CashMovement::create([
            'pos_session_id' => $session->id,
            'type' => CashMovement::CASH_REFUND,
            'source' => CashMovement::SOURCE_REFUND,
            'amount' => round($cashAmount, 2),
            'note' => "Order {$order->order_number} advance returned",
            'created_by' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    /**
     * Records the cash portion of a refund against a specific open till
     * session — called automatically from ReturnService::create(). Returns
     * don't carry their own `pos_session_id` (they're not always processed
     * at a till), so the caller resolves and passes the session explicitly.
     * The caller is responsible for refusing the refund up front when no
     * session is open for the branch — see ReturnService::create() — so an
     * open $session is guaranteed here, never optional.
     */
    public function recordRefundCash(ReturnDoc $return, PosSession $session, float $cashAmount): void
    {
        if ($cashAmount <= 0.001) {
            return;
        }

        CashMovement::create([
            'pos_session_id' => $session->id,
            'type' => CashMovement::CASH_REFUND,
            'source' => CashMovement::SOURCE_REFUND,
            'return_id' => $return->id,
            'amount' => round($cashAmount, 2),
            'note' => "Return {$return->return_number}",
            'created_by' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    /**
     * Expected cash in the drawer right now: opening balance plus every
     * cash movement recorded against the session since it opened.
     *
     * Single aggregated query (was 3 separate SUMs) — the cash_movements
     * table grows per shift and was the bottleneck for "owner takes out"
     * (cash withdrawal) latency.
     */
    public function expectedBalance(PosSession $session): float
    {
        $sums = DB::table('cash_movements')
            ->where('pos_session_id', $session->id)
            ->selectRaw("
                SUM(CASE WHEN type = '".CashMovement::IN."' THEN amount ELSE 0 END) as sum_in,
                SUM(CASE WHEN type = '".CashMovement::OUT."' THEN amount ELSE 0 END) as sum_out,
                SUM(CASE WHEN type = '".CashMovement::CASH_REFUND."' THEN amount ELSE 0 END) as sum_refunds
            ")
            ->first();

        $in = (float) ($sums->sum_in ?? 0);
        $out = (float) ($sums->sum_out ?? 0);
        $refunds = (float) ($sums->sum_refunds ?? 0);

        return round((float) $session->opening_balance + $in - $out - $refunds, 2);
    }

    public function taCash(PosSession $session): array
    {
        return $this->taCashForSessions([$session->id]);
    }

    /** @param  list<int>  $sessionIds
     * @return array{sales: float, refunds: float}
     */
    private function taCashForSessions(array $sessionIds): array
    {
        $sales = (float) DB::table('cash_movements as m')
            ->join('invoices as i', 'i.id', '=', 'm.invoice_id')
            ->whereIn('m.pos_session_id', $sessionIds)
            ->where('m.type', CashMovement::IN)
            ->where('i.is_ta_invoice', true)
            ->sum('m.amount');

        $refunds = (float) DB::table('cash_movements as m')
            ->whereIn('m.pos_session_id', $sessionIds)
            ->where('m.type', CashMovement::CASH_REFUND)
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('return_items as ri')
                ->join('invoices as i', 'i.id', '=', 'ri.invoice_id')
                ->whereColumn('ri.return_id', 'm.return_id')
                ->where('i.is_ta_invoice', true))
            ->sum('m.amount');

        return ['sales' => round($sales, 2), 'refunds' => round($refunds, 2)];
    }

    public function normalOpeningBalance(PosSession $session): float
    {
        if ($session->normal_cash_carry_forward === false) {
            return (float) $session->opening_balance;
        }

        $previousSessions = PosSession::withoutGlobalScope(BranchScope::class)
            ->where('till_id', $session->till_id)
            ->where('id', '<', $session->id)
            ->whereNotNull('closing_balance')
            ->where('closed_at', '<=', $session->opened_at)
            ->orderByDesc('closed_at')
            ->orderByDesc('id')
            ->get(['id', 'till_id', 'opened_at', 'closed_at', 'opening_balance', 'closing_balance', 'normal_cash_carry_forward']);

        $current = $session;
        $carriedSessions = [];
        foreach ($previousSessions as $previous) {
            if ($previous->closed_at->greaterThan($current->opened_at)) {
                continue;
            }

            // Legacy sessions have no explicit choice; matching balances
            // indicate that their opening was carried from the previous shift.
            $carried = $current->normal_cash_carry_forward
                ?? (round((float) $current->opening_balance - (float) $previous->closing_balance, 2) === 0.0);
            if (! $carried) {
                break;
            }

            $carriedSessions[] = (int) $previous->id;
            $current = $previous;
        }

        if ($carriedSessions === []) {
            return (float) $session->opening_balance;
        }

        $difference = 0.0;
        foreach (array_chunk($carriedSessions, 500) as $ids) {
            $ta = $this->taCashForSessions($ids);
            $difference += $ta['sales'] - $ta['refunds'];
        }

        return round((float) $session->opening_balance - $difference, 2);
    }

    public function normalClosingBalance(PosSession $session): float
    {
        $ta = $this->taCash($session);
        $openingDifference = (float) $session->opening_balance - $this->normalOpeningBalance($session);

        return round((float) $session->closing_balance - $openingDifference - $ta['sales'] + $ta['refunds'], 2);
    }

    public function normalExpectedBalance(PosSession $session): float
    {
        $ta = $this->taCash($session);
        $openingDifference = (float) $session->opening_balance - $this->normalOpeningBalance($session);

        return round($this->expectedBalance($session) - $openingDifference - $ta['sales'] + $ta['refunds'], 2);
    }
}
