<?php

namespace App\Filament\Resources\CardMachineResource\RelationManagers;

use App\Filament\Resources\CardMachineResource;
use App\Filament\Resources\CardMachineResource\Pages\ViewCardMachine;
use App\Filament\Support\ReportDateRange;
use App\Filament\Support\TableFilters;
use App\Models\Sales\CardMachineSettlement;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use App\Support\ReasonOptions;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Every settlement recorded for a card machine: what the ledger expected,
 * what the bank settled, the difference and why, and the bank's commission.
 */
class SettlementsRelationManager extends RelationManager
{
    protected static string $relationship = 'settlements';

    protected static ?string $title = 'Settlements';

    protected static bool $shouldSkipAuthorization = true;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $pageClass === ViewCardMachine::class && CardMachineResource::canView($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();

        return $table
            // The machine is the scope here; its settlements follow it
            // whatever branch the viewer has pinned.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withoutGlobalScope(BranchScope::class)->with('settledBy:id,name'))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No settlements yet')
            ->emptyStateDescription('Use "Record settlement" when the machine\'s batch is settled to the bank.')
            ->columns([
                TextColumn::make('settlement_number')->label('Settlement')->searchable(),
                TextColumn::make('settled_at')->label('Settled on')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('batch_number')->label('Batch')->placeholder('—'),
                TextColumn::make('expected_amount')->label('Expected')->money($currency),
                TextColumn::make('settled_amount')->label('Settled')->money($currency)->weight('bold'),
                TextColumn::make('variance')
                    ->money($currency)
                    ->color(fn (CardMachineSettlement $record): string => match (true) {
                        (float) $record->variance < -0.001 => 'danger',
                        (float) $record->variance > 0.001 => 'warning',
                        default => 'success',
                    })
                    ->description(fn (CardMachineSettlement $record): ?string => (float) $record->carried_forward > 0.001
                        ? 'Carried forward'
                        : null),
                TextColumn::make('reason')
                    ->label('Reason')
                    ->state(fn (CardMachineSettlement $record): ?string => ReasonOptions::combine($record->reason, $record->note, ReasonOptions::cardMachineVariance()))
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('fee_amount')->label('Commission')->money($currency)->toggleable(),
                TextColumn::make('net_amount')->label('Net to bank')->money($currency)->toggleable(),
                TextColumn::make('bank_reference')->label('Bank ref.')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('settledBy.name')->label('By')->placeholder('—')->toggleable(),
            ])
            ->filters([
                ReportDateRange::filter('settled_at', allowAll: true),
                TableFilters::user('settled_by', 'settledBy', 'Settled by'),
                TableFilters::toggle('has_variance', 'With a difference', fn (Builder $query) => $query->where('variance', '!=', 0)),
            ]);
    }
}
