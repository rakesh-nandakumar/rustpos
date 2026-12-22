<?php

namespace App\Services;

use App\Models\Sales\CashMovement;
use App\Models\Sales\PosSession;
use App\Models\Scopes\BranchScope;
use App\Support\TillCash;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The open-to-close story of a till session, as the Till History screen and
 * its printouts (80mm, A4, PDF) tell it.
 *
 * The cash figures come from {@see PosSessionService::reconciliation()}, the
 * one place that already builds the Z-report, so a reprint from history
 * agrees to the cent with the slip printed at the counter when the till was
 * closed. On top of that this adds the parts only a history view needs: what
 * was sold on the shift across every payment method (cash is only one
 * tender), and a chronological activity log of every movement through the
 * drawer, with a running balance, between opening and closing.
 */
class TillHistoryService
{
    public function __construct(private readonly PosSessionService $sessions) {}

    /**
     * Everything the detail page and the printouts render for one session.
     *
     * @return array{reconciliation: array<string, mixed>, sales: array<string, mixed>, activity: array<int, array<string, mixed>>, is_open: bool, duration: ?string}
     */
    public function detail(PosSession $session): array
    {
        $session->loadMissing(['till.branch', 'branch', 'status', 'openedBy', 'closedBy']);

        $reconciliation = $this->sessions->reconciliation($session);
        if (TillCash::normalOnly()) {
            $cash = app(CashMovementService::class);
            $ta = $cash->taCash($session);
            $reconciliation['opening_balance'] = $cash->normalOpeningBalance($session);
            $reconciliation['sales_cash'] = round($reconciliation['sales_cash'] - $ta['sales'], 2);
            $reconciliation['refunds'] = round($reconciliation['refunds'] - $ta['refunds'], 2);
            $reconciliation['expected_balance'] = $cash->normalExpectedBalance($session);
            $reconciliation['counted_balance'] = $session->closing_balance !== null
                ? $cash->normalClosingBalance($session)
                : null;
            $reconciliation['variance'] = $reconciliation['counted_balance'] !== null
                ? round($reconciliation['counted_balance'] - $reconciliation['expected_balance'], 2)
                : null;
        }

        return [
            'reconciliation' => $reconciliation,
            'sales' => $this->salesSummary($session),
            'activity' => $this->activity($session),
            'is_open' => $session->isOpen(),
            'duration' => $this->duration($session),
        ];
    }

    /**
     * The date-range report: every session's detail in the order given, plus
     * the period totals across them. Opening, expected and counted cash are
     * per-drawer figures, so they are not added up. Only the flows (sales,
     * refunds, pay-ins, pay-outs) and the net variance are.
     *
     * @param  iterable<PosSession>  $sessions
     * @return array{sessions: array<int, array{session: PosSession, detail: array<string, mixed>}>, totals: array<string, mixed>}
     */
    public function report(iterable $sessions): array
    {
        $rows = [];
        $totals = [
            'sessions' => 0,
            'open' => 0,
            'invoice_count' => 0,
            'sales_total' => 0.0,
            'sales_cash' => 0.0,
            'refunds' => 0.0,
            'cash_in' => 0.0,
            'cash_out' => 0.0,
            'voucher_payouts' => 0.0,
            'vouchers_applied_count' => 0,
            'vouchers_applied_total' => 0.0,
            'variance' => 0.0,
            'by_method' => [],
        ];

        foreach ($sessions as $session) {
            $detail = $this->detail($session);
            $rows[] = ['session' => $session, 'detail' => $detail];

            $r = $detail['reconciliation'];
            $totals['sessions']++;
            $totals['open'] += $detail['is_open'] ? 1 : 0;
            $totals['invoice_count'] += $detail['sales']['invoice_count'];
            $totals['sales_total'] += $detail['sales']['total'];
            $totals['sales_cash'] += $r['sales_cash'];
            $totals['refunds'] += $r['refunds'];
            $totals['cash_in'] += $r['cash_in'];
            $totals['cash_out'] += $r['cash_out'];
            $totals['voucher_payouts'] += (float) ($r['voucher_payouts'] ?? 0);
            $totals['vouchers_applied_count'] += count($r['vouchers_applied'] ?? []);
            $totals['vouchers_applied_total'] += (float) ($r['vouchers_applied_total'] ?? 0);
            $totals['variance'] += (float) ($r['variance'] ?? 0);

            foreach ($detail['sales']['by_method'] as $method) {
                $totals['by_method'][$method['name']] = ($totals['by_method'][$method['name']] ?? 0) + $method['amount'];
            }
        }

        foreach (['sales_total', 'sales_cash', 'refunds', 'cash_in', 'cash_out', 'voucher_payouts', 'vouchers_applied_total', 'variance'] as $key) {
            $totals[$key] = round($totals[$key], 2);
        }

        $totals['by_method'] = collect($totals['by_method'])
            ->map(fn (float $amount, string $name): array => ['name' => $name, 'amount' => round($amount, 2)])
            ->values()
            ->all();

        return ['sessions' => $rows, 'totals' => $totals];
    }

