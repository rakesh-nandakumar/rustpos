<?php

namespace App\Filament\Exports;

use App\Models\Purchasing\SupplierPayment;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class SupplierPaymentExporter extends Exporter
{
    protected static ?string $model = SupplierPayment::class;

    public static function getColumns(): array
    {
        return array_map(fn (string $column): ExportColumn => ExportColumn::make($column), [
            'payment_number', 'supplier.name', 'branch.name', 'payment_date', 'amount', 'paymentMethod.name',
            'status', 'settled_date', 'reference', 'invoice_reference', 'payee', 'bank_name', 'bank_account',
            'cheque_number', 'cheque_bank', 'cheque_branch', 'cheque_date', 'status_reason', 'notes', 'creator.name', 'created_at',
        ]);
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return $export->successful_rows.' supplier payment records exported. Failed rows: '.$export->getFailedRowsCount().'.';
    }
}
