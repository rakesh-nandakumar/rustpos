<?php

namespace App\Services\Returns;

use App\Filament\Resources\ReturnResource;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\ReturnReason;
use App\Models\Returns\RefundMethod;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Services\AuditLog;
use App\Services\CashMovementService;
use App\Services\ReturnService;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Refund With Exchange at the till: goods come back from an earlier sale and
 * their value pays towards the replacement goods on the bill.
 *
 * Nothing is booked when the cashier confirms the return. The return is
 * *staged* on the bill (quote(): checked against the sale, valued, but not
 * written), shown at the top of the terminal and deducted from what the
 * replacement costs. It is held and resumed with the bill. Only checkout books
 * it, and books it in the same database transaction as the replacement sale
 * (PosCheckoutService): the return first (goods back on the shelf when asked,
 * at the lot they were sold from), then the sale, paid in part by an Exchange
 * tender worth what the return gave back. Either both stand or neither does, so
 * a refused sale never leaves a return behind, and a return can never be spent
 * on a second sale:
 *
 *   - ReturnService caps every line at what is still returnable, under a lock
 *     on the original invoice, so two bills staging the same goods cannot both
 *     be paid for;
 *   - the staged exchange carries a request key, so a retried checkout cannot
 *     book the return twice, and a key already spent is refused (book());
 *   - `returns.exchange_invoice_id` is unique: one return, one sale.
 *
 * The replacement is meant to cover the whole return amount. Where it does not,
 * checkout refuses the sale unless the cashier has asked for the rest to be
 * given back in cash, which needs approval (ApprovalPasswords::
 * POS_EXCHANGE_CASH_BACK). That cash leaves the open till shift as a refund
 * (giveCashBack()) and is kept on the return as `exchange_cash_back`.
 *
 * The value is what the customer paid for the goods — their share of the
 * invoice after every discount, VAT included (ReturnableSale::lineAmount()) —
 * capped, like any refund, at what the sale collected less what earlier returns
 * already gave back.
 */
final class PosExchange
{
    /**
     * The shape a staged exchange travels in (checkout payload, held bill).
     *
     * @return array<string, mixed>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'invoice_id' => 'required|integer|min:1',
            $prefix.'lines' => 'required|array|min:1|max:200',
            $prefix.'lines.*.invoice_item_id' => 'required|integer|min:1',
            $prefix.'lines.*.quantity' => 'required|numeric|min:0.0001|max:1000000',
            $prefix.'reason_code' => 'nullable|string|max:40',
            $prefix.'note' => 'nullable|string|max:500',
            $prefix.'add_back_to_stock' => 'nullable|boolean',
            $prefix.'in_return_box' => 'nullable|boolean',
            $prefix.'stock_reason' => 'nullable|string|max:500',
            $prefix.'request_key' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9-]{1,64}$/'],
            $prefix.'amount' => 'nullable|numeric|min:0|max:99999999.99',
            // Checkout only, and never kept with the staged exchange: what the
            // cashier agreed to give back in cash, and who approved it.
            $prefix.'cash_back' => 'nullable|numeric|min:0|max:99999999.99',
            $prefix.'cash_back_password' => 'nullable|string|max:20',
        ];
    }

    /**
     * Check a return against its sale and value it, without writing anything.
     *
     * Call with the branch context already bound: the sale must be one of this
     * branch's, and still have the goods to give back.
     *
     * @param  array<string, mixed>  $request  the staged exchange (rules())
     * @return array<string, mixed>  the exchange as the terminal stages it
     *
     * @throws RuntimeException with the message the cashier reads
     */
    public function quote(array $request): array
    {
        $validator = Validator::make($request, self::rules());

        if ($validator->fails()) {
            throw new RuntimeException(implode(' ', $validator->errors()->all()));
        }

        $invoice = ReturnResource::invoiceQuery()->find((int) $request['invoice_id']);

        if (! $invoice) {
            throw new RuntimeException('The sale this exchange returns goods from is not one of this branch\'s, or it was cancelled.');
        }

        $sale = ReturnableSale::payload($invoice);
        $returnable = collect($sale['lines'])->keyBy('invoice_item_id');

        $reason = filled($request['reason_code'] ?? null)
            ? ReturnReason::query()->where('is_active', true)->where('code', $request['reason_code'])->first()
            : null;

        if (filled($request['reason_code'] ?? null) && ! $reason) {
            throw new RuntimeException('That return reason is no longer in use. Choose another.');
        }

        $note = trim((string) ($request['note'] ?? ''));
        if ($reason?->requires_note && $note === '') {
            throw new RuntimeException('This reason needs a note saying what it is.');
        }

        $damaged = (bool) $reason?->triggers_damage;
        $addBack = ! $damaged && (bool) ($request['add_back_to_stock'] ?? true);
        $inReturnBox = ! $damaged && ! $addBack;
        $stockReason = trim((string) ($request['stock_reason'] ?? ''));

        if ($inReturnBox && $stockReason === '') {
            throw new RuntimeException('Explain why the goods are not being added back to stock.');
        }

        $lines = [];
        $seen = [];

        foreach ($request['lines'] as $requested) {
            $id = (int) $requested['invoice_item_id'];
            $source = $returnable->get($id);

            if (! $source) {
                throw new RuntimeException('One of the returned lines is not on invoice '.$invoice->invoice_number.'.');
            }

            if (isset($seen[$id])) {
                throw new RuntimeException('“'.$source['name'].'” is listed twice in the exchange.');
            }
            $seen[$id] = true;

            $quantity = round((float) $requested['quantity'], 4);

            if ($quantity > (float) $source['returnable'] + 0.000001) {
                throw new RuntimeException($source['returnable'] > 0
                    ? 'Only '.self::qty((float) $source['returnable']).' of “'.$source['name'].'” can still come back on '.$invoice->invoice_number.'.'
                    : '“'.$source['name'].'” on '.$invoice->invoice_number.' has already been returned in full.');
            }

            $lines[] = [
                'invoice_item_id' => $id,
                'product_id' => $source['product_id'],
                'name' => $source['name'],
                'unit' => $source['unit'],
                'quantity' => $quantity,
                'unit_price' => (float) $source['unit_price'],
                'amount' => ReturnableSale::lineAmount($source, $quantity),
            ];
        }

        $total = round(array_sum(array_column($lines, 'amount')), 2);

        // Like any refund: never more than the sale collected, less what
        // earlier returns already gave back (ReturnService applies the same cap).
        $amount = round(min($total, (float) $sale['refundable']), 2);

        if ($amount <= 0.001) {
            throw new RuntimeException('Nothing was paid on '.$invoice->invoice_number.' that these goods could give back, so there is nothing to exchange them for.');
        }

        return [
            'invoice_id' => (int) $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'customer' => $sale['customer'],
            'lines' => $lines,
            'total' => $total,
            'amount' => $amount,
            'reason_code' => $reason?->code,
            'reason' => $reason?->name,
            'note' => $note !== '' ? $note : null,
            'add_back_to_stock' => $addBack,
            'in_return_box' => $inReturnBox,
            'damaged' => $damaged,
            'stock_reason' => $inReturnBox && $stockReason !== '' ? $stockReason : null,
            'request_key' => $request['request_key'] ?? null,
        ];
    }

