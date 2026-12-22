<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Sales\Invoice;
use App\Services\CostTracking;
use App\Services\GrossProfitService;
use App\Support\Quantity;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\View;

class SalesAccumulationReport extends ReportPage
{
    protected static ?int $navigationSort = 15;

    protected static string|\UnitEnum|null $navigationGroup = 'Point of Sale';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?string $navigationLabel = 'Day Book';

    protected static ?string $title = 'Day Book Report';

    protected static ?string $slug = 'reports/sales-accumulation';

    private array $reportCache = [];

    public static function moduleKey(): string
    {
        return 'reports_sales_accumulation';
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
        return 'Daily sales after discounts and returns, excluding VAT, less original product costs. Recorded Expenses / Cash-outs includes recorded expenses and manual till cash-outs; supplier payments are totaled separately. Net Profit / Loss subtracts Recorded Expenses / Cash-outs from Gross Profit / Loss. Pieces Sold converts sold quantities into the respective product base units; returned quantities are not deducted. Includes unpaid invoices; returns are recorded on their return date. Payment methods and outstanding balances reflect the current status of invoices grouped by sale date, not daily cash collections. Pending and voided payments are excluded; returns are not deducted. Split payments count the same sale under each method. Saleable returns reverse cost, while damaged or refund-only returns do not. Missing costs use the original net selling value as an assumed cost and are marked estimated. Product attributes show current values; barcode and name use invoice snapshots where available.';
    }

