<?php

namespace App\Filament\Resources\PurchaseOrderResource\Pages;

use App\Filament\Resources\PurchaseOrderResource;
use App\Models\Inventory\Grn;
use App\Models\Purchasing\PurchaseOrderItem;
use App\Services\Ai\OrderRecommendationEngine;
use App\Services\CurrentContext;
use App\Support\Ai\AiBrand;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * The confirm/send/cancel transitions here are the same Action objects the
 * table row uses (PurchaseOrderResource::transitionActions()), minus the
 * redundant "view" link — same pattern as GRN's ViewGrn.
 */
class ViewPurchaseOrder extends ViewRecord
{
    protected static string $resource = PurchaseOrderResource::class;

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                TextEntry::make('po_number')->label('PO #'),
                TextEntry::make('supplier.name'),
                TextEntry::make('branch.name'),
                TextEntry::make('status.name')->badge()->color(fn () => $this->record->status?->color ?? 'gray'),
                TextEntry::make('expected_date')->date(),
                TextEntry::make('confirmedBy.name')->label('Confirmed by')->placeholder('—'),
                TextEntry::make('confirmed_at')->label('Confirmed at')->dateTime()->placeholder('—'),
                TextEntry::make('ai_generated')
                    ->label('')
                    ->badge()
                    ->icon(Heroicon::OutlinedSparkles)
                    ->color('primary')
                    ->formatStateUsing(fn (): string => AiBrand::NAME.'-generated')
                    ->visible(fn (): bool => (bool) $this->record->ai_generated),
                TextEntry::make('ai_summary')
                    ->label(AiBrand::POWERED_BY)
                    ->formatStateUsing(function (?array $state): string {
                        $mode = ($state['mode'] ?? null) === OrderRecommendationEngine::MODE_REORDER_LEVEL
                            ? 'Below reorder level only'
                            : 'AI recommendations';
                        $generatedAt = isset($state['generated_at'])
                            ? CarbonImmutable::parse($state['generated_at'])->diffForHumans()
                            : null;

                        return trim($mode.($generatedAt ? " · generated {$generatedAt}" : ''));
                    })
                    ->visible(fn (): bool => (bool) $this->record->ai_generated)
                    ->columnSpanFull(),
                TextEntry::make('notes')->columnSpanFull(),
            ])->columns(3),
            Section::make('Items')->schema([
                RepeatableEntry::make('items')
                    ->schema([
                        TextEntry::make('product.name')->label('Product'),
                        TextEntry::make('ordered_quantity')
                            ->label('Ordered')
                            ->formatStateUsing(fn ($state, PurchaseOrderItem $record): string => Quantity::format($state, $record->unit)),
                        TextEntry::make('received_quantity')
                            ->label('Received')
                            ->formatStateUsing(fn ($state, PurchaseOrderItem $record): string => Quantity::format($state, $record->unit)),
                        TextEntry::make('unit_cost')->money(fn () => app(CurrentContext::class)->currencyCode()),
                        TextEntry::make('ai_recommended_quantity')
                            ->label('AI recommends')
                            ->badge()
                            ->color('primary')
                            ->formatStateUsing(fn ($state, PurchaseOrderItem $record): string => Quantity::format($state, $record->unit))
                            ->visible(fn (PurchaseOrderItem $record): bool => $record->ai_reason !== null),
                        TextEntry::make('ai_reason')
                            ->label('AI reasoning')
                            ->formatStateUsing(fn (?array $state): string => implode(' ', $state['reasons'] ?? []))
                            ->visible(fn (PurchaseOrderItem $record): bool => $record->ai_reason !== null)
                            ->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]),
            Section::make('GRNs')->schema([
                RepeatableEntry::make('grns')
                    ->schema([
                        TextEntry::make('grn_number'),
                        TextEntry::make('grnStatus.name')
                            ->label('Status')
                            ->badge()
                            ->color(fn (Grn $record): string => $record->grnStatus?->color ?? 'gray'),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ])->visible(fn (): bool => $this->record->grns->isNotEmpty()),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return collect(PurchaseOrderResource::transitionActions())
            ->reject(fn ($action) => $action->getName() === 'view')
            ->all();
    }
}
