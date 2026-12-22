<?php

namespace App\Services;

use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierInvoice;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SupplierInvoiceService
{
    public function record(Supplier $supplier, array $data): SupplierInvoice
    {
        $data['invoice_number'] = trim((string) ($data['invoice_number'] ?? ''));
        $validated = Validator::make($data, [
            'invoice_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'invoice_number' => [
                'required', 'string', 'max:200',
                Rule::unique('supplier_invoices', 'invoice_number')->where('supplier_id', $supplier->id),
            ],
            'total_value' => ['required', 'numeric', 'gt:0', 'max:999999999999.99', 'decimal:0,2'],
        ])->validate();

        return DB::transaction(function () use ($supplier, $validated): SupplierInvoice {
            $invoice = SupplierInvoice::create([
                'supplier_id' => $supplier->id,
                'invoice_date' => $validated['invoice_date'],
                'invoice_number' => $validated['invoice_number'],
                'total_value' => $validated['total_value'],
                'created_by' => Auth::id(),
            ]);

            app(SupplierService::class)->debit(
                $supplier,
                (float) $invoice->total_value,
                $invoice,
                "Supplier invoice {$invoice->invoice_number}, dated {$invoice->invoice_date->toDateString()}",
            );

            AuditLog::record('supplier.invoice_recorded', $invoice, [
                'supplier_id' => $supplier->id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'total_value' => $invoice->total_value,
            ]);

            return $invoice;
        });
    }
}