    private const GROUPINGS = ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'yearly' => 'Yearly'];

    protected function tableFilters(): array
    {
        return array_values(array_filter(array_map(fn ($filter) => match ($filter->getName()) {
            'date' => Filter::make('date')
                ->label('Date Range')
                ->columnSpanFull()
                ->form([
                    Select::make('range')
                        ->label('Range')
                        ->options(self::GROUPINGS)
                        ->default('daily')
                        ->selectablePlaceholder(false)
                        ->live()
                        ->afterStateUpdated(function (Set $set) {
                            $set('custom_date', null);
                            $set('custom_week', null);
                            $set('custom_month', null);
                            $set('custom_year', null);
                        }),

                    DatePicker::make('custom_date')
                        ->label('Date')
                        ->native(false)
                        ->closeOnDateSelection()
                        ->maxDate(today())
                        ->placeholder('All dates')
                        ->live()
                        ->visible(fn (Get $get) => $get('range') === 'daily'),

                    DatePicker::make('custom_week')
                        ->label('Week Date')
                        ->native(false)
                        ->closeOnDateSelection()
                        ->maxDate(today())
                        ->placeholder('All weeks')
                        ->live()
                        ->visible(fn (Get $get) => $get('range') === 'weekly'),

                    Select::make('custom_month')
                        ->label('Month')
                        ->options(function () {
                            $months = [];
                            $currentYear = Carbon::now()->year;
                            $currentMonth = Carbon::now()->month;
                            for ($year = 2026; $year <= $currentYear; $year++) {
                                $maxMonth = ($year === $currentYear) ? $currentMonth : 12;
                                for ($i = 1; $i <= $maxMonth; $i++) {
                                    $months[$year.'-'.$i] = Carbon::create($year, $i, 1)->format('F Y');
                                }
                            }

                            return $months;
                        })
                        ->selectablePlaceholder(false)
                        ->placeholder('All months')
                        ->live()
                        ->visible(fn (Get $get) => $get('range') === 'monthly'),

                    Select::make('custom_year')
                        ->label('Year')
                        ->options(function () {
                            $years = [];
                            for ($i = 2026; $i <= Carbon::now()->year; $i++) {
                                $years[$i] = (string) $i;
                            }

                            return $years;
                        })
                        ->selectablePlaceholder(false)
                        ->placeholder('All years')
                        ->live()
                        ->visible(fn (Get $get) => $get('range') === 'yearly'),

                    Actions::make([
                        Action::make('clearCustomRange')
                            ->label('Clear selection')
                            ->icon(Heroicon::OutlinedXMark)
                            ->button()
                            ->outlined()
                            ->color('danger')
                            ->tooltip('Clears only the selected date/week/month/year. The Range type stays the same.')
                            ->extraAttributes(['class' => 'whitespace-nowrap'])
                            ->visible(fn (Get $get): bool => filled($get('custom_date'))
                                || filled($get('custom_week'))
                                || filled($get('custom_month'))
                                || filled($get('custom_year')))
                            ->action(function (Set $set) {
                                $set('custom_date', null);
                                $set('custom_week', null);
                                $set('custom_month', null);
                                $set('custom_year', null);
                            }),
                    ])->verticalAlignment(VerticalAlignment::End),
                ])
                ->columns(['default' => 1, 'md' => 3, 'xl' => 4])
                ->indicateUsing(function (array $data): ?string {
                    $range = $data['range'] ?? 'daily';
                    $label = 'Range: '.self::GROUPINGS[$range];
                    if ($range === 'daily' && isset($data['custom_date'])) {
                        $date = $data['custom_date'];
                        $label .= ' | Date: '.($date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString());
                    } elseif ($range === 'weekly' && isset($data['custom_week'])) {
                        $date = $data['custom_week'];
                        $weekDate = $date instanceof Carbon ? $date : Carbon::parse($date);
                        $startDate = $weekDate->copy()->startOfWeek();
                        $endDate = $weekDate->copy()->endOfWeek();
                        $label .= ' | Week: '.$startDate->toDateString().' to '.$endDate->toDateString();
                    } elseif ($range === 'monthly' && isset($data['custom_month'])) {
                        $month = $data['custom_month'];
                        $label .= ' | Month: '.Carbon::parse($month.'-01')->format('F Y');
                    } elseif ($range === 'yearly' && isset($data['custom_year'])) {
                        $year = $data['custom_year'];
                        $label .= ' | Year: '.$year;
                    }

                    return $label;
                }),
            'branch' => null,
            default => $filter,
        }, parent::tableFilters())));
    }

    private function grouping(?array $state = null): string
    {
        $range = ($state ?? $this->getTableFilterState('date') ?? [])['range'] ?? null;

        return array_key_exists($range, self::GROUPINGS) ? $range : 'daily';
    }

    public function dateRangeDescription(): string
    {
        $state = $this->getTableFilterState('date') ?? [];
        $grouping = $this->grouping($state);

        if ($grouping === 'daily' && isset($state['custom_date'])) {
            $date = $state['custom_date'];

            return 'Custom date: '.($date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString());
        } elseif ($grouping === 'weekly' && isset($state['custom_week'])) {
            $date = $state['custom_week'];
            $weekDate = $date instanceof Carbon ? $date : Carbon::parse($date);
            $startDate = $weekDate->copy()->startOfWeek();
            $endDate = $weekDate->copy()->endOfWeek();

            return 'Custom week: '.$startDate->toDateString().' to '.$endDate->toDateString();
        } elseif ($grouping === 'monthly' && isset($state['custom_month'])) {
            $month = $state['custom_month'];

            return 'Custom month: '.Carbon::parse($month.'-01')->format('F Y');
        } elseif ($grouping === 'yearly' && isset($state['custom_year'])) {
            $year = $state['custom_year'];

            return 'Custom year: '.$year;
        }

        return self::GROUPINGS[$grouping].' (all dates)';
    }

    public function data(): array
    {
        abort_unless(static::canAccess(), 403);
        $state = $this->getTableFilterState('date') ?? [];
        $grouping = $this->grouping($state);
        $dates = ['range' => ReportDateRange::ALL];

        // Check if custom date/month/year is set in the combined filter (only if not null/empty)
        if (! empty($state['custom_date']) && $grouping === 'daily') {
            $date = $state['custom_date'];
            $customDate = $date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString();
            $dates = ['range' => 'custom', 'from' => $customDate, 'to' => $customDate];
        } elseif (! empty($state['custom_week']) && $grouping === 'weekly') {
            $date = $state['custom_week'];
            $weekDate = $date instanceof Carbon ? $date : Carbon::parse($date);
            $startDate = $weekDate->copy()->startOfWeek();
            $endDate = $weekDate->copy()->endOfWeek();
            $dates = ['range' => 'custom', 'from' => $startDate->toDateString(), 'to' => $endDate->toDateString()];
        } elseif (! empty($state['custom_month']) && $grouping === 'monthly') {
            $month = $state['custom_month'];
            $startDate = Carbon::parse($month.'-01')->startOfMonth();
            $endDate = Carbon::parse($month.'-01')->endOfMonth();
            $dates = ['range' => 'custom', 'from' => $startDate->toDateString(), 'to' => $endDate->toDateString()];
        } elseif (! empty($state['custom_year']) && $grouping === 'yearly') {
            $year = $state['custom_year'];
            $startDate = Carbon::create($year, 1, 1)->startOfYear();
            $endDate = Carbon::create($year, 12, 31)->endOfYear();
            $dates = ['range' => 'custom', 'from' => $startDate->toDateString(), 'to' => $endDate->toDateString()];
        }

        $key = json_encode([$grouping, $dates, $state['custom_month'] ?? null, $state['custom_year'] ?? null]);

        if (! array_key_exists($key, $this->reportCache)) {
            $data = $this->grouped(
                app(GrossProfitService::class)->salesAccumulation($dates),
                $grouping,
            );

            foreach ($data['accumulation_days'] as &$period) {
                $period['supplier_payment_total'] ??= 0.0;
                $period['net_profit'] = round(
                    (float) $period['gross_profit']
                        - (float) $period['expense_total'],
                    2,
                );
            }
            unset($period);

            $data['totals']['net_profit'] = round(array_sum(array_column($data['accumulation_days'], 'net_profit')), 2);
            $this->reportCache[$key] = $data;
        }

        return $this->reportCache[$key];
    }

    /** Rolls the daily accumulation up into weeks (Monday start), months or years. */
    private function grouped(array $data, string $grouping): array
    {
        if ($grouping === 'daily') {
            return $data;
        }

        $periods = [];
        foreach ($data['accumulation_days'] as $date => $day) {
            $moment = Carbon::parse($date);
            $label = match ($grouping) {
                'weekly' => $moment->copy()->startOfWeek()->toDateString().' to '.$moment->copy()->endOfWeek()->toDateString(),
                'monthly' => $moment->format('Y-m'),
                default => $moment->format('Y'),
            };
            $period = &$periods[$label];
            $period ??= ['invoice_count' => 0, 'pieces_sold' => 0.0, 'net_sales' => 0.0, 'cogs' => 0.0, 'gross_profit' => 0.0, 'estimated' => false, 'products' => [], 'expenses' => [], 'expense_total' => 0.0, 'supplier_payment_total' => 0.0, 'payment_methods' => [], 'outstanding' => 0.0, 'cash_outs_accumulated' => []];
            $period['invoice_count'] += $day['invoice_count'];
            $period['pieces_sold'] += $day['pieces_sold'];
            $period['outstanding'] += $day['outstanding'];
            foreach ($day['payment_methods'] as $methodId => $method) {
                $period['payment_methods'][$methodId] ??= ['name' => $method['name'], 'sales' => 0, 'amount' => 0.0];
                $period['payment_methods'][$methodId]['sales'] += $method['sales'];
                $period['payment_methods'][$methodId]['amount'] += $method['amount'];
            }
            foreach (['net_sales', 'cogs', 'gross_profit'] as $metric) {
                $period[$metric] += $day[$metric];
            }
            $period['expense_total'] += $day['expense_total'];
            $period['supplier_payment_total'] += $day['supplier_payment_total'] ?? 0.0;
            array_push($period['expenses'], ...$day['expenses']);
            $period['estimated'] = $period['estimated'] || $day['estimated'];
            // Accumulate cash-outs by note for the period
            foreach ($day['cash_outs_accumulated'] ?? [] as $note => $total) {
                $period['cash_outs_accumulated'][$note] = ($period['cash_outs_accumulated'][$note] ?? 0) + $total;
            }
            foreach ($day['products'] as $product) {
                $productKey = json_encode([$product['product'], $product['barcode'], $product['unit']]);
                if (! isset($period['products'][$productKey])) {
                    $period['products'][$productKey] = $product;

                    continue;
                }
                $period['products'][$productKey]['sold'] += $product['sold'];
                $period['products'][$productKey]['returned'] += $product['returned'];
            }
            unset($period);
        }
        foreach ($periods as &$period) {
            $period['products'] = array_values($period['products']);
        }
        unset($period);
        krsort($periods);
        $data['accumulation_days'] = $periods;

        return $data;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => [['id' => 'sales-accumulation']])
            ->content(fn () => view('filament.pages.reports.sales-accumulation', [
                'days' => $this->data()['accumulation_days'],
                'grouping' => $this->grouping(),
            ]))
            ->filters($this->tableFilters())
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(1)
            ->persistFiltersInSession()
            ->paginated(false)
            ->headerActions([
                Action::make('export_csv')->label('Export CSV')->visible(fn (): bool => $this->canExport())->action(fn () => $this->exportCsv()),
                Action::make('export_json')->label('Export JSON')->visible(fn (): bool => $this->canExport())->action(fn () => $this->exportJson()),
                Action::make('export_pdf')->label('Export PDF')->visible(fn (): bool => $this->canExport())->action(fn () => $this->exportPdf()),
                Action::make('print')->label('Print')->visible(fn (): bool => $this->canExport())->action(fn () => $this->printReceipt()),
            ]);
    }

    public function summary(): array
    {
        $data = $this->data();
        $totals = $data['totals'];

        return [
            'Net Sales' => $this->formatAmount($totals['net_sales']),
            'Total Cost' => $this->formatAmount($totals['cogs']),
            ($totals['estimated'] ? 'Estimated Gross Profit / Loss' : 'Gross Profit / Loss') => $this->formatAmount($totals['gross_profit']),
            'Recorded Expenses / Cash-outs' => $this->formatAmount(array_sum(array_column($data['accumulation_days'], 'expense_total'))),
            'Supplier Payments (excluded from Net Profit / Loss)' => $this->formatAmount(array_sum(array_column($data['accumulation_days'], 'supplier_payment_total'))),
            'Net Profit / Loss' => $this->formatAmount($totals['net_profit']),
            'Invoices' => number_format(array_sum(array_column($data['accumulation_days'], 'invoice_count'))),
        ];
    }

    public function columns(): array
    {
        return [
            'date' => 'Period', 'net_sales' => 'Net Sales', 'cogs' => 'Total Cost',
            'gross_profit' => 'Gross Profit / Loss', 'cost_status' => 'Cost Status',
            'expense_total' => 'Recorded Expenses / Cash-outs', 'supplier_payment_total' => 'Supplier Payments',
            'net_profit' => 'Net Profit / Loss',
            'invoice_count' => 'Invoices', 'pieces_sold' => 'Pieces Sold',
            'products' => 'Products (sold / returned)', 'expenses' => 'Expense details',
            'payment_methods' => 'Payment methods', 'payment_total' => 'Total paid', 'outstanding' => 'Outstanding balance',
        ];
    }

    public function rows(): array
    {
        $rows = [];
        foreach ($this->data()['accumulation_days'] as $date => $day) {
            $products = array_map(fn (array $product): string => $this->productDescription($product), $day['products']);
            $expenses = array_map(fn (array $expense): string => $this->expenseDescription($expense), $day['expenses']);
            $rows[] = [
                'date' => $date, 'net_sales' => $day['net_sales'], 'cogs' => $day['cogs'],
                'gross_profit' => $day['gross_profit'], 'cost_status' => $day['estimated'] ? 'Estimated' : 'Verified',
                'expense_total' => $day['expense_total'], 'supplier_payment_total' => $day['supplier_payment_total'],
                'net_profit' => $day['net_profit'],
                'invoice_count' => $day['invoice_count'], 'pieces_sold' => $day['pieces_sold'],
                'products' => implode('; ', $products), 'expenses' => implode('; ', $expenses),
                'payment_methods' => implode('; ', array_map(fn (array $method): string => $method['name'].': '.$method['sales'].' sales — '.$this->formatAmount($method['amount']), $day['payment_methods'])),
                'payment_total' => round(array_sum(array_column($day['payment_methods'], 'amount')), 2),
                'outstanding' => $day['outstanding'],
            ];
        }

        return $rows;
    }

    public function productDescription(array $product): string
    {
        $details = array_filter([$product['barcode'], $product['attributes'], $product['unit']], fn ($value) => $value !== '');

        return $product['product'].($details ? ' ('.implode(', ', $details).')' : '')
            .' — '.Quantity::format($product['sold'], null).' sold / '.Quantity::format($product['returned'], null).' returned';
    }

    private function expenseDescription(array $expense): string
    {
        return $expense['date'].' | '.$expense['source'].': '.$expense['details']
            .' ('.$expense['reference'].', '.$expense['status'].', '.$expense['method'].', '.$expense['branch'].') — '
            .$this->formatAmount($expense['amount']);
    }

    public function csvFilename(): string
    {
        return 'day-book.csv';
    }

    protected function pdfRows(): array
    {
        $columns = $this->pdfColumns();

        return array_map(fn (array $row): array => array_intersect_key($row, $columns), $this->rows());
    }

    protected function pdfColumns(): array
    {
        return array_diff_key($this->columns(), ['products' => true, 'expenses' => true, 'payment_methods' => true]);
    }

    protected function pdfSections(): array
    {
        $products = [];
        $expenses = [];
        $payments = [];
        $cashOutsAccumulated = [];

        foreach ($this->data()['accumulation_days'] as $period => $day) {
            foreach ($day['payment_methods'] as $method) {
                $payments[] = [
                    'period' => $period,
                    'method' => $method['name'],
                    'sales' => $method['sales'],
                    'amount' => $this->formatAmount($method['amount']),
                ];
            }
            if ($day['payment_methods'] !== []) {
                $payments[] = [
                    'period' => $period,
                    'method' => 'Total paid',
                    'sales' => '—',
                    'amount' => $this->formatAmount(array_sum(array_column($day['payment_methods'], 'amount'))),
                ];
            }
            foreach ($day['products'] as $product) {
                $products[] = [
                    'period' => $period,
                    'product' => $product['product'],
                    'barcode' => $product['barcode'] ?: '—',
                    'attributes' => $product['attributes'] ?: '—',
                    'unit' => $product['unit'] ?: '—',
                    'sold' => Quantity::format($product['sold'], null),
                    'returned' => Quantity::format($product['returned'], null),
                ];
            }

            foreach ($day['expenses'] as $expense) {
                $expenses[] = [
                    'date' => $expense['date'],
                    'period' => $period,
                    'source' => $expense['source'],
                    'details' => $expense['details'] ?: '—',
                    'reference' => $expense['reference'],
                    'status' => $expense['status'],
                    'method' => $expense['method'],
                    'branch' => $expense['branch'],
                    'amount' => $this->formatAmount($expense['amount']),
                ];
            }

            foreach ($day['cash_outs_accumulated'] ?? [] as $note => $total) {
                $cashOutsAccumulated[] = [
                    'period' => $period,
                    'note' => $note,
                    'total' => $this->formatAmount($total),
                ];
            }
        }

        $sections = [];

        // Only include Product Sales and Returns for daily view
        if ($this->grouping() === 'daily') {
            $sections[] = [
                'title' => 'Product Sales and Returns',
                'columns' => [
                    'period' => 'Period', 'product' => 'Product', 'barcode' => 'Barcode',
                    'attributes' => 'Attributes', 'unit' => 'Unit', 'sold' => 'Sold', 'returned' => 'Returned',
                ],
                'rows' => $products,
            ];
        }

        $sections[] = [
            'title' => 'Recorded Expenses and Cash-outs',
            'description' => 'Lists recorded expenses, cleared supplier payments and manual till cash-outs. The summary separates supplier payments from Recorded Expenses / Cash-outs; Net Profit / Loss subtracts only recorded expenses and manual till cash-outs from Gross Profit / Loss.',
            'columns' => [
                'date' => 'Date', 'period' => 'Period', 'source' => 'Source', 'details' => 'Details',
                'reference' => 'Reference', 'status' => 'Status', 'method' => 'Payment Method / Till',
                'branch' => 'Branch', 'amount' => 'Amount',
            ],
            'rows' => $expenses,
        ];

        if ($cashOutsAccumulated !== []) {
            $sections[] = [
                'title' => 'Cash-outs Accumulated by Note',
                'description' => 'Cash-outs grouped by note/description showing the total amount for each note across the selected period.',
                'columns' => ['period' => 'Period', 'note' => 'Note / Details', 'total' => 'Total Amount'],
                'rows' => $cashOutsAccumulated,
            ];
        }

        $sections[] = [
            'title' => 'Payment Methods',
            'description' => 'Current approved payments for invoices grouped by sale date, not daily collections. Amounts can include VAT and non-cash tenders. Pending and voided payments are excluded; returns are not deducted. Split payments count the same sale under each method. Outstanding balances appear in the period table.',
            'columns' => ['period' => 'Sale Period', 'method' => 'Payment Method', 'sales' => 'Sales', 'amount' => 'Amount Paid'],
            'rows' => $payments,
        ];

        return $sections;
    }

    protected function receiptPayload(): array
    {
        $rows = $this->rows();

        return [
            'title' => static::getNavigationLabel(),
            'meta' => 'Period: '.$this->dateRangeDescription(),
            'summary' => $this->summary(),
            'rows' => array_map(fn (array $row): array => [
                'label' => $row['date'].' | '.$row['invoice_count'].' invoices | '
                    .Quantity::format($row['pieces_sold'], null).' pieces sold | '
                    .'Gross profit: '.$this->formatAmount($row['gross_profit']).' | '
                    .$this->formatAmount($row['expense_total']).' recorded expenses / cash-outs | '.$row['products']
                    .' | Supplier payments: '.$this->formatAmount($row['supplier_payment_total'])
                    .($row['expenses'] !== '' ? ' | '.$row['expenses'] : '')
                    .($row['payment_methods'] !== '' ? ' | Payments: '.$row['payment_methods'] : '')
                    .' | Total paid: '.$this->formatAmount($row['payment_total'])
                    .' | Outstanding: '.$this->formatAmount($row['outstanding'])
                    .($row['cash_outs_accumulated'] !== '' ? ' | Cash-outs by note: '.$row['cash_outs_accumulated'] : '')
                    .' | Net profit excludes supplier payments.',
                'value' => $this->formatAmount($row['net_profit']),
            ], array_slice($rows, 0, 25)),
            'recordCount' => count($rows),
            'omittedCount' => max(0, count($rows) - 25),
            'totals' => [],
            'footer' => 'Generated '.now()->format('d M Y, H:i'),
        ];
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
