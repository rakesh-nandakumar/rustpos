<?php

namespace App\Filament\Pages\Reports;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductAttribute;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Inventory\InventorySnapshot;
use App\Models\Inventory\StockBatch;
use App\Models\Scopes\BranchScope;
use App\Services\BatchService;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\PosSettings;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;

/**
 * Inventory report.
 *
 * CURRENT view: stock comes from Product::withStockFor($branchId). Each product
 * is classified ONCE, with mutually exclusive buckets:
 *   - out   : stock <= 0
 *   - low   : 0 < stock <= threshold, for products WITHOUT their own reorder level
 *   - below reorder level : 0 < stock <= reorder_level, for products WITH one
 *   - normal: everything else
 * The table colours, the summary cards and the Stock Status filter all use the
 * same rule (effective threshold = product reorder_level, else the manual box).
 *
 * HISTORICAL view: shows ONE snapshot date at a time (latest by default), so
 * totals are never summed across repeated snapshots of the same products.
 */
class InventoryReport extends ReportPage
{
    private const CRYSTAL_ART_NUMBER_ATTRIBUTE = 'Art Number';

    private const CRYSTAL_COLOR_ATTRIBUTE = 'Color';

    private const CRYSTAL_SIZE_ATTRIBUTE = 'Size';

    private const ALL_PRODUCTS_VALUE = '__inventory_all_products__';

    private const ALL_ART_NUMBERS_VALUE = '__inventory_all_art_numbers__';

    private const PRODUCT_ESCAPE_PREFIX = '__inventory_product__:';

    private const ART_NUMBER_ESCAPE_PREFIX = '__inventory_art_number__:';

    protected static ?int $navigationSort = 2;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Inventory Report';

    protected static ?string $slug = 'reports/inventory';

    protected static ?string $title = 'Inventory Report';

    /** The "Low stock threshold" box; null while it is being retyped. */
    public ?int $threshold = 10;

    // 'current' or 'historical'. Lives in the URL (?view=historical) so the
    // table, columns and filters are built for the right mode from the start
    // of the request. Any value other than 'historical' is treated as current
    // (see isHistorical()).
    #[Url(as: 'view')]
    public string $viewMode = 'current';

    // Auto-refresh every 30 seconds for current view (live stock updates)
    public function getPollingInterval(): ?int
    {
        return $this->isHistorical() ? null : 30000; // 30 seconds in milliseconds
    }

    /** @var array<int, array{price_min: float, price_max: float, lot_count: int}>|null */
    private ?array $priceRanges = null;

    /** @var array<int, int>|null */
    private ?array $filteredIds = null;

    private ?float $valuationCache = null;

    private ?float $costValuationCache = null;

    private ?Collection $itemsCache = null;

    /** @var array<int, array{cost_min: float, cost_max: float}>|null */
    private ?array $costRanges = null;

    public static function moduleKey(): string
    {
        return 'reports_inventory';
    }

    public function csvFilename(): string
    {
        return $this->isHistorical()
            ? 'inventory-report-historical.csv'
            : 'inventory-report.csv';
    }

    public function hasDateFilters(): bool
    {
        return false;
    }

    protected function isHistorical(): bool
    {
        return $this->viewMode === 'historical';
    }

    /* ------------------------------------------------------------------ */
    /*  Filters */
    /* ------------------------------------------------------------------ */

