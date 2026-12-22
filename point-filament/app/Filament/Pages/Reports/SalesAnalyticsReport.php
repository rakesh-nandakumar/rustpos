<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\People\Employee;
use App\Models\Purchasing\Supplier;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Sales Analytics Report - Flexible sales reporting with multiple grouping options.
 * Can generate Category Wise Sales, Location Wise Sales, Salesmen Wise Sales,
 * Supplier Wise Sales, and Below Cost Sales reports using filters and group-by.
 */
class SalesAnalyticsReport extends ReportPage
{
    protected static ?int $navigationSort = 4;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static ?string $navigationLabel = 'Sales Analytics';

    protected static ?string $slug = 'reports/sales-analytics';

    protected static ?string $title = 'Sales Analytics';

    protected function getGroupBy(): string
    {
        return $this->getTableFilterState('group_by')['value'] ?? 'main_category';
    }

    public static function moduleKey(): string
    {
        return 'reports_sales_analytics';
    }

    public function csvFilename(): string
    {
        return 'sales-analytics-report.csv';
    }

    public function reportDescription(): string
    {
        return 'This report provides flexible sales analytics. Use the filters and group-by options to generate different views: Category Wise Sales, Location Wise Sales, Salesmen Wise Sales, Supplier Wise Sales, and Below Cost Sales reports.';
    }

    public function columns(): array
    {
        $groupBy = $this->getGroupBy();
        $label = match ($groupBy) {
            'department' => 'Department',
            'main_category' => 'Main Category',
            'sub_category' => 'Sub Category',
            'branch' => 'Branch',
            'salesperson' => 'Employee Name',
            'product' => 'Product',
            'date' => 'Date',
            default => 'Group',
        };

        $columns = [
            'group_label' => $label,
            'branch' => 'Branch',
            'invoice_count' => 'Invoice Count',
            'total_sales' => 'Total Sales',
            'total_cost' => 'Total Cost',
        ];

        if ($groupBy === 'product') {
            $columns['sku'] = 'SKU';
            $columns['quantity_sold'] = 'Quantity Sold';
        }

        return $columns;
    }

    public function columnLegend(): array
    {
        return [
            'department' => 'The product department.',
            'category' => 'The product category.',
            'branch' => 'The branch/location.',
            'salesperson' => 'The salesperson/employee.',
            'supplier' => 'The supplier.',
            'product' => 'The product name.',
            'sku' => 'The product SKU.',
            'quantity_sold' => 'Total quantity sold.',
            'invoice_count' => 'Number of invoices.',
            'total_sales' => 'Total sales value.',
            'total_cost' => 'Total cost of goods sold.',
            'gross_profit' => 'Sales minus cost.',
            'profit_margin' => 'Profit as percentage of sales.',
            'date' => 'The sale date.',
        ];
    }

    public function hasDateFilters(): bool
    {
        return true;
    }

    protected function reportQuery(): Builder
    {
        $branchId = $this->branchFilter();
        $groupBy = $this->getGroupBy();
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        // For category and product grouping, we need to join invoice_items and products
        if (in_array($groupBy, ['department', 'main_category', 'sub_category', 'product'])) {
            $query = Invoice::query()
                ->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
                ->join('products', 'invoice_items.product_id', '=', 'products.id')
                ->whereNull('invoices.deleted_at');
        } elseif ($groupBy === 'branch') {
            // For branch grouping, join warehouses to get branch name
            $query = Invoice::query()
                ->join('warehouses', 'invoices.branch_id', '=', 'warehouses.id')
                ->whereNull('invoices.deleted_at');
        } elseif ($groupBy === 'salesperson') {
            // For salesperson grouping, use invoice_employees pivot table
            $query = Invoice::query()
                ->join('invoice_employees', 'invoices.id', '=', 'invoice_employees.invoice_id')
                ->join('employees', 'invoice_employees.employee_id', '=', 'employees.id')
                ->whereNull('invoices.deleted_at');
        } else {
            // For other groupings, just use Invoice
            $query = Invoice::query()
                ->whereNull('invoices.deleted_at');
        }

        // Apply branch filter
        if ($branchId !== null) {
            $query->where('invoices.branch_id', $branchId);
        }

        if ($isTaUser) {
            $query->where('invoices.is_ta_invoice', false);
        }

        // Apply grouping
        return $this->applyGroupBy($query);
    }

