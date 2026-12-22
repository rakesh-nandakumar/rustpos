<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TillFilter;
use App\Models\Branch;
use App\Models\Customers\Customer;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Sales\Transaction;
use App\Services\CurrentContext;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Ported from ReportController::payments(), including its cheque-overdue rule
 * (a cheque dated in the past whose status is not cleared/settled). Same date
 * window (now the shared date-range preset), same summary figures and CSV
 * columns; rows come from a native Filament table instead of a 500-row array.
 */
class PaymentsReport extends ReportPage
{
    protected static ?int $navigationSort = 3;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Payment Collections';

    protected static ?string $slug = 'reports/payments';

    protected static ?string $title = 'Payment Collections';

    public static function moduleKey(): string
    {
        return 'reports_payments';
    }

    public function csvFilename(): string
    {
        return 'payments-report.csv';
    }

    public function columns(): array
    {
        $columns = [
            'date' => 'Date',
            'reference' => 'Reference',
            'customer' => 'Customer',
            'method' => 'Method',
            'amount' => 'Amount',
            'status' => 'Status',
        ];

        if ($this->chequeMethodSelected()) {
            $columns['cheque_number'] = 'Cheque #';
            $columns['cheque_date'] = 'Cheque Date';
        }

        return $columns;
    }

    public function reportDescription(): string
    {
        return 'This report shows every payment received in the period you choose — who paid, how much, and by which method. The summary cards show the total collected, how many cheques are still waiting to clear, and how many cheques are overdue with their combined value. Use the date range at the top to narrow it down.';
    }

