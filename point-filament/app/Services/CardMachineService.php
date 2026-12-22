<?php

namespace App\Services;

use App\Models\Lookups\PaymentMethod;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CardMachine;
use App\Models\Sales\CardMachineMovement;
use App\Models\Sales\CardMachineSettlement;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\Transaction;
use App\Models\Scopes\BranchScope;
use App\Support\ReasonOptions;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The card machine ledger — the card-terminal counterpart of
 * CashMovementService. Every change to what a machine holds is its own
 * `card_machine_movements` row, and its expected balance (what the bank should
 * still settle) is always the sum of that ledger: card sales in; reversals,
 * refunds and settlements out; adjustments and settlement variances either
 * way. Nothing is ever hand-edited on a balance column.
 *
 * There is no shift: a terminal is not opened with a float and counted at the
 * end. What the till's close does for cash, settle() does for a machine —
 * the bank's settled figure is compared with what the ledger expected and any
 * difference is either explained and written off, or carried to the next
 * settlement (a sale that fell after the batch cut-off).
 */
class CardMachineService
{
    // ─────────────────────────────────────────────────────────────────────
    // Which machine a card tender was taken on
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Whether a card tender in this branch has to name its machine: as soon
     * as the branch has an active one. A business with no card machines set
     * up takes cards exactly as before.
     */
    public function requiresMachine(?int $branchId): bool
    {
        return $branchId !== null && CardMachine::activeForBranch($branchId)->isNotEmpty();
    }

