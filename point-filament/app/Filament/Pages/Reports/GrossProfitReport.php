<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Sales\Invoice;
use App\Services\CostTracking;
use App\Services\GrossProfitService;
use App\Support\Reports\ProfitPresentation;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class GrossProfitReport extends ReportPage
{
    protected static ?int $navigationSort = 14;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Gross Profit';

    protected static ?string $title = 'Gross Profit';

    protected static ?string $slug = 'reports/gross-profit';

    private array $reportCache = [];

    public static function moduleKey(): string
    {
        return 'reports_gross_profit';
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && app(CostTracking::class)->enabled();
    }

    public function canExport(): bool
    {
        return static::canAccess() && parent::canExport();
    }

    public function reportDescription(): string
    {
        return 'Saved sales after discounts, excluding VAT, less the original cost of goods sold. Purchase costs include GRN free quantities and supplier discounts, including allocated bill discounts. Includes unpaid invoices. Saleable returns reverse original revenue and cost; damaged and refund-only returns reverse revenue only. Unknown costs assume the original net selling value for this report only. Estimated / Provisional results include missing costs. Refreshes automatically.';
    }

    public function data(): array
    {
        abort_unless(static::canAccess(), 403);
        $branch = $this->branchFilter();
        $dates = $this->getTableFilterState('date') ?? [];
        $product = $this->getTableFilterState('product')['id'] ?? null;
        $category = $this->getTableFilterState('category')['id'] ?? null;
        $key = json_encode([$dates, $branch, $product, $category]);

        return $this->reportCache[$key] ??= app(GrossProfitService::class)->report(
            $dates, $branch, filled($product) ? (int) $product : null, filled($category) ? (int) $category : null,
        );
    }

    public function table(Table $table): Table
    {
        return $table->records(fn (): array => [['key' => 'profit-statement']])
            ->content(fn () => view('filament.pages.reports.profit-dashboard', ['profit' => $this->presentation(), 'period' => $this->dateRangeDescription()]))
            ->filters($this->tableFilters())->paginated(false)
            ->striped()
            ->columns([
                TextColumn::make('product')->label('Product'),
                TextColumn::make('net_sales')->label('Net Sales')->numeric(2),
                TextColumn::make('verified_cogs')->label('Verified COGS')->numeric(2),
                TextColumn::make('assumed_cogs')->label('Assumed COGS')->numeric(2),
                TextColumn::make('cogs')->label('COGS')->numeric(2),
                TextColumn::make('gross_profit')->label('Gross Profit')->numeric(2),
                TextColumn::make('gross_margin')->label('Gross Margin %')->numeric(2)->placeholder('—'),
                TextColumn::make('status')->label('Cost status')->badge()
                    ->color(fn (string $state): string => $state === 'Verified' ? 'success' : 'warning'),
            ]);
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter(),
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
            Filter::make('product')->schema([
                Select::make('id')->label('Product')->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Product::where('name', 'like', '%'.$search.'%')->limit(50)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Product::find($value)?->name),
            ]),
            Filter::make('category')->schema([
                Select::make('id')->label('Category')->searchable()->options(fn (): array => MainCategory::pluck('name', 'id')->all()),
            ]),
        ];
    }

    public function summary(): array
    {
        $total = $this->data()['totals'];

        return [
            'Net Sales' => $this->formatAmount($total['net_sales']),
            'Verified COGS' => $this->formatAmount($total['verified_cogs']),
            'Assumed COGS' => $this->formatAmount($total['assumed_cogs']),
            'COGS' => $this->formatAmount($total['cogs']),
            ($total['estimated'] ? 'Estimated Gross Profit' : 'Gross Profit') => $this->formatAmount($total['gross_profit']),
            'Gross Margin %' => $total['gross_margin'] === null ? '—' : number_format($total['gross_margin'], 2).'%',
            'Cost status' => $total['estimated'] ? 'Estimated / Provisional' : 'Verified',
        ];
    }

    public function presentation(): array
    {
        $data = $this->data();

        return ProfitPresentation::make($data);
    }

    public function rows(): array
    {
        return array_map(fn (array $row): array => array_intersect_key($row, $this->columns()), array_values($this->data()['products']));
    }

    public function columns(): array
    {
        return ['product' => 'Product', 'net_sales' => 'Net Sales', 'verified_cogs' => 'Verified COGS', 'assumed_cogs' => 'Assumed COGS',
            'cogs' => 'COGS', 'gross_profit' => 'Gross Profit', 'gross_margin' => 'Gross Margin %', 'status' => 'Cost status'];
    }

    protected function pdfRows(): array
    {
        return array_slice($this->rows(), 0, 5000);
    }

    public function csvFilename(): string
    {
        return 'gross-profit.csv';
    }

    protected function reportQuery(): Builder
    {
        return Invoice::query();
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
