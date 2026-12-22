<?php

namespace App\Services;

use App\Models\Lookups\Status;
use App\Models\Sales\Invoice;
use App\Models\Sales\Repair;
use App\Support\Returns\InvoiceSearchRange;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RepairService
{
    public function createFromInvoice(
        int $invoiceId,
        int $invoiceItemId,
        ?string $note,
        ?int $searchCustomerId = null,
        ?int $productId = null,
        ?string $invoiceFrom = null,
        ?string $invoiceUntil = null,
    ): Repair {
        return DB::transaction(function () use ($invoiceId, $invoiceItemId, $note, $searchCustomerId, $productId, $invoiceFrom, $invoiceUntil): Repair {
            $invoice = Invoice::query()
                ->whereDoesntHave('orderStatus', fn ($query) => $query->whereIn('code', [Status::CANCELLED, Status::VOID]))
                ->lockForUpdate()
                ->find($invoiceId);

            if (! $invoice) {
                throw ValidationException::withMessages(['invoice_id' => 'Select a valid sales invoice.']);
            }

            $item = $invoice->items()->whereKey($invoiceItemId)->first();

            if (! $item) {
                throw ValidationException::withMessages(['invoice_item_id' => 'Select a product from the chosen invoice.']);
            }

            if ($searchCustomerId !== null && (int) $invoice->customer_id !== $searchCustomerId) {
                throw ValidationException::withMessages(['invoice_id' => 'Choose an invoice belonging to the selected customer.']);
            }

            if ($productId !== null && ((int) $item->product_id !== $productId
                || ! InvoiceSearchRange::contains($invoice->created_at, $invoiceFrom, $invoiceUntil))) {
                throw ValidationException::withMessages(['invoice_id' => 'Choose an invoice matching the product and date range.']);
            }

            $statusId = Status::idOf(Status::CTX_REPAIR, Status::REPAIR_PENDING);

            if (! $statusId) {
                throw new RuntimeException('Repair statuses are not seeded. Run the lookup seeder before creating repair notes.');
            }

            $repair = Repair::create([
                'repair_number' => app(DocumentNumberService::class)->next('repair'),
                'invoice_id' => $invoice->id,
                'invoice_item_id' => $item->id,
                'invoice_number' => $invoice->invoice_number,
                'product_name' => $item->product_name,
                'product_sku' => $item->product_sku,
                'customer_id' => $invoice->customer_id,
                'branch_id' => $invoice->branch_id,
                'status_id' => $statusId,
                'repair_note' => filled($note) ? trim($note) : null,
                'received_at' => now(),
            ]);

            AuditLog::record('repair.created', $repair, [
                'repair_number' => $repair->repair_number,
                'invoice_number' => $repair->invoice_number,
                'product_name' => $repair->product_name,
            ]);

            return $repair;
        });
    }

    public function complete(int $repairId): Repair
    {
        return DB::transaction(function () use ($repairId): Repair {
            $repair = Repair::query()->lockForUpdate()->findOrFail($repairId);
            $completedStatusId = Status::idOf(Status::CTX_REPAIR, Status::REPAIR_COMPLETED);

            if (! $completedStatusId) {
                throw new RuntimeException('Repair statuses are not seeded. Run the lookup seeder before completing repairs.');
            }

            $pendingStatusId = Status::idOf(Status::CTX_REPAIR, Status::REPAIR_PENDING);

            if (! $pendingStatusId) {
                throw new RuntimeException('Repair statuses are not seeded. Run the lookup seeder before completing repairs.');
            }

            if ((int) $repair->status_id !== $pendingStatusId) {
                throw ValidationException::withMessages(['repair' => 'Only pending repairs can be marked completed.']);
            }

            $repair->update([
                'status_id' => $completedStatusId,
                'completed_at' => now(),
            ]);

            AuditLog::record('repair.completed', $repair, [
                'repair_number' => $repair->repair_number,
            ]);

            return $repair->refresh();
        });
    }
}
