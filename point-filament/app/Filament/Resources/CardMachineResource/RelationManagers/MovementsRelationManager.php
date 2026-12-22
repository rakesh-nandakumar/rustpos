<?php

namespace App\Filament\Resources\CardMachineResource\RelationManagers;

use App\Filament\Resources\CardMachineResource;
use App\Filament\Resources\CardMachineResource\Pages\ViewCardMachine;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Support\ReportDateRange;
use App\Filament\Support\TableFilters;
use App\Models\Sales\CardMachineMovement;
use App\Services\CurrentContext;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A card machine's statement: every movement on it, newest first, with the
 * balance it left the machine on. Read-only — the ledger is only ever added to
 * (CardMachineService).
 */
class MovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'movements';

    protected static ?string $title = 'Statement';

    // Visibility is the machine's own (CardMachineResource::canView()).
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

        // The balance after each row: everything on the machine up to and
        // including it. One correlated sum per row on the page.
        $balanceAfter = DB::table('card_machine_movements as m2')
            ->selectRaw("SUM(CASE WHEN m2.type = '".CardMachineMovement::IN."' THEN m2.amount ELSE -m2.amount END)")
            ->whereColumn('m2.card_machine_id', 'card_machine_movements.card_machine_id')
            ->whereColumn('m2.id', '<=', 'card_machine_movements.id');

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->select('card_machine_movements.*')
                ->selectSub($balanceAfter, 'balance_after')
                ->with(['creator:id,name', 'invoice:id,invoice_number', 'returnDoc:id,return_number', 'settlement:id,settlement_number']))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Nothing on this machine yet')
            ->emptyStateDescription('Card payments taken on it at the till, card refunds, settlements and adjustments appear here.')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('source')
                    ->label('Entry')
                    ->badge()
                    ->formatStateUsing(fn (CardMachineMovement $record): string => match (true) {
                        $record->source === CardMachineMovement::SOURCE_REFUND && $record->type === CardMachineMovement::IN => 'Card refund reversed',
                        default => CardMachineMovement::SOURCE_LABELS[$record->source] ?? $record->source,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        CardMachineMovement::SOURCE_SALE => 'success',
                        CardMachineMovement::SOURCE_SETTLEMENT => 'info',
                        CardMachineMovement::SOURCE_VARIANCE, CardMachineMovement::SOURCE_REVERSAL => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('note')
                    ->label('Details')
                    ->wrap()
                    ->description(fn (CardMachineMovement $record): ?string => $record->reference)
                    ->url(fn (CardMachineMovement $record): ?string => $record->invoice_id && $record->invoice
                        ? ViewInvoice::getUrl(['record' => $record->invoice_id])
                        : null)
                    ->placeholder('—'),
                TextColumn::make('in')
                    ->label('In')
                    ->state(fn (CardMachineMovement $record): ?float => $record->type === CardMachineMovement::IN ? (float) $record->amount : null)
                    ->money($currency)
                    ->color('success')
                    ->placeholder(''),
                TextColumn::make('out')
                    ->label('Out')
                    ->state(fn (CardMachineMovement $record): ?float => $record->type === CardMachineMovement::OUT ? (float) $record->amount : null)
                    ->money($currency)
                    ->color('danger')
                    ->placeholder(''),
                TextColumn::make('balance_after')->label('Balance')->money($currency)->weight('bold'),
                TextColumn::make('creator.name')->label('By')->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('source')
                    ->label('Entry')
                    ->options(CardMachineMovement::SOURCE_LABELS),
                ReportDateRange::filter('created_at', allowAll: true),
                TableFilters::user('created_by', 'creator', 'Done by'),
            ]);
    }
}
