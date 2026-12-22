<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Widgets\Concerns\HasTenantInsights;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class TenantFinancialsWidget extends TableWidget
{
    use HasTenantInsights;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $currency = fn () => $this->insightReport()['currency'];

        return $this->insightTable($table, 'tenants')->heading('Sales, profit & returns by tenant')
            ->description(fn () => $this->insightDescription().'. Sales and returned sales exclude VAT. Profit excludes unrecorded costs.')
            ->emptyStateHeading('No live tenants for these filters')
            ->defaultSort('net_sales', 'desc')
            ->columns([
                TextColumn::make('name')->label('Tenant')->searchable()->sortable()->wrap()
                    ->url(fn (array $record) => TenantResource::getUrl('edit', ['record' => $record['id']])),
                TextColumn::make('net_sales')->label('Net sales')->money($currency)->sortable(),
                TextColumn::make('net_profit')->label('Recorded profit / loss')->money($currency)->sortable()->color(fn ($state) => $state < 0 ? 'danger' : 'success'),
                TextColumn::make('returns')->label('Returns')->numeric()->sortable(),
                TextColumn::make('returned_sales')->label('Returned sales')->money($currency)->sortable(),
                TextColumn::make('estimated')->label('Profit data')->state(fn (array $record) => $record['estimated'] || $record['expense_count'] === 0 ? 'Provisional' : 'Recorded costs')
                    ->badge()->color(fn ($state) => $state === 'Provisional' ? 'warning' : 'gray')
                    ->tooltip('Unrecorded costs are excluded. Provisional also means purchase costs or classifications are missing, or no expenses were recorded.'),
                TextColumn::make('invoices')->label('Invoices')->numeric()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('refunded')->label('Cash refunds')->money($currency)->sortable()->toggleable(),
                TextColumn::make('refund_total')->label('All refunds incl. credit notes')->money($currency)->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('gross_profit')->label('Gross profit')->money($currency)->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('outstanding')->label('Outstanding now')->money($currency)->sortable()->toggleable(isToggledHiddenByDefault: true),
            ]);
    }
}
