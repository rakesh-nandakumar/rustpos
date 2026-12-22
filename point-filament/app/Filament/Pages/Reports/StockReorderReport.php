<?php

namespace App\Filament\Pages\Reports;

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Stock & Reorder Report - Consolidated report for Zero Stock Items,
 * Reorder Items, Supplier Wise Reorder, Location Wise Reorder, and Supplier Wise Stock.
 *
 * Uses dynamic grouping by Product, Supplier, Branch, or Category with
 * stock status filtering (All, In Stock, Low Stock, Zero Stock, Reorder Required).
 */
class StockReorderReport extends ReportPage
{
    protected static ?int $navigationSort = 5;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxArrowDown;

    protected static ?string $navigationLabel = 'Stock & Reorder';

    protected static ?string $slug = 'reports/stock-reorder';

    protected static ?string $title = 'Stock & Reorder';

    public static function moduleKey(): string
    {
        return 'reports_stock_reorder';
    }

    public function csvFilename(): string
    {
        return 'stock-reorder-report.csv';
    }

    public function reportDescription(): string
    {
        return 'This report provides stock and reorder analysis across products, suppliers, branches, and categories. Use the filters to view zero stock items, items requiring reorder, or group by different dimensions to see stock levels from various perspectives.';
    }

    public function columnLegend(): array
    {
        return [
            'group_label' => 'The grouping value (product name, supplier name, branch name, or category name).',
            'stock_quantity' => 'Total stock quantity for the grouped items.',
            'reorder_level' => 'The reorder level threshold.',
            'stock_value' => 'Total stock value calculated from lot prices.',
            'items_count' => 'Number of unique items in this group.',
            'low_stock_count' => 'Number of items below reorder level.',
            'zero_stock_count' => 'Number of items with zero stock.',
        ];
    }

    public function hasDateFilters(): bool
    {
        return true;
    }

    protected function getGroupBy(): string
    {
        return $this->getTableFilterState('group_by')['value'] ?? 'product';
    }

    protected function getStockStatus(): string
    {
        return $this->getTableFilterState('stock_status')['value'] ?? 'all';
    }

    protected function reportQuery(): Builder
    {
        $branchId = $this->branchFilter();
        $groupBy = $this->getGroupBy();
        $stockStatus = $this->getStockStatus();

        // Base query - start with branch_stock to get actual stock quantities
        $query = Product::query()
            ->join('branch_stock', 'products.id', '=', 'branch_stock.product_id')
            ->with(['mainCategory:id,name,department:id,name', 'subCategory:id,name', 'baseUnit:id,code:name']);

        // Apply branch filter to branch_stock
        if ($branchId !== null) {
            $query->where('branch_stock.branch_id', $branchId);
        }

        // Apply stock status filter
        if ($stockStatus !== 'all') {
            $query->where(function ($q) use ($stockStatus) {
                match ($stockStatus) {
                    'in_stock' => $q->where('branch_stock.quantity', '>', 0),
                    'low_stock' => $q->where('branch_stock.quantity', '>', 0)->whereColumn('branch_stock.quantity', '<=', 'products.reorder_level'),
                    'zero_stock' => $q->where('branch_stock.quantity', '<=', 0),
                    'reorder_required' => $q->whereColumn('branch_stock.quantity', '<=', 'products.reorder_level'),
                    default => $q,
                };
            });
        }

        // Apply supplier filter: the product's own supplier (one per product).
        $supplierFilter = $this->getTableFilterState('supplier');
        if (isset($supplierFilter['value']) && is_array($supplierFilter['value']) && ! empty($supplierFilter['value'])) {
            $query->whereHas('stockBatches', function ($q) use ($supplierFilter, $branchId) {
                $q->whereHas('grn', function ($grnQ) use ($supplierFilter) {
                    $grnQ->whereIn('supplier_id', $supplierFilter['value']);
                });
                if ($branchId !== null) {
                    $q->where('branch_id', $branchId);
                }
            });
        }

        // Apply department filter
        $departmentFilter = $this->getTableFilterState('department');
        if (isset($departmentFilter['value']) && is_array($departmentFilter['value']) && ! empty($departmentFilter['value'])) {
            $query->whereHas('mainCategory', function ($q) use ($departmentFilter) {
                $q->whereIn('department_id', $departmentFilter['value']);
            });
        }

        // Apply category filter
        $categoryFilter = $this->getTableFilterState('category');
        if (isset($categoryFilter['value']) && is_array($categoryFilter['value']) && ! empty($categoryFilter['value'])) {
            $query->whereIn('products.main_category_id', $categoryFilter['value']);
        }

        // Apply subcategory filter
        $subcategoryFilter = $this->getTableFilterState('subcategory');
        if (isset($subcategoryFilter['value']) && is_array($subcategoryFilter['value']) && ! empty($subcategoryFilter['value'])) {
            $query->whereIn('products.sub_category_id', $subcategoryFilter['value']);
        }

        // Apply product filter
        $productFilter = $this->getTableFilterState('product');
        if (isset($productFilter['value']) && is_array($productFilter['value']) && ! empty($productFilter['value'])) {
            $query->whereIn('products.id', $productFilter['value']);
        }

        return $this->applyGroupBy($query);
    }