    /**
     * The machine a card tender names, checked against the branch it was
     * taken in, or null when it names none.
     *
     * A machine switched off since the sale was rung up is still accepted:
     * the card was paid on it, and a till sale posted late (QueuedSaleProcessor)
     * must not be refused for it. Only a deleted machine, or one from another
     * branch, is refused.
     *
     * @throws RuntimeException
     */
    public function machineForPayment(mixed $machineId, ?int $branchId, bool $required = false): ?CardMachine
    {
        if ($machineId === null || $machineId === '' || (int) $machineId === 0) {
            if ($required && $this->requiresMachine($branchId)) {
                throw new RuntimeException('Choose the card machine the card was paid on.');
            }

            return null;
        }

        $machine = CardMachine::withoutGlobalScope(BranchScope::class)->find((int) $machineId);

        if (! $machine) {
            throw new RuntimeException('That card machine no longer exists. Choose another one.');
        }

        if ($branchId !== null && (int) $machine->branch_id !== $branchId) {
            throw new RuntimeException("Card machine {$machine->name} belongs to another branch. Choose one of this branch's machines.");
        }

        return $machine;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Payments and refunds (written by PaymentService / ReturnService)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * A card payment taken on a machine — called as each card transaction is
     * created (PaymentService). Nothing for a payment that names no machine.
     */
    public function recordPayment(Transaction $transaction, ?Invoice $invoice = null): void
    {
        if (! $transaction->card_machine_id || (float) $transaction->amount <= 0.001) {
            return;
        }

        CardMachineMovement::create([
            'card_machine_id' => $transaction->card_machine_id,
            'type' => CardMachineMovement::IN,
            'source' => CardMachineMovement::SOURCE_SALE,
            'amount' => round((float) $transaction->amount, 2),
            'transaction_id' => $transaction->id,
            'invoice_id' => $invoice?->id,
            'pos_session_id' => $invoice?->pos_session_id ?? $transaction->pos_session_id,
            'reference' => $transaction->reference,
            'note' => $invoice ? "Sale {$invoice->invoice_number}" : "Payment {$transaction->transaction_number}",
            'created_by' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    /**
     * A card payment taken off its machine again — its transaction was deleted
     * (a payment voided or corrected at the till, an invoice deleted). Called
     * from Transaction's `deleted` event, so every path that removes a payment
     * is covered. Safe to call twice: what is no longer standing is not
     * reversed again.
     */
    public function reverseTransaction(Transaction $transaction): void
    {
        $this->syncTransaction($transaction, gone: true);
    }

    /** A deleted card payment brought back: it is on its machine again. */
    public function restoreTransaction(Transaction $transaction): void
    {
        $this->syncTransaction($transaction);
    }

    /**
     * Make each machine hold exactly what a payment should leave on it: its
     * amount on the machine it names while it is a live card payment, and
     * nothing anywhere else. The difference is written as a sale (on) or a
     * reversal (off), so the statement shows every change. Called when a
     * payment is deleted or restored, and when one is edited after it was
     * taken (its amount, its method or its machine: Transaction's `updated`
     * event).
     *
     * @param  bool  $gone  the payment is being deleted
     */
    public function syncTransaction(Transaction $transaction, bool $gone = false): void
    {
        $isCard = $transaction->payment_method_id
            && PaymentMethod::query()->whereKey($transaction->payment_method_id)->value('code') === PaymentMethod::CARD;

        $should = [];
        if (! $gone && ! $transaction->trashed() && $isCard && $transaction->card_machine_id && (float) $transaction->amount > 0.001) {
            $should[(int) $transaction->card_machine_id] = round((float) $transaction->amount, 2);
        }

        $standing = $this->standingByMachine($transaction);

        // The payment's first entry: the sale and shift it belongs to, so a
        // correction nets out on the same Z-report.
        $original = CardMachineMovement::query()
            ->where('transaction_id', $transaction->id)
            ->where('source', CardMachineMovement::SOURCE_SALE)
            ->oldest('id')
            ->first();

        $what = match (true) {
            $gone || $transaction->trashed() => 'reversed',
            $original === null => 'taken',
            $transaction->wasChanged(['amount', 'payment_method_id', 'card_machine_id']) => 'corrected',
            default => 'restored',
        };

        foreach (array_unique([...array_keys($standing), ...array_keys($should)]) as $machineId) {
            $difference = round(($should[$machineId] ?? 0.0) - ($standing[$machineId] ?? 0.0), 2);

            if (abs($difference) <= 0.001) {
                continue;
            }

            CardMachineMovement::create([
                'card_machine_id' => $machineId,
                'type' => $difference > 0 ? CardMachineMovement::IN : CardMachineMovement::OUT,
                'source' => $difference > 0 ? CardMachineMovement::SOURCE_SALE : CardMachineMovement::SOURCE_REVERSAL,
                'amount' => abs($difference),
                'transaction_id' => $transaction->id,
                'invoice_id' => $original?->invoice_id,
                'pos_session_id' => $original?->pos_session_id ?? $transaction->pos_session_id,
                'reference' => $transaction->reference,
                'note' => 'Payment '.$transaction->transaction_number.' '.$what
                    .($original?->note ? ' ('.$original->note.')' : ''),
                'created_by' => Auth::id(),
                'created_at' => now(),
            ]);
        }
    }

    /**
     * How much of a payment is on each machine right now.
     *
     * @return array<int, float> machine id => amount standing
     */
    private function standingByMachine(Transaction $transaction): array
    {
        return DB::table('card_machine_movements')
            ->where('transaction_id', $transaction->id)
            ->groupBy('card_machine_id')
            ->selectRaw("
                card_machine_id,
                SUM(CASE WHEN source = '".CardMachineMovement::SOURCE_SALE."' THEN amount ELSE 0 END)
                - SUM(CASE WHEN source = '".CardMachineMovement::SOURCE_REVERSAL."' THEN amount ELSE 0 END) as standing
            ")
            ->pluck('standing', 'card_machine_id')
            ->map(fn ($amount): float => round((float) $amount, 2))
            ->all();
    }

    /**
     * Money given back to a customer's card through a machine — called from
     * ReturnService for a card refund. A refund on the terminal is netted off
     * the batch, so it comes off what the bank will settle.
     */
    public function recordRefund(ReturnDoc $return, CardMachine $machine, float $amount, ?int $posSessionId = null): void
    {
        if ($amount <= 0.001) {
            return;
        }

        CardMachineMovement::create([
            'card_machine_id' => $machine->id,
            'type' => CardMachineMovement::OUT,
            'source' => CardMachineMovement::SOURCE_REFUND,
            'amount' => round($amount, 2),
            'return_id' => $return->id,
            'pos_session_id' => $posSessionId,
            'note' => "Return {$return->return_number}",
            'created_by' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    /**
     * A card refund undone — its return was deleted, so the money the machine
     * gave back is counted on it again. Written as a refund row going the other
     * way, against the same return; safe to call twice.
     */
    public function reverseRefund(ReturnDoc $return): void
    {
        $row = DB::table('card_machine_movements')
            ->where('return_id', $return->id)
            ->where('source', CardMachineMovement::SOURCE_REFUND)
            ->groupBy('card_machine_id')
            ->selectRaw("card_machine_id,
                SUM(CASE WHEN type = '".CardMachineMovement::OUT."' THEN amount ELSE -amount END) as standing")
            ->get();

        foreach ($row as $line) {
            if ((float) $line->standing <= 0.001) {
                continue;
            }

            CardMachineMovement::create([
                'card_machine_id' => $line->card_machine_id,
                'type' => CardMachineMovement::IN,
                'source' => CardMachineMovement::SOURCE_REFUND,
                'amount' => round((float) $line->standing, 2),
                'return_id' => $return->id,
                'note' => "Return {$return->return_number} deleted — card refund reversed",
                'created_by' => Auth::id(),
                'created_at' => now(),
            ]);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Corrections and settlements (back office)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Corrects a machine's balance by hand — a card sale taken on the terminal
     * but never rung through the POS, one voided on the terminal, one recorded
     * on the wrong machine. Always with a reason, either way: unlike cash, a
     * card balance only moves when the bank moves money, so every correction
     * is an exception worth explaining. A correction out can never take the
     * machine below nothing.
     *
     * @param  'in'|'out'  $direction
     */
    public function adjust(CardMachine $machine, string $direction, float $amount, ?string $reason, ?string $note = null): CardMachineMovement
    {
        if (! in_array($direction, [CardMachineMovement::IN, CardMachineMovement::OUT], true)) {
            throw new RuntimeException('Choose whether the adjustment adds to the machine or takes off it.');
        }

        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RuntimeException('The adjustment must be greater than zero.');
        }

        [$reason, $note] = $this->explained($reason, $note, ReasonOptions::cardMachineAdjustment(), 'Choose why the balance is being adjusted.');

        return DB::transaction(function () use ($machine, $direction, $amount, $reason, $note): CardMachineMovement {
            $machine = $this->lock($machine);

            if ($direction === CardMachineMovement::OUT) {
                $available = $this->expectedBalance($machine);
                if ($amount > $available + 0.001) {
                    throw new RuntimeException(
                        'Cannot take off more than the machine\'s expected balance of '.number_format($available, 2).'.'
                    );
                }
            }

            $movement = CardMachineMovement::create([
                'card_machine_id' => $machine->id,
                'type' => $direction,
                'source' => CardMachineMovement::SOURCE_ADJUSTMENT,
                'amount' => $amount,
                'reason' => $reason,
                'note' => ReasonOptions::combine($reason, $note, ReasonOptions::cardMachineAdjustment()),
                'created_by' => Auth::id(),
                'created_at' => now(),
            ]);

            AuditLog::record('card_machine.adjusted', $machine, [
                'direction' => $direction,
                'amount' => (string) $amount,
                'reason' => $movement->note,
                'balance_after' => (string) $this->expectedBalance($machine),
            ]);

            return $movement;
        });
    }

    /**
     * Records a settlement — the machine's batch settled to the bank, or money
     * otherwise withdrawn off it — against what the ledger expected.
     *
     * The settled amount is the terminal's settlement slip (or the bank's
     * credit). When it does not match the expected balance the difference
     * needs a reason, as a till's count does, and then:
     *
     *  - settled MORE than expected: the surplus is written off as a variance
     *    in, so the machine ends on nothing;
     *  - settled LESS: written off as a variance out (the machine ends on
     *    nothing), or, with $carryForward, left on the machine for the next
     *    settlement — the usual case of a sale made after the batch cut-off.
     *
     * The bank's commission is recorded for the bank reconciliation (the net
     * that reaches the account); it does not touch the machine's balance,
     * because the terminal settles the gross.
     *
     * @param  array{settled_amount: float|int|string, fee_amount?: float|int|string|null, batch_number?: ?string, bank_reference?: ?string, reason?: ?string, note?: ?string, carry_forward?: bool, settled_at?: CarbonInterface|string|null}  $data
     */
    public function settle(CardMachine $machine, array $data): CardMachineSettlement
    {
        $settled = round((float) ($data['settled_amount'] ?? 0), 2);
        $fee = round((float) ($data['fee_amount'] ?? 0), 2);

        if ($settled < 0) {
            throw new RuntimeException('The settled amount cannot be negative.');
        }
        if ($fee < 0 || $fee > $settled + 0.001) {
            throw new RuntimeException('The bank commission must be between zero and the settled amount.');
        }

        return DB::transaction(function () use ($machine, $data, $settled, $fee): CardMachineSettlement {
            $machine = $this->lock($machine);
            $expected = $this->expectedBalance($machine);

            if ($settled <= 0.001 && abs($expected) <= 0.001) {
                throw new RuntimeException("Card machine {$machine->name} has nothing to settle.");
            }

            $variance = round($settled - $expected, 2);
            $reason = null;
            $note = trim((string) ($data['note'] ?? '')) ?: null;

            if (abs($variance) > 0.001) {
                [$reason, $note] = $this->explained(
                    $data['reason'] ?? null,
                    $note,
                    ReasonOptions::cardMachineVariance(),
                    'The settled amount ('.number_format($settled, 2).') does not match the expected balance ('
                        .number_format($expected, 2).'). Choose a reason for the '.($variance > 0 ? 'surplus' : 'shortfall').'.',
                );
            } else {
                $variance = 0.0;
            }

            // Only a shortfall can wait for the next batch; a surplus is money
            // the ledger never knew about and is always explained now.
            $carried = $variance < 0 && ! empty($data['carry_forward']) ? round(-$variance, 2) : 0.0;
            $settledAt = $data['settled_at'] ?? null;

            $settlement = CardMachineSettlement::create([
                'settlement_number' => app(DocumentNumberService::class)->next('card_settlement'),
                'card_machine_id' => $machine->id,
                'branch_id' => $machine->branch_id,
                'batch_number' => trim((string) ($data['batch_number'] ?? '')) ?: null,
                'expected_amount' => $expected,
                'settled_amount' => $settled,
                'variance' => $variance,
                'carried_forward' => $carried,
                'fee_amount' => $fee,
                'net_amount' => round($settled - $fee, 2),
                'reason' => $reason,
                'note' => $note,
                'bank_reference' => trim((string) ($data['bank_reference'] ?? '')) ?: null,
                'settled_at' => $settledAt ? Carbon::parse($settledAt) : now(),
                'settled_by' => Auth::id(),
            ]);

            $reference = $settlement->batch_number ? 'Batch '.$settlement->batch_number : null;

            if ($settled > 0.001) {
                CardMachineMovement::create([
                    'card_machine_id' => $machine->id,
                    'type' => CardMachineMovement::OUT,
                    'source' => CardMachineMovement::SOURCE_SETTLEMENT,
                    'amount' => $settled,
                    'settlement_id' => $settlement->id,
                    'reference' => $reference,
                    'note' => "Settlement {$settlement->settlement_number}",
                    'created_by' => Auth::id(),
                    'created_at' => now(),
                ]);
            }

            if (abs($variance) > 0.001 && $carried <= 0.001) {
                CardMachineMovement::create([
                    'card_machine_id' => $machine->id,
                    'type' => $variance > 0 ? CardMachineMovement::IN : CardMachineMovement::OUT,
                    'source' => CardMachineMovement::SOURCE_VARIANCE,
                    'amount' => abs($variance),
                    'settlement_id' => $settlement->id,
                    'reason' => $reason,
                    'reference' => $reference,
                    'note' => ReasonOptions::combine($reason, $note, ReasonOptions::cardMachineVariance()),
                    'created_by' => Auth::id(),
                    'created_at' => now(),
                ]);
            }

            AuditLog::record('card_machine.settled', $machine, [
                'settlement' => $settlement->settlement_number,
                'expected' => (string) $expected,
                'settled' => (string) $settled,
                'variance' => (string) $variance,
                'carried_forward' => (string) $carried,
                'fee' => (string) $fee,
                'reason' => ReasonOptions::combine($reason, $note, ReasonOptions::cardMachineVariance()),
            ]);

            return $settlement;
        });
    }

    // ─────────────────────────────────────────────────────────────────────
    // Balances and statements
    // ─────────────────────────────────────────────────────────────────────

    /**
     * What the bank should still settle for this machine: everything in less
     * everything out, as at $asOf (now when null). One aggregated query.
     */
    public function expectedBalance(CardMachine|int $machine, ?CarbonInterface $asOf = null): float
    {
        $id = $machine instanceof CardMachine ? $machine->id : $machine;

        $row = DB::table('card_machine_movements')
            ->where('card_machine_id', $id)
            ->when($asOf, fn ($q) => $q->where('created_at', '<', $asOf))
            ->selectRaw("
                SUM(CASE WHEN type = '".CardMachineMovement::IN."' THEN amount ELSE 0 END) as sum_in,
                SUM(CASE WHEN type = '".CardMachineMovement::OUT."' THEN amount ELSE 0 END) as sum_out
            ")
            ->first();

        return round((float) ($row->sum_in ?? 0) - (float) ($row->sum_out ?? 0), 2);
    }

    /**
     * Expected balances for several machines in one query, by machine id.
     *
     * @param  array<int, int>  $machineIds
     * @return array<int, float>
     */
    public function expectedBalances(array $machineIds): array
    {
        if ($machineIds === []) {
            return [];
        }

        return DB::table('card_machine_movements')
            ->whereIn('card_machine_id', $machineIds)
            ->groupBy('card_machine_id')
            ->selectRaw("card_machine_id,
                SUM(CASE WHEN type = '".CardMachineMovement::IN."' THEN amount ELSE -amount END) as balance")
            ->pluck('balance', 'card_machine_id')
            ->map(fn ($balance): float => round((float) $balance, 2))
            ->all() + array_fill_keys($machineIds, 0.0);
    }

    /**
     * A machine's statement for a period: the balance brought forward, what
     * moved by kind, and the balance carried at the end. The machine view page
     * and its printed statement read this.
     *
     * @return array{opening: float, sales: float, reversals: float, refunds: float, adjustments_in: float, adjustments_out: float, settlements: float, variance_in: float, variance_out: float, net_sales: float, closing: float, count: int}
     */
    public function statement(CardMachine $machine, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $rows = DB::table('card_machine_movements')
            ->where('card_machine_id', $machine->id)
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->groupBy('source', 'type')
            ->selectRaw('source, type, COUNT(*) as n, SUM(amount) as total')
            ->get();

        $sum = fn (string $source, ?string $type = null): float => round((float) $rows
            ->filter(fn ($row): bool => $row->source === $source && ($type === null || $row->type === $type))
            ->sum('total'), 2);

        $opening = $from ? $this->expectedBalance($machine, $from) : 0.0;
        $in = (float) $rows->where('type', CardMachineMovement::IN)->sum('total');
        $out = (float) $rows->where('type', CardMachineMovement::OUT)->sum('total');

        $sales = $sum(CardMachineMovement::SOURCE_SALE);
        $reversals = $sum(CardMachineMovement::SOURCE_REVERSAL);
        // A refund undone (its return deleted) is a refund row coming back in.
        $refunds = round($sum(CardMachineMovement::SOURCE_REFUND, CardMachineMovement::OUT)
            - $sum(CardMachineMovement::SOURCE_REFUND, CardMachineMovement::IN), 2);

        return [
            'opening' => round($opening, 2),
            'sales' => $sales,
            'reversals' => $reversals,
            'refunds' => $refunds,
            'net_sales' => round($sales - $reversals - $refunds, 2),
            'adjustments_in' => $sum(CardMachineMovement::SOURCE_ADJUSTMENT, CardMachineMovement::IN),
            'adjustments_out' => $sum(CardMachineMovement::SOURCE_ADJUSTMENT, CardMachineMovement::OUT),
            'settlements' => $sum(CardMachineMovement::SOURCE_SETTLEMENT),
            'variance_in' => $sum(CardMachineMovement::SOURCE_VARIANCE, CardMachineMovement::IN),
            'variance_out' => $sum(CardMachineMovement::SOURCE_VARIANCE, CardMachineMovement::OUT),
            'closing' => round($opening + $in - $out, 2),
            'count' => (int) $rows->sum('n'),
        ];
    }

    /**
     * What is waiting for the next settlement: the last settlement (null when
     * the machine was never settled), the balance it left on the machine (a
     * shortfall carried forward), and what has moved since — the figures the
     * next settlement slip should add up to.
     *
     * @return array{last: ?CardMachineSettlement, brought_forward: float, sales: float, reversals: float, refunds: float, adjustments: float, expected: float, since: ?Carbon, count: int}
     */
    public function sinceLastSettlement(CardMachine $machine): array
    {
        $last = CardMachineSettlement::withoutGlobalScopes()
            ->where('card_machine_id', $machine->id)
            ->latest('id')
            ->first();

        $afterId = $last
            ? (int) CardMachineMovement::query()->where('settlement_id', $last->id)->max('id')
            : 0;

        $base = DB::table('card_machine_movements')->where('card_machine_id', $machine->id);
        $signed = "SUM(CASE WHEN type = '".CardMachineMovement::IN."' THEN amount ELSE -amount END)";

        $broughtForward = $afterId > 0
            ? round((float) (clone $base)->where('id', '<=', $afterId)->selectRaw("{$signed} as b")->value('b'), 2)
            : 0.0;

        $rows = (clone $base)->where('id', '>', $afterId)
            ->groupBy('source')
            ->selectRaw("source, COUNT(*) as n, {$signed} as total, MIN(created_at) as first_at")
            ->get()
            ->keyBy('source');

        $net = fn (string $source): float => round((float) ($rows[$source]->total ?? 0), 2);
        $since = $rows->pluck('first_at')->filter()->min();

        return [
            'last' => $last,
            'brought_forward' => $broughtForward,
            'sales' => $net(CardMachineMovement::SOURCE_SALE),
            'reversals' => -$net(CardMachineMovement::SOURCE_REVERSAL),
            'refunds' => -$net(CardMachineMovement::SOURCE_REFUND),
            'adjustments' => $net(CardMachineMovement::SOURCE_ADJUSTMENT),
            'expected' => $this->expectedBalance($machine),
            'since' => $since ? Carbon::parse($since) : null,
            'count' => (int) ($rows[CardMachineMovement::SOURCE_SALE]->n ?? 0),
        ];
    }

    /**
     * The card takings of one till shift, machine by machine, for its Z-report:
     * card sales taken on the shift, less those reversed and the card refunds
     * given on it. Empty when no card was taken on a machine that shift.
     *
     * @return array<int, array{name: string, sales: float, refunds: float, net: float, count: int}>
     */
    public function sessionBreakdown(PosSession $session): array
    {
        $rows = DB::table('card_machine_movements')
            ->where('pos_session_id', $session->id)
            ->whereIn('source', [CardMachineMovement::SOURCE_SALE, CardMachineMovement::SOURCE_REVERSAL, CardMachineMovement::SOURCE_REFUND])
            ->groupBy('card_machine_id', 'source')
            ->selectRaw("card_machine_id, source,
                SUM(CASE WHEN type = '".CardMachineMovement::IN."' THEN 1 ELSE 0 END) as n,
                SUM(CASE WHEN type = '".CardMachineMovement::OUT."' THEN amount ELSE -amount END) as total")
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $names = CardMachine::withoutGlobalScopes()->withTrashed()
            ->whereKey($rows->pluck('card_machine_id')->unique()->all())
            ->get()
            ->mapWithKeys(fn (CardMachine $machine): array => [$machine->id => $machine->label()]);

        return $rows->groupBy('card_machine_id')
            ->map(function ($group, $machineId) use ($names): array {
                // `total` is signed out-minus-in, so a sale reads negative.
                $total = fn (string $source): float => (float) $group->where('source', $source)->sum('total');
                $sales = -$total(CardMachineMovement::SOURCE_SALE);
                $refunds = $total(CardMachineMovement::SOURCE_REVERSAL) + $total(CardMachineMovement::SOURCE_REFUND);

                return [
                    'name' => $names[$machineId] ?? 'Card machine #'.$machineId,
                    'sales' => round($sales, 2),
                    'refunds' => round($refunds, 2),
                    'net' => round($sales - $refunds, 2),
                    'count' => (int) $group->where('source', CardMachineMovement::SOURCE_SALE)->sum('n'),
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * The machine row locked for the rest of the transaction, so two people
     * settling or adjusting the same machine at once are taken one at a time
     * and each sees the other's result.
     */
    private function lock(CardMachine $machine): CardMachine
    {
        return CardMachine::withoutGlobalScope(BranchScope::class)->lockForUpdate()->findOrFail($machine->id);
    }

    /**
     * The preset reason and its detail, checked: a reason (or at least a note)
     * is required, and "Other" needs the detail.
     *
     * @param  array<string, string>  $options
     * @return array{0: ?string, 1: ?string}
     */
    private function explained(?string $reason, ?string $note, array $options, string $missing): array
    {
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        if ($reason === null && $note === null) {
            throw new RuntimeException($missing);
        }

        if ($reason !== null && ! array_key_exists($reason, $options)) {
            throw new RuntimeException('Choose one of the listed reasons.');
        }

        if (ReasonOptions::isOther($reason) && $note === null) {
            throw new RuntimeException('Describe the reason.');
        }

        return [$reason, $note];
    }
}
