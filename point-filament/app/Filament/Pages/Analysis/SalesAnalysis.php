<?php

namespace App\Filament\Pages\Analysis;

use App\Filament\Support\ReportDateRange;
use App\Models\Catalog\MainCategory;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Services\CurrentContext;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class SalesAnalysis extends AnalysisPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bolt';

    protected static ?string $navigationLabel = 'Sales Analysis';

    protected static ?string $slug = 'analysis.sales';

    protected static ?string $title = 'Sales Analysis';

    protected static ?int $navigationSort = 1;

    /** Hourly chart filter: all | weekday | weekend */
    public string $dayOfWeek = 'all';

    /** Shared period filter for all charts: all | week | month | quarter | year */
    public string $sharedPeriod = 'all';

    /** Shared quarter selection: current | 1 | 2 | 3 | 4 */
    public string $sharedQuarter = 'current';

    /** Shared week selection: current | week number */
    public string $sharedWeek = 'current';

    /** Shared month selection: current | 1-12 */
    public string $sharedMonth = 'current';

    public static function moduleKey(): string
    {
        return 'analysis_sales';
    }

    /**
     * Reset the filters of one chart ('trend' or 'hourly').
     */
    public function resetChartFilter(string $which): void
    {
        if ($which === 'trend') {
            $this->tableFilters['group_by']['value'] = 'all';
        }

        if ($which === 'hourly') {
            $this->dayOfWeek = 'all';
        }
    }

    /**
     * Whether a chart currently has a non-default filter (used for the badge).
     */
    public function isChartFiltered(string $which): bool
    {
        return match ($which) {
            'trend' => ($this->getTableFilterState('group_by')['value'] ?? 'all') !== 'all',
            'hourly' => $this->dayOfWeek !== 'all',
            default => false,
        };
    }

    public function reportDescription(): string
    {
        return 'Visual analytics for sales performance with interactive charts showing sales trends, revenue breakdowns, category analysis, and hourly sales patterns.';
    }

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('global_filter')
                ->label('Filter')
                ->icon('heroicon-o-funnel')
                ->color('gray')
                ->action(fn () => $this->dispatch('open-modal', id: 'global-filter')),
            \Filament\Actions\Action::make('view_reports')
                ->label('View Reports')
                ->icon('heroicon-o-document-text')
                ->url('/wasana/app/reports/sales-analytics')
                ->color('gray'),
        ];
    }

    protected function reportQuery(?string $forChart = null): Builder
    {
        $dateFilter = $this->getTableFilterState('date');
        $startDate = $dateFilter['startDate'] ?? null;
        $endDate = $dateFilter['endDate'] ?? null;

        $branchId = $this->branchFilter();
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        // Apply shared period filter (from modal) for all charts and KPIs
        if (in_array($forChart, ['category', 'rcp', 'dayOfWeek', 'peakHours', 'hourlySales', 'salesVelocity', 'salesTrend', 'kpi']) && $this->sharedPeriod !== 'all') {
            $now = now();

            if ($this->sharedPeriod === 'quarter') {
                $quarter = $this->sharedQuarter === 'current' ? ceil($now->month / 3) : (int) $this->sharedQuarter;
                $year = $now->year;
                $startDate = Carbon::createFromDate($year, ($quarter - 1) * 3 + 1, 1)->startOfDay();
                $endDate = Carbon::createFromDate($year, $quarter * 3, 1)->endOfMonth()->endOfDay();
            } elseif ($this->sharedPeriod === 'week') {
                $weekNum = $this->sharedWeek === 'current' ? null : (int) $this->sharedWeek;

                if ($weekNum === null) {
                    $startDate = $now->startOfWeek();
                    $endDate = $now->endOfWeek();
                } else {
                    $startDate = Carbon::now()->setISODate($now->year, $weekNum)->startOfWeek();
                    $endDate = Carbon::now()->setISODate($now->year, $weekNum)->endOfWeek();
                }
            } elseif ($this->sharedPeriod === 'month') {
                $monthNum = $this->sharedMonth === 'current' ? $now->month : (int) $this->sharedMonth;
                $year = $now->year;
                $startDate = Carbon::createFromDate($year, $monthNum, 1)->startOfDay();
                $endDate = Carbon::createFromDate($year, $monthNum, 1)->endOfMonth()->endOfDay();
            } else {
                $startDate = match ($this->sharedPeriod) {
                    'year' => $now->subYear(),
                    default => $startDate,
                };
                $endDate = $now;
            }
        }

        $query = Invoice::query()
            ->withoutGlobalScope(\App\Models\Concerns\BranchScope::class)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($startDate, fn ($q) => $q->where('invoices.created_at', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->where('invoices.created_at', '<=', $endDate))
            ->with(['items.product', 'branch', 'creator'])
            ->orderByDesc('invoices.created_at');

        if ($isTaUser) {
            $query->where('is_ta_invoice', false);
        }

        return $query;
    }

    protected function tableFilters(): array
    {
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        $filters = [
            ReportDateRange::filter('created_at', allowAll: true),
            SelectFilter::make('group_by')
                ->label('View As')
                ->options([
                    'all' => 'All Sales',
                    'hourly' => 'Hourly',
                    'daily' => 'Daily',
                    'weekly' => 'Weekly',
                    'monthly' => 'Monthly',
                    'quarterly' => 'Quarterly',
                    'product' => 'By Product',
                ])
                ->default('all')
                ->native(false)
                ->query(fn ($query) => $query),
        ];

        if ($isTaUser) {
            $filters[] = SelectFilter::make('ta')
                ->label('Archived Invoice')
                ->options([
                    'ta' => 'Archived invoices only',
                    'normal' => 'Normal invoices only',
                ])
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $value) => match ($value) {
                        'ta' => $q->where('is_ta_invoice', true),
                        'normal' => $q->where('is_ta_invoice', false),
                        default => $q,
                    },
                ));
        }

        return $filters;
    }

    public function table(Table $table): Table
    {
        $groupBy = $this->getTableFilterState('group_by')['value'] ?? 'all';
        $currency = fn () => app(CurrentContext::class)->currencyCode();
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        $table = $table
            ->filters($this->tableFilters())
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->extremePaginationLinks();

        if ($groupBy === 'product') {
            $query = $this->getProductQuery();

            $columns = [
                TextColumn::make('rank')
                    ->label('#')
                    ->rowIndex()
                    ->badge()
                    ->color('gray')
                    ->alignCenter(),
                TextColumn::make('product_name')
                    ->label('Product')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn ($record): string => 'Product ID ' . $record->product_id)
                    ->wrap()
                    ->searchable(),
                TextColumn::make('quantity')
                    ->label('Qty Sold')
                    ->badge()
                    ->color('info')
                    ->icon(Heroicon::OutlinedShoppingBag)
                    ->numeric()
                    ->alignCenter()
                    ->sortable(),
                TextColumn::make('total_sales')
                    ->label('Total Sales')
                    ->money($currency)
                    ->fontFamily(FontFamily::Mono)
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('total_discount')
                    ->label('Discount')
                    ->money($currency)
                    ->badge()
                    ->color(fn ($state): string => (float) $state > 0 ? 'warning' : 'gray')
                    ->alignEnd()
                    ->toggleable()
                    ->sortable(),
                TextColumn::make('total_vat')
                    ->label('VAT')
                    ->money($currency)
                    ->color('gray')
                    ->fontFamily(FontFamily::Mono)
                    ->alignEnd()
                    ->toggleable()
                    ->sortable(),
                TextColumn::make('net_total')
                    ->label('Net Total')
                    ->money($currency)
                    ->badge()
                    ->color('success')
                    ->weight(FontWeight::Bold)
                    ->alignEnd()
                    ->sortable(),
            ];

            if ($isTaUser) {
                $columns[] = TextColumn::make('is_ta_invoice')
                    ->label('Archived')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No')
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->toggleable();
            }

            return $table
                ->query(fn (): Builder => $query)
                ->searchPlaceholder('Search products...')
                ->emptyStateIcon(Heroicon::OutlinedCube)
                ->emptyStateHeading('No product sales found')
                ->emptyStateDescription('Try widening the date range or clearing some filters.')
                ->columns($columns);
        }

        // 'all' and other time-based groupings show all invoices
        $query = $this->reportQuery();

        return $table
            ->query(fn (): Builder => $query)
            ->searchPlaceholder('Search invoices...')
            ->emptyStateIcon(Heroicon::OutlinedDocumentText)
            ->emptyStateHeading('No invoices found')
            ->emptyStateDescription('Try widening the date range or clearing some filters.')
            ->columns([
                TextColumn::make('invoice_number')
                    ->label('Invoice')
                    ->prefix('#')
                    ->fontFamily(FontFamily::Mono)
                    ->weight(FontWeight::Bold)
                    ->color('primary')
                    ->copyable()
                    ->copyMessage('Invoice number copied')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime('d M Y')
                    ->description(fn ($record): string => $record->created_at
                        ? $record->created_at->format('h:i A') . ' · ' . $record->created_at->diffForHumans()
                        : '')
                    ->sortable(),
                TextColumn::make('branch.name')
                    ->label('Branch')
                    ->icon(Heroicon::OutlinedBuildingStorefront)
                    ->badge()
                    ->color('gray')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('items_count')
                    ->label('Items')
                    ->counts('items')
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn ($state): string => $state . ' ' . Str::plural('item', (int) $state))
                    ->alignCenter()
                    ->toggleable(),
                TextColumn::make('creator.name')
                    ->label('Salesperson')
                    ->icon(Heroicon::OutlinedUserCircle)
                    ->iconColor('primary')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('total')
                    ->label('Total')
                    ->money($currency)
                    ->badge()
                    ->color('success')
                    ->weight(FontWeight::Bold)
                    ->alignEnd()
                    ->sortable(),
            ]);

        if ($isTaUser && $groupBy !== 'product') {
            $table = $table->column('is_ta_invoice')
                ->label('Archived')
                ->badge()
                ->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No')
                ->color(fn ($state): string => $state ? 'success' : 'gray')
                ->toggleable();
        }
    }

    /**
     * Get product-based query for product grouping
     */
    protected function getProductQuery(): Builder
    {
        $query = $this->reportQuery();
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        $taFilter = $this->getTableFilterState('ta')['value'] ?? null;
        if ($taFilter) {
            $query = match ($taFilter) {
                'ta' => $query->where('is_ta_invoice', true),
                'normal' => $query->where('is_ta_invoice', false),
                default => $query,
            };
        }

        $selectFields = [
            'invoice_items.product_name',
            'invoice_items.product_id',
            'SUM(invoice_items.quantity) as quantity',
            'SUM(invoice_items.line_total) as total_sales',
            'SUM(invoice_items.discount_amount) as total_discount',
            'SUM(invoice_items.vat_amount) as total_vat',
            'SUM(invoice_items.line_total) as net_total',
        ];

        if ($isTaUser) {
            $selectFields[] = 'MAX(invoices.is_ta_invoice) as is_ta_invoice';
        }

        return $query->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->selectRaw(implode(', ', $selectFields))
            ->groupBy('invoice_items.product_id', 'invoice_items.product_name')
            ->orderByDesc('total_sales');
    }

    /**
     * Get sales trend data for charts.
     * Labels are formatted per grouping (Q1 2026, W45 2026, Nov 2026, 16 Nov, 9 AM ...).
     */
    public function getSalesTrendData(): array
    {
        $groupBy = $this->getTableFilterState('group_by')['value'] ?? 'all';
        $query = $this->reportQuery('salesTrend')->reorder(); // clear the "newest first" sort so points run in time order

        $labels = [];
        $values = [];

        switch ($groupBy) {
            case 'hourly':
                $data = $query->selectRaw('HOUR(invoices.created_at) as period, SUM(total) as total')
                    ->groupBy('period')
                    ->orderBy('period')
                    ->get();

                $labels = $data->pluck('period')
                    ->map(fn ($h) => date('g A', strtotime(sprintf('%02d:00', (int) $h))))
                    ->toArray();
                $values = $data->pluck('total')->toArray();
                break;

            case 'weekly':
                // ISO week (mode 3): value looks like 202645 = year 2026, week 45
                $data = $query->selectRaw('YEARWEEK(invoices.created_at, 3) as period, SUM(total) as total')
                    ->groupBy('period')
                    ->orderBy('period')
                    ->get();

                $labels = $data->pluck('period')
                    ->map(fn ($p) => 'W' . str_pad((string) ((int) $p % 100), 2, '0', STR_PAD_LEFT) . ' ' . intdiv((int) $p, 100))
                    ->toArray();
                $values = $data->pluck('total')->toArray();
                break;

            case 'monthly':
                $data = $query->selectRaw('DATE_FORMAT(invoices.created_at, "%Y-%m") as period, SUM(total) as total')
                    ->groupBy('period')
                    ->orderBy('period')
                    ->get();

                $labels = $data->pluck('period')
                    ->map(fn ($p) => Carbon::createFromFormat('!Y-m', $p)->format('M Y'))
                    ->toArray();
                $values = $data->pluck('total')->toArray();
                break;

            case 'quarterly':
                // value looks like 20264 = year 2026, quarter 4
                $data = $query->selectRaw('(YEAR(invoices.created_at) * 10 + QUARTER(invoices.created_at)) as period, SUM(total) as total')
                    ->groupBy('period')
                    ->orderBy('period')
                    ->get();

                $labels = $data->pluck('period')
                    ->map(fn ($p) => 'Q' . ((int) $p % 10) . ' ' . intdiv((int) $p, 10))
                    ->toArray();
                $values = $data->pluck('total')->toArray();
                break;

            case 'product':
                $data = $query->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
                    ->selectRaw('
                        invoice_items.product_name as period,
                        SUM(invoice_items.quantity) as quantity,
                        SUM(invoice_items.line_total) as total_sales,
                        SUM(invoice_items.discount_amount) as total_discount,
                        SUM(invoice_items.vat_amount) as total_vat,
                        SUM(invoice_items.line_total) as net_total
                    ')
                    ->groupBy('invoice_items.product_id', 'invoice_items.product_name')
                    ->orderByDesc('total_sales')
                    ->get();

                return [
                    'labels' => $data->pluck('period')->toArray(),
                    'values' => $data->pluck('total_sales')->toArray(),
                    'productData' => $data->map(fn ($item) => [
                        'product' => $item->period,
                        'quantity' => (float) $item->quantity,
                        'total_sales' => (float) $item->total_sales,
                        'total_discount' => (float) $item->total_discount,
                        'total_vat' => (float) $item->total_vat,
                        'net_total' => (float) $item->net_total,
                    ])->toArray(),
                ];

            case 'all':
            case 'daily':
            default:
                $data = $query->selectRaw('DATE(invoices.created_at) as period, SUM(total) as total')
                    ->groupBy('period')
                    ->orderBy('period')
                    ->get();

                // Only show the year when the data spans more than one year
                $multiYear = $data->pluck('period')->map(fn ($d) => substr((string) $d, 0, 4))->unique()->count() > 1;
                $labels = $data->pluck('period')
                    ->map(fn ($d) => Carbon::parse($d)->format($multiYear ? 'd M Y' : 'd M'))
                    ->toArray();
                $values = $data->pluck('total')->toArray();
        }

        return [
            'labels' => $labels,
            'values' => $values,
        ];
    }

    /**
     * Get revenue, cost & profit data
     */
    public function getRevenueCostProfitData(): array
    {
        $query = $this->reportQuery('rcp');

        $revenue = (float) $query->sum('total');

        // Calculate cost from invoice items (cogs_total = cost of goods sold)
        $cost = InvoiceItem::query()
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->whereIn('invoices.id', $query->pluck('id'))
            ->sum('invoice_items.cogs_total');

        return [
            'revenue' => $revenue,
            'cost' => (float) $cost,
            'profit' => $revenue - (float) $cost,
        ];
    }

    /**
     * Get sales by category data
     */
    public function getSalesByCategoryData(): array
    {
        $query = $this->reportQuery('category');

        $data = $query->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->join('products', 'invoice_items.product_id', '=', 'products.id')
            ->join('main_categories', 'products.main_category_id', '=', 'main_categories.id')
            ->selectRaw('main_categories.name as category, SUM(invoice_items.line_total) as total')
            ->groupBy('main_categories.id', 'main_categories.name')
            ->orderByDesc('total')
            ->get();

        return [
            'labels' => $data->pluck('category')->toArray(),
            'values' => $data->pluck('total')->toArray(),
            'colors' => $this->categoryPalette(),
        ];
    }

    /**
     * Get hourly sales data (respects the Day of Week filter)
     */
    public function getHourlySalesData(): array
    {
        $query = $this->reportQuery('hourlySales')
            ->reorder() // time order, left to right
            // WEEKDAY(): 0 = Monday ... 6 = Sunday
            ->when($this->dayOfWeek === 'weekday', fn ($q) => $q->whereRaw('WEEKDAY(invoices.created_at) < 5'))
            ->when($this->dayOfWeek === 'weekend', fn ($q) => $q->whereRaw('WEEKDAY(invoices.created_at) >= 5'));

        $data = $query->selectRaw('HOUR(invoices.created_at) as hour, SUM(total) as total')
            ->groupBy('hour')
            ->orderBy('hour')
            ->get();

        return [
            // e.g. "9 AM", "2 PM" instead of "9:00", "14:00"
            'labels' => $data->pluck('hour')->map(fn ($h) => date('g A', strtotime(sprintf('%02d:00', (int) $h))))->toArray(),
            'values' => $data->pluck('total')->toArray(),
        ];
    }

    /**
     * Get sales by day of week
     */
    public function getSalesByDayOfWeekData(): array
    {
        $data = $this->reportQuery('dayOfWeek')
            ->selectRaw('DAYNAME(invoices.created_at) as day, SUM(total) as sales')
            ->groupBy('day')
            ->orderByRaw('FIELD(day, "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday")')
            ->get();

        return [
            'labels' => $data->pluck('day')->toArray(),
            'values' => $data->pluck('sales')->toArray(),
        ];
    }

    /**
     * Get quarterly sales comparison
     */
    public function getQuarterlySalesComparisonData(): array
    {
        $query = $this->reportQuery();

        $data = $query->selectRaw('QUARTER(invoices.created_at) as quarter, YEAR(invoices.created_at) as year, SUM(total) as sales')
            ->groupBy('year', 'quarter')
            ->orderBy('year')
            ->orderBy('quarter')
            ->get();

        $labels = [];
        $values = [];
        foreach ($data as $row) {
            $labels[] = "Q{$row->quarter} {$row->year}";
            $values[] = (float) $row->sales;
        }

        return [
            'labels' => $labels,
            'values' => $values,
        ];
    }

    /**
     * Get peak sales hours
     */
    public function getPeakSalesHoursData(): array
    {
        $data = $this->reportQuery('peakHours')
            ->selectRaw('HOUR(invoices.created_at) as hour, SUM(total) as sales, COUNT(*) as transactions')
            ->groupBy('hour')
            ->orderByDesc('sales')
            ->limit(10)
            ->get();

        return [
            'labels' => $data->map(fn($d) => $d->hour . ':00')->toArray(),
            'values' => $data->pluck('sales')->toArray(),
        ];
    }

    /**
     * Get sales velocity (daily sales rate)
     */
    public function getSalesVelocityData(): array
    {
        $data = $this->reportQuery('salesVelocity')
            ->selectRaw('DATE(invoices.created_at) as date, SUM(total) as sales, COUNT(*) as transactions')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Calculate velocity (sales per day)
        $labels = [];
        $values = [];
        foreach ($data as $row) {
            $labels[] = $row->date;
            $values[] = (float) $row->sales;
        }

        return [
            'labels' => $labels,
            'values' => $values,
        ];
    }

    /**
     * Get chart data for the analysis page
     */
    public function getChartData(): array
    {
        $salesTrend = $this->getSalesTrendData();
        $revenueCostProfit = $this->getRevenueCostProfitData();
        $salesByCategory = $this->getSalesByCategoryData();
        $hourlySales = $this->getHourlySalesData();
        $salesByDayOfWeek = $this->getSalesByDayOfWeekData();
        $quarterlySales = $this->getQuarterlySalesComparisonData();
        $peakSalesHours = $this->getPeakSalesHoursData();
        $salesVelocity = $this->getSalesVelocityData();

        return [
            [
                'id' => 'salesTrendChart',
                'title' => 'Sales Trend',
                'type' => 'line',
                'data' => $salesTrend,
            ],
            [
                'id' => 'revenueCostProfitChart',
                'title' => 'Revenue, Cost & Profit',
                'type' => 'bar',
                'data' => [
                    'labels' => ['Revenue', 'Cost', 'Profit'],
                    'values' => [
                        $revenueCostProfit['revenue'],
                        $revenueCostProfit['cost'],
                        $revenueCostProfit['profit'],
                    ],
                    'colors' => ['rgb(34, 197, 94)', 'rgb(239, 68, 68)', 'rgb(59, 130, 246)'],
                ],
            ],
            [
                'id' => 'salesByCategoryChart',
                'title' => 'Sales by Category',
                'type' => 'doughnut',
                'data' => $salesByCategory,
            ],
            [
                'id' => 'hourlySalesChart',
                'title' => 'Hourly Sales',
                'type' => 'bar',
                'data' => $hourlySales,
            ],
            [
                'id' => 'salesByDayOfWeekChart',
                'title' => 'Sales by Day of Week',
                'type' => 'bar',
                'data' => $salesByDayOfWeek,
            ],
            [
                'id' => 'quarterlySalesChart',
                'title' => 'Quarterly Sales Comparison',
                'type' => 'bar',
                'data' => $quarterlySales,
            ],
            [
                'id' => 'peakSalesHoursChart',
                'title' => 'Peak Sales Hours',
                'type' => 'bar',
                'data' => $peakSalesHours,
            ],
            [
                'id' => 'salesVelocityChart',
                'title' => 'Sales Velocity',
                'type' => 'line',
                'data' => $salesVelocity,
            ],
        ];
    }

    /**
     * Get KPI summary cards
     */
    public function getKpiData(): array
    {
        $query = $this->reportQuery('kpi');
        $totalRevenue = (float) ($query->sum('total') ?? 0);
        $avgInvoiceValue = (float) ($query->avg('total') ?? 0);

        return [
            'Total Invoices' => (int) $query->count(),
            'Total Revenue' => $totalRevenue,
            'Avg Invoice Value' => $avgInvoiceValue,
            'Branches' => (int) $query->distinct('branch_id')->count('branch_id'),
        ];
    }

    /**
     * Distinct, readable colours for the category doughnut.
     */
    protected function categoryPalette(): array
    {
        return [
            'rgb(59, 130, 246)',
            'rgb(34, 197, 94)',
            'rgb(245, 158, 11)',
            'rgb(239, 68, 68)',
            'rgb(168, 85, 247)',
            'rgb(20, 184, 166)',
            'rgb(236, 72, 153)',
            'rgb(100, 116, 139)',
        ];
    }
}