    /**
     * Book a staged exchange's return. Only ever called by checkout, inside the
     * transaction that also posts the replacement sale.
     *
     * @param  array<string, mixed>  $quote  what quote() returned
     *
     * @throws RuntimeException
     */
    public function book(array $quote, int $branchId, ?int $sessionId): ReturnDoc
    {
        // The tender must exist before the refund lookup names itself after it.
        PaymentMethod::exchange();

        $invoice = Invoice::query()->findOrFail((int) $quote['invoice_id']);

        $return = app(ReturnService::class)->create(
            header: [
                'request_key' => $quote['request_key'] ?? null,
                'customer_id' => $invoice->customer_id,
                'branch_id' => $branchId,
                'pos_session_id' => $sessionId,
                'refund_method' => RefundMethod::EXCHANGE,
                'note' => $quote['note'] ?? null,
            ],
            lines: array_map(fn (array $line): array => [
                'invoice_id' => (int) $invoice->id,
                'invoice_item_id' => (int) $line['invoice_item_id'],
                'product_id' => $line['product_id'],
                'quantity' => (float) $line['quantity'],
                'unit_price' => (float) $line['unit_price'],
                'paid_total' => (float) $line['amount'],
                'return_reason_code' => $quote['reason_code'] ?? null,
                'is_add_back_to_stock' => (bool) $quote['add_back_to_stock'],
                'is_in_return_box' => (bool) $quote['in_return_box'],
                'reason_note' => $quote['stock_reason'] ?? null,
            ], $quote['lines']),
        );

        // ReturnService hands back the return a request key already made. For
        // an exchange that means this one was paid out on a sale already.
        if (! $return->wasRecentlyCreated || $return->exchange_invoice_id !== null) {
            throw new RuntimeException('This exchange was already used on another sale. Remove it from the bill and take the return again.');
        }

        return $return;
    }

    /**
     * Gives back in cash what the replacement did not cover: a refund out of
     * this shift's drawer, like any cash refund. The caller has checked the
     * approval and holds the lock on the shift.
     */
    public function giveCashBack(ReturnDoc $return, PosSession $session, float $amount): void
    {
        app(CashMovementService::class)->recordRefundCash($return, $session, round($amount, 2));
        $return->update(['exchange_cash_back' => round($amount, 2)]);
    }

    /** Ties the booked return to the sale it paid towards. */
    public function link(ReturnDoc $return, Invoice $invoice, float $amount, ?string $approver = null): void
    {
        $return->update(['exchange_invoice_id' => $invoice->id]);
        $cashBack = round((float) $return->exchange_cash_back, 2);

        AuditLog::record('return.exchanged', $return, [
            'reference' => $return->return_number,
            'invoice' => $invoice->invoice_number,
            'amount' => (string) round($amount, 2),
            ...($cashBack > 0 ? ['cash_back' => (string) $cashBack, 'approver' => $approver] : []),
        ]);
    }

    private static function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }
}
