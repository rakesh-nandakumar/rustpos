<?php

namespace App\Filament\Exports;

use App\Filament\Resources\TillSessionResource;
use App\Models\Sales\PosSession;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;

/**
 * Columns mirror TillSessionResource::table(). The cash totals are the
 * subselects TillSessionResource::withCashTotals() adds, so an export of a
 * few hundred sessions does not load every cash movement behind them.
 */
class TillSessionExporter extends Exporter
{
    protected static ?string $model = PosSession::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('Session #'),
            ExportColumn::make('till.name')->label('Till'),
            ExportColumn::make('branch.name')->label('Branch'),
            ExportColumn::make('state')
                ->label('Status')
                ->state(fn (PosSession $record): string => $record->closed_at === null ? 'Open' : 'Closed'),
            ExportColumn::make('opened_at')->label('Opened at'),
            ExportColumn::make('openedBy.name')->label('Opened by'),
            ExportColumn::make('closed_at')->label('Closed at'),
            ExportColumn::make('closedBy.name')->label('Closed by'),
            ExportColumn::make('opening_balance')->label('Opening float'),
            ExportColumn::make('sales_cash_total')->label('Cash sales'),
            ExportColumn::make('refunds_total')->label('Cash refunds'),
            ExportColumn::make('cash_in_total')->label('Manual cash in'),
            ExportColumn::make('cash_out_total')->label('Manual cash out'),
            ExportColumn::make('voucher_payout_total')->label('Voucher cash-outs'),
            ExportColumn::make('expected')
                ->label('Expected')
                ->state(fn (PosSession $record): float => TillSessionResource::expectedFor($record)),
            ExportColumn::make('closing_balance')->label('Counted'),
            ExportColumn::make('variance'),
            ExportColumn::make('invoice_count')->label('Invoices'),
            ExportColumn::make('sales_total')->label('Total sales'),
            ExportColumn::make('opening_note')->label('Opening note'),
            ExportColumn::make('close_note')->label('Close note'),
        ];
    }

    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with(['till:id,name', 'branch:id,name', 'openedBy:id,name', 'closedBy:id,name']);
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your till history export has completed and '.Number::format($export->successful_rows).' '.str('row')->plural($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
