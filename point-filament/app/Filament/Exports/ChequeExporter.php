<?php

namespace App\Filament\Exports;

use App\Models\Cheques\Cheque;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

/**
 * Columns mirror ChequeResource::table().
 */
class ChequeExporter extends Exporter
{
    protected static ?string $model = Cheque::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('cheque_number')->label('Cheque no.'),
            ExportColumn::make('cheque_date')->label('Cheque date'),
            ExportColumn::make('payee')->label('Pay'),
            ExportColumn::make('amount'),
            ExportColumn::make('bank_name')->label('Bank'),
            ExportColumn::make('branch_name')->label('Branch'),
            ExportColumn::make('account_number')->label('Account no.'),
            ExportColumn::make('details'),
            ExportColumn::make('status')->formatStateUsing(fn (?string $state): string => Cheque::STATUSES[$state] ?? (string) $state),
            ExportColumn::make('cancel_reason'),
            ExportColumn::make('creator.name')->label('Written by'),
            ExportColumn::make('created_at')->label('Written at'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your cheque export has completed and '.Number::format($export->successful_rows).' '.str('row')->plural($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