    /**
     * What the shift sold: invoice count, total, and the split by payment
     * method. Cash sales on the reconciliation only count what went into the
     * drawer; this counts the whole sale, cards and transfers included.
     *
     * Deleted invoices and deleted payments are left out, the same as the
     * invoice list does.
     *
     * @return array{invoice_count: int, total: float, by_method: array<int, array{name: string, amount: float}>}
     */
    public function salesSummary(PosSession $session): array
    {
        // Invoice is BranchScoped, but the session already fixes the branch.
        // Keeping the scope would hide a session's invoices whenever the
        // user's current branch is a different one.
        $invoices = $session->invoices()->withoutGlobalScope(BranchScope::class);

        $byMethod = DB::table('transaction_claims as c')
            ->join('invoices as i', 'i.id', '=', 'c.invoice_id')
            ->join('transactions as t', 't.id', '=', 'c.transaction_id')
            ->leftJoin('payment_methods as m', 'm.id', '=', 't.payment_method_id')
            ->where('i.pos_session_id', $session->id)
            ->whereNull('i.deleted_at')
            ->whereNull('t.deleted_at')
            ->groupBy('m.id', 'm.name', 'm.sort_order')
            ->orderBy('m.sort_order')
            ->selectRaw('m.name as name, SUM(c.amount) as amount')
            ->get()
            ->map(fn ($row): array => [
                'name' => $row->name ?? 'Unknown',
                'amount' => round((float) $row->amount, 2),
            ])
            ->all();

        return [
            'invoice_count' => (clone $invoices)->count(),
            'total' => round((float) (clone $invoices)->sum('net_total'), 2),
            'by_method' => $byMethod,
        ];
    }

    /**
     * Every event in the drawer from opening to closing, oldest first: the
     * opening float, each cash movement (sales, refunds, pay-ins, pay-outs)
     * and the count at close. Each movement carries the drawer balance just
     * after it, so a reader can see where a shortage crept in.
     *
     * @return array<int, array{kind: string, at: ?CarbonInterface, label: string, detail: ?string, by: ?string, in: ?float, out: ?float, balance: ?float}>
     */
    public function activity(PosSession $session): array
    {
        $session->loadMissing(['cashMovements.reason:id,name', 'cashMovements.creator:id,name', 'openedBy', 'closedBy']);

        $normalOnly = TillCash::normalOnly();
        $cash = app(CashMovementService::class);
        $balance = $normalOnly
            ? $cash->normalOpeningBalance($session)
            : (float) $session->opening_balance;

        $events = [[
            'kind' => 'opened',
            'at' => $session->opened_at,
            'label' => 'Till opened',
            'detail' => $session->opening_note ?: 'Opening float counted into the drawer',
            'by' => $session->openedBy?->name,
            'in' => null,
            'out' => null,
            'balance' => round($balance, 2),
        ]];

        $movements = $session->cashMovements->sortBy([['created_at', 'asc'], ['id', 'asc']]);

        foreach ($movements as $movement) {
            $amount = (float) $movement->amount;
            $isIn = $movement->type === CashMovement::IN;
            $balance += $isIn ? $amount : -$amount;

            $events[] = [
                'kind' => $movement->source ?? CashMovement::SOURCE_MANUAL,
                'at' => $movement->created_at,
                'label' => $this->movementLabel($movement),
                'detail' => collect([$movement->reason?->name, $movement->note])->filter()->implode(' · ') ?: null,
                'by' => $movement->creator?->name,
                'in' => $isIn ? round($amount, 2) : null,
                'out' => $isIn ? null : round($amount, 2),
                'balance' => round($balance, 2),
            ];
        }

        if (! $session->isOpen() && $session->closed_at !== null) {
            $closingBalance = $normalOnly
                ? $cash->normalClosingBalance($session)
                : (float) $session->closing_balance;
            $variance = $normalOnly
                ? round($closingBalance - $cash->normalExpectedBalance($session), 2)
                : ($session->variance !== null ? (float) $session->variance : null);

            $events[] = [
                'kind' => 'closed',
                'at' => $session->closed_at,
                'label' => 'Till closed',
                'detail' => collect([
                    $session->closing_balance !== null ? 'Counted '.number_format($closingBalance, 2) : null,
                    $variance !== null && abs($variance) > 0.001
                        ? ($variance > 0 ? 'over by ' : 'short by ').number_format(abs($variance), 2)
                        : ($variance !== null ? 'balanced' : null),
                    $session->close_note,
                ])->filter()->implode(' · ') ?: null,
                'by' => $session->closedBy?->name,
                'in' => null,
                'out' => null,
                'balance' => $session->closing_balance !== null ? round($closingBalance, 2) : null,
            ];
        }

        return $events;
    }

    /**
     * How long the till was open, e.g. "8h 12m". An open session counts up
     * to now.
     */
    public function duration(PosSession $session): ?string
    {
        if ($session->opened_at === null) {
            return null;
        }

        $minutes = (int) $session->opened_at->diffInMinutes($session->closed_at ?? now());

        return intdiv($minutes, 60).'h '.($minutes % 60).'m';
    }

    private function movementLabel(CashMovement $movement): string
    {
        return match (true) {
            $movement->source === CashMovement::SOURCE_SALE => 'Cash sale',
            $movement->source === CashMovement::SOURCE_REFUND => 'Cash refund',
            $movement->source === CashMovement::SOURCE_VOUCHER => 'Voucher cash-out',
            $movement->type === CashMovement::IN => 'Cash in',
            $movement->type === CashMovement::OUT => 'Cash out',
            default => 'Cash refund',
        };
    }
}
