<?php

namespace App\Filament\Support;

use App\Filament\Resources\ProductResource;
use App\Models\Branch;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use App\Services\ProductTrackingSettings;
use App\Support\Quantity;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

class ProductOpeningStock
{
    public static function section(): Section
    {
        return Section::make('Opening stock')
            ->description('Add stock already on hand while creating this product. Saving receives it immediately, with the same costs, selling prices and tracking details as a confirmed GRN. With a Supplier chosen under Details, it is received from that supplier and recorded against their account, just like a GRN from them.')
            ->visible(fn (string $operation): bool => $operation === 'create' && ProductResource::canAddOpeningStock())
            ->schema([
                Toggle::make('add_opening_stock')
                    ->label('Add opening stock')
                    ->default(fn (): bool => ProductResource::canAddOpeningStock())
                    ->helperText('On by default. Enter the opening quantity and prices below, or switch it off to create this product without stock.'),
                Group::make()
                            ->statePath('opening_stock')
                            ->visibleJs('$wire.data.add_opening_stock')
                            ->schema([
                                RelationSelect::standalone(
                                    name: 'branch_id',
                                    modelClass: Branch::class,
                                    titleAttribute: 'name',
                                    modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                                )
                                    ->label('Branch')
                                    ->required(fn (Get $get): bool => (bool) $get('data.add_opening_stock', isAbsolute: true))
                                    ->default(fn (): ?int => app(CurrentContext::class)->soleBranchId() ?? app(CurrentContext::class)->branchId())
                                    ->disabled(fn (): bool => app(CurrentContext::class)->soleBranchId() !== null)
                                    ->dehydrated()
                                    ->helperText('The branch holding this opening stock.'),
                                TextInput::make('reference')
                                    ->label('Reference')
                                    ->maxLength(100)
                                    ->helperText('Leave blank to generate a reference.'),
                                Textarea::make('note')->maxLength(500),
                                Repeater::make('items')
                                    ->label(fn (Get $get): string => static::tracks($get, 'is_batch_tracked') ? 'Opening lots' : 'Opening quantity & prices')
                                    // Service validation must point back to the rendered
                                    // row, whose key is a UUID rather than a line number.
                                    ->mutateDehydratedStateUsing(fn (?array $state): array => $state ?? [])
                                    ->schema([
                                        TextInput::make('quantity')
                                            ->numeric()
                                            ->required(fn (Get $get): bool => (bool) $get('data.add_opening_stock', isAbsolute: true))
                                            ->minValue(0.0001)
                                            ->step(fn (Get $get): string => static::allowsFractionalQuantity($get) ? '0.0001' : '1')
                                            ->rule(fn (Get $get): string => static::allowsFractionalQuantity($get) ? 'decimal:0,4' : 'integer')
                                            ->live(onBlur: true)
                                            ->suffix(fn (Get $get): ?string => Quantity::unitLabel(static::unit($get)))
                                            ->helperText("Quantity already on hand, in the product's base unit."),
                                        TextInput::make('unit_cost')
                                            ->label('Cost Price')
                                            ->numeric()
                                            ->minValue(0)
                                            ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol())
                                            ->helperText('Cost per unit. Leave blank if unknown.'),
                                        TextInput::make('sale_price')
                                            ->label('Selling Price')
                                            ->numeric()
                                            ->required(fn (Get $get): bool => (bool) $get('data.add_opening_stock', isAbsolute: true))
                                            ->minValue(0.01)
                                            ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol())
                                            ->helperText('Selling price per unit for this stock.'),
                                        DatePicker::make('expiry_date')
                                            ->visible(fn (Get $get): bool => static::tracks($get, 'is_expiry_tracked'))
                                            ->required(fn (Get $get): bool => (bool) $get('data.add_opening_stock', isAbsolute: true) && static::tracks($get, 'is_expiry_tracked')),
                                        DatePicker::make('manufacture_date')
                                            ->visible(fn (Get $get): bool => static::tracks($get, 'is_expiry_tracked')),
                                        TextInput::make('batch_cost')
                                            ->label('Batch Cost')
                                            ->numeric()
                                            ->minValue(0)
                                            ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol())
                                            ->visible(fn (Get $get): bool => static::tracks($get, 'is_batch_tracked'))
                                            ->helperText('Optional cost per unit for this lot; overrides Cost Price for stock valuation.'),
                                        Repeater::make('serial_numbers')
                                            ->label('Serial numbers')
                                            ->simple(TextInput::make('serial')->required(fn (Get $get): bool => (bool) $get('data.add_opening_stock', isAbsolute: true))->maxLength(150)->extraInputAttributes(['data-scan-ignore' => true]))
                                            ->visible(fn (Get $get): bool => static::tracks($get, 'is_serial_tracked'))
                                            ->minItems(fn (Get $get): int => static::tracks($get, 'is_serial_tracked') ? max(0, (int) $get('quantity')) : 0)
                                            ->maxItems(fn (Get $get): ?int => static::tracks($get, 'is_serial_tracked') ? max(0, (int) $get('quantity')) : null)
                                            ->defaultItems(0)
                                            ->addActionLabel('Add serial number')
                                            ->helperText('Enter one unique serial number for every unit.')
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(2)
                                    ->defaultItems(1)
                                    ->minItems(fn (Get $get): int => $get('data.add_opening_stock', isAbsolute: true) ? 1 : 0)
                                    ->maxItems(fn (Get $get): ?int => static::tracks($get, 'is_batch_tracked') ? null : 1)
                                    ->addActionLabel('Add opening lot')
                                    ->reorderable(false)
                                    ->columnSpanFull(),
                            ])
                            ->columns(2)
                            ->columnSpanFull(),
                            
            ])
            ->columnSpanFull();
    }

    /** Match the tracking policy that will be applied when the product is saved. */
    private static function tracks(Get $get, string $flag): bool
    {
        $tracking = app(ProductTrackingSettings::class);
        $flags = $tracking->forcedFlags();

        if ($flags === null) {
            $batch = (bool) $get('data.is_batch_tracked', isAbsolute: true);
            $serial = $batch && (bool) $get('data.is_serial_tracked', isAbsolute: true);
            $expiry = $batch && (bool) $get('data.is_expiry_tracked', isAbsolute: true);

            if (! $tracking->isUnrestricted()) {
                $profile = $get('data.tracking_profile', isAbsolute: true);
                $flags = ProductTrackingSettings::FIXED_FLAGS[$profile] ?? null;
            }

            $flags ??= ProductTrackingSettings::FIXED_FLAGS[$tracking->nearestAllowed($batch, $serial, $expiry)];
        }

        return (bool) $flags[$flag];
    }

    private static function unit(Get $get): ?UnitOfMeasure
    {
        return UnitOfMeasure::find($get('data.base_unit_id', isAbsolute: true));
    }

    private static function allowsFractionalQuantity(Get $get): bool
    {
        return ! static::tracks($get, 'is_serial_tracked') && (bool) static::unit($get)?->is_fractional;
    }
}
