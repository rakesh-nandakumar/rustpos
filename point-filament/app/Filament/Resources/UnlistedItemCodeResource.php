<?php

namespace App\Filament\Resources;

use App\Filament\Pages\Reports\UnlistedItemSalesReport;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\UnlistedItemCodeResource\Pages\CreateUnlistedItemCode;
use App\Filament\Resources\UnlistedItemCodeResource\Pages\EditUnlistedItemCode;
use App\Filament\Resources\UnlistedItemCodeResource\Pages\ListUnlistedItemCodes;
use App\Filament\Support\TableFilters;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Catalog\UnlistedItemCode;
use App\Models\Department;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\JsContent;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

/**
 * Unlisted item codes: "*1", "*2", "2" … typed in the till's search box, each
 * opens the unlisted item builder already filled in with its name, unit,
 * categories and default price. See App\Models\Catalog\UnlistedItemCode.
 */
class UnlistedItemCodeResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = UnlistedItemCode::class;

    protected static string $permissionModuleKey = 'isms_unlisted_codes';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedHashtag;

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Unlisted Item Codes';

    protected static ?string $modelLabel = 'Unlisted Item Code';

    protected static ?string $pluralModelLabel = 'Unlisted Item Codes';

    protected static ?int $navigationSort = 26;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Code')
                ->description('What the cashier types in the POS search box, then Enter. The unlisted item is filled in from this code — in the keyboard layout it goes straight onto the bill and is typed in the row, in the touch layout the unlisted item dialog opens. The cashier can still change the name, and goes on to the quantity, unit price and discount. It sells without stock, like any unlisted item.')
                ->schema([
                    TextInput::make('code')
                        ->required()
                        ->maxLength(30)
                        ->default(fn (): string => UnlistedItemCode::nextSuggestedCode())
                        ->regex('/^[A-Za-z0-9*#+.\/_-]+$/')
                        ->validationMessages(['regex' => 'Use letters, digits and * # + . / _ - only, with no spaces.'])
                        ->helperText('By convention codes start with * (*1, *2 …). Plain codes such as 2 work too. A code wins over a product with the same barcode or SKU.')
                        ->unique(
                            table: 'unlisted_item_codes',
                            column: 'code',
                            ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('tenant_id', app(CurrentContext::class)->tenantId()),
                        )
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn ($state, Set $set) => $set('code', UnlistedItemCode::normalize((string) $state)))
                        ->hint(fn (Get $get): ?string => self::productWithCode((string) $get('code'), $get('product_id')))
                        ->hintColor('warning'),
                    TextInput::make('name')
                        ->required()
                        ->maxLength(100)
                        ->default(UnlistedItemCode::DEFAULT_NAME)
                        ->helperText('The line\'s name on the bill. The cashier can change it on each sale.'),
                    Toggle::make('is_active')
                        ->label('Active')
                        ->default(true)
                        ->helperText('Inactive codes are not recognised at the till. Their past sales stay in the report.'),
                ])
                ->columns(3),

            Section::make('Filed under')
                ->description('The department and categories the line is filed under. Leave them empty if the code is not for one kind of goods.')
                ->schema([
                    Select::make('department_id')
                        ->label('Department')
                        ->options(fn (): array => Department::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(function (Set $set): void {
                            $set('main_category_id', null);
                            $set('sub_category_id', null);
                        }),
                    Select::make('main_category_id')
                        ->label('Main category')
                        ->options(fn (Get $get): array => MainCategory::query()
                            ->when($get('department_id'), fn (Builder $q, $id) => $q->where('department_id', $id))
                            ->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('sub_category_id', null)),
                    Select::make('sub_category_id')
                        ->label('Sub category')
                        ->options(fn (Get $get): array => $get('main_category_id')
                            ? SubCategory::query()->where('main_category_id', $get('main_category_id'))->orderBy('name')->pluck('name', 'id')->all()
                            : [])
                        ->searchable()
                        ->disabled(fn (Get $get): bool => ! $get('main_category_id'))
                        ->placeholder(fn (Get $get): string => $get('main_category_id') ? 'Select an option' : 'Pick a main category first'),
                ])
                ->columns(3),

            Section::make('Defaults at the till')
                ->schema([
                    Select::make('unit_id')
                        ->label('Unit of measure')
                        ->options(fn (): array => UnitOfMeasure::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->placeholder('None'),
                    TextInput::make('default_price')
                        ->label('Default unit price')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(99999999.99)
                        ->placeholder('Typed at the till')
                        ->helperText('Filled in as the unit price; the cashier can change it. Leave empty to type it each time.'),
                    // The two discount fields react in the browser (no server
                    // round trip); their limits are checked on save, as rules
                    // rather than input attributes that would go stale.
                    Select::make('default_discount_type')
                        ->label('Default discount')
                        ->options([
                            UnlistedItemCode::DISCOUNT_PERCENTAGE => 'Percentage (%)',
                            UnlistedItemCode::DISCOUNT_FIXED => 'Amount off each unit',
                        ])
                        ->placeholder('No discount')
                        ->helperText('Put on the line as soon as the code is rung up, even before the price is typed. The cashier can change or clear it.'),
                    TextInput::make('default_discount_value')
                        ->label(JsContent::make(<<<'JS'
                            $get('default_discount_type') === 'fixed' ? 'Discount per unit' : 'Discount %'
                            JS))
                        ->validationAttribute('discount')
                        ->markAsRequired()
                        ->visibleJs(<<<'JS'
                            !! $get('default_discount_type')
                            JS)
                        ->numeric()
                        ->requiredWith('default_discount_type')
                        ->rule('min:0.01', fn (Get $get): bool => filled($get('default_discount_type')))
                        ->rule(
                            fn (Get $get): string => 'max:'.($get('default_discount_type') === UnlistedItemCode::DISCOUNT_PERCENTAGE
                                ? 100
                                : ((float) $get('default_price') > 0 ? (float) $get('default_price') : 99999999.99)),
                            fn (Get $get): bool => filled($get('default_discount_type')),
                        )
                        ->validationMessages(['max' => 'At most 100% — or, off each unit, no more than the default unit price.'])
                        ->dehydrated(fn (Get $get): bool => filled($get('default_discount_type'))),
                    Select::make('product_id')
                        ->label('Linked product (optional)')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => Product::query()
                            ->where(fn (Builder $q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")->orWhere('barcode', $search))
                            ->orderBy('sku')->limit(50)->get(['id', 'sku', 'name'])
                            ->mapWithKeys(fn (Product $p): array => [$p->id => trim($p->sku.' — '.$p->name)])->all())
                        ->getOptionLabelUsing(fn ($value): ?string => ($p = Product::withTrashed()->find($value)) ? trim($p->sku.' — '.$p->name) : null)
                        ->live()
                        ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                            $product = $state ? Product::find($state) : null;
                            if (! $product) {
                                return;
                            }

                            // Fills in only what is still empty: a product
                            // picked to link its sales never overwrites what
                            // was already set up here.
                            foreach (UnlistedItemCode::attributesFromProduct($product) as $field => $value) {
                                if (in_array($field, ['product_id', 'code'], true) || $value === null) {
                                    continue;
                                }
                                $current = $get($field);
                                if ($current === null || $current === '' || ($field === 'name' && $current === UnlistedItemCode::DEFAULT_NAME)) {
                                    $set($field, $value);
                                }
                            }
                        })
                        ->helperText('A product you used to sell in place of this code (for example "2 COSMETIC ITEM" at Rs 1). Its sales are counted under this code in the Unlisted Item Sales report.')
                        ->columnSpanFull(),
                ])
                ->columns(4),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['department:id,name', 'mainCategory:id,name', 'subCategory:id,name', 'unit:id,name', 'product:id,sku,name'])
                ->withExists('invoiceItems as has_sales'))
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No unlisted item codes yet')
            ->emptyStateDescription('Add a code such as *1 for goods you sell without a product, or use "Add from products" to turn existing stand-in products into codes.')
            ->description(static::tableInfoBox('Shortcut codes for unlisted items. At the POS, type a code (for example *1) in the search box and press Enter: the unlisted item is filled in with the name, unit, categories, price and discount below, and the cursor goes name → quantity → unit price → discount (in the keyboard layout, right in the bill\'s row). The sale keeps no stock. See what each code sold under Reports → Unlisted Item Sales.'))
            ->columns([
                TextColumn::make('code')->badge()->fontFamily('mono')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('department.name')->label('Department')->placeholder('—')->toggleable(),
                TextColumn::make('category')
                    ->label('Category')
                    ->state(fn (UnlistedItemCode $record): string => $record->categoryLabel())
                    ->placeholder('—'),
                TextColumn::make('unit.name')->label('Unit')->placeholder('—'),
                TextColumn::make('default_price')
                    ->label('Default price')
                    ->numeric(2)
                    ->placeholder('Typed at the till')
                    ->sortable(),
                TextColumn::make('default_discount')
                    ->label('Default discount')
                    ->state(fn (UnlistedItemCode $record): string => $record->discountLabel())
                    ->placeholder('—'),
                TextColumn::make('product.name')
                    ->label('Linked product')
                    ->description(fn (UnlistedItemCode $record): ?string => $record->product?->sku)
                    ->placeholder('—')
                    ->toggleable(),
                IconColumn::make('is_active')->boolean()->label('Active'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
                SelectFilter::make('department_id')->label('Department')->relationship('department', 'name')->searchable()->preload(),
                SelectFilter::make('unit_id')->label('Unit')->relationship('unit', 'name')->searchable()->preload(),
                TableFilters::toggle('linked', 'Linked to a product', fn (Builder $query) => $query->whereNotNull('product_id')),
            ])
            ->defaultSort('code')
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                EditAction::make(),
                // A code that has been sold stays, so its sales keep their
                // code in the report: switch it off instead.
                DeleteAction::make()
                    ->hidden(fn (UnlistedItemCode $record): bool => (bool) $record->has_sales)
                    ->after(fn (UnlistedItemCode $record) => AuditLog::record('unlisted_item_code.deleted', $record, [
                        'code' => $record->code,
                        'name' => $record->name,
                        'description' => 'Deleted unlisted item code '.$record->code.' ("'.$record->name.'").',
                    ])),
            ]);
    }

    /** A warning when a catalogue product already answers to this code. */
    protected static function productWithCode(string $code, mixed $linkedProductId): ?string
    {
        $code = UnlistedItemCode::normalize($code);
        if ($code === '') {
            return null;
        }

        $product = Product::query()
            ->where(fn (Builder $q) => $q->where('sku', $code)->orWhere('barcode', $code))
            ->first(['id', 'name']);

        if (! $product || (string) $product->id === (string) $linkedProductId) {
            return null;
        }

        return 'Product "'.$product->name.'" has this code too. At the till, the unlisted item code is used.';
    }

    public static function salesReportUrl(): ?string
    {
        return UnlistedItemSalesReport::canAccess() ? UnlistedItemSalesReport::getUrl() : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUnlistedItemCodes::route('/'),
            'create' => CreateUnlistedItemCode::route('/create'),
            'edit' => EditUnlistedItemCode::route('/{record}/edit'),
        ];
    }
}
