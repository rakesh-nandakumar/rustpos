<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Filament\Support\TillFilter;
use App\Models\Branch;
use App\Models\Sales\Transaction;
use App\Services\CurrentContext;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Payment Method Report - Shows sales aggregated by payment method.
 * Displays each payment method with total amount, count, and average transaction value.
 */
class PaymentMethodReport extends ReportPage
{
    protected static ?int $navigationSort = 10;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static ?string $navigationLabel = 'Payment Method Report';

    protected static ?string $slug = 'reports/payment-method-report';

    protected static ?string $title = 'Payment Method Report';

    public static function moduleKey(): string
    {
        return 'reports_payment_method';
    }

    public function csvFilename(): string
    {
        return 'credit-card-wise-sales-report.csv';
    }

    public function reportDescription(): string
    {
        return 'This report shows sales aggregated by payment method. It displays each payment method with the total amount collected, number of transactions, and average transaction value.';
    }

    public function columns(): array
    {
        return [
            'payment_method' => 'Payment Method',
            'transaction_count' => 'Transaction Count',
            'total_amount' => 'Total Amount',
            'average_amount' => 'Average Amount',
        ];
    }

    public function columnLegend(): array
    {
        return [
            'payment_method' => 'The payment method used (e.g., Cash, Credit Card, Bank Transfer).',
            'transaction_count' => 'The number of transactions made with this payment method.',
            'total_amount' => 'The total amount collected via this payment method.',
            'average_amount' => 'The average transaction amount for this payment method.',
        ];
    }

    public function hasDateFilters(): bool
    {
        return true;
    }

    protected function reportQuery(): Builder
    {
        return Transaction::query()
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'transactions.payment_method_id')
            ->select('payment_methods.id', 'payment_methods.name as payment_method')
            ->selectRaw('COUNT(transactions.id) AS transaction_count')
            ->selectRaw('COALESCE(SUM(transactions.amount), 0) AS total_amount')
            ->selectRaw('CASE WHEN COUNT(transactions.id) > 0 THEN COALESCE(SUM(transactions.amount), 0) / COUNT(transactions.id) ELSE 0 END AS average_amount')
            ->groupBy('payment_methods.id', 'payment_methods.name')
            ->orderByDesc('total_amount');
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('transactions.taken_on', allowAll: true),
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
                ->query(fn (Builder $query): Builder => $query),
            TillFilter::make(TillFilter::payments(...)),
        ];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('payment_method')->label('Payment Method')->searchable()->sortable(),
                TextColumn::make('transaction_count')->label('Transaction Count')->numeric()->sortable(),
                TextColumn::make('total_amount')->label('Total Amount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('average_amount')->label('Average Amount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
            ])
            ->defaultSort('total_amount', 'desc')
            ->persistFiltersInSession()
            ->persistSearchInSession();
    }

    protected function exportRow(Model $record): array
    {
        return [
            'payment_method' => $record->payment_method ?? 'Unknown',
            'transaction_count' => (int) $record->transaction_count,
            'total_amount' => round((float) $record->total_amount, 2),
            'average_amount' => round((float) $record->average_amount, 2),
        ];
    }

    public function summary(): array
    {
        $rows = $this->filteredQuery()->get();
        $totalAmount = (float) $rows->sum('total_amount');

        return [
            'Total transactions' => number_format((int) $rows->sum('transaction_count')),
            'Total amount' => app(CurrentContext::class)->currencySymbol().number_format($totalAmount, 2),
            'Payment methods' => (string) $rows->count(),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        return [
            'label' => $record->payment_method ?? 'Unknown',
            'value' => app(CurrentContext::class)->currencySymbol().number_format((float) $record->total_amount, 2),
        ];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->filteredQuery()->get();

        return [
            ['label' => 'Total transactions', 'value' => (string) $rows->sum('transaction_count')],
            ['label' => 'Total amount', 'value' => $this->formatAmount($rows->sum('total_amount'))],
            ['label' => 'Payment methods', 'value' => (string) $rows->count()],
        ];
    }
}
