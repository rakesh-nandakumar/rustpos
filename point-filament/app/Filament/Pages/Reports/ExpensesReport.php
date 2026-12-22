<?php

namespace App\Filament\Pages\Reports;

/** Accrual expenses, including dated reversals, from posted journal lines. */
// Commented out as requested
/*
class ExpensesReport extends ReportPage
{
    protected static ?int $navigationSort = 20;
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static ?string $navigationLabel = 'Expenses Report';

    protected static ?string $slug = 'reports/expenses';

    protected static ?string $title = 'Expenses Report';

    public static function moduleKey(): string
    {
        return 'reports_expenses';
    }

    public function reportDescription(): string
    {
        return 'Recorded expenses by incurred date, including unpaid entries. Recurring templates are excluded. Add or edit entries from Expenses.';
    }

    public function columnLegend(): array
    {
        return [];
    }

    protected function reportQuery(): Builder
    {
        $branch = $this->branchFilter();

        return Expense::query()->where('is_template', false)->with(['category', 'branch'])
            ->when($branch !== null, fn ($q) => $q->where('branch_id', $branch));
    }

    protected function tableFilters(): array
    {
        return [ReportDateRange::filter('expense_date')];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)->columns([
            TextColumn::make('expense_date')->label('Date')->date()->sortable(),
            TextColumn::make('category.name')->label('Category')->searchable(),
            TextColumn::make('branch.name')->label('Branch'),
            TextColumn::make('amount')->numeric(2)->sortable(),
            TextColumn::make('payment_status')->label('Payment status')->badge(),
            TextColumn::make('reference')->searchable(),
        ]);
    }

    public function columns(): array
    {
        return ['date' => 'Expense Date', 'category' => 'Category', 'branch' => 'Branch', 'amount' => 'Amount', 'payment_status' => 'Payment Status', 'reference' => 'Reference'];
    }

    protected function exportRow(Model $record): array
    {
        return ['date' => $record->expense_date->toDateString(), 'category' => $record->category?->name,
            'branch' => $record->branch?->name, 'amount' => $record->amount, 'payment_status' => $record->payment_status, 'reference' => $record->reference];
    }

    public function summary(): array
    {
        $query = $this->filteredQuery();

        return ['Recorded Expenses' => $this->formatAmount((clone $query)->sum('amount')),
            'Unpaid' => $this->formatAmount((clone $query)->where('payment_status', 'unpaid')->sum('amount'))];
    }

    public function csvFilename(): string
    {
        return 'expenses.csv';
    }

    protected function receiptLine(Model $record): array
    {
        return ['label' => $record->category?->name ?? 'Expense', 'value' => $this->formatAmount($record->amount)];
    }
}
*/
