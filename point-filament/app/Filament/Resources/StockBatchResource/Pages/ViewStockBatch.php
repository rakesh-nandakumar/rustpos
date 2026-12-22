<?php

namespace App\Filament\Resources\StockBatchResource\Pages;

use App\Filament\Resources\StockBatchResource;
use App\Models\Inventory\StockBatch;
use App\Models\StockMovement;
use App\Services\CostTracking;
use App\Services\DiscountLimits;
use App\Services\PriceSettings;
use App\Support\Quantity;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ViewStockBatch extends ViewRecord
{
    protected function getHeaderActions(): array
    {
        return [StockBatchResource::pricingAction()];
    }

    protected static string $resource = StockBatchResource::class;

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                TextEntry::make('internal_batch_number'),
                TextEntry::make('product.name'),
                TextEntry::make('branch.name'),
                TextEntry::make('batch_cost')->label('Cost Price')->numeric(6),
                TextEntry::make('minimum_selling_price')->label('Minimum Selling Price')
                    ->state(fn (StockBatch $record): ?float => app(DiscountLimits::class)->forLot($record)->minimum)
                    ->numeric(2)->placeholder('Cost unknown')
                    ->visible(fn (): bool => app(CostTracking::class)->enabled() && app(PriceSettings::class)->costCalculated()),
                TextEntry::make('cashier_discount_limit')->label('Cashier Discount Limit')
                    ->state(fn (StockBatch $record): ?float => app(DiscountLimits::class)->forLot($record)->limit)
                    ->numeric(2)->placeholder('None')
                    ->visible(fn (): bool => app(PriceSettings::class)->costCalculated()),
                TextEntry::make('sale_price')->label('Selling Price')->numeric(2),
                TextEntry::make('available_quantity')
                    ->formatStateUsing(fn ($state, StockBatch $record): string => Quantity::format($state, $record->product?->baseUnit)),
                TextEntry::make('expiry_date')->date()->placeholder('—'),
                TextEntry::make('status.name')->badge()->color(fn () => $this->record->status?->color ?? 'gray'),
            ])->columns(3),
            Section::make('Movement History')->schema([
                RepeatableEntry::make('movements')
                    ->getStateUsing(fn () => StockMovement::with('unit')->where('stock_batch_id', $this->record->id)->orderByDesc('created_at')->get())
                    ->schema([
                        TextEntry::make('movementType.name')->label('Type'),
                        TextEntry::make('quantity_change')
                            ->formatStateUsing(fn ($state, StockMovement $record): string => Quantity::format($state, $record->unit)),
                        TextEntry::make('created_at')->dateTime(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ]),
        ]);
    }
}
