<?php

namespace App\Filament\Resources\CardMachineResource\Pages;

use App\Filament\Resources\CardMachineResource;
use App\Models\Sales\CardMachine;
use App\Services\CardMachineService;
use App\Services\CurrentContext;
use App\Support\ReasonOptions;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * One card machine: who it belongs to, what it is expected to hold now, and
 * what has built up since it was last settled — the figures the next
 * settlement slip should add up to. Below, its full statement (every movement
 * with the balance after it) and its settlements.
 */
class ViewCardMachine extends ViewRecord
{
    protected static string $resource = CardMachineResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CardMachineResource::settleAction(),
            CardMachineResource::adjustAction(),
            EditAction::make(),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        $money = fn (): string => app(CurrentContext::class)->currencyCode();

        /** @var CardMachine $machine */
        $machine = $this->getRecord();
        $pending = app(CardMachineService::class)->sinceLastSettlement($machine);
        $last = $pending['last'];

        return $schema->components([
            Section::make()->schema([
                TextEntry::make('identifier'),
                TextEntry::make('name'),
                TextEntry::make('branch.name')->label('Branch')->placeholder('—'),
                TextEntry::make('provider')->label('Bank / provider')->placeholder('—'),
                TextEntry::make('terminal_id')->label('Terminal ID (TID)')->placeholder('—'),
                TextEntry::make('merchant_id')->label('Merchant ID (MID)')->placeholder('—'),
                IconEntry::make('is_active')->label('Active')->boolean(),
                IconEntry::make('is_ta_machine')->label('TA machine')->boolean(),
                TextEntry::make('notes')->columnSpanFull()->visible(fn (CardMachine $record): bool => filled($record->notes)),
            ])->columns(4)->columnSpanFull(),

            Grid::make(['default' => 1, 'lg' => 2])->columnSpanFull()->schema([
                Section::make('Waiting to be settled')
                    ->description($last
                        ? 'Since settlement '.$last->settlement_number.' on '.$last->settled_at?->format('d M Y, H:i').'.'
                        : 'This machine has never been settled.')
                    ->schema([
                        TextEntry::make('pending_brought_forward')->label('Left from the last settlement')->state($pending['brought_forward'])->money($money)->inlineLabel()
                            ->visible(abs($pending['brought_forward']) > 0.001),
                        TextEntry::make('pending_sales')->label('Card sales ('.$pending['count'].')')->state($pending['sales'])->money($money)->inlineLabel(),
                        TextEntry::make('pending_reversals')->label('Payments reversed')->state(0.0 - abs($pending['reversals']))->money($money)->inlineLabel(),
                        TextEntry::make('pending_refunds')->label('Card refunds')->state(0.0 - $pending['refunds'])->money($money)->inlineLabel(),
                        TextEntry::make('pending_adjustments')->label('Adjustments')->state($pending['adjustments'])->money($money)->inlineLabel()
                            ->visible(abs($pending['adjustments']) > 0.001),
                        TextEntry::make('pending_expected')
                            ->label('Expected balance')
                            ->state($pending['expected'])
                            ->money($money)
                            ->weight('bold')
                            ->size('lg')
                            ->inlineLabel()
                            ->helperText('What the next settlement should come to.'),
                        TextEntry::make('pending_since')->label('Oldest unsettled entry')->state($pending['since'])->dateTime('d M Y, H:i')->placeholder('—')->inlineLabel(),
                    ]),
                Section::make('Last settlement')
                    ->visible($last !== null)
                    ->schema($last ? [
                        TextEntry::make('last_number')->label('Settlement')->state($last->settlement_number)->inlineLabel(),
                        TextEntry::make('last_batch')->label('Batch')->state($last->batch_number)->placeholder('—')->inlineLabel(),
                        TextEntry::make('last_expected')->label('Expected')->state((float) $last->expected_amount)->money($money)->inlineLabel(),
                        TextEntry::make('last_settled')->label('Settled')->state((float) $last->settled_amount)->money($money)->weight('bold')->inlineLabel(),
                        TextEntry::make('last_variance')
                            ->label('Variance')
                            ->state((float) $last->variance)
                            ->money($money)
                            ->inlineLabel()
                            ->color(match (true) {
                                (float) $last->variance < -0.001 => 'danger',
                                (float) $last->variance > 0.001 => 'warning',
                                default => 'success',
                            })
                            ->helperText(match (true) {
                                (float) $last->carried_forward > 0.001 => 'Shortfall left on the machine for the next settlement.',
                                abs((float) $last->variance) > 0.001 => 'Written off.',
                                default => 'Balanced.',
                            }),
                        TextEntry::make('last_reason')
                            ->label('Reason')
                            ->state(ReasonOptions::combine($last->reason, $last->note, ReasonOptions::cardMachineVariance()))
                            ->placeholder('—')
                            ->inlineLabel(),
                        TextEntry::make('last_fee')->label('Bank commission')->state((float) $last->fee_amount)->money($money)->inlineLabel()
                            ->visible((float) $last->fee_amount > 0),
                        TextEntry::make('last_net')->label('Net to bank')->state((float) $last->net_amount)->money($money)->inlineLabel(),
                        TextEntry::make('last_by')->label('Recorded by')->state($last->settledBy?->name)->placeholder('—')->inlineLabel(),
                    ] : []),
            ]),
        ]);
    }
}
