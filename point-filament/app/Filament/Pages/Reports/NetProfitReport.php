<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportMonthRange;
use App\Models\Branch;
use App\Models\Finance\Expense;
use App\Services\CostTracking;
use App\Services\NetProfitService;
use App\Support\Reports\ProfitPresentation;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class NetProfitReport extends ReportPage
{
    protected static ?int $navigationSort = 15;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?string $navigationLabel = 'Net Profit';

    protected static ?string $title = 'Net Profit';

    protected static ?string $slug = 'reports/net-profit';

    private array $reportCache = [];

    public static function moduleKey(): string
    {
        return 'reports_net_profit';
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && app(CostTracking::class)->enabled();
    }

    public function canExport(): bool
    {
        return static::canAccess() && parent::canExport();
    }

    public function hasDateFilters(): bool
    {
        return false;
    }

    public function dateRangeDescription(): string
    {
        return ReportMonthRange::describe($this->getTableFilterState('period') ?? []);
    }

    public function reportDescription(): string
    {
        return 'Gross Profit plus other earned income, less recorded expenses and income tax. GRN supplier discounts are included in the cost of goods sold through Gross Profit as goods are sold. Income and expenses follow their incurred or earned date, including unpaid and pending entries. Net Profit Margin is Net Profit divided by Net Sales. Refreshes automatically.';
    }

    public function data(): array
    {
        abort_unless(static::canAccess(), 403);
        $period = $this->getTableFilterState('period') ?? [];
        $branch = $this->branchFilter();
        $key = json_encode([$period, $branch]);

        return $this->reportCache[$key] ??= app(NetProfitService::class)->report($period, $branch);
    }

    public function table(Table $table): Table
    {
        return $table->records(fn (): array => [['key' => 'profit-statement']])->paginated(false)->striped()
            ->content(fn () => view('filament.pages.reports.profit-dashboard', ['profit' => $this->presentation(), 'period' => $this->dateRangeDescription()]))
            ->filters([
                ReportMonthRange::filter(),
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
            ])
            ->columns([TextColumn::make('line')->label('Breakdown'), TextColumn::make('amount')->numeric(2),
                TextColumn::make('status')->label('Cost status')->badge()->color(fn (string $state): string => $state === 'Verified' ? 'success' : 'warning')]);
    }

    public function summary(): array
    {
        $total = $this->data()['totals'];

        return [
            'Net Sales' => $this->formatAmount($total['net_sales']), 'COGS' => $this->formatAmount($total['cogs']),
            'Gross Profit' => $this->formatAmount($total['gross_profit']), 'Other Income' => $this->formatAmount($total['other_income']),
            'Operating Expenses' => $this->formatAmount($total['operating_expenses']),
            'Non-operating / Finance Expenses' => $this->formatAmount($total['non_operating_expenses'] + $total['finance_costs']),
            'Income Tax' => $this->formatAmount($total['income_tax']),
            ($total['estimated'] ? 'Estimated Net Profit' : 'Net Profit') => $this->formatAmount($total['net_profit']),
            'Net Profit Margin %' => $total['net_margin'] === null ? '—' : number_format($total['net_margin'], 2).'%',
        ];
    }

    public function presentation(): array
    {
        $data = $this->data();

        return ProfitPresentation::make($data, net: true);
    }

    public function rows(): array
    {
        return $this->data()['rows'];
    }

    public function columns(): array
    {
        return ['line' => 'Breakdown', 'amount' => 'Amount', 'status' => 'Cost status'];
    }

    protected function pdfRows(): array
    {
        return array_slice($this->rows(), 0, 5000);
    }

    public function csvFilename(): string
    {
        return 'net-profit.csv';
    }

    protected function reportQuery(): Builder
    {
        return Expense::query();
    }

    protected function exportRow(Model $record): array
    {
        return [];
    }

    protected function receiptLine(Model $record): array
    {
        return [];
    }
}
