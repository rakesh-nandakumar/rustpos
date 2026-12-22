<?php

namespace App\Filament\Resources\TillSessionResource\Pages;

use App\Filament\Resources\TillSessionResource;
use App\Models\Sales\PosSession;
use App\Services\CurrentContext;
use App\Services\PosSettings;
use App\Services\TillHistoryService;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * One till session from open to close: who ran it, the cash reconciliation
 * (the same figures as the 80mm Z-report), what was sold by payment method,
 * and every movement through the drawer in order. The header prints it as
 * the 80mm Z-report or the A4 report, or downloads it as a PDF.
 */
class ViewTillSession extends ViewRecord
{
    protected static string $resource = TillSessionResource::class;

    /** @var array<string, mixed>|null */
    protected ?array $detail = null;

    /**
     * @return array<string, mixed>
     */
    protected function detail(): array
    {
        /** @var PosSession $session */
        $session = $this->getRecord();

        return $this->detail ??= app(TillHistoryService::class)->detail($session);
    }

    public function infolist(Schema $schema): Schema
    {
        $money = fn (): string => app(CurrentContext::class)->currencyCode();
        $detail = $this->detail();
        $r = $detail['reconciliation'];
        $isOpen = $detail['is_open'];

        $methodEntries = [];
        foreach ($detail['sales']['by_method'] as $i => $method) {
            $methodEntries[] = TextEntry::make("sales_method_{$i}")
                ->label($method['name'])
                ->state($method['amount'])
                ->money($money)
                ->inlineLabel();
        }

        return $schema->components([
            Section::make()->schema([
                TextEntry::make('till.name')->label('Till')->placeholder('—'),
                TextEntry::make('branch.name')->label('Branch')->placeholder('—'),
                TextEntry::make('state')
                    ->label('Status')
                    ->badge()
                    ->state($isOpen ? 'Open' : 'Closed')
                    ->color($isOpen ? 'warning' : 'success'),
                TextEntry::make('openedBy.name')->label('Opened by')->placeholder('—'),
                TextEntry::make('opened_at')->label('Opened at')->dateTime('d M Y, H:i'),
                TextEntry::make('duration')->label($isOpen ? 'Open for' : 'Duration')->state($detail['duration'])->placeholder('—'),
                TextEntry::make('closedBy.name')->label('Closed by')->placeholder('Still open'),
                TextEntry::make('closed_at')->label('Closed at')->dateTime('d M Y, H:i')->placeholder('Still open'),
                TextEntry::make('invoice_total_count')->label('Invoices')->state($detail['sales']['invoice_count'])->numeric(),
                TextEntry::make('opening_note')
                    ->label('Opening note')
                    ->columnSpanFull()
                    ->visible(fn (PosSession $record): bool => filled($record->opening_note)),
                TextEntry::make('close_note')
                    ->label('Reason for variance / close note')
                    ->columnSpanFull()
                    ->visible(fn (PosSession $record): bool => filled($record->close_note)),
            ])->columns(3),

            Grid::make(['default' => 1, 'lg' => 2])->schema([
                Section::make('Cash reconciliation')
                    ->description($isOpen
                        ? 'Running figures. The drawer is counted when the till is closed.'
                        : 'As recorded when the till was closed.')
                    ->schema([
                        TextEntry::make('rec_opening')->label('Opening float')->state($r['opening_balance'])->money($money)->inlineLabel(),
                        TextEntry::make('rec_sales')->label('Cash sales')->state($r['sales_cash'])->money($money)->inlineLabel(),
                        TextEntry::make('rec_refunds')->label('Cash refunds')->state(-abs($r['refunds']))->money($money)->inlineLabel(),
                        TextEntry::make('rec_in')->label('Manual cash in')->state($r['cash_in'])->money($money)->inlineLabel(),
                        TextEntry::make('rec_out')->label('Manual cash out')->state(-abs($r['cash_out']))->money($money)->inlineLabel(),
                        TextEntry::make('rec_voucher_out')->label('Voucher cash-outs')->state(-abs((float) ($r['voucher_payouts'] ?? 0)))->money($money)->inlineLabel()
                            ->visible((float) ($r['voucher_payouts'] ?? 0) > 0),
                        TextEntry::make('rec_expected')->label('Expected in drawer')->state($r['expected_balance'])->money($money)->weight('bold')->inlineLabel(),
                        TextEntry::make('rec_counted')->label('Counted (actual)')->state($r['counted_balance'])->money($money)->weight('bold')->inlineLabel()
                            ->visible(! $isOpen),
                        TextEntry::make('rec_variance')
                            ->label('Variance')
                            ->state($r['variance'])
                            ->money($money)
                            ->weight('bold')
                            ->inlineLabel()
                            ->color(match (true) {
                                $r['variance'] === null => null,
                                $r['variance'] < -0.001 => 'danger',
                                $r['variance'] > 0.001 => 'warning',
                                default => 'success',
                            })
                            ->helperText(match (true) {
                                $r['variance'] === null => null,
                                $r['variance'] < -0.001 => 'Shortage: less cash than expected',
                                $r['variance'] > 0.001 => 'Overage: more cash than expected',
                                default => 'Drawer balanced',
                            })
                            ->visible(! $isOpen),
                    ]),
                Section::make('Sales on this shift')
                    ->description('Every tender. Only the cash part goes through the drawer.')
                    ->schema([
                        TextEntry::make('sales_count')->label('Invoices')->state($detail['sales']['invoice_count'])->numeric()->inlineLabel(),
                        ...$methodEntries,
                        TextEntry::make('sales_total')->label('Total sales')->state($detail['sales']['total'])->money($money)->weight('bold')->inlineLabel(),
                    ]),
            ]),

            Section::make('Vouchers')
                ->description('Every voucher code applied to this shift\'s sales, and the vouchers cashed out from its drawer.')
                ->visible(($r['vouchers_applied'] ?? []) !== [] || ($r['voucher_encashments'] ?? []) !== [] || app(PosSettings::class)->vouchersEnabled())
                ->schema([
                    ViewEntry::make('vouchers')
                        ->hiddenLabel()
                        ->view('filament.infolists.till-vouchers')
                        ->state($r)
                        ->columnSpanFull(),
                ]),

            Section::make($isOpen ? 'Activity: opened to now' : 'Activity: opened to closed')
                ->description('Every movement through the drawer in order, with the cash that should be in the till after each one.')
                ->schema([
                    ViewEntry::make('activity')
                        ->hiddenLabel()
                        ->view('filament.infolists.till-activity')
                        ->state($detail['activity'])
                        ->columnSpanFull(),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return TillSessionResource::sessionPrintActions();
    }
}