    protected function applyGroupBy(Builder $query): Builder
    {
        $groupBy = $this->getGroupBy();

        return match ($groupBy) {
            'department' => $query->join('main_categories', 'products.main_category_id', '=', 'main_categories.id')
                ->join('departments', 'main_categories.department_id', '=', 'departments.id')
                ->selectRaw('
                    departments.name as group_label,
                    COUNT(DISTINCT invoices.id) as invoice_count,
                    SUM(invoice_items.quantity * invoice_items.unit_price) as total_sales,
                    SUM(invoice_items.quantity * invoice_items.unit_price) as total_cost
                ')
                ->groupBy('departments.id', 'departments.name'),
            'main_category' => $query->join('main_categories', 'products.main_category_id', '=', 'main_categories.id')
                ->selectRaw('
                    main_categories.name as group_label,
                    COUNT(DISTINCT invoices.id) as invoice_count,
                    SUM(invoice_items.quantity * invoice_items.unit_price) as total_sales,
                    SUM(invoice_items.quantity * invoice_items.unit_price) as total_cost
                ')
                ->groupBy('main_categories.id', 'main_categories.name'),
            'sub_category' => $query->join('sub_categories', 'products.sub_category_id', '=', 'sub_categories.id')
                ->selectRaw('
                    sub_categories.name as group_label,
                    COUNT(DISTINCT invoices.id) as invoice_count,
                    SUM(invoice_items.quantity * invoice_items.unit_price) as total_sales,
                    SUM(invoice_items.quantity * invoice_items.unit_price) as total_cost
                ')
                ->groupBy('sub_categories.id', 'sub_categories.name'),
            'branch' => $query->selectRaw('
                    warehouses.name as group_label,
                    COUNT(*) as invoice_count,
                    SUM(invoices.net_total) as total_sales,
                    SUM(invoices.net_total) as total_cost
                ')
                ->groupBy('warehouses.id', 'warehouses.name'),
            'salesperson' => $query->selectRaw('
                    CONCAT_WS(" ", employees.first_name, employees.last_name) as group_label,
                    COUNT(DISTINCT invoices.id) as invoice_count,
                    SUM(invoices.net_total) as total_sales,
                    SUM(invoices.net_total) as total_cost
                ')
                ->groupBy('employees.id', 'employees.first_name', 'employees.last_name'),
            'product' => $query->selectRaw('
                    products.name as group_label,
                    products.sku as sku,
                    SUM(invoice_items.quantity) as quantity_sold,
                    SUM(invoice_items.quantity * invoice_items.unit_price) as total_sales,
                    SUM(invoice_items.quantity * invoice_items.unit_price) as total_cost
                ')
                ->groupBy('products.id', 'products.name', 'products.sku'),
            'date' => $query->selectRaw('
                    DATE(created_at) as group_label,
                    COUNT(*) as invoice_count,
                    SUM(net_total) as total_sales,
                    SUM(net_total) as total_cost
                ')
                ->groupBy(DB::raw('DATE(created_at)')),
            default => $query->orderByDesc('created_at'),
        };
    }

    protected function tableFilters(): array
    {
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        $filters = [
            ReportDateRange::filter('invoices.created_at', allowAll: false),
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
                ->options(function (): array {
                    $options = [
                        'department' => 'Department',
                        'main_category' => 'Main Category',
                        'sub_category' => 'Sub Category',
                        'branch' => 'Branch',
                        'product' => 'Product',
                        'date' => 'Date',
                    ];

                    if (Employee::tenantHasEmployees()) {
                        $options = array_merge(
                            array_slice($options, 0, 4, true),
                            ['salesperson' => 'Salesperson'],
                            array_slice($options, 4, null, true),
                        );
                    }

                    return $options;
                })
                ->default('main_category')
                ->query(function ($query, $data) {
                    // No-op query - just to make Filament recognize this as an active filter
                    // The actual grouping logic is in reportQuery()
                    return $query;
                }),
            SelectFilter::make('sale_condition')
                ->label('Sale Condition')
                ->options([
                    'below_cost' => 'Below Cost',
                    'discounted' => 'Discounted',
                ])
                ->query(function ($query, $data) {
                    $saleCondition = $data['value'] ?? null;
                    $groupBy = $this->getGroupBy();

                    if ($saleCondition === 'below_cost') {
                        // Only show items sold below cost (requires invoice_items join)
                        if (! in_array($groupBy, ['department', 'main_category', 'sub_category', 'product'])) {
                            $query = $query->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id');
                        }
                        $query->whereRaw('invoice_items.unit_price < COALESCE(invoice_items.cost_unit_amount, 0)');
                    } elseif ($saleCondition === 'discounted') {
                        // Only show discounted items (requires invoice_items join)
                        if (! in_array($groupBy, ['department', 'main_category', 'sub_category', 'product'])) {
                            $query = $query->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id');
                        }
                        $query->whereNotNull('invoice_items.discount_type')
                            ->where('invoice_items.discount_amount', '>', 0);
                    }

                    return $query;
                }),
        ];

        if ($isTaUser) {
            $filters[] = SelectFilter::make('ta')
                ->label('Archived Invoice')
                ->options([
                    'ta' => 'Archived invoices only',
                    'normal' => 'Normal invoices only',
                ])
                ->query(function ($query, $data) {
                    $taFilter = $data['value'] ?? null;
                    if ($taFilter) {
                        $query = match ($taFilter) {
                            'ta' => $query->where('invoices.is_ta_invoice', true),
                            'normal' => $query->where('invoices.is_ta_invoice', false),
                            default => $query,
                        };
                    }

                    return $query;
                });
        }

        return $filters;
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
                TextColumn::make('group_label')->label(fn () => match ($this->getGroupBy()) {
                    'department' => 'Department',
                    'main_category' => 'Main Category',
                    'sub_category' => 'Sub Category',
                    'branch' => 'Branch',
                    'salesperson' => 'Employee Name',
                    'product' => 'Product',
                    'date' => 'Date',
                    default => 'Group',
                })->searchable(),
                TextColumn::make('branch_name')->label('Branch')
                    ->state(fn (): string => $this->branchFilter() ? Branch::find($this->branchFilter())?->name ?? '—' : 'All branches')
                    ->sortable(),
                TextColumn::make('sku')->label('SKU')->searchable()->visible($groupBy === 'product'),
                TextColumn::make('quantity_sold')->label('Quantity Sold')->numeric()->sortable()->visible($groupBy === 'product'),
                TextColumn::make('invoice_count')->label('Invoice Count')->numeric()->sortable(),
                TextColumn::make('total_sales')->label('Total Sales')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('total_cost')->label('Total Cost')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
            ]);
    }

    public function updatedTableFilters(): void
    {
        // Force full component re-render
        $this->dispatch('$refresh');
    }

    protected function exportRow(Model $record): array
    {
        $groupBy = $this->getGroupBy();

        $row = [
            'group_label' => $record->group_label ?? '—',
            'branch' => $this->branchFilter() ? Branch::find($this->branchFilter())?->name ?? '—' : 'All branches',
            'invoice_count' => (int) ($record->invoice_count ?? 0),
            'total_sales' => round((float) ($record->total_sales ?? 0), 2),
            'total_cost' => round((float) ($record->total_cost ?? 0), 2),
        ];

        if ($groupBy === 'product') {
            $row['sku'] = $record->sku ?? '—';
            $row['quantity_sold'] = (int) ($record->quantity_sold ?? 0);
        }

        return $row;
    }

    public function summary(): array
    {
        $rows = $this->rows();

        $totalSales = array_sum(array_column($rows, 'total_sales'));
        $totalCost = array_sum(array_column($rows, 'total_cost'));
        $totalInvoices = array_sum(array_column($rows, 'invoice_count'));
        $grossProfit = $totalSales - $totalCost;
        $profitMargin = $totalSales > 0 ? ($grossProfit / $totalSales) * 100 : 0;

        return [
            'Total Records' => (string) count($rows),
            'Total Invoices' => (string) $totalInvoices,
            'Total Sales' => app(CurrentContext::class)->currencySymbol().number_format($totalSales, 2),
            'Total Cost' => app(CurrentContext::class)->currencySymbol().number_format($totalCost, 2),
            'Gross Profit' => app(CurrentContext::class)->currencySymbol().number_format($grossProfit, 2),
            'Profit Margin' => number_format($profitMargin, 2).'%',
        ];
    }

    protected function receiptLine(Model $record): array
    {
        $label = $record->group_label ?? '—';
        $value = $this->formatAmount((float) ($record->total_sales ?? 0));

        return ['label' => $label, 'value' => $value];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->rows();
        $totalSales = array_sum(array_column($rows, 'total_sales'));

        return [
            ['label' => 'Total Sales', 'value' => $this->formatAmount($totalSales)],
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
                ->url('/wasana/app/analysis.sales')
                ->color('primary'));
        }

        return $actions;
    }

    protected function hasAnalyticsAccess(): bool
    {
        // Check if user has access to sales analysis
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        // Check user permission for sales analysis
        if (! $user->hasPermissionTo('analysis_sales.access')) {
            return false;
        }

        // Check tenant entitlement for analytics
        $tenant = app(CurrentContext::class)->tenant();
        if (! $tenant) {
            return false;
        }

        // Check if tenant has analytics permission entitlement
        $entitledPermissions = $tenant->entitledPermissionNames();
        $hasAnalyticsEntitlement = in_array('analysis_sales.access', $entitledPermissions);

        return $hasAnalyticsEntitlement;
    }
}
