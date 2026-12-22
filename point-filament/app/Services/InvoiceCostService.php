<?php

namespace App\Services;

use App\Models\Inventory\StockBatch;
use App\Models\Returns\ReturnItem;
use App\Models\Sales\Invoice;
use App\Models\Scopes\BranchScope;

class InvoiceCostService
{
    /** All quantities and costs here are in the product's base unit. */
    public function unitCost(StockBatch $batch): ?float
    {
        if ($batch->product?->is_batch_tracked) {
            return $batch->batch_cost === null || (float) $batch->batch_cost < 0 ? null : (float) $batch->batch_cost;
        }

        $lots = StockBatch::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $batch->branch_id)->where('product_id', $batch->product_id)
            ->where('available_quantity', '>', 0)->lockForUpdate()->get();
        $quantity = (float) $lots->sum('available_quantity');
        if ($quantity <= 0 || $lots->contains(fn ($lot) => $lot->batch_cost === null || (float) $lot->batch_cost < 0)) {
            return null;
        }

        return $lots->sum(fn ($lot) => (float) $lot->available_quantity * (float) $lot->batch_cost) / $quantity;
    }

    /** Allocate the current VAT-exclusive payable, without subtracting line discounts twice. */
    public function netSales(Invoice $invoice): array
    {
        $items = $invoice->items;
        $base = (float) $items->sum(fn ($item) => max(0, (float) $item->line_total));
        $target = round(max(0, (float) $invoice->net_total - (float) $invoice->vat_total), 2);
        $remaining = $target;
        $result = [];
        $eligible = $items->filter(fn ($item) => (float) $item->line_total > 0);
        $lastId = $eligible->last()?->id;
        foreach ($items as $item) {
            $share = $base > 0 ? round($target * max(0, (float) $item->line_total) / $base, 2) : 0;
            $share = $item->id === $lastId ? $remaining : min($remaining, $share);
            $result[$item->id] = $share;
            $remaining = round($remaining - $share, 2);
        }

        return $result;
    }

    public function captureNetSales(Invoice $invoice): void
    {
        $invoice->load('items');
        foreach ($this->netSales($invoice) as $id => $amount) {
            $item = $invoice->items->find($id);
            $item->update(['original_net_sales' => $amount]);
            // Revenue follows saved invoice edits. Return cost reversals keep
            // their original purchase-cost snapshot.
            foreach (ReturnItem::fromActiveReturn()->where('invoice_item_id', $id)->get() as $returned) {
                $revenue = $amount * (float) $returned->quantity / max(0.000001, (float) $item->quantity);
                $returned->update([
                    'net_sales_reversal' => $revenue,
                    'assumed_cogs_reversal' => $returned->verified_cogs_reversal === null && $returned->is_add_back_to_stock ? $revenue : 0,
                ]);
            }
        }
    }
}
