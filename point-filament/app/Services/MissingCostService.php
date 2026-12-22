<?php

namespace App\Services;

use App\Models\Lookups\Status;
use App\Models\Returns\ReturnItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MissingCostService
{
    public function canCorrect(): bool
    {
        return app(CostTracking::class)->enabled()
            && (Auth::user()?->hasPermissionTo('reports_missing_cost.access') ?? false)
            && (Auth::user()?->hasPermissionTo('reports_missing_cost.edit') ?? false);
    }

    public function query(?int $branchId = null): Builder
    {
        abort_unless(app(CostTracking::class)->enabled() && Auth::user()?->hasPermissionTo('reports_missing_cost.access'), 403);
        abort_if($branchId !== null && ! app(CurrentContext::class)->canAccessBranch($branchId), 403);

        return InvoiceItem::whereNull('cogs_total')->whereHas('invoice', fn ($q) => $this->activeInvoice($q)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId)))
            ->with(['invoice.items', 'invoice.branch', 'unit']);
    }

    public function amounts(InvoiceItem $item): array
    {
        $invoice = $item->invoice->loadMissing('items');
        $net = app(InvoiceCostService::class)->netSales($invoice)[$item->id] ?? 0;

        return ['net_sales' => $net, 'assumed_cogs' => (float) ($item->original_net_sales ?? $net)];
    }

    public function correct(int $itemId, mixed $unitCost): InvoiceItem
    {
        abort_unless($this->canCorrect(), 403);
        if (is_numeric($unitCost) && ! is_finite((float) $unitCost)) {
            throw ValidationException::withMessages(['unit_cost' => 'Enter a finite purchase cost.']);
        }
        Validator::make(['unit_cost' => $unitCost], [
            'unit_cost' => ['bail', 'required', 'numeric', 'min:0', 'max:9999999999.999999', 'decimal:0,6'],
        ])->validate();

        return DB::transaction(function () use ($itemId, $unitCost): InvoiceItem {
            $item = InvoiceItem::findOrFail($itemId);
            $invoice = $this->activeInvoice(Invoice::withoutGlobalScope(BranchScope::class))
                ->lockForUpdate()->findOrFail($item->invoice_id);
            abort_unless(app(CurrentContext::class)->canAccessBranch((int) $invoice->branch_id), 403);
            $item = InvoiceItem::lockForUpdate()->findOrFail($itemId);
            if ($item->cogs_total !== null) {
                throw ValidationException::withMessages(['unit_cost' => 'This invoice line already has a verified cost. Reload the report.']);
            }
            $total = round((float) $unitCost * (float) $item->quantity, 6);
            if (! is_finite($total) || $total < 0 || $total > 999999999999.999999 || (float) $item->quantity <= 0) {
                throw ValidationException::withMessages(['unit_cost' => 'The quantity or resulting total cost is invalid.']);
            }
            $item->update(['cogs_total' => $total]);
            $invoice->load('items');
            $revenue = $item->original_net_sales ?? (app(InvoiceCostService::class)->netSales($invoice)[$item->id] ?? 0);
            $product = $item->product;
            $units = app(UnitConversionService::class);
            $baseQuantity = $product && $item->unit_id ? $units->toBaseUnit($product, (int) $item->unit_id, (float) $item->quantity) : (float) $item->quantity;
            foreach (ReturnItem::where('invoice_item_id', $item->id)->with('reason')->get() as $returned) {
                $returnQuantity = $product && ($returned->unit_id ?? $item->unit_id)
                    ? $units->toBaseUnit($product, (int) ($returned->unit_id ?? $item->unit_id), (float) $returned->quantity)
                    : (float) $returned->quantity;
                $ratio = min(1, $returnQuantity / max(0.000001, $baseQuantity));
                $returned->update([
                    'net_sales_reversal' => $returned->net_sales_reversal ?? (float) $revenue * $ratio,
                    'verified_cogs_reversal' => $returned->is_add_back_to_stock && ! $returned->reason?->triggers_damage ? $total * $ratio : 0,
                    'assumed_cogs_reversal' => 0,
                ]);
            }
            AuditLog::record('invoice_item.cost_corrected', $item, [
                'invoice' => $invoice->invoice_number, 'product' => $item->product_name,
                'unit_id' => $item->unit_id, 'quantity' => $item->quantity,
                'original_purchase_cost_per_sold_unit' => $unitCost, 'cogs_total' => $total,
            ]);

            return $item->refresh();
        }, 3);
    }

    private function activeInvoice(Builder $query): Builder
    {
        return $query->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', [Status::CANCELLED, Status::VOID]));
    }
}