    public function columnLegend(): array
    {
        return [
            'date' => 'The day the payment was received.',
            'reference' => 'The payment reference number.',
            'customer' => 'The customer who made the payment.',
            'method' => 'How the payment was made, for example cash, card or bank transfer.',
            'amount' => 'The amount received.',
            'status' => 'Where the payment stands, for example completed, held or cleared. A cheque dated in the past that is not cleared or settled is treated as overdue.',
            'cheque_number' => 'The cheque number, when the payment was made by cheque.',
            'cheque_date' => 'The date printed on the cheque.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $filterState = $this->getTableFilterState('payment_method') ?? [];
        $paymentMethodId = $filterState['value'] ?? null;

        $filterState = $this->getTableFilterState('payment_status') ?? [];
        $paymentStatus = $filterState['value'] ?? null;

        $filterState = $this->getTableFilterState('customer') ?? [];
        $customerId = $filterState['value'] ?? null;

        $filterState = $this->getTableFilterState('amount_min') ?? [];
        $minAmount = $filterState['value'] ?? null;

        $filterState = $this->getTableFilterState('amount_max') ?? [];
        $maxAmount = $filterState['value'] ?? null;

        return Transaction::query()
            ->when($this->branchFilter(), fn ($q, $branchId) => $q->where('branch_id', $branchId))
            ->when($paymentMethodId, fn ($q) => $q->where('payment_method_id', $paymentMethodId))
            ->when($paymentStatus, fn ($q) => $q->where('status_id', $paymentStatus))
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->when($minAmount, fn ($q) => $q->where('amount', '>=', $minAmount))
            ->when($maxAmount, fn ($q) => $q->where('amount', '<=', $maxAmount))
            ->with(['customer:id,business_name', 'status:id,code,name', 'paymentMethod:id,name'])
            ->orderByDesc('created_at');
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('created_at')->label('Date')->date()->sortable(),
                TextColumn::make('transaction_number')->label('Reference')
                    ->state(fn (Transaction $record): string => $record->transaction_number ?? (string) $record->id)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->where('transaction_number', 'like', "%{$search}%"))
                    ->sortable(),
                TextColumn::make('customer.business_name')->label('Customer')->placeholder('—')->searchable(),
                TextColumn::make('paymentMethod.name')->label('Method')->placeholder('—'),
                TextColumn::make('amount')->label('Amount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('paymentStatus.code')->label('Status')
                    ->badge()
                    ->color(fn (string $state): ?string => StatusLookup::colorOf(Status::CTX_TRANSACTION, $state))
                    ->formatStateUsing(fn (string $state): string => StatusLookup::nameOf(Status::CTX_TRANSACTION, $state)),
                TextColumn::make('cheque_number')
                    ->label('Cheque #')
                    ->placeholder('—')
                    ->searchable()
                    ->visible(fn (): bool => $this->chequeMethodSelected()),
                TextColumn::make('cheque_date')
                    ->label('Cheque Date')
                    ->date()
                    ->placeholder('—')
                    ->visible(fn (): bool => $this->chequeMethodSelected()),
            ])
            ->recordActions([$this->transactionViewAction()]);
    }

    protected function transactionViewAction(): Action
    {
        return Action::make('view')
            ->label('View')
            ->icon('heroicon-m-eye')
            ->color('gray')
            ->schema([
                Section::make()->columns(4)->schema([
                    TextEntry::make('transaction_number')->label('Reference')
                        ->state(fn (Transaction $record): string => $record->transaction_number ?? (string) $record->id),
                    TextEntry::make('created_at')->label('Date')->dateTime(),
                    TextEntry::make('customer.business_name')->label('Customer')->placeholder('—'),
                    TextEntry::make('paymentMethod.name')->label('Method')->placeholder('—'),
                    TextEntry::make('amount')->label('Amount')
                        ->money(fn (): string => app(CurrentContext::class)->currencyCode()),
                    TextEntry::make('paymentStatus.name')->label('Status')->badge()
                        ->color(fn (Transaction $record): ?string => StatusLookup::colorOf(Status::CTX_TRANSACTION, (string) ($record->paymentStatus?->code ?? ''))),
                    TextEntry::make('taken_on')->label('Taken on')->dateTime()->placeholder('—'),
                    TextEntry::make('reference')->label('Reference note')->placeholder('—'),
                    TextEntry::make('note')->label('Note')->placeholder('—')->columnSpanFull(),
                ]),

                Section::make('Cheque')
                    ->visible(fn (Transaction $record): bool => filled($record->cheque_number))
                    ->columns(4)
                    ->schema([
                        TextEntry::make('cheque_number')->label('Cheque #'),
                        TextEntry::make('cheque_bank')->label('Bank')->placeholder('—'),
                        TextEntry::make('cheque_branch_code')->label('Branch code')->placeholder('—'),
                        TextEntry::make('cheque_date')->label('Cheque date')->date(),
                    ]),
            ]);
    }

    protected function exportRow(Model $record): array
    {
        $t = $record;

        $row = [
            'date' => $t->created_at->toDateString(),
            'reference' => $t->transaction_number ?? $t->id,
            'customer' => $t->customer?->business_name ?? '—',
            'method' => $t->paymentMethod?->name ?? '—',
            'amount' => (float) $t->amount,
            'status' => $t->paymentStatus?->code ?? '',
        ];

        if ($this->chequeMethodSelected()) {
            $row['cheque_number'] = $t->cheque_number;
            $row['cheque_date'] = $t->cheque_date;
        }

        return $row;
    }

    private function chequeMethodSelected(): bool
    {
        $paymentMethodId = $this->getTableFilterState('payment_method')['value'] ?? null;

        if (blank($paymentMethodId)) {
            return false;
        }

        return PaymentMethod::query()
            ->whereKey((int) $paymentMethodId)
            ->where('code', PaymentMethod::CHEQUE)
            ->exists();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function overdueCheques(): array
    {
        return $this->filteredQuery()
            ->get()
            ->filter(fn (Transaction $t): bool => $t->cheque_date
                && now()->isAfter($t->cheque_date)
                && ! in_array($t->paymentStatus?->code ?? '', ['cleared', 'settled']))
            ->all();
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
                ->query(fn ($query) => $query),
            TillFilter::make(TillFilter::payments(...)),
            SelectFilter::make('payment_method')
                ->label('Payment Method')
                ->options(PaymentMethod::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('payment_status')
                ->label('Transaction Status')
                ->options(Status::query()->where('context', Status::CTX_TRANSACTION)->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('customer')
                ->label('Customer')
                ->options(Customer::query()->pluck('business_name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            Filter::make('amount_min')
                ->label('Min Amount')
                ->form([
                    TextInput::make('value')
                        ->label('Min Amount')
                        ->numeric()
                        ->placeholder('0.00'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('amount_max')
                ->label('Max Amount')
                ->form([
                    TextInput::make('value')
                        ->label('Max Amount')
                        ->numeric()
                        ->placeholder('0.00'),
                ])
                ->query(fn ($query) => $query),
        ];
    }

    public function summary(): array
    {
        $records = $this->filteredQuery()->get();

        $total = (float) $records->sum('amount');
        $pendingCheques = $records->filter(fn (Transaction $t): bool => $t->cheque_number
            && ! in_array($t->paymentStatus?->code ?? '', ['cleared', 'settled']));
        $overdue = $this->overdueCheques();
        $overdueAmount = array_sum(array_map(
            fn (Transaction $t): float => (float) $t->amount,
            $overdue,
        ));

        return [
            'Total collected' => 'Rs. '.number_format($total, 2),
            'Pending cheques' => (string) $pendingCheques->count(),
            'Overdue cheques' => (string) count($overdue),
            'Overdue amount' => 'Rs. '.number_format($overdueAmount, 2),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        $t = $record;

        return [
            'label' => $t->created_at->format('d/m/y').' '.($t->transaction_number ?? $t->id).' — '.($t->customer?->business_name ?? '—'),
            'value' => $this->formatAmount($t->amount),
        ];
    }

    protected function receiptTotals(): array
    {
        return [
            ['label' => 'Total collected', 'value' => $this->formatAmount($this->filteredQuery()->sum('amount'))],
        ];
    }
}
