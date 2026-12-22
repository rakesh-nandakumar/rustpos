<?php

namespace App\Filament\Exports;

use App\Models\Sales\CardMachine;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

/**
 * Columns mirror CardMachineResource::table().
 */
class CardMachineExporter extends Exporter
{
    protected static ?string $model = CardMachine::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('identifier'),
            ExportColumn::make('name'),
            ExportColumn::make('branch.name')->label('Branch'),
            ExportColumn::make('provider')->label('Bank / provider'),
            ExportColumn::make('terminal_id')->label('Terminal ID'),
            ExportColumn::make('merchant_id')->label('Merchant ID'),
            ExportColumn::make('expected_balance')->label('Expected balance'),
            ExportColumn::make('last_settled_at')->label('Last settled'),
            ExportColumn::make('is_active')->label('Active'),
            ExportColumn::make('is_ta_machine')->label('TA machine'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your card machine export has completed and '.Number::format($export->successful_rows).' '.str('row')->plural($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
