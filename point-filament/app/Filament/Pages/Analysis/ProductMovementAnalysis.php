<?php

namespace App\Filament\Pages\Analysis;

use App\Filament\Support\ReportDateRange;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Concerns\BranchScope;
use App\Models\Sales\InvoiceItem;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProductMovementAnalysis extends AnalysisPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $navigationLabel = 'Product Movement Analysis';

    protected static ?string $slug = 'analysis.product-movement';

    protected static ?string $title = 'Product Movement Analysis';

    protected string $view = 'filament.pages.analysis.product-movement';

    protected static ?int $navigationSort = 2;

    protected const PALETTE = [
        '#3b82f6', '#22c55e', '#f59e0b', '#ef4444', '#a855f7', '#14b8a6', '#ec4899', '#64748b',
    ];

    /** Fast moving period: all | week | month | quarter | year */
    public string $fastMovingPeriod = 'all';

    /** Fast moving specific quarter: current | 1 | 2 | 3 | 4 */
    public string $fastMovingQuarter = 'current';

    /** Fast moving specific week: current | week number */
    public string $fastMovingWeek = 'current';

    /** Slow moving period: all | week | month | quarter | year */
    public string $slowMovingPeriod = 'all';

    /** Slow moving specific quarter: current | 1 | 2 | 3 | 4 */
    public string $slowMovingQuarter = 'current';

    /** Slow moving specific week: current | week number */
    public string $slowMovingWeek = 'current';

    public static function moduleKey(): string
    {
        return 'analysis_product_movement';
    }

    public function reportDescription(): string
    {
        return 'Visual analytics for product movement including fast-moving, slow-moving, and non-moving products with stock aging analysis.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('view_reports')
                ->label('View Reports')
                ->icon('heroicon-o-document-text')
                ->url('/wasana/app/reports/stock-reorder')
                ->color('gray'),
        ];
    }

    protected function reportQuery(): Builder
    {
        $branchId = $this->branchFilter();
        $categoryId = $this->getTableFilterState('category')['value'] ?? null;
        $subCategoryId = $this->getTableFilterState('subcategory')['value'] ?? null;

        return Product::query()
            ->withoutGlobalScope(BranchScope::class)
            ->when($categoryId, fn ($q) => $q->where('main_category_id', $categoryId))
            ->when($subCategoryId, fn ($q) => $q->where('sub_category_id', $subCategoryId))
            ->where('name', 'not like', '%bag%')
            ->where('name', 'not like', '%Bag%')

            ->with(['mainCategory', 'subCategory'])
            ->with(['branchStock' => fn ($q) => $q->when($branchId, fn ($sq) => $sq->where('branch_id', $branchId))])
            ->withSum('branchStock as stock', 'quantity')
            ->orderByDesc('stock');
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('created_at', allowAll: true),
            SelectFilter::make('time_group')
                ->label('Time Group')
                ->options([
                    'daily' => 'Daily',
                    'weekly' => 'Weekly',
                    'monthly' => 'Monthly',
                    'quarterly' => 'Quarterly',
                ])
                ->default('daily')
                ->query(fn ($query) => $query),
            SelectFilter::make('category')
                ->label('Category')
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('../subcategory.value', null)))
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('subcategory')
                ->label('Subcategory')
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->key(fn (Get $get): string => 'movement-subcategory-filter-'.(($get('../category.value') ?: 'all')))
                    ->options(fn (Get $get): array => SubCategory::query()
                        ->when($get('../category.value'), fn ($query, $categoryId) => $query->where('main_category_id', $categoryId))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()))
                ->searchable()
                ->query(fn ($query) => $query),
        ];
    }

    public function table(Table $table): Table
    {
        // Not used - tables are rendered as separate Livewire components
        return $table;
    }

    /**
     * Get top selling products data
     */
    public function getTopSellingProductsData(): array
    {
        $dateFilter = $this->getTableFilterState('date');
        $startDate = $dateFilter['startDate'] ?? now()->subDays(30)->toDateString();
        $endDate = $dateFilter['endDate'] ?? now()->toDateString();

        $data = InvoiceItem::query()
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->join('products', 'invoice_items.product_id', '=', 'products.id')
            ->whereBetween('invoices.created_at', [$startDate, $endDate])
            ->where('products.name', 'not like', '%bag%')
            ->where('products.name', 'not like', '%Bag%')
            ->selectRaw('products.name as product, SUM(invoice_items.quantity) as total_quantity, SUM(invoice_items.line_total) as total')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total_quantity')
            ->limit(10)
            ->get();

        return [
            'labels' => $data->pluck('product')->toArray(),
            'values' => $data->pluck('total_quantity')->toArray(),
        ];
    }

    /**
     * Get fast moving products data
     */
    public function getFastMovingData(): array
    {
        $branchId = $this->branchFilter();

        // Calculate date range based on fast moving period
        $startDate = null;
        $endDate = null;
        $dateFilter = $this->getTableFilterState('date');

        if ($this->fastMovingPeriod !== 'all') {
            $now = now();

            if ($this->fastMovingPeriod === 'quarter') {
                $quarter = $this->fastMovingQuarter === 'current' ? ceil($now->month / 3) : (int) $this->fastMovingQuarter;
                $year = $now->year;
                $startDate = Carbon::createFromDate($year, ($quarter - 1) * 3 + 1, 1)->startOfDay();
                $endDate = Carbon::createFromDate($year, $quarter * 3, 1)->endOfMonth()->endOfDay();
            } elseif ($this->fastMovingPeriod === 'week') {
                $weekNum = $this->fastMovingWeek === 'current' ? null : (int) $this->fastMovingWeek;
                if ($weekNum === null) {
                    $startDate = $now->startOfWeek();
                    $endDate = $now->endOfWeek();
                } else {
                    $startDate = Carbon::now()->setISODate($now->year, $weekNum)->startOfWeek();
                    $endDate = Carbon::now()->setISODate($now->year, $weekNum)->endOfWeek();
                }
            } elseif ($this->fastMovingPeriod === 'month') {
                $monthNum = $this->fastMovingPeriod === 'current' ? $now->month : (int) $this->fastMovingPeriod;
                $year = $now->year;
                $startDate = Carbon::createFromDate($year, $monthNum, 1)->startOfDay();
                $endDate = Carbon::createFromDate($year, $monthNum, 1)->endOfMonth()->endOfDay();
            } elseif ($this->fastMovingPeriod === 'year') {
                $startDate = $now->subYear();
                $endDate = $now;
            }
        } else {
            // Use main date filter
            $startDate = $dateFilter['startDate'] ?? now()->subDays(30)->toDateString();
            $endDate = $dateFilter['endDate'] ?? now()->toDateString();
        }

        // Get top fast moving products by sales quantity (exclude bag/packaging)
        $data = InvoiceItem::query()
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->join('products', 'invoice_items.product_id', '=', 'products.id')
            ->when($branchId, fn ($q) => $q->where('invoices.branch_id', $branchId))
            ->when($startDate, fn ($q) => $q->where('invoices.created_at', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->where('invoices.created_at', '<=', $endDate))
            ->where('products.name', 'not like', '%bag%')
            ->where('products.name', 'not like', '%Bag%')
            ->selectRaw('products.name as product, SUM(invoice_items.quantity) as total_sold')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total_sold')
            ->limit(5)
            ->get();

        $total = $data->sum('total_sold');
        $percentages = $data->map(fn ($item) => $total > 0 ? round(($item->total_sold / $total) * 100, 1) : 0);

        return [
            'labels' => $data->pluck('product')->toArray(),
            'values' => $data->pluck('total_sold')->toArray(),
            'percentages' => $percentages->toArray(),
        ];
    }

    /**
     * Get slow moving products data
     */
    public function getSlowMovingData(): array
    {
        $branchId = $this->branchFilter();

        // Calculate date range based on slow moving period
        $startDate = null;
        $endDate = null;
        $dateFilter = $this->getTableFilterState('date');

        if ($this->slowMovingPeriod !== 'all') {
            $now = now();

            if ($this->slowMovingPeriod === 'quarter') {
                $quarter = $this->slowMovingQuarter === 'current' ? ceil($now->month / 3) : (int) $this->slowMovingQuarter;
                $year = $now->year;
                $startDate = Carbon::createFromDate($year, ($quarter - 1) * 3 + 1, 1)->startOfDay();
                $endDate = Carbon::createFromDate($year, $quarter * 3, 1)->endOfMonth()->endOfDay();
            } elseif ($this->slowMovingPeriod === 'week') {
                $weekNum = $this->slowMovingWeek === 'current' ? null : (int) $this->slowMovingWeek;
                if ($weekNum === null) {
                    $startDate = $now->startOfWeek();
                    $endDate = $now->endOfWeek();
                } else {
                    $startDate = Carbon::now()->setISODate($now->year, $weekNum)->startOfWeek();
                    $endDate = Carbon::now()->setISODate($now->year, $weekNum)->endOfWeek();
                }
            } elseif ($this->slowMovingPeriod === 'month') {
                $monthNum = $this->slowMovingPeriod === 'current' ? $now->month : (int) $this->slowMovingPeriod;
                $year = $now->year;
                $startDate = Carbon::createFromDate($year, $monthNum, 1)->startOfDay();
                $endDate = Carbon::createFromDate($year, $monthNum, 1)->endOfMonth()->endOfDay();
            } elseif ($this->slowMovingPeriod === 'year') {
                $startDate = $now->subYear();
                $endDate = $now;
            }
        } else {
            // Use main date filter
            $startDate = $dateFilter['startDate'] ?? now()->subDays(30)->toDateString();
            $endDate = $dateFilter['endDate'] ?? now()->toDateString();
        }

        // Get products with low sales but some sales (exclude bag/packaging)
        $data = InvoiceItem::query()
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->join('products', 'invoice_items.product_id', '=', 'products.id')
            ->when($branchId, fn ($q) => $q->where('invoices.branch_id', $branchId))
            ->when($startDate, fn ($q) => $q->where('invoices.created_at', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->where('invoices.created_at', '<=', $endDate))
            ->where('products.name', 'not like', '%bag%')
            ->where('products.name', 'not like', '%Bag%')
            ->selectRaw('products.name as product, SUM(invoice_items.quantity) as total_sold')
            ->groupBy('products.id', 'products.name')
            ->orderBy('total_sold')
            ->limit(5)
            ->get();

        $total = $data->sum('total_sold');
        $percentages = $data->map(fn ($item) => $total > 0 ? round(($item->total_sold / $total) * 100, 1) : 0);

        return [
            'labels' => $data->pluck('product')->toArray(),
            'values' => $data->pluck('total_sold')->toArray(),
            'percentages' => $percentages->toArray(),
        ];
    }

    /**
     * Get stock aging data
     */
    public function getStockAgingData(): array
    {
        $query = $this->reportQuery();

        $products = $query->get();

        $noStock = $products->where(fn ($p) => ($p->stock ?? 0) <= 0)->count();
        $lowStock = $products->where(fn ($p) => ($p->stock ?? 0) > 0 && ($p->stock ?? 0) <= 10)->count();
        $mediumStock = $products->where(fn ($p) => ($p->stock ?? 0) > 10 && ($p->stock ?? 0) <= 50)->count();
        $highStock = $products->where(fn ($p) => ($p->stock ?? 0) > 50)->count();

        $data = collect();
        if ($noStock > 0) {
            $data['No Stock (≤ 0)'] = $noStock;
        }
        if ($lowStock > 0) {
            $data['Low Stock (1-10)'] = $lowStock;
        }
        if ($mediumStock > 0) {
            $data['Medium Stock (11-50)'] = $mediumStock;
        }
        if ($highStock > 0) {
            $data['High Stock (> 50)'] = $highStock;
        }

        return [
            'labels' => $data->keys()->toArray(),
            'values' => $data->values()->toArray(),
        ];
    }

    /**
     * Get inventory value distribution
     */
    public function getInventoryValueData(): array
    {
        // Use branch stock quantity instead of stock batches for simpler data
        // Exclude bag products
        $data = BranchStock::query()
            ->join('products', 'branch_stock.product_id', '=', 'products.id')
            ->join('main_categories', 'products.main_category_id', '=', 'main_categories.id')
            ->where('products.name', 'not like', '%bag%')
            ->where('products.name', 'not like', '%Bag%')
            ->where('branch_stock.quantity', '>', 0)
            ->selectRaw('main_categories.name as category, SUM(branch_stock.quantity) as total_value')
            ->groupBy('main_categories.id', 'main_categories.name')
            ->orderByDesc('total_value')
            ->get();

        return [
            'labels' => $data->pluck('category')->toArray(),
            'values' => $data->pluck('total_value')->toArray(),
        ];
    }

    /**
     * Get category distribution data
     */
    public function getCategoryDistributionData(): array
    {
        // Simple query to get all categories with product counts
        $data = MainCategory::query()
            ->withCount('products')
            ->get()
            ->map(fn ($cat) => [
                'name' => $cat->name,
                'count' => $cat->products_count,
            ])
            ->sortByDesc('count');

        $total = $data->sum('count');
        $percentages = $data->map(fn ($item) => $total > 0 ? round(($item['count'] / $total) * 100, 1) : 0);

        return [
            'labels' => $data->pluck('name')->toArray(),
            'values' => $data->pluck('count')->toArray(),
            'percentages' => $percentages->toArray(),
        ];
    }

    /**
     * Whether a chart currently has a non-default filter (used for the badge).
     */
    public function isChartFiltered(string $which): bool
    {
        return match ($which) {
            'trend' => ($this->getTableFilterState('time_group')['value'] ?? 'daily') !== 'daily',
            'fast' => $this->fastMovingPeriod !== 'all',
            'slow' => $this->slowMovingPeriod !== 'all',
            default => false,
        };
    }

    /**
     * Reset a chart's filter to its default.
     */
    public function resetChartFilter(string $which): void
    {
        if ($which === 'trend') {
            $this->tableFilters['time_group']['value'] = 'daily';
        } elseif ($which === 'fast') {
            $this->fastMovingPeriod = 'all';
        } elseif ($which === 'slow') {
            $this->slowMovingPeriod = 'all';
        }
    }

    /**
     * Get product sales trend data
     */
    public function getProductSalesTrendData(): array
    {
        $groupBy = $this->getTableFilterState('time_group')['value'] ?? 'daily';
        $branchId = $this->branchFilter();

        // Get top 5 products by sales (excluding bags)
        $topProducts = InvoiceItem::query()
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->join('products', 'invoice_items.product_id', '=', 'products.id')
            ->when($branchId, fn ($q) => $q->where('invoices.branch_id', $branchId))
            ->where('products.name', 'not like', '%bag%')
            ->where('products.name', 'not like', '%Bag%')
            ->selectRaw('invoice_items.product_id, SUM(invoice_items.quantity) as total')
            ->groupBy('invoice_items.product_id')
            ->orderByDesc('total')
            ->limit(5)
            ->pluck('product_id')
            ->toArray();

        if (empty($topProducts)) {
            return ['labels' => [], 'datasets' => []];
        }

        // Get product names
        $productNames = Product::whereIn('id', $topProducts)
            ->pluck('name', 'id')
            ->toArray();

        // Get sales data for top products (last 90 days for quarterly to have data)
        $startDate = now()->subDays(90)->startOfDay()->toDateTimeString();
        $endDate = now()->endOfDay()->toDateTimeString();

        $query = InvoiceItem::query()
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->join('products', 'invoice_items.product_id', '=', 'products.id')
            ->when($branchId, fn ($q) => $q->where('invoices.branch_id', $branchId))
            ->whereBetween('invoices.created_at', [$startDate, $endDate])
            ->whereIn('invoice_items.product_id', $topProducts)
            ->where('products.name', 'not like', '%bag%')
            ->where('products.name', 'not like', '%Bag%');

        // Apply time grouping
        if ($groupBy === 'daily') {
            $query->selectRaw('DATE(invoices.created_at) as date, invoice_items.product_id, SUM(invoice_items.quantity) as total')
                ->groupBy('date', 'invoice_items.product_id')
                ->orderBy('date');
        } elseif ($groupBy === 'weekly') {
            $query->selectRaw('DATE(invoices.created_at) as date, invoice_items.product_id, SUM(invoice_items.quantity) as total')
                ->groupBy('date', 'invoice_items.product_id')
                ->orderBy('date');
        } elseif ($groupBy === 'monthly') {
            $query->selectRaw('DATE_FORMAT(invoices.created_at, "%Y-%m") as date, invoice_items.product_id, SUM(invoice_items.quantity) as total')
                ->groupBy('date', 'invoice_items.product_id')
                ->orderBy('date');
        } elseif ($groupBy === 'quarterly') {
            $query->selectRaw('CONCAT(YEAR(invoices.created_at), "-Q", QUARTER(invoices.created_at)) as date, invoice_items.product_id, SUM(invoice_items.quantity) as total')
                ->groupBy('date', 'invoice_items.product_id')
                ->orderBy('date');
        }

        $data = $query->get();

        // Group by date for line chart
        $groupedData = $data->groupBy('date')->map(fn ($group) => $group->keyBy('product_id')->map(fn ($item) => $item->total));

        $dates = $groupedData->keys()->sort()->values()->toArray();

        // Convert dates to readable format
        $formattedDates = array_map(function ($date) use ($groupBy) {
            if ($groupBy === 'daily' || $groupBy === 'weekly') {
                return date('M d', strtotime($date));
            } elseif ($groupBy === 'monthly') {
                return $date;
            } elseif ($groupBy === 'quarterly') {
                return $date;
            }

            return $date;
        }, $dates);

        $data = $query->get();

        // Group by date for line chart
        $groupedData = $data->groupBy('date')->map(fn ($group) => $group->keyBy('product_id')->map(fn ($item) => $item->total));

        $dates = $groupedData->keys()->sort()->values()->toArray();
        $datasets = [];

        foreach ($topProducts as $i => $productId) {
            $datasetData = [];
            foreach ($dates as $date) {
                $datasetData[] = $groupedData[$date][$productId] ?? 0;
            }
            $datasets[] = [
                'label' => $productNames[$productId] ?? "Product {$productId}",
                'data' => $datasetData,
                'borderColor' => self::PALETTE[$i % count(self::PALETTE)],
                'backgroundColor' => self::PALETTE[$i % count(self::PALETTE)],
            ];
        }

        return [
            'labels' => $formattedDates,
            'datasets' => $datasets,
        ];
    }

    public function getChartData(): array
    {
        return [
            [
                'id' => 'topSellingChart',
                'title' => 'Top Selling Products',
                'type' => 'bar',
                'data' => $this->getTopSellingProductsData(),
            ],
            [
                'id' => 'fastMovingChart',
                'title' => 'Fast Moving Products',
                'type' => 'pie',
                'data' => $this->getFastMovingData(),
            ],
            [
                'id' => 'slowMovingChart',
                'title' => 'Slow Moving Products',
                'type' => 'pie',
                'data' => $this->getSlowMovingData(),
            ],
            [
                'id' => 'productSalesTrendChart',
                'title' => 'Product Sales Trend',
                'type' => 'line',
                'data' => $this->getProductSalesTrendData(),
            ],
            [
                'id' => 'stockAgingChart',
                'title' => 'Stock Aging',
                'type' => 'bar',
                'data' => $this->getStockAgingData(),
            ],
            [
                'id' => 'categoryDistributionChart',
                'title' => 'Category Distribution',
                'type' => 'pie',
                'data' => $this->getCategoryDistributionData(),
            ],
            [
                'id' => 'inventoryValueChart',
                'title' => 'Inventory Value Distribution',
                'type' => 'doughnut',
                'data' => $this->getInventoryValueData(),
            ],
        ];
    }

    /**
     * Get KPI summary cards
     */
    public function getKpiData(): array
    {
        $query = $this->reportQuery();

        $products = $query->get();

        return [
            'Total Products' => $products->count(),
            'Total Stock' => (int) $products->sum('stock'),
            'Low Stock Products' => $products->where('stock', '>', 0)->where('stock', '<=', 10)->count(),
            'No Stock Products' => $products->where('stock', '<=', 0)->count(),
        ];
    }
}
