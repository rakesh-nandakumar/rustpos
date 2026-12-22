<?php

namespace App\Filament\Resources\SupplierResource\RelationManagers;

use App\Filament\Resources\ProductResource;
use App\Filament\Resources\SupplierResource;
use App\Filament\Resources\SupplierResource\Pages\EditSupplier;
use App\Filament\Resources\SupplierResource\Pages\ViewSupplier;
use App\Filament\Support\Perm;
use App\Filament\Support\TableFilters;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Purchasing\Supplier;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\PriceSettings;
use App\Services\SupplierPricing;
use App\Services\SupplierProducts;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The products bought from a supplier (Master Data → Suppliers → Products).
 * Every product has at most one supplier (products.supplier_id); the same
 * goods from another supplier are a separate product.
 *
 * Products are added one by one or a whole category at a time, moved to
 * another supplier, or taken off (they stay, with no supplier). Each one's
 * supplier prices can be edited here, as on the product form.
 */
class ProductsRelationManager extends RelationManager
{
    protected static string $relationship = 'products';

    protected static ?string $title = 'Products';

    protected static ?string $recordTitleAttribute = 'name';

    // There is no Product policy: who may see and change this is decided below.
    protected static bool $shouldSkipAuthorization = true;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return in_array($pageClass, [ViewSupplier::class, EditSupplier::class], true) && SupplierResource::canView($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return $this->getPageClass() !== EditSupplier::class
            || ! SupplierResource::canEdit($this->getOwnerRecord())
            || ! Perm::can('isms_products', 'edit');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        $prices = fn (): bool => app(PriceSettings::class)->costCalculated();

        return $table
            ->recordTitleAttribute('name')
            ->description('The products bought from this supplier. A product has one supplier: if you buy the same goods from another supplier too, add them there as a separate product. Taking a product off leaves it without a supplier.')
            ->emptyStateHeading('No products from this supplier yet')
            ->emptyStateDescription('Use Add products to pick them one by one or a whole category at a time, or choose this supplier on a product (Master Data → Products).')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['department:id,name', 'mainCategory:id,name', 'subCategory:id,name', 'supplierPrice']))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('sku')->label('Code')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->sortable()->wrap(),
                TextColumn::make('barcode')->placeholder('—')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('department.name')->label('Department')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('mainCategory.name')->label('Main Category')->placeholder('—')->toggleable(),
                TextColumn::make('subCategory.name')->label('Sub Category')->placeholder('—')->toggleable(),
                TextColumn::make('supplierPrice.supplier_price')
                    ->label('Supplier Price')
                    ->numeric(2)
                    ->placeholder('—')
                    ->visible(fn (): bool => $prices() && app(CostTracking::class)->enabled()),
                TextColumn::make('supplierPrice.sale_price')
                    ->label('Selling Price')
                    ->numeric(2)
                    ->placeholder('—')
                    ->visible($prices),
                TextColumn::make('max_cashier_discount')
                    ->label('Max. Cashier Discount')
                    ->state(fn (Product $record): ?string => $record->supplierPrice?->max_discount === null ? null
                        : ($record->supplierPrice->max_discount_type === 'percentage'
                            ? rtrim(rtrim(number_format((float) $record->supplierPrice->max_discount, 2), '0'), '.').'%'
                            : number_format((float) $record->supplierPrice->max_discount, 2)))
                    ->placeholder('—')
                    ->visible($prices),
                IconColumn::make('is_active')->label('Active')->boolean()->toggleable(),
            ])
            ->filters([
                TableFilters::barcode(),
                SelectFilter::make('sub_category_id')
                    ->label('Sub Category')
                    ->options(fn (): array => SubCategory::query()
                        ->whereIn('id', $this->getOwnerRecord()->products()->whereNotNull('sub_category_id')->select('sub_category_id'))
                        ->with('mainCategory:id,name')
                        ->get(['id', 'name', 'main_category_id'])
                        ->mapWithKeys(fn (SubCategory $sub): array => [$sub->id => ($sub->mainCategory ? $sub->mainCategory->name.' › ' : '').$sub->name])
                        ->sort(SORT_NATURAL | SORT_FLAG_CASE)
                        ->all())
                    ->searchable(),
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->headerActions([
                $this->addProductsAction(),
            ])
            ->recordActions([
                $this->editPricesAction()->visible(fn (): bool => $prices() && ! $this->isReadOnly()),
                Action::make('open')
                    ->label('Open')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Product $record): string => ProductResource::getUrl('edit', ['record' => $record]))
                    // Packaging & Add-ons have their own page, which ProductResource never opens.
                    ->visible(fn (Product $record): bool => ProductResource::canEdit($record) && (int) $record->main_category_id !== (int) MainCategory::packaging()?->id),
                $this->moveAction(),
                Action::make('remove')
                    ->label('Take off')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Take this product off the supplier?')
                    ->modalDescription('The product stays, with no supplier and no supplier prices. Its stock and history are not touched.')
                    ->hidden(fn (): bool => $this->isReadOnly())
                    ->action(fn (Product $record) => $this->notifyRemoved(app(SupplierProducts::class)->remove($this->supplier(), [$record->getKey()]))),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('move_selected')
                        ->label('Move selected to another supplier')
                        ->icon('heroicon-o-arrows-right-left')
                        ->schema([$this->otherSupplierSelect()])
                        ->hidden(fn (): bool => $this->isReadOnly())
                        ->action(fn (Collection $records, array $data) => $this->move($records->modelKeys(), (int) $data['supplier_id'])),
                    BulkAction::make('remove_selected')
                        ->label('Take selected off this supplier')
                        ->icon('heroicon-o-x-mark')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription('The products stay, with no supplier and no supplier prices.')
                        ->hidden(fn (): bool => $this->isReadOnly())
                        ->action(fn (Collection $records) => $this->notifyRemoved(app(SupplierProducts::class)->remove($this->supplier(), $records->modelKeys()))),
                ]),
            ]);
    }

    private function addProductsAction(): Action
    {
        return Action::make('add_products')
            ->label('Add products')
            ->icon('heroicon-o-plus')
            ->modalHeading('Add products bought from this supplier')
            ->modalDescription('A product has one supplier. Products that already have another supplier are only moved here when you switch on "Move them here".')
            ->hidden(fn (): bool => $this->isReadOnly())
            ->schema([
                Select::make('mode')
                    ->label('Add')
                    ->options(['pick' => 'Products I pick', 'category' => 'Every product in a category'])
                    ->default('pick')
                    ->required()
                    ->live(),
                Select::make('product_ids')
                    ->label('Products')
                    ->multiple()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $this->productOptions($search))
                    ->getOptionLabelsUsing(fn (array $values): array => $this->productLabels($values))
                    ->helperText('Search by code, name or barcode. A product of another supplier shows that supplier\'s name.')
                    ->visible(fn (Get $get): bool => $get('mode') === 'pick')
                    ->required(fn (Get $get): bool => $get('mode') === 'pick'),
                Select::make('department_id')
                    ->label('Department')
                    ->options(fn (): array => Department::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('main_category_id', null))
                    ->visible(fn (Get $get): bool => $get('mode') === 'category')
                    ->required(fn (Get $get): bool => $get('mode') === 'category'),
                Select::make('main_category_id')
                    ->label('Main Category')
                    ->options(fn (Get $get): array => MainCategory::query()->where('is_active', true)->where('is_system', false)
                        ->where('department_id', $get('department_id'))->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('sub_category_id', null))
                    ->helperText('Leave blank for the whole department.')
                    ->visible(fn (Get $get): bool => $get('mode') === 'category' && filled($get('department_id'))),
                Select::make('sub_category_id')
                    ->label('Sub Category')
                    ->options(fn (Get $get): array => SubCategory::query()->where('is_active', true)
                        ->where('main_category_id', $get('main_category_id'))->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->live()
                    ->helperText('Leave blank for the whole main category.')
                    ->visible(fn (Get $get): bool => $get('mode') === 'category' && filled($get('main_category_id'))),
                Toggle::make('move')
                    ->label('Move them here if they have another supplier')
                    ->helperText('Off: products of another supplier are left with it. On: they become this supplier\'s, with their supplier prices.')
                    ->default(false),
            ])
            ->action(function (array $data): void {
                $ids = ($data['mode'] ?? 'pick') === 'category'
                    ? app(SupplierProducts::class)->inCategory(
                        self::intOrNull($data['department_id'] ?? null),
                        self::intOrNull($data['main_category_id'] ?? null),
                        self::intOrNull($data['sub_category_id'] ?? null),
                    )->pluck('id')->all()
                    : (array) ($data['product_ids'] ?? []);

                $counts = app(SupplierProducts::class)->assign($this->supplier(), $ids, (bool) ($data['move'] ?? false));

                $body = collect([
                    $counts['added'] ? number_format($counts['added']).' added' : null,
                    $counts['moved'] ? number_format($counts['moved']).' moved from another supplier' : null,
                    $counts['skipped'] ? number_format($counts['skipped']).' left with their own supplier' : null,
                ])->filter()->implode(', ');

                Notification::make()
                    ->title($counts['added'] + $counts['moved'] > 0 ? 'Products added' : 'No products added')
                    ->body($body !== '' ? Str::ucfirst($body).'.' : 'Nothing matched.')
                    ->success()
                    ->send();
            });
    }

    private function editPricesAction(): Action
    {
        $costs = fn (): bool => app(CostTracking::class)->enabled();
        $money = fn (): string => app(CurrentContext::class)->currencySymbol();

        return Action::make('edit_prices')
            ->label('Prices')
            ->icon('heroicon-o-currency-dollar')
            ->modalHeading(fn (Product $record): string => "Supplier prices: {$record->name}")
            ->modalDescription('What this supplier charges for it, what it sells for, and the most a cashier may take off that price on their own. A GRN from this supplier fills these in.')
            ->fillForm(fn (Product $record): array => app(SupplierPricing::class)->formState($record))
            ->schema([
                TextInput::make('supplier_price')->label('Supplier Price')->numeric()->minValue(0)->prefix($money)->visible($costs),
                TextInput::make('sale_price')->label('Selling Price')->numeric()->minValue(0)->prefix($money),
                Select::make('max_discount_type')
                    ->label('Max. Cashier Discount is')
                    ->options(['fixed' => 'A fixed amount', 'percentage' => 'A percentage'])
                    ->default('fixed')
                    ->required(),
                TextInput::make('max_discount')
                    ->label('Max. Cashier Discount')
                    ->numeric()
                    ->minValue(0)
                    ->helperText('Required with a Selling Price; 0 for none.'),
            ])
            ->action(function (Product $record, array $data, Action $action): void {
                $errors = app(SupplierPricing::class)->errors($data);
                if ($errors !== []) {
                    Notification::make()->title('Prices not saved')->body(implode(' ', $errors))->danger()->send();
                    $action->halt();
                }

                app(SupplierPricing::class)->sync($record, $data);
                Notification::make()->title('Supplier prices saved')->success()->send();
            });
    }

    private function moveAction(): Action
    {
        return Action::make('move')
            ->label('Move')
            ->icon('heroicon-o-arrows-right-left')
            ->modalHeading('Move this product to another supplier')
            ->modalDescription('Its supplier prices go with it.')
            ->schema([$this->otherSupplierSelect()])
            ->hidden(fn (): bool => $this->isReadOnly())
            ->action(fn (Product $record, array $data) => $this->move([$record->getKey()], (int) $data['supplier_id']));
    }

    private function otherSupplierSelect(): Select
    {
        return Select::make('supplier_id')
            ->label('Supplier')
            ->options(fn (): array => Supplier::query()->whereKeyNot($this->supplier()->getKey())->orderBy('name')->pluck('name', 'id')->all())
            ->searchable()
            ->required();
    }

    /** @param  array<int, int|string>  $productIds */
    private function move(array $productIds, int $supplierId): void
    {
        $target = Supplier::query()->whereKeyNot($this->supplier()->getKey())->find($supplierId);
        abort_if($target === null, 404);

        $mine = $this->supplier()->products()->whereKey($productIds)->pluck('id')->all();
        $counts = app(SupplierProducts::class)->assign($target, $mine, true);

        Notification::make()
            ->title(number_format($counts['moved']).' '.Str::plural('product', $counts['moved'])." moved to {$target->name}")
            ->success()
            ->send();
    }

    private function notifyRemoved(int $count): void
    {
        Notification::make()
            ->title(number_format($count).' '.Str::plural('product', $count).' taken off this supplier')
            ->success()
            ->send();
    }

    /** @return array<int|string, string> */
    private function productOptions(string $search): array
    {
        $search = mb_substr(trim($search), 0, 100);
        $like = '%'.addcslashes($search, '%_\\').'%';

        return Product::query()
            ->with('supplier:id,name')
            ->where(fn (Builder $q) => $q->whereNull('supplier_id')->orWhere('supplier_id', '!=', $this->supplier()->getKey()))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', 'like', $like)))
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'sku', 'name', 'supplier_id'])
            ->mapWithKeys(fn (Product $product): array => [$product->id => self::label($product)])
            ->all();
    }

    /** @return array<int|string, string> */
    private function productLabels(array $values): array
    {
        return Product::query()
            ->with('supplier:id,name')
            ->whereKey($values)
            ->get(['id', 'sku', 'name', 'supplier_id'])
            ->mapWithKeys(fn (Product $product): array => [$product->id => self::label($product)])
            ->all();
    }

    private static function label(Product $product): string
    {
        return "{$product->sku} — {$product->name}".($product->supplier ? " (now: {$product->supplier->name})" : '');
    }

    private function supplier(): Supplier
    {
        /** @var Supplier $supplier */
        $supplier = $this->getOwnerRecord();

        return $supplier;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
