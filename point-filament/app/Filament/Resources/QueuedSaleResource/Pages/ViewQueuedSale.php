<?php

namespace App\Filament\Resources\QueuedSaleResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\QueuedSaleResource;
use App\Models\Sales\QueuedSale;
use App\Services\CurrentContext;
use App\Services\Pos\QueuedSaleDiagnoser;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * One parked till sale: what the customer bought and paid, exactly as the
 * terminal recorded it, beside what is wrong with it today. The header offers
 * the same three actions as the list.
 */
class ViewQueuedSale extends ViewRecord
{
    protected static string $resource = QueuedSaleResource::class;

    public function infolist(Schema $schema): Schema
    {
        /** @var QueuedSale $sale */
        $sale = $this->getRecord();
        $money = fn (): string => app(CurrentContext::class)->currencyCode();
        $waiting = $sale->status === QueuedSale::NEEDS_REVIEW;

        return $schema->components([
            Section::make('Sale')->schema([
                TextEntry::make('reference')->label('Receipt ref')->state($sale->reference ?: substr($sale->uuid, -8))->copyable(),
                TextEntry::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state)))
                    ->color(fn (string $state): string => match ($state) {
                        QueuedSale::NEEDS_REVIEW => 'danger',
                        QueuedSale::RESOLVED, QueuedSale::POSTED => 'success',
                        QueuedSale::VOIDED => 'gray',
                        default => 'warning',
                    }),
                TextEntry::make('reason_code')->label('Why held')->badge()->color('gray')
                    ->formatStateUsing(fn (?string $state): string => QueuedSaleResource::reasonLabel($state))
                    ->placeholder('—'),
                TextEntry::make('cashier.name')->label('Cashier')->placeholder('—'),
                TextEntry::make('till.name')->label('Till')->placeholder('—'),
                TextEntry::make('branch.name')->label('Branch')->placeholder('—'),
                TextEntry::make('sold_at')->label('Sold at the till')->dateTime('d M Y, H:i:s'),
                TextEntry::make('received_at')->label('Reached the server')->dateTime('d M Y, H:i:s'),
                TextEntry::make('expected_total')->label('Total the customer paid')->money($money)->weight('bold'),
                TextEntry::make('attempts')->label('Attempts')->numeric(),
                TextEntry::make('invoice.invoice_number')->label('Invoice')->placeholder('Not posted')
                    ->url(fn (QueuedSale $record): ?string => $record->invoice_id && InvoiceResource::canView($record->invoice)
                        ? InvoiceResource::getUrl('view', ['record' => $record->invoice_id])
                        : null),
            ])->columns(3),

            Section::make('Why the server held it')
                ->description('The customer has already left with the goods and a receipt. Fix the books so they match what happened at the till.')
                ->schema([
                    TextEntry::make('error')->hiddenLabel()->color('danger')->columnSpanFull(),
                ])
                ->visible($waiting && filled($sale->error)),

            Section::make('What was sold')
                ->description($waiting ? 'As recorded at the till, beside what is wrong with each line right now.' : 'As recorded at the till.')
                ->schema([
                    ViewEntry::make('detail')
                        ->hiddenLabel()
                        ->view('filament.infolists.queued-sale-detail')
                        ->state($this->detail($sale))
                        ->columnSpanFull(),
                ]),

            Section::make($sale->status === QueuedSale::VOIDED ? 'How it was cancelled' : 'How it was resolved')
                ->schema([
                    TextEntry::make('resolver.name')->label('By')->placeholder('—'),
                    TextEntry::make('resolved_at')->label('At')->dateTime('d M Y, H:i'),
                    TextEntry::make('resolution_note')
                        ->label('Reason')
                        ->state($sale->void_reason ?: ($sale->resolution['note'] ?? null))
                        ->columnSpanFull(),
                    TextEntry::make('resolution_fixes')
                        ->label('Fixes applied')
                        ->state($this->fixesApplied($sale))
                        ->bulleted()
                        ->columnSpanFull()
                        ->visible(fn (): bool => $this->fixesApplied($sale) !== []),
                ])
                ->columns(2)
                ->visible(in_array($sale->status, [QueuedSale::RESOLVED, QueuedSale::VOIDED], true)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(QueuedSale $sale): array
    {
        $diagnosis = in_array($sale->status, [QueuedSale::NEEDS_REVIEW, QueuedSale::RECEIVED], true)
            ? app(QueuedSaleDiagnoser::class)->diagnose($sale)
            : null;

        $items = array_values($sale->payload['items'] ?? []);

        return [
            'lines' => collect($items)->map(fn (array $item, int $index): array => [
                'name' => $item['name'] ?? 'Item',
                'quantity' => (float) ($item['quantity'] ?? 0),
                'price' => (float) ($item['price'] ?? 0),
                'discount' => ($item['discount_value'] ?? 0) > 0
                    ? (($item['discount_type'] ?? '') === 'percentage' ? rtrim(rtrim(number_format((float) $item['discount_value'], 2), '0'), '.').'%' : number_format((float) $item['discount_value'], 2).' each')
                    : null,
                'issues' => $diagnosis['lines'][$index]['issues'] ?? [],
                'lots' => $diagnosis['lines'][$index]['lots'] ?? [],
                'chosen_lot_id' => $diagnosis['lines'][$index]['chosen_lot_id'] ?? null,
            ])->all(),
            'payments' => collect($sale->payload['payments'] ?? [])->map(fn (array $p): array => [
                'method' => str_replace('_', ' ', (string) ($p['method'] ?? '')),
                'amount' => (float) ($p['amount'] ?? 0),
                'reference' => $p['reference'] ?? $p['cheque_number'] ?? null,
            ])->all(),
            'sale_issues' => $diagnosis['sale_issues'] ?? [],
            'session' => $diagnosis['session'] ?? null,
            'discount' => (float) ($sale->payload['discount'] ?? 0),
            'note' => $sale->payload['order_notes'] ?? null,
            'total' => $sale->expected_total !== null ? (float) $sale->expected_total : null,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function fixesApplied(QueuedSale $sale): array
    {
        $resolution = $sale->resolution ?? [];
        $overrides = $resolution['overrides'] ?? [];
        $fixes = [];

        foreach ($resolution['stock_adjustments'] ?? [] as $adjustment) {
            $fixes[] = "Added {$adjustment['added']} unit(s) of stock to lot #{$adjustment['lot_id']} (stock adjustment #{$adjustment['adjustment_id']}).";
        }

        foreach ($overrides['lot_by_line'] ?? [] as $line => $lotId) {
            $fixes[] = 'Line '.($line + 1).' sold from lot #'.$lotId.'.';
        }

        if (! empty($overrides['honour_receipt_total']) && in_array('price_changed', $resolution['problems'] ?? [], true)) {
            $fixes[] = 'Invoice made to match the total on the receipt the customer was given.';
        }

        if (! empty($overrides['skip_discount_permissions'])) {
            $fixes[] = 'Discount approved by the manager.';
        }

        if (! empty($overrides['detach_from_shift'])) {
            $fixes[] = 'Posted without adding its cash to the closed till shift.';
        }

        return $fixes;
    }

    protected function getHeaderActions(): array
    {
        return [
            QueuedSaleResource::retryAction(),
            QueuedSaleResource::resolveAction(),
            QueuedSaleResource::voidAction(),
        ];
    }
}
