<?php

namespace App\Filament\Exports;

use App\Models\Inventory\Grn;
use App\Services\CostTracking;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

/**
 * Columns mirror GrnResource::table() exactly.
 */
class GrnExporter extends Exporter
{
    protected static ?string $model = Grn::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('reference')->label('GRN Number'),
            ExportColumn::make('grn_date')->label('GRN Date')->formatStateUsing(fn ($state): ?string => $state?->toDateString()),
            ExportColumn::make('grn_number')->label('Doc #'),
            ExportColumn::make('branch.name')->label('Branch'),
            ExportColumn::make('items_count')->label('Items')->counts('items'),
            ExportColumn::make('grnStatus.name')->label('Status'),
            ...(app(CostTracking::class)->enabled() ? [
                ExportColumn::make('gross_total')->label('Before discounts'),
                ExportColumn::make('free_discount_total')->label('Free quantity saving'),
                ExportColumn::make('line_discount_total')->label('Unit and line discounts'),
                ExportColumn::make('bill_discount_total')->label('Bill discounts'),
                ExportColumn::make('expense_total')->label('Expenses'),
                ExportColumn::make('net_total')->label('Net purchase total'),
            ] : []),
            ExportColumn::make('created_at'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your grn export has completed and '.Number::format($export->successful_rows).' '.str('row')->plural($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
