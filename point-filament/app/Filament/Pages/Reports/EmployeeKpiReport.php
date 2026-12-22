<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\People\Employee;
use App\Services\CurrentContext;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

class EmployeeKpiReport extends ReportPage
{
    protected static ?int $navigationSort = 9;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static ?string $navigationLabel = 'Employee Sales & KPI Report';

    protected static ?string $slug = 'reports/employee-kpi';

    protected static ?string $title = 'Employee Sales & KPI Report';

    public static function moduleKey(): string
    {
        return 'reports_employee_kpi';
    }

    public function csvFilename(): string
    {
        return 'employee-sales-kpi-report.csv';
    }

    public function reportDescription(): string
    {
        return 'Employee sales performance and KPI metrics. Shows sales count, sales value, average sale value, and commission points (1 point per sale, divided by contributors). Filter by date range, branch, product, or minimum sales metrics.';
    }

    public function columns(): array
    {
        return [
            'employee_id' => 'Employee ID',
            'name' => 'Employee',
            'sales_count' => 'Sales Count',
            'sales_value' => 'Sales Value',
            'avg_sale_value' => 'Avg Sale Value',
            'points' => 'Sale Points',
        ];
    }

    public function columnLegend(): array
    {
        return [
            'employee_id' => 'The employee ID entered at checkout.',
            'name' => 'The employee who contributed to the sale.',
            'sales_count' => 'The number of sales this employee helped complete.',
            'sales_value' => 'Total value of sales attributed to this employee (invoice value divided by contributors).',
            'avg_sale_value' => 'Average value per sale for this employee.',
            'points' => '1 point per sale, divided by the number of contributors on each sale.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $branchId = $this->branchFilter();
        $bounds = ReportDateRange::bounds($this->getTableFilterState('date') ?? []);

        $query = Employee::query()
            ->leftJoin('invoice_employees', 'invoice_employees.employee_id', '=', 'employees.id')
            ->leftJoin('invoices', function (JoinClause $join) use ($branchId, $bounds): void {
                $join->on('invoices.id', '=', 'invoice_employees.invoice_id')
                    ->on('invoices.tenant_id', '=', 'employees.tenant_id')
                    ->whereNull('invoices.deleted_at');

                if ($bounds !== null) {
                    [$from, $to] = $bounds;
                    if ($from->year > 1) {
                        $join->where('invoices.created_at', '>=', $from);
                    }
                    if ($to->year < 9999) {
                        $join->where('invoices.created_at', '<=', $to);
                    }
                }

                app(CurrentContext::class)->restrictToAccessibleBranches($join, 'invoices.branch_id');
                if ($branchId !== null) {
                    $join->where('invoices.branch_id', $branchId);
                }
            });

        $query->select('employees.id', 'employees.employee_id', 'employees.first_name', 'employees.middle_name', 'employees.last_name')
            ->selectRaw('COUNT(DISTINCT invoices.id) AS sales_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN invoices.id IS NOT NULL THEN invoices.net_total / invoice_employees.contributor_count ELSE 0 END), 0) AS sales_value')
            ->selectRaw('CASE WHEN COUNT(DISTINCT invoices.id) > 0 THEN COALESCE(SUM(CASE WHEN invoices.id IS NOT NULL THEN invoices.net_total / invoice_employees.contributor_count ELSE 0 END), 0) / COUNT(DISTINCT invoices.id) ELSE 0 END AS avg_sale_value')
            ->selectRaw('COALESCE(SUM(CASE WHEN invoices.id IS NOT NULL THEN 1.0 / invoice_employees.contributor_count ELSE 0 END), 0) AS points')
            ->groupBy('employees.id', 'employees.employee_id', 'employees.first_name', 'employees.middle_name', 'employees.last_name');

        return $query;
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('invoices.created_at', allowAll: true),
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
                ->query(fn ($query) => $query),
            SelectFilter::make('employee')
                ->label('Employee')
                ->visible(fn (): bool => Employee::tenantHasEmployees())
                ->options(Employee::options())
                ->searchable()
                ->query(fn ($query) => $query),
            Filter::make('min_sales_count')
                ->label('Minimum Sales Count')
                ->form([
                    TextInput::make('min_count')
                        ->label('Minimum Sales Count')
                        ->numeric()
                        ->minValue(1)
                        ->placeholder('No minimum'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when(isset($data['min_count']) && $data['min_count'] > 0, fn (Builder $q) => $q->having('sales_count', '>=', $data['min_count']))),
            Filter::make('min_sales_value')
                ->label('Minimum Sales Value')
                ->form([
                    TextInput::make('min_value')
                        ->label('Minimum Sales Value')
                        ->numeric()
                        ->minValue(0)
                        ->placeholder('No minimum'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when(isset($data['min_value']) && $data['min_value'] > 0, fn (Builder $q) => $q->having('sales_value', '>=', $data['min_value']))),
            Filter::make('min_points')
                ->label('Minimum Sales Points')
                ->form([
                    TextInput::make('min_points')
                        ->label('Minimum Sales Points')
                        ->numeric()
                        ->minValue(0)
                        ->placeholder('No minimum'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when(isset($data['min_points']) && $data['min_points'] > 0, fn (Builder $q) => $q->having('points', '>=', $data['min_points']))),
        ];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('employee_id')->label('Employee ID')->searchable()->sortable(),
                TextColumn::make('full_name')->label('Employee')->searchable(['first_name', 'middle_name', 'last_name']),
                TextColumn::make('sales_count')->label('Sales Count')->sortable(),
                TextColumn::make('sales_value')->label('Sales Value')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('avg_sale_value')->label('Avg Sale Value')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('points')->label('Sale Points')->numeric(decimalPlaces: 2)->sortable(),
            ])
            ->defaultSort('points', 'desc');
    }

    protected function exportRow(Model $record): array
    {
        return [
            'employee_id' => $record->employee_id,
            'name' => $record->full_name,
            'sales_count' => (int) $record->sales_count,
            'sales_value' => round((float) $record->sales_value, 2),
            'avg_sale_value' => round((float) $record->avg_sale_value, 2),
            'points' => round((float) $record->points, 2),
        ];
    }

    public function summary(): array
    {
        $rows = $this->filteredQuery()->get();
        $ranked = $rows->sortByDesc('points')->values();
        $format = fn ($employees): string => $employees->map(fn (Employee $employee): string => $employee->full_name.' ('.number_format((float) $employee->points, 2).')'
        )->implode(', ') ?: '—';

        return [
            'Total sales' => number_format((int) $rows->sum('sales_count')),
            'Total sales value' => app(CurrentContext::class)->currencySymbol().number_format((float) $rows->sum('sales_value'), 2),
            'Points awarded' => number_format((float) $rows->sum('points'), 2),
            'Contributing employees' => (string) $rows->filter(fn (Employee $employee): bool => (int) $employee->sales_count > 0)->count(),
            'Top performers' => $format($ranked->take(3)),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        return ['label' => $record->employee_id.' '.$record->full_name, 'value' => number_format((float) $record->points, 2).' points'];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->filteredQuery()->get();

        return [
            ['label' => 'Total sales', 'value' => number_format((int) $rows->sum('sales_count'))],
            ['label' => 'Total sales value', 'value' => app(CurrentContext::class)->currencySymbol().number_format((float) $rows->sum('sales_value'), 2)],
            ['label' => 'Total points', 'value' => number_format((float) $rows->sum('points'), 2)],
        ];
    }
}
