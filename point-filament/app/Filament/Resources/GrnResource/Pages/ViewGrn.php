<?php

namespace App\Filament\Resources\GrnResource\Pages;

use App\Filament\Resources\GrnResource;
use App\Models\Inventory\Grn;
use App\Models\Inventory\GrnItem;
use App\Services\CostBreakdown;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\GrnDiscountCalculator;
use App\Support\Quantity;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * The confirm/delete transitions here are the same Action objects the table
 * row uses (GrnResource::transitionActions()), minus the redundant "view"
 * link, so a GRN can be confirmed or deleted from its own detail page
 * instead of only from the list.
 */
class ViewGrn extends ViewRecord
{
    protected static string $resource = GrnResource::class;

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                TextEntry::make('reference')->label('GRN Number')->placeholder('—'),
                TextEntry::make('grn_date')->label('GRN Date')->date()->placeholder('—'),
                TextEntry::make('grn_number')->label('Doc #'),
                TextEntry::make('branch.name'),
                TextEntry::make('supplier.name')->placeholder('—'),
                TextEntry::make('grnStatus.name')
                    ->label('Status')
                    ->badge()
                    ->color(fn (Grn $record): string => $record->grnStatus?->color ?? 'gray'),
                TextEntry::make('confirmedBy.name')->label('Confirmed by')->placeholder('—'),
                TextEntry::make('note')->columnSpanFull(),
            ])->columns(3),
            ...(GrnResource::costCalculated() ? $this->calculatedSections() : $this->enteredSections()),

        ]);
    }

    /**
     * With calculated costs: the Supplier Price, how the Cost Price was worked
     * out and the price levels it gave the goods.
     *
     * @return array<int, mixed>
     */
    private function calculatedSections(): array
    {
        return [
            Section::make('Items')->schema([
                RepeatableEntry::make('items')
                    ->schema([
                        TextEntry::make('product.name')->label('Product'),
                        TextEntry::make('quantity')
                            ->state(fn (GrnItem $record): float => $record->paidQuantity())
                            ->formatStateUsing(fn ($state, GrnItem $record): string => Quantity::format($state, $record->unit)),
                        ...static::freeQuantityEntries(),
                        TextEntry::make('unit_cost')->label('Supplier Price')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—'),
                        TextEntry::make('effective_unit_cost')->label('Cost Price')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Unknown')
                            ->visible(fn (): bool => app(CostTracking::class)->enabled()),
                        TextEntry::make('min_sale_price')->label('Minimum Selling Price')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—')
                            ->helperText(fn (GrnItem $record): ?string => $record->min_sale_price === null ? null : ($record->min_sale_price_entered ? 'Entered' : 'Cost Price + markup'))
                            ->visible(fn (GrnItem $record): bool => app(CostTracking::class)->enabled() || $record->min_sale_price_entered),
                        TextEntry::make('discount_limit_price')->label('Cashier Discount Limit')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Usual share'),
                        // Kept on the line so the price this GRN pushed onto the
                        // product stays readable after later GRNs move it on.
                        TextEntry::make('sale_price')->label('Selling Price')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—'),
                        Section::make('How the Cost Price is calculated')
                            ->schema([
                                ViewEntry::make('cost_breakdown')
                                    ->hiddenLabel()
                                    ->view('filament.infolists.cost-breakdown')
                                    ->state(function (GrnItem $record): array {
                                        // Spare every line a query for the GRN it is already on.
                                        $record->setRelation('grn', $this->getRecord());

                                        return [
                                            'breakdown' => app(CostBreakdown::class)->forItem($record),
                                            'currency' => app(CurrentContext::class)->currencySymbol(),
                                        ];
                                    })
                                    ->columnSpanFull(),
                            ])->collapsible()->columnSpanFull()
                            ->visible(fn (): bool => app(CostTracking::class)->enabled()),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]),
            Section::make('Purchase totals')
                ->visible(fn (Grn $record): bool => app(CostTracking::class)->enabled() && $record->total_cost !== null)
                ->description('Supplier discounts and free goods reduce inventory cost and flow into Gross Profit and Net Profit as goods are sold.')
                ->schema([
                    TextEntry::make('charged_total')->label('Supplier price of charged units')
                        ->state(fn (Grn $record): ?float => $record->gross_total === null ? null : round((float) $record->gross_total - (float) $record->free_discount_total, 2))
                        ->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Incomplete costs'),
                    TextEntry::make('line_discount_total')->label('Unit and line discounts')->money(fn () => app(CurrentContext::class)->currencyCode()),
                    TextEntry::make('bill_discount_total')->label('Bill discounts')->money(fn () => app(CurrentContext::class)->currencyCode()),
                    TextEntry::make('expense_total')->label('Expenses')->money(fn () => app(CurrentContext::class)->currencyCode())
                        ->visible(fn (Grn $record): bool => (float) $record->expense_total > 0),
                    TextEntry::make('net_total')->label('Net purchase total')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Incomplete costs'),
                    TextEntry::make('supplier_adjustment_amount')->label('Supplier adjustment')->money(fn () => app(CurrentContext::class)->currencyCode())
                        ->visible(fn (Grn $record): bool => (float) $record->supplier_adjustment_amount > 0),
                    TextEntry::make('supplier_adjustment_reason')->label('Adjustment reason')
                        ->state(fn (Grn $record): string => match ($record->supplier_adjustment_reason) {
                            'shortage' => 'Shortage',
                            'return' => 'Return',
                            'damage' => 'Damage',
                            'other' => 'Other: '.$record->supplier_adjustment_other_reason,
                            default => (string) $record->supplier_adjustment_reason,
                        })
                        ->visible(fn (Grn $record): bool => filled($record->supplier_adjustment_reason)),
                    TextEntry::make('supplier_payable')->label('Final supplier amount')
                        ->state(fn (Grn $record): float => $record->supplierPayableCents() / 100)
                        ->money(fn () => app(CurrentContext::class)->currencyCode()),
                    TextEntry::make('free_discount_total')->label('Free goods, at supplier price')->money(fn () => app(CurrentContext::class)->currencyCode())
                        ->visible(fn (Grn $record): bool => (float) $record->free_discount_total > 0),
                    TextEntry::make('free_goods_allocation')->label('Free goods spread')
                        ->state(fn (Grn $record): string => GrnDiscountCalculator::freeGoodsMethod($record->free_goods_allocation) === GrnDiscountCalculator::FREE_GOODS_BILL
                            ? 'Across the whole bill' : 'Over the same item')
                        ->visible(fn (Grn $record): bool => (float) $record->free_discount_total > 0),
                    TextEntry::make('stock_value')->label('Value added to stock')
                        ->state(fn (Grn $record): float => round((float) $record->items->sum(fn (GrnItem $item): float => (float) ($item->cost_total ?? $item->net_total)), 2))
                        ->money(fn () => app(CurrentContext::class)->currencyCode())
                        ->visible(fn (Grn $record): bool => $record->items->contains(fn (GrnItem $item): bool => $item->cost_override !== null)),
                    RepeatableEntry::make('discounts')->label('Bill discounts in application order')
                        ->visible(fn (Grn $record): bool => ! empty($record->discounts))
                        ->schema(static::billDiscountEntries())->columns(3)->columnSpanFull(),
                    RepeatableEntry::make('expenses')->label('Expenses')
                        ->visible(fn (Grn $record): bool => ! empty($record->expenses))
                        ->schema([
                            TextEntry::make('name')->label('Description')->placeholder('—'),
                            TextEntry::make('amount')->label('Amount')->money(fn () => app(CurrentContext::class)->currencyCode()),
                        ])->columns(2)->columnSpanFull(),
                ])->columns(3),
        ];
    }

    /**
     * With entered costs: the receipt as it was shown before calculated costs.
     *
     * @return array<int, mixed>
     */
    private function enteredSections(): array
    {
        return [
            Section::make('Items')->schema([
                RepeatableEntry::make('items')
                    ->schema([
                        TextEntry::make('product.name')->label('Product'),
                        TextEntry::make('quantity')
                            ->state(fn (GrnItem $record): float => $record->paidQuantity())
                            ->formatStateUsing(fn ($state, GrnItem $record): string => Quantity::format($state, $record->unit)),
                        ...static::freeQuantityEntries(),
                        TextEntry::make('unit_cost')->label('Cost Price')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—'),
                        // Kept on the line so the price this GRN pushed onto the
                        // product stays readable after later GRNs move it on.
                        TextEntry::make('sale_price')->label('Selling Price')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—'),
                        Section::make('Purchase cost and supplier discounts')
                            ->schema([
                                TextEntry::make('gross_total')->label('Before discounts')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Not recorded'),
                                TextEntry::make('free_discount_total')->label('Free quantity saving')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Not recorded'),
                                TextEntry::make('line_discount_total')->label('Unit and line discounts')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Not recorded'),
                                TextEntry::make('bill_discount_total')->label('Allocated bill discounts')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Not recorded'),
                                TextEntry::make('net_total')->label('Net line cost')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Unknown'),
                                TextEntry::make('effective_unit_cost')->label('Net cost per received unit')->numeric(6)->placeholder('Unknown'),
                                RepeatableEntry::make('discounts')->label('Discounts in application order')
                                    ->visible(fn (GrnItem $record): bool => ! empty($record->discounts))
                                    ->schema(static::discountEntries(true))->columns(3)->columnSpanFull(),
                            ])->columns(3)->collapsible()->columnSpanFull()
                            ->visible(fn (GrnItem $record): bool => app(CostTracking::class)->enabled()
                                && ((float) $record->free_quantity > 0 || ! empty($record->discounts) || (float) $record->bill_discount_total > 0)),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]),
            Section::make('Purchase totals')
                ->visible(fn (Grn $record): bool => app(CostTracking::class)->enabled() && $record->total_cost !== null)
                ->description('Supplier discounts reduce inventory cost and flow into Gross Profit and Net Profit as goods are sold.')
                ->schema([
                    TextEntry::make('gross_total')->label('Before discounts')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Incomplete costs'),
                    TextEntry::make('free_discount_total')->label('Free quantity saving')->money(fn () => app(CurrentContext::class)->currencyCode()),
                    TextEntry::make('line_discount_total')->label('Unit and line discounts')->money(fn () => app(CurrentContext::class)->currencyCode()),
                    TextEntry::make('bill_discount_total')->label('Bill discounts')->money(fn () => app(CurrentContext::class)->currencyCode()),
                    TextEntry::make('net_total')->label('Net purchase total')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('Incomplete costs'),
                    RepeatableEntry::make('discounts')->label('Bill discounts in application order')
                        ->visible(fn (Grn $record): bool => ! empty($record->discounts))
                        ->schema(static::discountEntries(false))->columns(3)->columnSpanFull(),
                ])->columns(3),
        ];
    }

    /** The free units beside the quantity paid for, and what the two come to. */
    private static function freeQuantityEntries(): array
    {
        $hasFree = fn (GrnItem $record): bool => (float) $record->free_quantity > 0;

        return [
            TextEntry::make('free_quantity')->label('Free quantity')
                ->formatStateUsing(fn ($state, GrnItem $record): string => Quantity::format($state, $record->unit))
                ->visible($hasFree),
            TextEntry::make('received_quantity')->label('Total received')
                ->state(fn (GrnItem $record): string => Quantity::format($record->quantity, $record->unit))
                ->visible($hasFree),
        ];
    }

    private static function discountEntries(bool $line): array
    {
        return [
            TextEntry::make('label')->label('Description')->placeholder('Supplier discount'),
            TextEntry::make('type')->label('Type')->formatStateUsing(fn ($state): string => $state === 'percentage' ? 'Percentage' : 'Fixed amount'),
            TextEntry::make('value')->label('Entered discount')->numeric(4),
            ...($line ? [TextEntry::make('scope')->label('Applied to')->formatStateUsing(fn ($state): string => $state === 'unit' ? 'Per charged unit' : 'Whole line')] : [
                TextEntry::make('minimum_amount')->label('Minimum subtotal')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('None'),
                TextEntry::make('minimum_quantity')->label('Minimum received quantity')->numeric(4)->placeholder('None'),
                TextEntry::make('eligible')->label('Minimum met')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No'),
            ]),
            TextEntry::make('basis')->label('Balance before discount')->money(fn () => app(CurrentContext::class)->currencyCode()),
            TextEntry::make('amount')->label('Applied discount')->money(fn () => app(CurrentContext::class)->currencyCode()),
        ];
    }

    private static function billDiscountEntries(): array
    {
        return [
            TextEntry::make('label')->label('Description')->placeholder('Supplier discount'),
            TextEntry::make('type')->label('Type')->formatStateUsing(fn ($state): string => $state === 'percentage' ? 'Percentage' : 'Fixed amount'),
            TextEntry::make('value')->label('Entered discount')->numeric(4),
            TextEntry::make('minimum_amount')->label('Minimum subtotal')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('None'),
            TextEntry::make('minimum_quantity')->label('Minimum received quantity')->numeric(4)->placeholder('None'),
            TextEntry::make('eligible')->label('Minimum met')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No'),
            TextEntry::make('basis')->label('Balance before discount')->money(fn () => app(CurrentContext::class)->currencyCode()),
            TextEntry::make('amount')->label('Applied discount')->money(fn () => app(CurrentContext::class)->currencyCode()),
        ];
    }

    protected function getHeaderActions(): array
    {
        return array_merge([
            Action::make('print80')
                ->label('Print 80 mm')
                ->icon('heroicon-o-printer')
                ->url(fn (Grn $record): string => route('grns.print', ['grn' => $record->id, 'paper' => 'thermal80']))
                ->openUrlInNewTab()
                ->authorize(fn (Grn $record): bool => GrnResource::canView($record)),
            Action::make('printA4')
                ->label('Print A4')
                ->icon('heroicon-o-printer')
                ->url(fn (Grn $record): string => route('grns.print', ['grn' => $record->id, 'paper' => 'a4']))
                ->openUrlInNewTab()
                ->authorize(fn (Grn $record): bool => GrnResource::canView($record)),
            Action::make('barcodeLabels')
                ->label('Barcode Labels')
                ->icon('heroicon-o-tag')
                ->modalContent(fn (Grn $record): \Illuminate\Contracts\View\View => view('filament.grns.barcode-labels-modal', ['grn' => $record]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->authorize(fn (Grn $record): bool => GrnResource::canView($record)),
            Action::make('payment')
                ->label('Payment')
                ->icon('heroicon-o-currency-dollar')
                ->modalContent(fn (Grn $record): \Illuminate\Contracts\View\View => view('filament.grns.payment-section-modal', ['grn' => $record]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->authorize(fn (Grn $record): bool => GrnResource::canView($record)),
            EditAction::make(),
        ], collect(GrnResource::transitionActions())
            ->reject(fn ($action) => $action->getName() === 'view')
            ->all());
    }
}
