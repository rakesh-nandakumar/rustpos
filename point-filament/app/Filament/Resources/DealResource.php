<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\DealResource\Pages\CreateDeal;
use App\Filament\Resources\DealResource\Pages\EditDeal;
use App\Filament\Resources\DealResource\Pages\ListDeals;
use App\Filament\Support\Perm;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\RelationSelect;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\SubCategory;
use App\Models\Lookups\DiscountType;
use App\Models\Promotions\Deal;
use App\Models\Promotions\DealGroup;
use App\Models\Purchasing\Supplier;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Support\ProductSearch;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

/**
 * Item-level promotional engine (new feature — the source Inertia app has no
 * deals; see docs/migration-plan.md Decisions Log). While a deal is active,
 * every sale of its target products gets an automatic per-line discount,
 * evaluated authoritatively in InvoiceService::create() via DealService.
 *
 * Products are chosen in bulk (everything, or by supplier and category) or one
 * by one, and any of them can be left out: see App\Support\Deals\DealCoverage.
 * The list under the form, with each price after the deal and a warning where
 * it falls below cost, is Concerns\ChoosesDealProducts.
 *
 * Schedule follows the ProductBundle convention: starts_at/ends_at are
 * optional day-level bounds (blank = open-ended), inclusive on both ends,
 * and ends_at must be on/after starts_at.
 */
class DealResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Deal::class;

    protected static string $permissionModuleKey = 'isms_deals';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|\UnitEnum|null $navigationGroup = 'Promotions & Loyalty';

    protected static ?string $navigationLabel = 'Deals';

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Details')
                ->description('While a deal is running, its products are discounted automatically as they are scanned. The deal replaces the discount an item normally starts with.')
                ->schema([
                    TextInput::make('name')->required()->maxLength(150)->columnSpanFull(),
                    RelationSelect::standalone(
                        name: 'discount_type_id',
                        modelClass: DiscountType::class,
                        titleAttribute: 'name',
                    )
                        ->label('Discount type')
                        ->required()
                        ->live()
                        ->helperText('Percentage takes a % of each item\'s price. Fixed takes the same amount off each unit sold, e.g. Rs. 20 off every box.'),
                    TextInput::make('discount_value')
                        ->label('Discount')
                        ->required()->numeric()->minValue(0)
                        ->maxValue(fn (Get $get): ?int => static::isPercentage($get) ? 100 : null)
                        // The price list below follows it.
                        ->live(debounce: 500)
                        ->suffix(fn (Get $get): ?string => $get('discount_type_id')
                            ? (DiscountType::find((int) $get('discount_type_id'))?->code === DiscountType::PERCENTAGE ? '%' : null)
                            : null)
                        ->helperText(fn (Get $get): string => $get('discount_type_id') && DiscountType::find((int) $get('discount_type_id'))?->code === DiscountType::FIXED
                            ? 'Fixed amount off per unit sold (applied to each unit of the quantity), e.g. Rs. 20 off each item.'
                            : 'Percentage off the price of each unit sold, e.g. 10 = 10% off every item.'),
                    Toggle::make('is_active')
                        ->label('Active')
                        ->live()
                        ->default(true)
                        ->helperText('On: the discount applies to sales right now. Off: the deal is paused and does nothing, but its settings are kept for later.'),
                    DatePicker::make('starts_at')
                        ->label('Start date')
                        ->live()
                        ->helperText('Optional. Leave blank to start today.'),
                    DatePicker::make('ends_at')
                        ->label('End date')
                        ->live()
                        ->rule(fn (Get $get, ?Deal $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record): void {
                            $end = static::day($value);
                            $start = static::day($get('starts_at'));

                            if ($end === null) {
                                return;
                            }
                            if ($start !== null && $end->lt($start)) {
                                $fail('End date must be on or after the start date.');
                            } elseif ($start === null && $end->lt(today()) && ! $record?->ends_at?->isSameDay($end)) {
                                $fail('With no start date the deal starts today, so it cannot end before today.');
                            }
                        })
                        ->helperText('Optional. The deal runs to the end of this day; leave blank for no end date.'),
                    Text::make(fn (Get $get, ?Deal $record): string => Deal::describeSchedule(
                        static::day($get('starts_at')) ?? $record?->created_at,
                        static::day($get('ends_at')),
                    ).($get('is_active') ? '' : ' It is switched off, so it does nothing until you switch it on.'))
                        ->weight('medium')
                        ->color(fn (Get $get): string => $get('is_active') ? 'primary' : 'warning')
                        ->columnSpanFull(),
                    Textarea::make('description')->maxLength(1000)->columnSpanFull(),
                ])->columns(3)->columnSpanFull(),

            Section::make('Products')
                ->description('Choose whole groups of products, single products, or everything. Products added to a chosen group later join the deal by themselves.')
                ->schema([
                    Toggle::make('applies_to_all')
                        ->label('All products')
                        ->default(false)
                        ->live()
                        ->helperText('On: the deal is for every product you sell.')
                        ->columnSpanFull(),
                    Repeater::make('groups')
                        ->relationship('groups')
                        ->label('Product groups')
                        ->helperText('Each row adds every product that matches all of what is chosen in it. For all of a supplier\'s products choose only the supplier; for a whole category choose only the category.')
                        ->hidden(fn (Get $get): bool => (bool) $get('applies_to_all'))
                        ->schema([
                            RelationSelect::standalone(
                                name: 'supplier_id',
                                modelClass: Supplier::class,
                                titleAttribute: 'name',
                                modifyQueryUsing: fn ($query) => $query->orderBy('name'),
                            )
                                ->label('Supplier')
                                ->placeholder('Any supplier')
                                ->visible(fn (): bool => Perm::can('isms_suppliers', 'access'))
                                ->live(),
                            Select::make('main_category_id')
                                ->label('Main category')
                                ->placeholder('Any main category')
                                ->options(fn (): array => MainCategory::query()->orderBy('name')->pluck('name', 'id')->all())
                                ->searchable()
                                ->live()
                                ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                                    $sub = $get('sub_category_id');
                                    if ($sub && $state && (int) SubCategory::whereKey($sub)->value('main_category_id') !== (int) $state) {
                                        $set('sub_category_id', null);
                                    }
                                }),
                            Select::make('sub_category_id')
                                ->label('Sub category')
                                ->placeholder('Any sub category')
                                ->options(fn (Get $get): array => static::subCategoryOptions($get('main_category_id')))
                                ->searchable()
                                ->live(),
                        ])
                        ->columns(3)
                        ->defaultItems(1)
                        ->reorderable(false)
                        ->live()
                        ->addActionLabel('Add another group')
                        ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): ?array => array_filter(array_intersect_key($data, array_flip(DealGroup::COLUMNS))) === [] ? null : $data)
                        ->columnSpanFull(),
                    Select::make('products')
                        ->relationship('products', 'name')
                        ->multiple()
                        ->searchable(ProductSelect::searchColumns())
                        ->preload()
                        ->getSearchResultsUsing(
                            fn (Select $component, ?string $search) => ProductSearch::relationshipOptions(
                                $component,
                                $search,
                                'name',
                                ProductSelect::searchColumns(),
                            ),
                        )
                        ->label('Single products')
                        ->helperText('Optional. Products to add on top of the groups above.')
                        ->hidden(fn (Get $get): bool => (bool) $get('applies_to_all'))
                        ->live()
                        ->columnSpanFull(),
                    View::make('filament.deals.products')
                        ->viewData(fn ($livewire): array => ['list' => $livewire->dealProductList()])
                        ->columnSpanFull(),
                ])->columnSpanFull(),
        ]);
    }

    private static function isPercentage(Get $get): bool
    {
        return $get('discount_type_id') && DiscountType::find((int) $get('discount_type_id'))?->code === DiscountType::PERCENTAGE;
    }

    /** A date from the form, or none. */
    private static function day(mixed $value): ?CarbonImmutable
    {
        return filled($value) ? CarbonImmutable::parse($value)->startOfDay() : null;
    }

    /** @return array<int, string> named with their main category while none is chosen, as two can share a name */
    private static function subCategoryOptions(mixed $mainCategoryId): array
    {
        return SubCategory::query()
            ->with('mainCategory:id,name')
            ->when($mainCategoryId, fn ($query) => $query->where('main_category_id', (int) $mainCategoryId))
            ->orderBy('name')
            ->get(['id', 'name', 'main_category_id'])
            ->mapWithKeys(fn (SubCategory $sub): array => [
                $sub->id => $mainCategoryId || ! $sub->mainCategory ? $sub->name : "{$sub->name} ({$sub->mainCategory->name})",
            ])
            ->all();
    }

    /** What a deal is for, in a line: "Acme Ltd; Biscuits · Cream; 3 single products". */
    private static function coverageText(Deal $deal): string
    {
        if ($deal->applies_to_all) {
            return 'All products';
        }

        return $deal->groups
            ->map(fn (DealGroup $group): string => $group->label())
            ->filter()
            ->when($deal->products_count > 0, fn ($parts) => $parts->push($deal->products_count.' single '.str('product')->plural($deal->products_count)))
            ->implode('; ') ?: 'No products';
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No deals yet')
            ->emptyStateDescription('Start a promotion to fill this board.')
            ->description(static::tableInfoBox('Every deal, running or not. A running deal is taken off its products as they are scanned at the till. If a product is in more than one running deal, only the one created first applies. Click a row to edit it.'))
            ->modifyQueryUsing(fn ($query) => $query->with(['discountType', 'groups.supplier', 'groups.mainCategory', 'groups.subCategory'])->withCount(['products', 'exemptProducts']))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('discount_value')->label('Discount')->sortable()
                    ->formatStateUsing(fn (Deal $record): string => $record->discountLabel(app(CurrentContext::class)->currencyCode())),
                TextColumn::make('covers')->label('For')->wrap()
                    ->state(fn (Deal $record): string => static::coverageText($record))
                    ->description(fn (Deal $record): ?string => $record->exempt_products_count > 0
                        ? number_format($record->exempt_products_count).' left out'
                        : null),
                TextColumn::make('schedule')->label('When')->wrap()
                    ->state(fn (Deal $record): string => $record->scheduleText()),
                TextColumn::make('status')->badge()
                    ->state(fn (Deal $record): string => $record->scheduleStatus())
                    ->color(fn (string $state): string => match ($state) {
                        Deal::STATUS_RUNNING => 'success',
                        Deal::STATUS_SCHEDULED => 'info',
                        Deal::STATUS_PAUSED => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->defaultSort('name')
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->after(fn (Deal $record) => AuditLog::record('deal.deleted', $record, [
                        'name' => $record->name,
                    ])),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeals::route('/'),
            'create' => CreateDeal::route('/create'),
            'edit' => EditDeal::route('/{record}/edit'),
        ];
    }
}
