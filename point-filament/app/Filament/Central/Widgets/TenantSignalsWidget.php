<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Widgets\Concerns\HasTenantInsights;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class TenantSignalsWidget extends TableWidget
{
    use HasTenantInsights;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $this->insightTable($table, 'signals')->heading('Tenants needing attention')->defaultSort('impact', 'desc')
            ->emptyStateHeading('No exceptions found at the current thresholds')
            ->emptyStateDescription('Check the activity table for the full history of recorded actions.')
            ->columns([
                TextColumn::make('tenant')->label('Tenant')->searchable()->sortable()->wrap(),
                TextColumn::make('title')->label('What happened')->searchable()->wrap(),
                TextColumn::make('kind')->label('Type')->badge()->formatStateUsing(fn ($state) => match ($state) {
                    'danger' => 'Review', 'opportunity' => 'Growth', default => 'Attention'
                })
                    ->color(fn ($state) => $state === 'opportunity' ? 'success' : ($state === 'danger' ? 'danger' : 'warning')),
                TextColumn::make('impact')->label('Amount involved')->money(fn () => $this->insightReport()['currency'])->sortable()
                    ->tooltip('Amount used to prioritize this signal; it is not an estimate of money you will recover.'),
            ])
            ->recordActions([
                Action::make('evidence')->label('Why?')->icon('heroicon-m-information-circle')
                    ->modalHeading(fn (array $record) => $record['title'])->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->schema([
                        TextEntry::make('tenant')->label('Tenant')->state(fn (array $record) => $record['tenant']),
                        TextEntry::make('evidence')->label('Evidence & next step')->state(fn (array $record) => $record['evidence']),
                    ]),
                Action::make('tenant')->label('Open tenant')->url(fn (array $record) => TenantResource::getUrl('edit', ['record' => $record['tenant_id']])),
            ]);
    }
}
