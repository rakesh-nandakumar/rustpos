<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\UnitOfMeasureResource\Pages\CreateUnitOfMeasure;
use App\Filament\Resources\UnitOfMeasureResource\Pages\EditUnitOfMeasure;
use App\Filament\Resources\UnitOfMeasureResource\Pages\ListUnitOfMeasures;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\AuditLog;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

/**
 * The unit of measure master.
 *
 * Beyond naming the unit, a row carries the tracking defaults a product
 * measured in it starts with. Those are a PREFILL TEMPLATE and nothing else:
 * pick a base unit on the product form and the three tracking toggles fill in
 * from here, then the operator changes whatever they like. Stock, pricing,
 * GRN and POS all read the product's own flags, never these — so a unit that
 * defaults to batch-tracked never stops an individual product from being
 * saved without it.
 *
 * Editing a unit's defaults therefore affects products created FROM THEN ON.
 * Existing products keep the flags they were saved with, which is the point:
 * changing a template must not silently re-key how stock already on the shelf
 * is tracked.
 */
class UnitOfMeasureResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = UnitOfMeasure::class;

    protected static string $permissionModuleKey = 'isms_units';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Units of Measure';

    protected static ?string $modelLabel = 'Unit of Measure';

    protected static ?string $pluralModelLabel = 'Units of Measure';

    protected static ?int $navigationSort = 25;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Unit')
                ->schema([
                    TextInput::make('code')
                        ->required()
                        ->maxLength(20)
                        ->alphaNum()
                        ->helperText('Short identifier used in code and on documents, e.g. EACH, KG, BOX. Cannot be changed once products use it.')
                        ->disabled(fn (?UnitOfMeasure $record): bool => $record !== null)
                        ->dehydrated(fn (?UnitOfMeasure $record): bool => $record === null)
                        ->unique(table: 'unit_of_measures', column: 'code', ignoreRecord: true)
                        ->afterStateUpdated(fn ($state, Set $set) => $set('code', Str::upper(trim((string) $state)))),
                    TextInput::make('name')
                        ->required()
                        ->maxLength(60)
                        ->helperText('What operators see in selects, e.g. Kilogram.'),
                    TextInput::make('sort_order')
                        ->numeric()
                        ->default(0)
                        ->minValue(0)
                        ->maxValue(65535)
                        ->helperText('Lower sorts first in unit selects.'),
                    Toggle::make('is_fractional')
                        ->label('Allows fractional quantities')
                        ->helperText('On for units sold by weight or volume, where 1.5 is a valid quantity. Off for units counted in whole numbers.'),
                    Toggle::make('is_active')
                        ->default(true)
                        ->helperText('Inactive units stay on existing products but are no longer offered when creating one.'),
                ])
                ->columns(2),

            Section::make('Default product tracking')
                ->description('A template to save typing, not a rule. These values prefill the tracking toggles when this unit is chosen as a product\'s base unit; the product form can override every one of them, and the product\'s own settings are what stock and pricing use. Changing them here never alters products that already exist.')
                ->schema([
                    Toggle::make('default_is_batch_tracked')
                        ->label('Batch-tracked by default')
                        ->helperText('On: new products in this unit start tracking stock per batch/lot, each with its own cost, price and dates. Off: they start as a single pool whose price the latest receipt overwrites.')
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set): void {
                            if (! $state) {
                                $set('default_is_expiry_tracked', false);
                                $set('default_is_serial_tracked', false);
                            }
                        }),
                    Toggle::make('default_is_serial_tracked')
                        ->label('Serial-tracked by default')
                        ->helperText('On: new products in this unit start requiring a serial number for every unit received on a GRN. Needs batch tracking.')
                        ->disabled(fn (Get $get): bool => ! $get('default_is_batch_tracked'))
                        ->dehydrateStateUsing(fn ($state, Get $get) => $get('default_is_batch_tracked') ? (bool) $state : false),
                    Toggle::make('default_is_expiry_tracked')
                        ->label('Expiry-tracked by default')
                        ->helperText('On: new products in this unit start requiring an expiry date on every GRN line and sell soonest-expiry-first. Needs batch tracking.')
                        ->disabled(fn (Get $get): bool => ! $get('default_is_batch_tracked'))
                        ->dehydrateStateUsing(fn ($state, Get $get) => $get('default_is_batch_tracked') ? (bool) $state : false),
                ])
                ->columns(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No units of measure yet')
            ->emptyStateDescription('Add the units your products are counted, weighed or measured in.')
            ->description(static::tableInfoBox('The units your products are counted, weighed or measured in — e.g. EACH, KG, BOX. Each unit carries the tracking defaults new products start with (batch/serial/expiry), plus whether fractional quantities like 1.5 are allowed. Search or filter by active/batch/fractional; open a row to edit; the Products column shows how many products use each unit.'))
            ->columns([
                TextColumn::make('code')->badge()->searchable()->sortable(),
                TextColumn::make('name')->searchable()->sortable(),
                IconColumn::make('is_fractional')->boolean()->label('Fractional'),
                IconColumn::make('default_is_batch_tracked')->boolean()->label('Batch'),
                IconColumn::make('default_is_serial_tracked')->boolean()->label('Serial'),
                IconColumn::make('default_is_expiry_tracked')->boolean()->label('Expiry'),
                TextColumn::make('products_count')
                    ->label('Products')
                    ->counts('products'),
                TextColumn::make('sort_order')->label('Order')->sortable()->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')->boolean()->label('Active'),
                TextColumn::make('deleter.name')->label('Deleted by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')->label('Deleted at')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
                TernaryFilter::make('default_is_batch_tracked')->label('Batch-tracked by default'),
                TernaryFilter::make('is_fractional')->label('Fractional'),
                TrashedFilter::make(),
            ])
            ->defaultSort('sort_order')
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                EditAction::make(),
                // Deleting a unit still in use is allowed — it is a soft
                // delete (product_units.unit_id's restrictOnDelete only
                // matters for a hard delete, which this never does), and
                // products/product_units keep resolving it via
                // ->withTrashed(). It just stops being offered on new
                // products/units going forward.
                DeleteAction::make()
                    ->after(fn (UnitOfMeasure $record) => AuditLog::record('unit_of_measure.deleted', $record, [
                        'code' => $record->code,
                        'name' => $record->name,
                        'description' => 'Deleted unit of measure "'.$record->name.'" ('.$record->code.'). Existing products keep it; it is no longer offered for new ones.',
                    ])),
                RestoreAction::make()
                    ->after(fn (UnitOfMeasure $record) => AuditLog::record('unit_of_measure.restored', $record, [
                        'code' => $record->code,
                        'name' => $record->name,
                    ])),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUnitOfMeasures::route('/'),
            'create' => CreateUnitOfMeasure::route('/create'),
            'edit' => EditUnitOfMeasure::route('/{record}/edit'),
        ];
    }
}
