<?php

namespace App\Services\Returns;

use App\Models\Catalog\Product;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Returns\ReturnDoc;
use App\Models\Returns\ReturnItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Scopes\BranchScope;
use App\Services\InvoiceCostService;
use App\Support\Invoice\InvoiceCode;
use App\Support\Returns\RefundOptions;
use Illuminate\Database\Eloquent\Builder;

/**
 * One sale, read for returning against: found from what is printed on it, and
 * described line by line with what each line still has left to give back.
 *
 * The same answer serves the Returns resource, the POS return panel and the
 * scanner, so "how much of this line can still come back" is worked out once
 * rather than three times with three chances of disagreeing.
 */
final class ReturnableSale
{
    public static function productByCode(string $code): ?Product
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        // A return identifies something already sold, including labels whose
        // lot or serial is no longer sellable. Tenant and invoice scopes apply.
        $products = Product::withTrashed()->whereIn('id', InvoiceItem::query()
            ->select('product_id')->whereHas('invoice'));

        return (clone $products)->where('barcode', $code)->first()
            ?? (clone $products)->where('sku', $code)->first()
            ?? (clone $products)->whereKey(BarcodeLabel::withTrashed()
                ->withoutGlobalScope(BranchScope::class)->where('code', $code)->value('product_id'))->first();
    }

    /**
     * What returning `$quantity` of a payload() line is worth: that share of
     * what the line was paid, to the cent. The till's return panel works the
     * same figure out as the cashier types (retLineTotal()).
     *
     * @param  array<string, mixed>  $line  one of payload()['lines']
     */
    public static function lineAmount(array $line, float $quantity): float
    {
        $sold = (float) ($line['quantity'] ?? 0);

        if ($sold <= 0 || $quantity <= 0) {
            return 0.0;
        }

        return round((float) ($line['paid_total'] ?? 0) * $quantity / $sold, 2);
    }

    /**
     * The sale a scanned or typed code names.
     *
     * An invoice's printed barcode carries its invoice number, and a till
     * receipt printed the instant the sale completed carries the till's bill
     * number — both as digits only, without their I or T (InvoiceCode). The
     * digits are read back into either number by their length, and whichever
     * exists is the sale; a code typed in full matches exactly. Scanning
     * either piece of paper finds the same sale.
     */
    public static function byCode(string $code): ?Invoice
    {
        $code = trim($code);

        if ($code === '') {
            return null;
        }

        foreach (InvoiceCode::candidates($code) as [$column, $value]) {
            $invoice = Invoice::query()->where($column, $value)->first();
            if ($invoice !== null) {
                return $invoice;
            }
        }

        return Invoice::query()->where('physical_reference', $code)->first();
    }

    /**
     * What a surface needs to put a return together against this sale.
     *
     * `returnable` per line is what was sold on it less what earlier returns
     * already took back (through fromActiveReturn(), so a deleted return stops
     * counting). `refundable` is what the money side can give back at most:
     * what was actually collected on the sale, less what has been refunded
     * already — the cap ReturnService::create() applies for itself.
     *
     * @return array<string, mixed>
     */
    public static function payload(Invoice $invoice): array
    {
        $invoice->loadMissing(['items.product:id,name,sku', 'items.unit:id,name,code', 'customer:id,business_name,phone']);

        // What each line actually cost the customer: its share of the invoice
        // total after every discount — its own, its deal's, and its part of the
        // bill discount, cart rule, voucher and points — plus its VAT. The
        // same revenue split the return books (ReturnService reverses
        // original_net_sales), so the money a return gives back always matches
        // the sale it reverses. The lines add up to the invoice's net total.
        $netSales = app(InvoiceCostService::class)->netSales($invoice);

        // A gift voucher sold on the bill is not goods to bring back
        // (ReturnService refuses it): voiding the bill un-issues it.
        $lines = $invoice->items
            ->whereNull('voucher_id')
            ->map(function (InvoiceItem $item) use ($netSales): array {
                $sold = (float) $item->quantity;
                $returned = (float) ReturnItem::fromActiveReturn()
                    ->where('invoice_item_id', $item->id)
                    ->sum('quantity');
                $returned += (float) ReturnItem::fromActiveReturn()
                    ->where('invoice_id', $item->invoice_id)->where('product_id', $item->product_id)
                    ->whereNull('invoice_item_id')->sum('quantity');

                $paidTotal = round(
                    (float) ($item->original_net_sales ?? ($netSales[$item->id] ?? 0)) + (float) $item->vat_amount,
                    2,
                );

                return [
                    'invoice_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'name' => $item->product_name ?: ($item->product?->name ?? 'Item'),
                    'code' => $item->product?->sku,
                    'unit_id' => $item->unit_id,
                    'unit' => $item->unit?->name,
                    'quantity' => round($sold, 4),
                    'returned' => round($returned, 4),
                    'returnable' => round(max(0, $sold - $returned), 4),
                    'unit_price' => round((float) $item->unit_price, 2),
                    // What the whole line was paid (see above), and per unit
                    // for display. A return of part of the line is worth
                    // lineAmount() of it.
                    'paid_total' => $paidTotal,
                    'paid_unit' => $sold > 0 ? round($paidTotal / $sold, 2) : 0.0,
                    // A line with no product behind it (an unlisted item) can
                    // still be refunded; there is simply no stock to put back.
                    'is_unlisted' => (bool) $item->is_unlisted,
                ];
            })
            ->values()
            ->all();

        $alreadyRefunded = (float) ReturnItem::fromActiveReturn()
            ->where('invoice_id', $invoice->id)
            ->sum('grand_total');

        // Earlier returns against this invoice (deleted ones never count — they
        // are gone from the audit maths, so they are not "previous returns" any
        // surface should point at).
        $previousReturns = ReturnDoc::query()
            ->with(['items.product:id,name', 'refundMethod:id,name,code', 'status:id,name'])
            ->whereHas('items', fn (Builder $query) => $query->where('invoice_id', $invoice->id))
            ->whereNull('deleted_at')
            ->oldest()
            ->get()
            ->map(function (ReturnDoc $return): array {
                return [
                    'return_number' => $return->return_number,
                    'returned_at' => $return->created_at?->toIso8601String(),
                    'status' => $return->status?->name ?? null,
                    'method' => $return->refundMethod?->name ?? null,
                    'amount' => round((float) ($return->refund_amount ?? $return->total), 2),
                    'items' => $return->items->map(function (ReturnItem $item): array {
                        return [
                            'product' => $item->product?->name ?? 'Item',
                            'quantity' => round((float) $item->quantity, 4),
                        ];
                    })->values()->all(),
                ];
            })
            ->values()
            ->all();

        $hasCustomer = $invoice->customer_id !== null;

        return [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'reference' => $invoice->offline_reference,
            'branch_id' => $invoice->branch_id,
            'sold_at' => $invoice->created_at?->toIso8601String(),
            'customer_id' => $invoice->customer_id,
            'customer' => $invoice->customer?->business_name,
            'has_customer' => $hasCustomer,
            'net_total' => round((float) $invoice->net_total, 2),
            'paid_amount' => round((float) $invoice->paid_amount, 2),
            'already_refunded' => round($alreadyRefunded, 2),
            'refundable' => round(max(0, (float) $invoice->paid_amount - $alreadyRefunded), 2),
            'lines' => $lines,
            // What this sale may be refunded with as it stands. Naming a
            // walk-in sale's customer changes the answer, which is why the
            // surfaces re-read it after attaching one.
            'refunds' => RefundOptions::all($hasCustomer),
            'credit_note_allowed' => RefundOptions::creditNoteAllowed($hasCustomer),
            'previous_returns' => $previousReturns,
        ];
    }
}