    protected function tableFilters(): array
    {
        if ($this->isHistorical()) {
            // Historical view defaults to yesterday (not today, since today is covered by Current view)
            $yesterday = now()->subDay()->toDateString();

            // The day the filter names. "Custom" applies as soon as it is
            // chosen, so until its date is picked the view stays on yesterday.
            $snapshotDate = function (array $data) use ($yesterday): ?string {
                if (($data['date_preset'] ?? null) !== 'custom') {
                    return $data['date_preset'] ?? null;
                }

                return filled($data['custom_date'] ?? null)
                    ? Carbon::parse($data['custom_date'])->toDateString()
                    : $yesterday;
            };

            return [
                // Always constrained to a single snapshot date. When none is
                // picked, fall back to the latest one so totals aren't inflated
                // by summing the same products across many dates.
                Filter::make('snapshot_date')
                    ->label('Snapshot Date')
                    ->indicateUsing(function (array $data) use ($snapshotDate): ?string {
                        $date = $snapshotDate($data);

                        return $date ? "Date: {$date}" : null;
                    })
                    ->form([
                        Select::make('date_preset')
                            ->label('Date')
                            ->options(function () {
                                $yesterday = now()->subDay()->toDateString();
                                $twoDaysAgo = now()->subDays(2)->toDateString();
                                $threeDaysAgo = now()->subDays(3)->toDateString();

                                return [
                                    $yesterday => 'Yesterday ('.now()->subDay()->format('M d').')',
                                    $twoDaysAgo => now()->subDays(2)->format('M d'),
                                    $threeDaysAgo => now()->subDays(3)->format('M d'),
                                    'custom' => 'Custom',
                                ];
                            })
                            ->default($yesterday)
                            ->live(),
                        DatePicker::make('custom_date')
                            ->label('Custom Date')
                            ->native(false)
                            ->hidden(fn ($get) => $get('date_preset') !== 'custom'),
                    ])
                    ->query(function (Builder $query, array $data) use ($snapshotDate, $yesterday): Builder {
                        $date = $snapshotDate($data) ?? $yesterday;

                        return $date
                            ? $query->whereDate('snapshot_date', $date)
                            : $query;
                    }),
                // The capture command doesn't store categories on the snapshot,
                // so category comes from the product.
                SelectFilter::make('department')
                    ->label('Department')
                    ->options(fn () => Department::query()->pluck('name', 'id')->toArray())
                    ->searchable()
                    ->modifyFormFieldUsing(fn (Select $field): Select => $field
                        ->live()
                        ->afterStateUpdated(function (Set $set): void {
                            $set('../category.value', null);
                            $set('../subcategory.value', null);
                            $set('../product_name.value', null);
                        }))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $departmentId) => $q->whereHas('product.mainCategory', fn ($p) => $p->where('department_id', $departmentId)),
                    )),
                SelectFilter::make('category')
                    ->label('Category')
                    ->modifyFormFieldUsing(fn (Select $field): Select => $field
                        ->key(fn (Get $get): string => 'inventory-historical-category-filter-'.(($get('../department.value') ?: 'all')))
                        ->live()
                        ->options(fn (Get $get): array => MainCategory::query()
                            ->when($get('../department.value'), fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId))
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->afterStateUpdated(function (Set $set): void {
                            $set('../subcategory.value', null);
                            $set('../product_name.value', null);
                        }))
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $categoryId) => $q->whereHas('product', fn ($p) => $p->where('main_category_id', $categoryId)),
                    )),
                SelectFilter::make('subcategory')
                    ->label('Subcategory')
                    ->modifyFormFieldUsing(fn (Select $field): Select => $field
                        ->key(fn (Get $get): string => 'inventory-historical-subcategory-filter-'.(($get('../category.value') ?: 'all')).'-'.(($get('../department.value') ?: 'all')))
                        ->options(fn (Get $get): array => SubCategory::query()
                            ->when($get('../category.value'), fn (Builder $query, $categoryId) => $query->where('main_category_id', $categoryId))
                            ->when($get('../department.value'), fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId))
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all()))
                    ->modifyFormFieldUsing(fn (Select $field): Select => $field
                        ->live()
                        ->key(fn (Get $get): string => 'inventory-subcategory-filter-'
                            .(($get('../category.value') ?: 'all')).'-'
                            .(($get('../department.value') ?: 'all')))
                        ->options(fn (Get $get): array => SubCategory::query()
                            ->when($get('../category.value'), fn (Builder $query, $categoryId) => $query->where('main_category_id', $categoryId))
                            ->when($get('../department.value'), fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId))
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->afterStateUpdated(fn (Set $set) => $set('../product_name.value', null)))
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $subCategoryId) => $q->whereHas('product', fn ($p) => $p->where('sub_category_id', $subCategoryId)),
                    )),
            ];
        }

        return [
            SelectFilter::make('branch')
                ->label('Branch')
                ->visible(fn (): bool => $this->shouldShowBranchFilter())
                ->options(function () {
                    $branches = Branch::query()->orderBy('name')->get(['id', 'name']);
                    $options = ['all' => 'All branches'];
                    foreach ($branches as $branch) {
                        $options[$branch->id] = $branch->name;
                    }

                    return $options;
                })
                ->default('all')
                ->query(fn (Builder $query, array $data): Builder => $query),
            SelectFilter::make('department')
                ->label('Department')
                ->options(fn () => Department::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('../category.value', null);
                        $set('../subcategory.value', null);
                        $set('../product_name.value', null);
                    }))
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $departmentId) => $q->whereHas('mainCategory', fn ($p) => $p->where('department_id', $departmentId)),
                )),
            SelectFilter::make('category')
                ->label('Category')
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->key(fn (Get $get): string => 'inventory-category-filter-'.(($get('../department.value') ?: 'all')))
                    ->live()
                    ->options(fn (Get $get): array => MainCategory::query()
                        ->when(
                            $get('../department.value'),
                            fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId),
                        )
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->afterStateUpdated(function (Set $set): void {
                        $set('../subcategory.value', null);
                        $set('../product_name.value', null);
                    }))
                ->searchable()
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $categoryId) => $q->where('main_category_id', $categoryId),
                )),
            SelectFilter::make('subcategory')
                ->label('Subcategory')
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->key(fn (Get $get): string => 'inventory-subcategory-filter-'.(($get('../category.value') ?: 'all')).'-'.(($get('../department.value') ?: 'all')))
                    ->live()
                    ->options(fn (Get $get): array => SubCategory::query()
                        ->when(
                            $get('../category.value'),
                            fn (Builder $query, $categoryId) => $query->where('main_category_id', $categoryId),
                        )
                        ->when(
                            $get('../department.value'),
                            fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId),
                        )
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->afterStateUpdated(fn (Set $set) => $set('../product_name.value', null)))
                ->searchable()
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $subCategoryId) => $q->where('sub_category_id', $subCategoryId),
                )),
            SelectFilter::make('product_name')
                ->label(fn (): string => $this->isCrystalTenant() ? 'Art Number' : 'Product / Attributes')
                ->options(fn (): array => $this->inventoryProductFilterOptions())
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->live()
                    ->key(fn (Get $get): string => 'inventory-product-filter-'
                        .(($get('../department.value') ?: 'all')).'-'
                        .(($get('../category.value') ?: 'all')).'-'
                        .(($get('../subcategory.value') ?: 'all')))
                    ->options(fn (Get $get): array => $this->inventoryProductFilterOptions(
                        $get('../department.value'),
                        $get('../category.value'),
                        $get('../subcategory.value'),
                    )))
                ->searchable()
                ->query(function (Builder $query, array $data): Builder {
                    if ($this->isCrystalTenant()) {
                        $artNumber = $this->artNumberFromFilter($data['value'] ?? null);

                        return $artNumber === null
                            ? $query
                            : $query->whereHas('attributes', fn (Builder $attributes): Builder => $attributes
                                ->whereRaw('LOWER(TRIM(product_attributes.key)) = ?', [mb_strtolower(self::CRYSTAL_ART_NUMBER_ATTRIBUTE)])
                                ->whereRaw('TRIM(product_attributes.value) = ?', [$artNumber]));
                    }

                    $name = $this->productNameFromFilter($data['value'] ?? null);

                    return $name !== null ? $query->where('products.name', $name) : $query;
                }),
            // Uses the SAME rule as stockColor() and summary(): a product's own
            // reorder_level wins, otherwise the manual threshold box.
            // Filter callbacks run inside Filament's nested WHERE group, so
            // use the same scoped stock aggregate as a correlated subquery.
            SelectFilter::make('stock_status')
                ->label('Stock Status')
                ->options([
                    'normal' => 'Normal Stock',
                    'low' => 'Low Stock (incl. below reorder level)',
                    'out' => 'Out of Stock',
                ])
                ->query(function (Builder $query, array $data): Builder {
                    $status = $data['value'] ?? null;

                    if (blank($status)) {
                        return $query;
                    }

                    $branchId = $this->branchFilter();
                    $stockQuery = BranchStock::query()
                        ->selectRaw('COALESCE(SUM(branch_stock.quantity), 0)')
                        ->whereColumn('branch_stock.product_id', 'products.id')
                        ->when(
                            $branchId !== null,
                            fn (Builder $stockQuery): Builder => $stockQuery
                                ->withoutGlobalScope(BranchScope::class)
                                ->where('branch_stock.branch_id', $branchId),
                        );
                    $stockSql = '('.$stockQuery->toSql().')';
                    $stockBindings = $stockQuery->getBindings();

                    return match ($status) {
                        'low' => $query->whereRaw(
                            "{$stockSql} > 0 AND {$stockSql} <= COALESCE(products.reorder_level, ?)",
                            [...$stockBindings, ...$stockBindings, $this->lowStockLevel()],
                        ),
                        'out' => $query->whereRaw("{$stockSql} <= 0", $stockBindings),
                        default => $query->whereRaw(
                            "{$stockSql} > COALESCE(products.reorder_level, ?)",
                            [...$stockBindings, $this->lowStockLevel()],
                        ),
                    };
                }),
        ];
    }

    public function extraFilters(): string
    {
        // The threshold has no meaning for historical snapshots.
        if ($this->isHistorical()) {
            return '';
        }

        return '<label class="text-sm">
            <span class="mb-1 block text-gray-500">Low stock threshold</span>
            <input type="number" min="0" wire:model.live.debounce.500ms="threshold"
                   class="fi-input rounded-lg border-gray-300 text-sm dark:bg-gray-800"
                   style="width: 8rem">
        </label>';
    }

    /* ------------------------------------------------------------------ */
    /*  Columns / descriptions (mode-aware so CSV headers match the rows) */
    /* ------------------------------------------------------------------ */

    public function columns(): array
    {
        if ($this->isHistorical()) {
            return [
                'date' => 'Date',
                'name' => 'Name',
                'sku' => 'SKU',
                'department' => 'Department',
                'category' => 'Category',
                'sub_category' => 'Sub-Category',
                'branch' => 'Branch',
                'stock' => 'Stock',
                ...(app(CostTracking::class)->enabled() ? ['stock_cost_value' => 'Stock Value'] : []),
                'stock_value' => 'Sales Value',
                'sale_price' => 'Sale Price',
            ];
        }

        return [
            'name' => 'Name',
            'sku' => 'SKU',
            ...($this->variantViewSelected() ? ['barcode' => 'Barcode', 'attributes' => 'Attributes'] : []),
            'category' => 'Category',
            'sub_category' => 'Sub-Category',
            'stock' => 'Stock',
            'reorder_level' => 'Reorder Level',
            'unit' => 'Unit',
            ...($this->tenantHasCostPrices() ? ['cost_price' => 'Cost Price'] : []),
            'sale_price' => 'Sale Price',
        ];
    }

    public function reportDescription(): string
    {
        if ($this->isHistorical()) {
            return 'This is the historical view of your inventory. It shows stock quantity, cost-based stock value, sales value and sale price recorded in a saved snapshot. Cost values are not available for snapshots captured before cost tracking was enabled and recorded. Pick a snapshot date to see that day; with no date picked, the latest snapshot is shown. Only one snapshot date is totalled at a time, so the summary is never inflated by repeated snapshots. Categories are the current product categories.';
        }

        $filterDescription = $this->isCrystalTenant()
            ? 'Select an Art Number or All Art Numbers to see matching inventory. When a single Art Number is selected, rows are grouped by Color and show Size in the Attributes column.'
            : 'Select a product name or All products to see barcode variants grouped by product and the first default product attribute; each row keeps its own attributes and stock.';

        return 'This report shows your current stock, product by product: how many units you have on hand and the sale price it is valued at. '.$filterDescription.' The summary cards show total stock value at batch cost (when cost tracking is enabled), total sales value at sale prices, and stock status counts. Stock value uses available quantities multiplied by batch cost; sales value uses available quantities multiplied by sale price. Missing batch costs contribute zero to cost value. A product with its own reorder level set (Product → Replenishment & Vellix AI) is judged against that and counted under "Below reorder level"; every other product is judged against the "Low stock threshold" box (10 by default) and counted under "Low stock". Stock figures are live for the moment you open the report. There is no date range; use the Historical view for past dates.';
    }

    public function columnLegend(): array
    {
        if ($this->isHistorical()) {
            return [
                'date' => 'The date the snapshot was taken.',
                'name' => 'The name of the product.',
                'sku' => 'The product\'s SKU — its stock-keeping code.',
                'department' => 'The product\'s department.',
                'category' => 'The product\'s main category.',
                'sub_category' => 'The product\'s sub-category, if any.',
                'branch' => 'The branch the snapshot belongs to.',
                'stock' => 'Units on hand at the time of the snapshot.',
                ...(app(CostTracking::class)->enabled() ? ['stock_cost_value' => 'Available units multiplied by batch cost at the time of the snapshot.'] : []),
                'stock_value' => 'Available units multiplied by sale price at the time of the snapshot.',
                'sale_price' => 'The sale price at the time; when batches had different prices, the range from lowest to highest.',
            ];
        }

        return [
            'name' => 'The name of the product.',
            'sku' => 'The product\'s SKU — its stock-keeping code.',
            ...($this->variantViewSelected() ? [
                'barcode' => 'The barcode identifying this product variant.',
                'attributes' => 'The saved attributes for this product variant.',
            ] : []),
            'department' => 'The product\'s department.',
            'category' => 'The main product category.',
            'sub_category' => 'The sub-category, if one is set.',
            'branch' => 'The branch the stock is in (for the selected branch filter).',
            'stock' => 'How many units are on hand right now, for the branch selected at the top (or all branches).',
            'reorder_level' => 'The stock level this product is flagged low at, if one is set on the product. Blank means the "Low stock threshold" box decides instead.',
            'unit' => 'The unit the stock count is in, for example EACH.',
            'sale_price' => 'The price the product sells at; when the batches were received at different prices, the range from lowest to highest is shown.',
        ];
    }

    /* ------------------------------------------------------------------ */
    /*  Query / table */
    /* ------------------------------------------------------------------ */

    protected function reportQuery(): Builder
    {
        if ($this->isHistorical()) {
            return InventorySnapshot::query()
                ->with(['product:id,name,sku,main_category_id,sub_category_id', 'product.mainCategory:id,name,department:id,name', 'product.subCategory:id,name', 'branch:id,name'])
                ->when($this->branchFilter(), fn ($q, $branchId) => $q->where('branch_id', $branchId))
                ->orderByDesc('snapshot_date')
                ->orderByDesc('id');
        }

        $query = Product::query()
            ->with(['mainCategory:id,name,department:id,name', 'subCategory:id,name', 'baseUnit:id,code,name'])
            ->when($this->variantViewSelected(), fn (Builder $query): Builder => $query->with('attributes'))
            ->withStockFor($this->branchFilter())
            ->orderBy('name');

        $status = $this->getTableFilterState('stock_status')['value'] ?? null;

        if ($status === null) {
            return $query;
        }

        [$stockExpression, $stockBindings] = $this->stockExpression();

        return match ($status) {
            'low' => $query->whereRaw(
                "COALESCE({$stockExpression}, 0) > 0
                 AND COALESCE({$stockExpression}, 0) <= COALESCE(products.reorder_level, ?)",
                [...$stockBindings, ...$stockBindings, $this->lowStockLevel()],
            ),
            'out' => $query->whereRaw(
                "COALESCE({$stockExpression}, 0) <= 0",
                $stockBindings,
            ),
            'normal' => $query->whereRaw(
                "COALESCE({$stockExpression}, 0) > COALESCE(products.reorder_level, ?)",
                [...$stockBindings, $this->lowStockLevel()],
            ),
            default => $query,
        };
    }

    /**
     * @return array{string, array<int, mixed>}
     */
    private function stockExpression(): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        $branchId = $this->branchFilter();

        $sql = '(SELECT COALESCE(SUM(bs.quantity), 0) FROM branch_stock bs
            WHERE bs.product_id = products.id';
        $bindings = [];

        if ($tenantId !== null) {
            $sql .= ' AND bs.tenant_id = ?';
            $bindings[] = $tenantId;
        }

        if ($branchId !== null) {
            $sql .= ' AND bs.branch_id = ?';
            $bindings[] = $branchId;
        } else {
            $branchIds = app(CurrentContext::class)->branches()->pluck('id')->all();
            if ($branchIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($branchIds), '?'));
                $sql .= " AND bs.branch_id IN ({$placeholders})";
                array_push($bindings, ...$branchIds);
            } else {
                $sql .= ' AND 1 = 0';
            }
        }

        return [$sql.')', $bindings];
    }

    public function table(Table $table): Table
    {
        if ($this->isHistorical()) {
            return $this->baseTable($table)
                ->filters($this->tableFilters())
                ->columns([
                    TextColumn::make('snapshot_date')->label('Date')->date()->sortable(),
                    TextColumn::make('product.name')->label('Name')->searchable()->sortable(),
                    TextColumn::make('product.sku')->label('SKU')->searchable()->sortable(),
                    TextColumn::make('product.mainCategory.department.name')->label('Department')->placeholder('—'),
                    TextColumn::make('product.mainCategory.name')->label('Category')->placeholder('—'),
                    TextColumn::make('product.subCategory.name')->label('Sub-Category')->placeholder('—'),
                    TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                    TextColumn::make('stock_quantity')->label('Stock')->numeric()->sortable(),
                    ...(app(CostTracking::class)->enabled() ? [
                        TextColumn::make('stock_cost_value')
                            ->label('Stock Value')
                            ->state(fn ($record): string => $record->stock_cost_value === null
                                ? 'Not captured'
                                : $this->formatAmount((float) $record->stock_cost_value))
                            ->sortable(),
                    ] : []),
                    TextColumn::make('stock_value')
                        ->label('Sales Value')
                        ->state(fn ($record): string => $this->formatAmount((float) ($record->stock_value ?? 0)))
                        ->sortable(),
                    TextColumn::make('sale_price_label')
                        ->label('Sale Price')
                        ->state(fn ($record): string => $this->snapshotPriceLabel($record)),
                ]);
        }

        return $this->baseTable($table)
            ->filters($this->tableFilters())
            ->defaultGroup(fn (): ?Group => $this->variantGroup())
            ->columns([
                TextColumn::make('name')->label('Name')->searchable()->sortable(),
                TextColumn::make('sku')->label('SKU')->searchable()->sortable(),
                TextColumn::make('barcode')->label('Barcode')->placeholder('—')
                    ->visible(fn (): bool => $this->variantViewSelected()),
                TextColumn::make('variant_attributes')->label('Attributes')
                    ->state(fn (Product $record): string => $this->variantRowAttributes($record))
                    ->visible(fn (): bool => $this->variantViewSelected()),
                TextColumn::make('mainCategory.department.name')->label('Department')->placeholder('—'),
                TextColumn::make('mainCategory.name')->label('Category')->placeholder('—'),
                TextColumn::make('subCategory.name')->label('Sub-Category')->placeholder('—'),
                TextColumn::make('branch_name')->label('Branch')
                    ->state(fn (): string => $this->branchFilter() ? Branch::find($this->branchFilter())?->name ?? '—' : 'All branches')
                    ->sortable(),
                TextColumn::make('stock')->label('Stock')
                    ->numeric()
                    ->sortable()
                    ->color(fn (Product $record): ?string => $this->stockColor($record)),
                TextColumn::make('reorder_level')->label('Reorder Level')->numeric()->placeholder('—'),
                TextColumn::make('baseUnit.code')->label('Unit')->placeholder('EACH'),
                ...($this->tenantHasCostPrices() ? [
                    TextColumn::make('cost_price')
                        ->label('Cost Price')
                        ->placeholder('—')
                        ->state(fn (Product $record): ?string => $this->costPriceLabel((int) $record->id)),
                ] : []),
                TextColumn::make('price')
                    ->label('Sale Price')
                    ->placeholder('—')
                    ->state(fn (Product $record): ?string => $this->priceLabel((int) $record->id)),
            ]);
    }

    private function selectedProductName(): ?string
    {
        return $this->productNameFromFilter($this->getTableFilterState('product_name')['value'] ?? null);
    }

    private function productNameFromFilter(mixed $value): ?string
    {
        if (! is_scalar($value) || blank((string) $value)) {
            return null;
        }

        $value = (string) $value;
        if ($value === self::ALL_PRODUCTS_VALUE) {
            return null;
        }

        return str_starts_with($value, self::PRODUCT_ESCAPE_PREFIX)
            ? substr($value, strlen(self::PRODUCT_ESCAPE_PREFIX))
            : $value;
    }

    private function productNameOptions(mixed $departmentId = null, mixed $categoryId = null, mixed $subcategoryId = null): array
    {
        $query = $this->productOptionsQuery($departmentId, $categoryId, $subcategoryId)->orderBy('name');

        $names = $query->distinct()->pluck('name');
        $options = [self::ALL_PRODUCTS_VALUE => 'All products'];

        foreach ($names as $name) {
            $value = $name === self::ALL_PRODUCTS_VALUE || str_starts_with($name, self::PRODUCT_ESCAPE_PREFIX)
                ? self::PRODUCT_ESCAPE_PREFIX.$name
                : $name;
            $options[$value] = $name;
        }

        return $options;
    }

    private function inventoryProductFilterOptions(mixed $departmentId = null, mixed $categoryId = null, mixed $subcategoryId = null): array
    {
        return $this->isCrystalTenant()
            ? $this->artNumberOptions($departmentId, $categoryId, $subcategoryId)
            : $this->productNameOptions($departmentId, $categoryId, $subcategoryId);
    }

    private function productOptionsQuery(mixed $departmentId = null, mixed $categoryId = null, mixed $subcategoryId = null): Builder
    {
        return Product::query()
            ->when(
                filled($departmentId),
                fn (Builder $query): Builder => $query->whereHas('mainCategory', fn (Builder $category): Builder => $category->where('department_id', (int) $departmentId)),
            )
            ->when(filled($categoryId), fn (Builder $query): Builder => $query->where('main_category_id', (int) $categoryId))
            ->when(filled($subcategoryId), fn (Builder $query): Builder => $query->where('sub_category_id', (int) $subcategoryId));
    }

    private function artNumberOptions(mixed $departmentId = null, mixed $categoryId = null, mixed $subcategoryId = null): array
    {
        $productIds = $this->productOptionsQuery($departmentId, $categoryId, $subcategoryId)
            ->select('products.id');

        $values = ProductAttribute::query()
            ->whereIn('product_attributes.product_id', $productIds)
            ->whereRaw('LOWER(TRIM(product_attributes.key)) = ?', [mb_strtolower(self::CRYSTAL_ART_NUMBER_ATTRIBUTE)])
            ->whereNotNull('product_attributes.value')
            ->whereRaw("TRIM(product_attributes.value) <> ''")
            ->selectRaw('DISTINCT TRIM(product_attributes.value) as value')
            ->orderBy('value')
            ->pluck('value');

        $options = [self::ALL_ART_NUMBERS_VALUE => 'All Art Numbers'];

        foreach ($values as $value) {
            $value = (string) $value;
            $optionValue = $value === self::ALL_ART_NUMBERS_VALUE || str_starts_with($value, self::ART_NUMBER_ESCAPE_PREFIX)
                ? self::ART_NUMBER_ESCAPE_PREFIX.$value
                : $value;
            $options[$optionValue] = $value;
        }

        return $options;
    }

    private function artNumberFromFilter(mixed $value): ?string
    {
        if (! is_scalar($value) || blank((string) $value)) {
            return null;
        }

        $value = (string) $value;
        if ($value === self::ALL_ART_NUMBERS_VALUE) {
            return null;
        }

        return str_starts_with($value, self::ART_NUMBER_ESCAPE_PREFIX)
            ? substr($value, strlen(self::ART_NUMBER_ESCAPE_PREFIX))
            : $value;
    }

    private function selectedArtNumber(): ?string
    {
        return $this->artNumberFromFilter($this->getTableFilterState('product_name')['value'] ?? null);
    }

    private function isCrystalTenant(): bool
    {
        return app(CurrentContext::class)->tenant()?->slug === 'crystal';
    }

    private function allProductsSelected(): bool
    {
        $value = $this->getTableFilterState('product_name')['value'] ?? null;

        return $value === ($this->isCrystalTenant() ? self::ALL_ART_NUMBERS_VALUE : self::ALL_PRODUCTS_VALUE);
    }

    private function variantViewSelected(): bool
    {
        return $this->allProductsSelected() || ($this->isCrystalTenant()
            ? $this->selectedArtNumber() !== null
            : $this->selectedProductName() !== null);
    }

    private function variantGroupingAttribute(): ?string
    {
        if (! $this->variantViewSelected()) {
            return null;
        }

        if ($this->isCrystalTenant() && $this->selectedArtNumber() !== null) {
            return self::CRYSTAL_COLOR_ATTRIBUTE;
        }

        $key = app(PosSettings::class)->forCurrentTenant()['default_product_attributes'][0]['key'] ?? null;

        return is_string($key) && filled($key) ? $key : null;
    }

    private function variantGroup(): ?Group
    {
        $key = $this->variantGroupingAttribute();
        $allProducts = $this->allProductsSelected();
        $artNumber = $this->isCrystalTenant() ? $this->selectedArtNumber() : null;
        $firstColorValue = $artNumber !== null ? $this->firstColorGroupValue() : null;
        if ($key === null && ! $allProducts) {
            return null;
        }

        $attributeValue = fn (Product $record): ?string => $key === null
            ? null
            : $record->attributes
                ->first(fn (ProductAttribute $attribute): bool => mb_strtolower(trim($attribute->key)) === mb_strtolower(trim($key)))
                ?->value;

        return Group::make('variant_group')
            ->getKeyFromRecordUsing(fn (Product $record): ?string => $allProducts
                ? json_encode([$record->name, $this->normalizedVariantGroupValue($attributeValue($record))], JSON_THROW_ON_ERROR)
                : $this->normalizedVariantGroupValue($attributeValue($record)))
            ->getTitleFromRecordUsing(function (Product $record) use ($allProducts, $key, $attributeValue, $artNumber, $firstColorValue): string|HtmlString {
                $attribute = $key === null ? null : $key.': '.(filled($attributeValue($record)) ? trim($attributeValue($record)) : 'Not specified');

                if ($artNumber !== null && $key === self::CRYSTAL_COLOR_ATTRIBUTE) {
                    $colorValue = filled($attributeValue($record)) ? trim($attributeValue($record)) : '';
                    $colorTitle = self::CRYSTAL_COLOR_ATTRIBUTE.': '.($colorValue !== '' ? $colorValue : 'Not specified');

                    if ($firstColorValue !== null && $this->normalizedVariantGroupValue($colorValue) === $this->normalizedVariantGroupValue($firstColorValue)) {
                        return new HtmlString(
                            '<span class="mb-1 block"><span class="rounded-sm bg-yellow-100 px-1 font-semibold text-yellow-900 dark:bg-yellow-500/20 dark:text-yellow-200">'
                                .e(self::CRYSTAL_ART_NUMBER_ATTRIBUTE.': '.$artNumber)
                                .'</span></span><span class="block"><span class="rounded-sm bg-yellow-100 px-1 font-semibold text-yellow-900 dark:bg-yellow-500/20 dark:text-yellow-200">'
                                .e($colorTitle)
                                .'</span></span>',
                        );
                    }

                    return new HtmlString(
                        '<span class="rounded-sm bg-yellow-100 px-1 font-semibold text-yellow-900 dark:bg-yellow-500/20 dark:text-yellow-200">'
                            .e($colorTitle)
                            .'</span>',
                    );
                }

                return $allProducts ? $record->name.($attribute !== null ? ' — '.$attribute : '') : $attribute;
            })
            ->titlePrefixedWithLabel(false)
            ->orderQueryUsing(function (Builder $query, string $direction) use ($key, $allProducts, $artNumber): Builder {
                if ($key === null) {
                    return $query;
                }
                $keyColumn = DB::getQueryGrammar()->wrap('product_attributes.key');
                $groupValue = ProductAttribute::query()
                    ->selectRaw($artNumber !== null
                        ? "COALESCE(NULLIF(LOWER(TRIM(product_attributes.value)), ''), '')"
                        : 'LOWER(TRIM(product_attributes.value))')
                    ->whereColumn('product_attributes.product_id', 'products.id')
                    ->whereRaw("LOWER(TRIM({$keyColumn})) = ?", [mb_strtolower(trim($key))])
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->limit(1);

                // Filament groups contiguous records. Reset the base product
                // name ordering so all variants with one attribute value stay
                // together; then sort products by name within that group.
                return $query->reorder()
                    ->when($allProducts, fn (Builder $ordered): Builder => $ordered->orderBy('products.name', $direction))
                    ->orderBy($groupValue, $direction)
                    ->orderBy('products.name', $direction)
                    ->orderBy('products.id', $direction);
            });
    }

    private function firstColorGroupValue(): ?string
    {
        $query = $this->getFilteredTableQuery();
        if ($query === null) {
            return null;
        }

        $keyColumn = DB::getQueryGrammar()->wrap('product_attributes.key');
        $firstColor = ProductAttribute::query()
            ->whereIn('product_attributes.product_id', $query->reorder()->select('products.id'))
            ->whereRaw("LOWER(TRIM({$keyColumn})) = ?", [mb_strtolower(self::CRYSTAL_COLOR_ATTRIBUTE)])
            ->selectRaw("COALESCE(NULLIF(LOWER(TRIM(product_attributes.value)), ''), '') as group_value")
            ->distinct()
            ->orderBy('group_value')
            ->first();

        return $firstColor?->group_value ?? '';
    }

    private function normalizedVariantGroupValue(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        // Attribute values can contain non-breaking spaces or invisible
        // Unicode format marks from imports. They look identical in the
        // table, but otherwise Filament treats them as separate groups.
        $value = preg_replace('/\p{Cf}/u', '', $value) ?? $value;
        $value = preg_replace('/[\p{Z}\s]+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim($value));
    }

    private function variantAttributes(Product $product, ?string $excludeKey = null, ?string $onlyKey = null): string
    {
        return $product->attributes
            ->reject(function (ProductAttribute $attribute) use ($excludeKey, $onlyKey): bool {
                $key = mb_strtolower(trim($attribute->key));

                return ($excludeKey !== null && $key === mb_strtolower(trim($excludeKey)))
                    || ($onlyKey !== null && $key !== mb_strtolower(trim($onlyKey)));
            })
            ->map(fn (ProductAttribute $attribute): string => $attribute->key.': '.(filled($attribute->value) ? trim($attribute->value) : 'Not specified'))
            ->join(' · ') ?: '—';
    }

    private function variantRowAttributes(Product $product): string
    {
        if ($this->isCrystalTenant() && $this->selectedArtNumber() !== null) {
            return $this->variantAttributes($product, onlyKey: self::CRYSTAL_SIZE_ATTRIBUTE);
        }

        return $this->variantAttributes($product, $this->variantGroupingAttribute());
    }

    /* ------------------------------------------------------------------ */
    /*  Classification helpers */
    /* ------------------------------------------------------------------ */

    /**
     * A product with its own reorder level is judged against that; everything
     * else falls back to the manual "Low stock threshold" box.
     */
    protected function effectiveThreshold(Product $product): float
    {
        return $product->reorder_level !== null ? (float) $product->reorder_level : (float) $this->lowStockLevel();
    }

    private function lowStockLevel(): int
    {
        return $this->threshold ?? 10;
    }

    protected function stockColor(Product $product): ?string
    {
        $stock = (float) ($product->stock ?? 0);

        return match (true) {
            $stock <= 0 => 'danger',
            $stock <= $this->effectiveThreshold($product) => 'warning',
            default => null,
        };
    }

    protected function snapshotPriceLabel(Model $record): string
    {
        $min = $record->sale_price_min;
        $max = $record->sale_price_max;

        // Compare against null, not truthiness: a price of 0 is a real price.
        if ($min === null || $max === null) {
            return '—';
        }

        return (float) $min === (float) $max
            ? number_format((float) $min, 2)
            : number_format((float) $min, 2).' – '.number_format((float) $max, 2);
    }

    /* ------------------------------------------------------------------ */
    /*  Cached per-request data (computed once, shared by all consumers) */
    /* ------------------------------------------------------------------ */

    /** @return array<int, int> */
    private function filteredProductIds(): array
    {
        if ($this->filteredIds === null) {
            $this->filteredIds = $this->filteredQuery()
                ->pluck('products.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return $this->filteredIds;
    }

    private function productItems(): Collection
    {
        if ($this->itemsCache === null) {
            $this->itemsCache = $this->filteredQuery()->get()->map(function (Product $p): array {
                $stock = (float) ($p->stock ?? 0);
                $hasOwnLevel = $p->reorder_level !== null;
                $limit = $this->effectiveThreshold($p);

                $isOut = $stock <= 0;
                $isAtOrBelow = ! $isOut && $stock <= $limit;

                return [
                    'stock' => $stock,
                    'is_out' => $isOut,
                    // Mutually exclusive buckets, so no product is double counted.
                    'is_low' => $isAtOrBelow && ! $hasOwnLevel,
                    'is_below_reorder_level' => $isAtOrBelow && $hasOwnLevel,
                ];
            });
        }

        return $this->itemsCache;
    }

    /**
     * Σ(lot.available_quantity × lot.sale_price) for the filtered products, on
     * the same branch semantics as the stock column (explicit branch = that
     * branch only, null = accessible branches via BranchScope).
     */
    private function stockValuation(): float
    {
        if ($this->valuationCache !== null) {
            return $this->valuationCache;
        }

        $ids = $this->filteredProductIds();
        $branchId = $this->branchFilter();

        return $this->valuationCache = $ids === []
            ? 0.0
            : (float) StockBatch::query()
                ->whereIn('product_id', $ids)
                ->when($branchId !== null, fn ($q) => $q
                    ->withoutGlobalScope(BranchScope::class)
                    ->where('branch_id', $branchId))
                ->active()
                ->where('available_quantity', '>', 0)
                ->whereNotNull('sale_price')
                ->sum(DB::raw('available_quantity * sale_price'));
    }

    /**
     * Σ(lot.available_quantity × lot.batch_cost) for filtered products.
     * Missing costs contribute zero, matching the expiry report's value-at-risk calculation.
     */
    private function stockCostValuation(): float
    {
        if ($this->costValuationCache !== null) {
            return $this->costValuationCache;
        }

        $ids = $this->filteredProductIds();
        $branchId = $this->branchFilter();

        return $this->costValuationCache = $ids === []
            ? 0.0
            : (float) StockBatch::query()
                ->whereIn('product_id', $ids)
                ->when($branchId !== null, fn ($q) => $q
                    ->withoutGlobalScope(BranchScope::class)
                    ->where('branch_id', $branchId))
                ->active()
                ->where('available_quantity', '>', 0)
                ->sum(DB::raw('available_quantity * COALESCE(batch_cost, 0)'));
    }

    private function historicalStockCostValue(Builder $query): ?float
    {
        $costQuery = clone $query;

        if ((clone $costQuery)->whereNull('stock_cost_value')->exists()) {
            return null;
        }

        return (float) $costQuery->sum('stock_cost_value');
    }

    /**
     * The row's price range across its sellable lots at the report branch,
     * loaded once per render (one grouped query), not once per row.
     */
    private function priceRangeFor(int $productId): ?array
    {
        if ($this->priceRanges === null) {
            $this->priceRanges = app(BatchService::class)
                ->priceRangesFor($this->filteredProductIds(), $this->branchFilter());
        }

        return $this->priceRanges[$productId] ?? null;
    }

    private function priceLabel(int $productId): ?string
    {
        $range = $this->priceRangeFor($productId);
        if (! $range) {
            return null;
        }

        $min = (float) $range['price_min'];
        $max = (float) $range['price_max'];

        return $min === $max ? number_format($min, 2) : number_format($min, 2).' – '.number_format($max, 2);
    }

    private function tenantHasCostPrices(): bool
    {
        return StockBatch::query()
            ->whereNotNull('batch_cost')
            ->exists();
    }

    /**
     * @return array<int, array{cost_min: float, cost_max: float}>
     */
    private function costRanges(): array
    {
        if ($this->costRanges !== null) {
            return $this->costRanges;
        }

        $ids = $this->filteredProductIds();
        if ($ids === []) {
            return $this->costRanges = [];
        }

        $branchId = $this->branchFilter();
        $ranges = StockBatch::query()
            ->whereIn('product_id', $ids)
            ->whereNotNull('batch_cost')
            ->when(
                $branchId !== null,
                fn (Builder $query): Builder => $query
                    ->withoutGlobalScope(BranchScope::class)
                    ->where('branch_id', $branchId),
            )
            ->active()
            ->where('available_quantity', '>', 0)
            ->groupBy('product_id')
            ->get([
                'product_id',
                DB::raw('MIN(batch_cost) as cost_min'),
                DB::raw('MAX(batch_cost) as cost_max'),
            ]);

        return $this->costRanges = $ranges
            ->mapWithKeys(fn (StockBatch $row): array => [(int) $row->product_id => [
                'cost_min' => (float) $row->cost_min,
                'cost_max' => (float) $row->cost_max,
            ]])
            ->all();
    }

    private function costPriceLabel(int $productId): ?string
    {
        $range = $this->costRanges()[$productId] ?? null;
        if (! $range) {
            return null;
        }

        $min = $range['cost_min'];
        $max = $range['cost_max'];

        return $min === $max ? number_format($min, 2) : number_format($min, 2).' – '.number_format($max, 2);
    }

    /* ------------------------------------------------------------------ */
    /*  Export / summary / receipt */
    /* ------------------------------------------------------------------ */

    protected function exportRow(Model $record): array
    {
        if ($this->isHistorical()) {
            return [
                'date' => $record->snapshot_date?->toDateString() ?? '—',
                'name' => $record->product?->name ?? '—',
                'sku' => $record->product?->sku ?? '—',
                'department' => $record->product?->mainCategory?->department?->name ?? '—',
                'category' => $record->product?->mainCategory?->name ?? '—',
                'sub_category' => $record->product?->subCategory?->name ?? '—',
                'branch' => $record->branch?->name ?? '—',
                'stock' => (float) ($record->stock_quantity ?? 0),
                ...(app(CostTracking::class)->enabled() ? [
                    'stock_cost_value' => $record->stock_cost_value === null ? 'Not captured' : (float) $record->stock_cost_value,
                ] : []),
                'stock_value' => (float) ($record->stock_value ?? 0),
                'sale_price' => $this->snapshotPriceLabel($record),
            ];
        }

        $product = $record;

        return [
            'name' => $product->name,
            'sku' => $product->sku,
            ...($this->variantViewSelected() ? [
                'barcode' => $product->barcode ?? '—',
                'attributes' => $this->isCrystalTenant() && $this->selectedArtNumber() !== null
                    ? $this->variantRowAttributes($product)
                    : $this->variantAttributes($product),
            ] : []),
            'department' => $product->mainCategory?->department?->name ?? '—',
            'category' => $product->mainCategory?->name ?? '—',
            'sub_category' => $product->subCategory?->name ?? '—',
            'stock' => (float) ($product->stock ?? 0),
            'reorder_level' => $product->reorder_level !== null ? (float) $product->reorder_level : '—',
            'unit' => $product->baseUnit?->code ?? 'EACH',
            ...($this->tenantHasCostPrices() ? [
                'cost_price' => $this->costPriceLabel((int) $product->id) ?? '—',
            ] : []),
            'sale_price' => $this->priceLabel((int) $product->id) ?? '—',
        ];
    }

    public function summary(): array
    {
        if ($this->isHistorical()) {
            $query = $this->filteredQuery();
            $summary = [];

            if (app(CostTracking::class)->enabled()) {
                $stockCostValue = $this->historicalStockCostValue($query);
                $summary['Total Stock Value'] = $stockCostValue === null
                    ? 'Not captured'
                    : $this->formatAmount($stockCostValue);
            }

            $summary['Total Sales Value'] = $this->formatAmount((float) $query->sum('stock_value'));
            $summary['Total snapshots'] = number_format((int) $query->count());
            $summary['Total items'] = number_format((float) $query->sum('stock_quantity'), 2);

            return $summary;
        }

        $items = $this->productItems();
        $summary = [];

        if (app(CostTracking::class)->enabled()) {
            $summary['Total Stock Value'] = $this->formatAmount($this->stockCostValuation());
        }

        $summary['Total Sales Value'] = $this->formatAmount($this->stockValuation());
        $summary['Total products'] = (string) $items->count();
        $summary['Low stock'] = (string) $items->where('is_low', true)->count();
        $summary['Below reorder level'] = (string) $items->where('is_below_reorder_level', true)->count();
        $summary['Out of stock'] = (string) $items->where('is_out', true)->count();

        return $summary;
    }

    protected function receiptLine(Model $record): array
    {
        if ($this->isHistorical()) {
            return [
                'label' => $record->snapshot_date?->toDateString().' '.$record->product?->name,
                'value' => $this->formatAmount((float) ($record->stock_value ?? 0)),
            ];
        }

        $product = $record;

        return [
            'label' => $product->name.($product->sku ? ' ['.$product->sku.']' : '')
                .($this->variantViewSelected() ? ' — '.$this->variantAttributes($product) : ''),
            'value' => ($product->baseUnit?->code ?? 'EACH').' '.number_format((float) ($product->stock ?? 0), 2),
        ];
    }

    protected function receiptTotals(): array
    {
        if ($this->isHistorical()) {
            $query = $this->filteredQuery();
            $totals = [];

            if (app(CostTracking::class)->enabled()) {
                $stockCostValue = $this->historicalStockCostValue($query);
                $totals[] = [
                    'label' => 'Total Stock Value',
                    'value' => $stockCostValue === null ? 'Not captured' : $this->formatAmount($stockCostValue),
                ];
            }

            $totals[] = ['label' => 'Total Sales Value', 'value' => $this->formatAmount((float) $query->sum('stock_value'))];

            return $totals;
        }

        $totals = [];

        if (app(CostTracking::class)->enabled()) {
            $totals[] = ['label' => 'Total Stock Value', 'value' => $this->formatAmount($this->stockCostValuation())];
        }

        $totals[] = ['label' => 'Total Sales Value', 'value' => $this->formatAmount($this->stockValuation())];

        return $totals;
    }

    /* ------------------------------------------------------------------ */
    /*  View toggle */
    /* ------------------------------------------------------------------ */

    public function toggleViewMode(): void
    {
        $next = $this->isHistorical() ? 'current' : 'historical';

        // Filament builds the table (columns, filters) and the header actions
        // once at the start of the request. Flipping $viewMode here would
        // update the summary but leave the table and the button on the old
        // mode, one click behind. A full reload with the new mode in the URL
        // rebuilds everything cleanly and also drops the old search, sort,
        // filters and page.
        $this->redirect(static::getUrl(['view' => $next]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggle_view')
                ->label(fn (): string => $this->isHistorical() ? 'Switch to Current View' : 'Switch to Historical View')
                ->icon(fn () => $this->isHistorical() ? Heroicon::OutlinedArchiveBox : Heroicon::OutlinedClock)
                ->action('toggleViewMode'),
        ];
    }
}
