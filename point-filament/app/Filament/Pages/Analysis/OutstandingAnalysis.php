<?php

namespace App\Filament\Pages\Analysis;

use App\Filament\Support\ReportDateRange;
use App\Models\Concerns\BranchScope;
use App\Models\Customers\Customer;
use App\Models\People\Employee;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OutstandingAnalysis extends AnalysisPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-trending-up';

    protected string $view = 'filament.pages.analysis.outstanding';

    public ?string $agingGroup = 'created';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('view_reports')
                ->label('View Reports')
                ->icon('heroicon-o-document-text')
                ->url('/wasana/app/reports/invoice-operations-audit')
                ->color('gray'),
        ];
    }

    protected static ?string $navigationLabel = 'Outstanding Analysis';

    protected static ?string $slug = 'analysis.outstanding';

    protected static ?string $title = 'Outstanding Analysis';

    protected static ?int $navigationSort = 3;

    public static function moduleKey(): string
    {
        return 'analysis_outstanding';
    }

    public function reportDescription(): string
    {
        return 'Visual analytics for customer outstanding amounts and payment recovery with aging analysis and collection trends.';
    }

    protected function reportQuery(): Builder
    {
        $dateFilter = $this->getTableFilterState('date');
        $startDate = $dateFilter['startDate'] ?? null;
        $endDate = $dateFilter['endDate'] ?? null;

        $branchId = $this->branchFilter();
        $customerId = $this->getTableFilterState('customer')['value'] ?? null;
        $salespersonId = $this->getTableFilterState('salesperson')['value'] ?? null;
        $paymentStatus = $this->getTableFilterState('payment_status')['value'] ?? null;
        $overdueDays = $this->getTableFilterState('overdue_days')['value'] ?? null;

        return Invoice::query()
            ->withoutGlobalScope(BranchScope::class)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->where('created_at', '<=', $endDate))
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->when($salespersonId, fn ($q) => $q->whereHas('employees', fn ($q) => $q->whereIn('employees.id', [$salespersonId])))
            ->when($paymentStatus === 'overdue', fn ($q) => $q->where('balance', '>', 0))
            ->when($overdueDays, fn ($q) => $q->where('balance', '>', 0))
            ->with(['customer', 'branch', 'creator'])
            ->orderByDesc('invoices.created_at');
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('created_at', allowAll: true),
            SelectFilter::make('customer')
                ->label('Customer')
                ->options(Customer::query()->pluck('business_name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('salesperson')
                ->label('Salesperson')
                ->visible(fn (): bool => Employee::tenantHasEmployees())
                ->options(Employee::options())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('payment_status')
                ->label('Payment Status')
                ->options([
                    'all' => 'All',
                    'paid' => 'Paid',
                    'partial' => 'Partial',
                    'overdue' => 'Overdue',
                ])
                ->default('all')
                ->query(fn ($query) => $query),
            SelectFilter::make('overdue_days')
                ->label('Overdue Days')
                ->options([
                    '30' => '0-30 Days',
                    '60' => '31-60 Days',
                    '90' => '61-90 Days',
                    '90_plus' => '90+ Days',
                ])
                ->query(fn ($query) => $query),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->reportQuery())
            ->filters($this->tableFilters())
            ->paginated([10, 25, 50, 100])
            ->columns([
                TextColumn::make('invoice_number')->label('Invoice')->searchable(),
                TextColumn::make('customer.business_name')->label('Customer')->searchable(),
                TextColumn::make('created_at')->label('Date')->dateTime()->sortable(),

                TextColumn::make('total')->label('Total')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('paid_amount')->label('Paid')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('balance')->label('Balance')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('branch.name')->label('Branch')->searchable(),
                TextColumn::make('creator.name')->label('Salesperson')->searchable(),
            ]);
    }

    /**
     * Get total outstanding data
     */
    public function getTotalOutstandingData(): array
    {
        $query = $this->reportQuery();

        $data = $query->selectRaw('
            SUM(balance) as total_outstanding,
            SUM(CASE WHEN balance > 0 THEN balance ELSE 0 END) as total_due,
            SUM(paid_amount) as total_paid,
            COUNT(CASE WHEN balance > 0 THEN 1 END) as outstanding_invoices
        ')->first();

        $totalOutstanding = (float) ($data->total_outstanding ?? 0);
        $totalDue = (float) ($data->total_due ?? 0);
        $totalPaid = (float) ($data->total_paid ?? 0);

        return [
            'total_outstanding' => $totalOutstanding,
            'total_due' => $totalDue,
            'total_paid' => $totalPaid,
            'outstanding_invoices' => (int) ($data->outstanding_invoices ?? 0),
        ];
    }

    /**
     * Get paid vs outstanding data
     */
    public function getPaidVsOutstandingData(): array
    {
        $query = $this->reportQuery();

        $data = $query->reorder()->limit(null)->selectRaw('
            SUM(paid_amount) as paid,
            SUM(balance) as outstanding
        ')->first();

        $paid = (float) ($data->paid ?? 0);
        $outstanding = (float) ($data->outstanding ?? 0);

        return [
            'labels' => ['Paid', 'Outstanding'],
            'values' => [$paid, $outstanding],
        ];
    }

    /**
     * Get outstanding by customer data
     */
    public function getOutstandingByCustomerData(): array
    {
        $query = $this->reportQuery()->where('balance', '>', 0);

        $data = $query->selectRaw('
            customers.business_name as customer,
            SUM(balance) as outstanding
        ')
            ->join('customers', 'invoices.customer_id', '=', 'customers.id')
            ->groupBy('customers.id', 'customers.business_name')
            ->orderByDesc('outstanding')
            ->limit(10)
            ->get();

        $values = $data->pluck('outstanding')->toArray();

        return [
            'labels' => $data->pluck('customer')->toArray(),
            'values' => $values,
        ];
    }

    /**
     * Get outstanding aging data
     */
    public function getOutstandingAgingData(): array
    {
        $query = $this->reportQuery()->where('balance', '>', 0);

        // Use created_at since due_date doesn't exist
        $data = $query->selectRaw("
            CASE
                WHEN created_at <= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN '0-30 Days'
                WHEN created_at <= DATE_SUB(NOW(), INTERVAL 60 DAY) THEN '31-60 Days'
                WHEN created_at <= DATE_SUB(NOW(), INTERVAL 90 DAY) THEN '61-90 Days'
                ELSE '90+ Days'
            END as age_group,
            SUM(balance) as outstanding
        ")
            ->groupBy('age_group')
            ->orderBy('age_group')
            ->get();

        $values = $data->pluck('outstanding')->toArray();

        return [
            'labels' => $data->pluck('age_group')->toArray(),
            'values' => $values,
        ];
    }

    /**
     * Get payment collection trends
     */
    public function getPaymentCollectionTrendsData(): array
    {
        $dateFilter = $this->getTableFilterState('date');
        $startDate = $dateFilter['startDate'] ?? now()->subDays(30)->toDateString();
        $endDate = $dateFilter['endDate'] ?? now()->toDateString();

        $data = Invoice::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('DATE(created_at) as date, SUM(paid_amount) as collected')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $values = $data->pluck('collected')->toArray();

        return [
            'labels' => $data->pluck('date')->toArray(),
            'values' => $values,
        ];
    }

    /**
     * Get monthly outstanding comparison
     */
    public function getMonthlyOutstandingComparisonData(): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        $thisMonth = now()->startOfMonth();
        $lastMonth = now()->subMonth()->startOfMonth();
        $sameMonthLastYear = now()->subYear()->startOfMonth();

        $thisMonthData = Invoice::query()
            ->where('tenant_id', $tenantId)
            ->where('created_at', '>=', $thisMonth)
            ->where('created_at', '<=', now())
            ->sum('balance');

        $lastMonthData = Invoice::query()
            ->where('tenant_id', $tenantId)
            ->where('created_at', '>=', $lastMonth)
            ->where('created_at', '<', $thisMonth)
            ->sum('balance');

        $sameMonthLastYearData = Invoice::query()
            ->where('tenant_id', $tenantId)
            ->where('created_at', '>=', $sameMonthLastYear)
            ->where('created_at', '<', $sameMonthLastYear->copy()->addMonth())
            ->sum('balance');

        return [
            'labels' => ['This Month', 'Last Month', 'Same Month Last Year'],
            'values' => [(float) $thisMonthData, (float) $lastMonthData, (float) $sameMonthLastYearData],
        ];
    }

    /**
     * Get payment timeliness data
     */
    public function getPaymentTimelinessData(): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        $query = Invoice::query()->where('tenant_id', $tenantId);

        $totalInvoices = $query->count();

        if ($totalInvoices == 0) {
            return [
                'labels' => ['No Data'],
                'values' => [1],
            ];
        }

        // For simplicity, classify based on balance status since we don't have due_date
        $paidInFull = (clone $query)->where('balance', '<=', 0)->count();
        $partialPaid = (clone $query)->where('balance', '>', 0)->where('paid_amount', '>', 0)->count();
        $unpaid = (clone $query)->where('balance', '>', 0)->where('paid_amount', '<=', 0)->count();

        // Ensure at least one category has data
        if ($paidInFull == 0 && $partialPaid == 0 && $unpaid == 0) {
            return [
                'labels' => ['No Data'],
                'values' => [1],
            ];
        }

        return [
            'labels' => ['Paid in Full', 'Partial', 'Unpaid'],
            'values' => [$paidInFull, $partialPaid, $unpaid],
        ];
    }

    /**
     * Get top high-value outstanding invoices
     */
    public function getTopHighValueOutstandingData(): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        $data = Invoice::query()
            ->where('tenant_id', $tenantId)
            ->where('balance', '>', 0)
            ->orderByDesc('balance')
            ->limit(10)
            ->get(['invoice_number', 'balance']);

        if ($data->isEmpty()) {
            return [
                'labels' => ['No Data'],
                'values' => [0],
            ];
        }

        $values = $data->pluck('balance')->toArray();

        return [
            'labels' => $data->pluck('invoice_number')->toArray(),
            'values' => $values,
        ];
    }

    public function getChartData(): array
    {
        return [
            [
                'id' => 'paidVsOutstandingChart',
                'title' => 'Paid vs Outstanding',
                'type' => 'doughnut',
                'data' => $this->getPaidVsOutstandingData(),
            ],
            [
                'id' => 'outstandingByCustomerChart',
                'title' => 'Outstanding by Customer',
                'type' => 'bar',
                'data' => $this->getOutstandingByCustomerData(),
            ],
            [
                'id' => 'outstandingAgingChart',
                'title' => 'Outstanding Aging',
                'type' => 'bar',
                'data' => $this->getOutstandingAgingData(),
            ],
            [
                'id' => 'paymentTrendsChart',
                'title' => 'Payment Collection Trends',
                'type' => 'line',
                'data' => $this->getPaymentCollectionTrendsData(),
            ],
            [
                'id' => 'monthlyOutstandingComparisonChart',
                'title' => 'Monthly Outstanding Comparison',
                'type' => 'bar',
                'data' => $this->getMonthlyOutstandingComparisonData(),
            ],
            [
                'id' => 'paymentTimelinessChart',
                'title' => 'Payment Timeliness',
                'type' => 'doughnut',
                'data' => $this->getPaymentTimelinessData(),
            ],
            [
                'id' => 'topHighValueOutstandingChart',
                'title' => 'Top High-Value Outstanding',
                'type' => 'bar',
                'data' => $this->getTopHighValueOutstandingData(),
            ],
        ];
    }

    /**
     * Get KPI summary cards
     */
    public function getKpiData(): array
    {
        $query = $this->reportQuery();

        $totalAmount = (float) ($query->sum('total') ?? 0);
        $totalPaid = (float) ($query->sum('paid_amount') ?? 0);
        $totalBalance = (float) ($query->sum('balance') ?? 0);

        return [
            'Total Invoices' => (int) $query->count(),
            'Total Amount' => $totalAmount,
            'Total Paid' => $totalPaid,
            'Total Balance' => $totalBalance,
            'Overdue Invoices' => (int) $query->where('balance', '>', 0)->count(),
        ];
    }

    /**
     * Check if a chart is filtered
     */
    public function isChartFiltered(string $filter): bool
    {
        if ($filter === 'aging') {
            return $this->agingGroup !== 'created';
        }

        return false;
    }

    /**
     * Reset a chart filter
     */
    public function resetChartFilter(string $filter): void
    {
        if ($filter === 'aging') {
            $this->agingGroup = 'created';
        }
    }
}
