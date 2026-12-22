<?php

namespace App\Services;

use App\Models\Sales\HeldSale;
use App\Models\Sales\HeldSaleItem;
use App\Models\Settings\ApprovalPassword;
use App\Models\Catalog\UnlistedItemCode;
use App\Support\LineCategory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Suspends a POS cart so the cashier can serve another customer, then
 * resumes it later. A held sale is a snapshot, not an invoice — no stock
 * movement and no accounting entries happen until the sale is actually
 * completed at checkout.
 */
class HeldSaleService
{
    public function __construct(private readonly DocumentNumberService $numbers) {}

    /**
     * @param  array{branch_id:int, till_id?:int|null, pos_session_id?:int|null, customer_id?:int|null, discount_type?:string|null, discount_value?:float, note?:string|null, exchange?:array<string,mixed>|null}  $header
     * @param  array<int,array{product_id?:int|null, product_bundle_id?:int|null, is_unlisted?:bool, main_category_id?:int|null, sub_category_id?:int|null, unit_id?:int|null, product_name:string, quantity:float, unit_price:float, vat_rate?:float, discount_type?:string|null, discount_value?:float, stock_batch_id?:int|null, serial_ids?:array<int,int>|null}>  $lines
     */
    public function hold(array $header, array $lines): HeldSale
    {
        return DB::transaction(function () use ($header, $lines) {
            $heldSale = HeldSale::create([
                'reference' => $this->numbers->next('held_sale'),
                'branch_id' => $header['branch_id'],
                'till_id' => $header['till_id'] ?? null,
                'pos_session_id' => $header['pos_session_id'] ?? null,
                'customer_id' => $header['customer_id'] ?? null,
                'discount_type' => $header['discount_type'] ?? null,
                'discount_value' => (float) ($header['discount_value'] ?? 0),
                'note' => $header['note'] ?? null,
                // A return staged as Refund With Exchange (PosExchange::quote()):
                // nothing about it is booked until the bill is paid.
                'exchange' => $header['exchange'] ?? null,
                'held_at' => now(),
                'created_by' => Auth::id(),
            ]);

            foreach ($lines as $line) {
                $isUnlisted = (bool) ($line['is_unlisted'] ?? false);

                HeldSaleItem::create([
                    'held_sale_id' => $heldSale->id,
                    'product_id' => $line['product_id'] ?? null,
                    'product_bundle_id' => $line['product_bundle_id'] ?? null,
                    // An unlisted line has no product to recover either of
                    // these from when the sale is resumed, so the snapshot
                    // carries them itself or the cashier gets back a line that
                    // has forgotten it was unlisted and what "2" meant.
                    'is_unlisted' => $isUnlisted,
                    // Likewise the categories it was filed under: nothing else
                    // remembers them (see LineCategory for what may be stored,
                    // and why a line with none names no category column).
                    ...LineCategory::columns($isUnlisted, $line['main_category_id'] ?? null, $line['sub_category_id'] ?? null),
                    // And the unlisted item code it was rung up with, if any.
                    ...UnlistedItemCode::lineColumns($isUnlisted, $line['unlisted_item_code_id'] ?? null),
                    'unit_id' => $line['unit_id'] ?? null,
                    'product_name' => $line['product_name'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'price_override' => (bool) ($line['price_override'] ?? false),
                    'vat_rate' => $line['vat_rate'] ?? 0,
                    'discount_type' => $line['discount_type'] ?? null,
                    'discount_value' => (float) ($line['discount_value'] ?? 0),
                    'stock_batch_id' => $line['stock_batch_id'] ?? null,
                    'selected_serial_ids' => $line['serial_ids'] ?? null,
                ]);
            }

            AuditLog::record('held_sale.created', $heldSale, [
                'reference' => $heldSale->reference,
                'items' => count($lines),
                ...(! empty($header['exchange']['invoice_number']) ? [
                    'exchange' => $header['exchange']['invoice_number'].' · '.number_format((float) ($header['exchange']['amount'] ?? 0), 2),
                ] : []),
            ]);

            return $heldSale->load('items');
        });
    }

    /**
     * Return the cart-shape payload the frontend needs to restore the sale,
     * then mark it as resumed with the invoice ID for tracking.
     *
     * @return array{header: array<string,mixed>, items: array<int,array<string,mixed>>}
     */
    public function resume(HeldSale $heldSale, ?int $invoiceId = null): array
    {
        $heldSale->load('items');

        $payload = [
            'header' => [
                'customer_id' => $heldSale->customer_id,
                'discount_type' => $heldSale->discount_type,
                'discount_value' => (float) $heldSale->discount_value,
                'exchange' => $heldSale->exchange ?: null,
            ],
            'items' => $heldSale->items->map(fn (HeldSaleItem $item) => [
                'product_id' => $item->product_id,
                'product_bundle_id' => $item->product_bundle_id,
                'is_unlisted' => (bool) $item->is_unlisted,
                'unlisted_item_code_id' => $item->unlisted_item_code_id,
                'main_category_id' => $item->main_category_id,
                'sub_category_id' => $item->sub_category_id,
                'unit_id' => $item->unit_id,
                'product_name' => $item->product_name,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'price_override' => (bool) $item->price_override,
                'vat_rate' => (float) $item->vat_rate,
                'discount_type' => $item->discount_type,
                'discount_value' => (float) $item->discount_value,
                'stock_batch_id' => $item->stock_batch_id,
                'serial_ids' => $item->selected_serial_ids,
            ])->values()->all(),
        ];

        AuditLog::record('held_sale.resumed', $heldSale, ['reference' => $heldSale->reference]);

        $heldSale->update([
            'status' => 'resumed',
            'invoice_id' => $invoiceId,
            'ended_at' => now(),
        ]);

        return $payload;
    }

    public function discard(HeldSale $heldSale, ?ApprovalPassword $approver = null): void
    {
        AuditLog::record('held_sale.discarded', $heldSale, [
            'reference' => $heldSale->reference,
            'items' => $heldSale->items()->count(),
        ] + ($approver !== null ? [
            'approver' => $approver->user?->name,
            'approver_id' => $approver->user_id,
            'category' => $approver->categoryLabel(),
        ] : []));

        $heldSale->update([
            'status' => 'discarded',
            'ended_at' => now(),
        ]);
    }
}