    protected function applyGroupBy(Builder $query): Builder
    {
        $groupBy = $this->getGroupBy();

        return match ($groupBy) {
            'product' => $query->selectRaw('
                    products.name as group_label,
                    products.sku as sku,
                    branch_stock.quantity as stock_quantity,
                    products.reorder_level as reorder_level
                ')
                ->groupBy('products.id', 'products.name', 'products.sku', 'branch_stock.quantity', 'products.reorder_level')
                ->orderBy('products.name'),
            // Each product counted once, under its own supplier.
            'supplier' => $query->join('suppliers', 'products.supplier_id', '=', 'suppliers.id')
                ->selectRaw('
                    suppliers.name as group_label,
                    SUM(branch_stock.quantity) as stock_quantity,
                    COUNT(DISTINCT products.id) as items_count,
                    SUM(CASE WHEN branch_stock.quantity <= 0 THEN 1 ELSE 0 END) as zero_stock_count,
                    SUM(CASE WHEN branch_stock.quantity > 0 AND branch_stock.quantity <= COALESCE(products.reorder_level, 0) THEN 1 ELSE 0 END) as low_stock_count
                ')
                ->groupBy('suppliers.id', 'suppliers.name')
                ->orderBy('suppliers.name'),
            'category' => $query->join('main_categories', 'products.main_category_id', '=', 'main_categories.id')
                ->selectRaw('
                    main_categories.name as group_label,
                    SUM(branch_stock.quantity) as stock_quantity,
                    COUNT(*) as items_count,
                    SUM(CASE WHEN branch_stock.quantity <= 0 THEN 1 ELSE 0 END) as zero_stock_count,
                    SUM(CASE WHEN branch_stock.quantity > 0 AND branch_stock.quantity <= COALESCE(products.reorder_level, 0) THEN 1 ELSE 0 END) as low_stock_count
                ')
                ->groupBy('main_categories.id', 'main_categories.name')
                ->orderBy('main_categories.name'),
            default => $query->orderBy('products.name'),
        };
    }

    protected function tableFilters(): array
    {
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
                ->query(function ($query) {
                    return $query;
                }),
            SelectFilter::make('group_by')
                ->label('Group By')
                ->options([
                    'product' => 'Product',
                    'supplier' => 'Supplier',
                    'category' => 'Category',
                ])
                ->default('product')
                ->query(function ($query, $data) {
                    return $query;
                }),
            SelectFilter::make('stock_status')
                ->label('Stock Status')
                ->options([
                    'all' => 'All',
                    'in_stock' => 'In Stock',
                    'low_stock' => 'Low Stock',
                    'zero_stock' => 'Zero Stock',
                    'reorder_required' => 'Reorder Required',
                ])
                ->default('all')
                ->query(function ($query, $data) {
                    return $query;
                }),
            SelectFilter::make('supplier')
                ->label('Supplier')
                ->options(Supplier::pluck('name', 'id')->toArray())
                ->searchable()
                ->multiple()
                ->query(function ($query, $data) {
                    return $query;
                }),
            SelectFilter::make('department')
                ->label('Department')
                ->options(Department::pluck('name', 'id')->toArray())
                ->searchable()
                ->multiple()
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('../category.values', []);
                        $set('../subcategory.values', []);
                    }))
                ->query(function ($query, $data) {
                    return $query;
                }),
            SelectFilter::make('category')
                ->label('Category')
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->key(fn (Get $get): string => 'reorder-category-filter-'.implode('-', ($get('../department.values') ?: ['all'])))
                    ->live()
                    ->options(fn (Get $get): array => MainCategory::query()
                        ->when(
                            filled($get('../department.values')),
                            fn (Builder $query) => $query->whereIn('department_id', $get('../department.values')),
                        )
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->afterStateUpdated(fn (Set $set) => $set('../subcategory.values', [])))
                ->searchable()
                ->multiple()
                ->query(function ($query, $data) {
                    return $query;
                }),
            SelectFilter::make('subcategory')
                ->label('Subcategory')
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->key(fn (Get $get): string => 'reorder-subcategory-filter-'.implode('-', ($get('../category.values') ?: ['all'])).'-'.implode('-', ($get('../department.values') ?: ['all'])))
                    ->options(fn (Get $get): array => SubCategory::query()
                        ->when(
                            filled($get('../category.values')),
                            fn (Builder $query) => $query->whereIn('main_category_id', $get('../category.values')),
                        )
                        ->when(
                            filled($get('../department.values')),
                            fn (Builder $query) => $query->whereIn('department_id', $get('../department.values')),
                        )
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()))
                ->searchable()
                ->multiple()
                ->query(function ($query, $data) {
                    return $query;
                }),
            SelectFilter::make('product')
                ->label('Product')
                ->options(Product::pluck('name', 'id')->toArray())
                ->searchable()
                ->multiple()
                ->query(function ($query, $data) {
                    return $query;
                }),
        ];
    }

    public function extraFilters(): string
    {
        return '';
    }

    public function table(Table $table): Table
    {
        $groupBy = $this->getGroupBy();

        return $this->baseTable($table)
            ->columns([
                TextColumn::make('group_label')->label(fn () => match ($groupBy) {
                    'product' => 'Product',
                    'supplier' => 'Supplier',
                    'category' => 'Category',
                    default => 'Group',
                })->searchable(),
                TextColumn::make('mainCategory.department.name')->label('Department')->placeholder('—')->visible($groupBy === 'product'),
                TextColumn::make('mainCategory.name')->label('Category')->placeholder('—')->visible($groupBy === 'product'),
                TextColumn::make('sku')->label('SKU')->searchable()->visible($groupBy === 'product'),
                TextColumn::make('stock_quantity')->label('Stock Quantity')->numeric()->sortable(),
                TextColumn::make('reorder_level')->label('Reorder Level')->numeric()->placeholder('—')->visible($groupBy === 'product'),
                TextColumn::make('items_count')->label('Items Count')->numeric()->sortable()->visible($groupBy !== 'product'),
                TextColumn::make('low_stock_count')->label('Low Stock Count')->numeric()->sortable()->visible($groupBy !== 'product'),
                TextColumn::make('zero_stock_count')->label('Zero Stock Count')->numeric()->sortable()->visible($groupBy !== 'product'),
            ]);
    }

    public function updatedTableFilters(): void
    {
        $this->dispatch('$refresh');
    }

    public function columns(): array
    {
        $groupBy = $this->getGroupBy();
        $label = match ($groupBy) {
            'product' => 'Product',
            'supplier' => 'Supplier',
            'category' => 'Category',
            default => 'Group',
        };

        $columns = [
            'group_label' => $label,
            'stock_quantity' => 'Stock Quantity',
        ];

        if ($groupBy === 'product') {
            $columns['sku'] = 'SKU';
            $columns['reorder_level'] = 'Reorder Level';
        } else {
            $columns['items_count'] = 'Items Count';
            $columns['low_stock_count'] = 'Low Stock Count';
            $columns['zero_stock_count'] = 'Zero Stock Count';
        }

        return $columns;
    }

    protected function exportRow(Model $record): array
    {
        $groupBy = $this->getGroupBy();

        $row = [
            'group_label' => $record->group_label ?? '—',
            'stock_quantity' => (float) ($record->stock_quantity ?? 0),
        ];

        if ($groupBy === 'product') {
            $row['sku'] = $record->sku ?? '—';
            $row['reorder_level'] = $record->reorder_level !== null ? (float) $record->reorder_level : '';
        } else {
            $row['items_count'] = (int) ($record->items_count ?? 0);
            $row['low_stock_count'] = (int) ($record->low_stock_count ?? 0);
            $row['zero_stock_count'] = (int) ($record->zero_stock_count ?? 0);
        }

        return $row;
    }

    public function summary(): array
    {
        $rows = $this->rows();

        $totalStock = array_sum(array_column($rows, 'stock_quantity'));
        $totalItems = array_sum(array_column($rows, 'items_count'));
        $totalLowStock = array_sum(array_column($rows, 'low_stock_count'));
        $totalZeroStock = array_sum(array_column($rows, 'zero_stock_count'));

        return [
            'Total Groups' => (string) count($rows),
            'Total Stock' => (string) $totalStock,
            'Total Items' => (string) $totalItems,
            'Low Stock Items' => (string) $totalLowStock,
            'Zero Stock Items' => (string) $totalZeroStock,
        ];
    }

    protected function receiptLine(Model $record): array
    {
        $label = $record->group_label ?? '—';
        $value = number_format((float) ($record->stock_quantity ?? 0), 2);

        return ['label' => $label, 'value' => $value];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->rows();
        $totalStock = array_sum(array_column($rows, 'stock_quantity'));

        return [
            ['label' => 'Total Stock', 'value' => number_format($totalStock, 2)],
        ];
    }

    public function getTableRecordKey(Model|array $record): string
    {
        return (string) ($record->group_label ?? $record['group_label'] ?? '');
    }

    protected function getHeaderActions(): array
    {
        $hasAnalyticsAccess = $this->hasAnalyticsAccess();
        $actions = parent::getHeaderActions();

        if ($hasAnalyticsAccess) {
            array_unshift($actions, Action::make('view_visualization')
                ->label('View Visualization')
                ->icon('heroicon-o-chart-bar')
                ->url('/wasana/app/analysis.product-movement')
                ->color('primary'));
        }

        return $actions;
    }

    protected function hasAnalyticsAccess(): bool
    {
        // Check if user has access to product movement analysis
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        // Check user permission for product movement analysis
        if (! $user->hasPermissionTo('analysis_product_movement.access')) {
            return false;
        }

        // Check tenant entitlement for analytics
        $tenant = app(CurrentContext::class)->tenant();
        if (! $tenant) {
            return false;
        }

        // Check if tenant has analytics permission entitlement
        $entitledPermissions = $tenant->entitledPermissionNames();
        $hasAnalyticsEntitlement = in_array('analysis_product_movement.access', $entitledPermissions);

        return $hasAnalyticsEntitlement;
    }
}
