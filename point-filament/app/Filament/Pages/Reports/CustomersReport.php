<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Resources\CustomerResource\Pages\ViewCustomer;
use App\Filament\Support\Perm;
use App\Filament\Support\ReportDateRange;
use App\Filament\Support\StatusLookup;
use App\Models\Branch;
use App\Models\Concerns\BranchScope;
use App\Models\Customers\Customer;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\People\Employee;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Comprehensive Customer Report - Shows customer-level and invoice-level data.
 * Customer View: Lifetime customer figures with option to filter by date range.
 * Invoice/Payment View: Invoice-level payment tracking with detailed filters.
 */
class CustomersReport extends ReportPage
{
    protected static ?int $navigationSort = 8;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $navigationLabel = 'Customer Report';

    protected static ?string $slug = 'reports/customers';

    protected static ?string $title = 'Customer Report';

    public string $viewMode = 'customer'; // 'customer' or 'invoice'

    public function getToggleViewLabel(): string
    {
        return $this->viewMode === 'customer' ? 'Switch to Invoice/Payment View' : 'Switch to Customer View';
    }

    public function getToggleViewIcon(): string
    {
        return $this->viewMode === 'customer' ? 'heroicon-o-receipt-percent' : 'heroicon-o-users';
    }

    public static function moduleKey(): string
    {
        return 'reports_customers';
    }

    public function csvFilename(): string
    {
        return $this->viewMode === 'customer' ? 'customers-report.csv' : 'customer-payments-report.csv';
    }

    public function hasDateFilters(): bool
    {
        return true;
    }

    public function columns(): array
    {
        if ($this->viewMode === 'customer') {
            return [
                'name' => 'Name',
                'phone' => 'Phone',
                'email' => 'Email',
                'credit_balance' => 'Credit Balance',
                'total_purchases' => 'Total Purchases',
                'total_paid' => 'Total Paid',
                'total_due' => 'Total Due',
                'last_transaction_date' => 'Last Transaction',
                'invoice_count' => 'Invoice Count',
            ];
        }

        // Invoice/Payment view columns
        return [
            'date' => 'Date',
            'customer' => 'Customer',
            'branch' => 'Branch',
            'invoice_number' => 'Invoice #',
            'subtotal' => 'Subtotal',
            'discount' => 'Discount',
            'vat' => 'VAT',
            'total' => 'Total',
            'paid' => 'Paid',
            'balance' => 'Balance',
            'payment_status' => 'Payment Status',
            'payment_method' => 'Payment Method',
            'collected_by' => 'Collected By',
        ];
    }

    public function reportDescription(): string
    {
        return $this->viewMode === 'customer'
            ? 'This report lists every active customer with their lifetime figures: everything they have bought, everything they have paid, what they still owe, and the date of their most recent payment. Use the date range to filter invoices for the selected period.'
            : 'This report tracks customer payments including invoice-level payment details. View payment details by customer, branch, payment method, and collector.';
    }

    public function columnLegend(): array
    {
        if ($this->viewMode === 'customer') {
            return [
                'name' => 'The customer\'s business name.',
                'phone' => 'The customer\'s phone number, if one is on file.',
                'email' => 'The customer\'s email address, if one is on file.',
                'credit_balance' => 'The balance of the customer\'s credit account.',
                'total_purchases' => 'The total value of everything the customer has ever bought, across all invoices.',
                'total_paid' => 'The total amount the customer has ever paid.',
                'total_due' => 'Everything the customer still owes on their invoices, added together.',
                'last_transaction_date' => 'The date of the customer\'s most recent payment.',
                'invoice_count' => 'The number of invoices for this customer.',
            ];
        }

        return [
            'date' => 'The date the invoice was created.',
            'customer' => 'The customer who made the purchase.',
            'branch' => 'The branch where the invoice was created.',
            'invoice_number' => 'The invoice number.',
            'subtotal' => 'The amount before discount and VAT.',
            'discount' => 'The discount applied to the invoice.',
            'vat' => 'The VAT/tax amount charged.',
            'total' => 'The final invoice total.',
            'paid' => 'The amount paid on the invoice.',
            'balance' => 'The amount still owed.',
            'payment_status' => 'The payment status (Paid, Part-paid, Unpaid).',
            'payment_method' => 'The method of payment.',
            'collected_by' => 'The employee who processed the payment.',
        ];
    }

    protected function reportQuery(): Builder
    {
        if ($this->viewMode === 'customer') {
            $bounds = ReportDateRange::bounds($this->getTableFilterState('date') ?? []);
            $tenantId = app(CurrentContext::class)->tenantId();

            $creditBalanceRange = $this->getTableFilterState('credit_balance_range')['value'] ?? null;
            $hasTransactions = $this->getTableFilterState('has_transactions')['value'] ?? null;

            $query = Customer::query()
                ->where('is_active', true)
                ->withSum('invoices as total_purchases', 'net_total')
                ->withSum('invoices as total_due', 'balance')
                ->withCount('invoices as invoice_count')
                ->withSum('transactions as total_paid', 'amount')
                ->withMax('transactions as last_transaction_date', 'taken_on')
                ->with('creditBalance:customer_id,balance')
                ->orderBy('business_name');

            // Apply credit balance filter
            if ($creditBalanceRange) {
                $query->whereHas('creditBalance', fn ($q) => match ($creditBalanceRange) {
                    'positive' => $q->where('balance', '>', 0),
                    'zero' => $q->where('balance', 0),
                    'negative' => $q->where('balance', '<', 0),
                    default => $q,
                });
            }

            // Apply has transactions filter
            if ($hasTransactions) {
                match ($hasTransactions) {
                    'yes' => $query->whereHas('invoices'),
                    'no' => $query->whereDoesntHave('invoices'),
                    default => null,
                };
            }

            // Apply date range to invoices if specified
            if ($bounds !== null) {
                [$from, $to] = $bounds;
                if ($from->year > 1 || $to->year < 9999) {
                    $query->whereHas('invoices', function ($q) use ($from, $to) {
                        if ($from->year > 1) {
                            $q->where('created_at', '>=', $from);
                        }
                        if ($to->year < 9999) {
                            $q->where('created_at', '<=', $to);
                        }
                    });
                }
            }

            return $query;
        }

        // Invoice/Payment view query
        $reportType = $this->getTableFilterState('report_type')['value'] ?? null;
        $dateFilter = $this->getTableFilterState('date');
        $startDate = $dateFilter['startDate'] ?? null;
        $endDate = $dateFilter['endDate'] ?? null;
        $customerId = $this->getTableFilterState('customer')['value'] ?? null;
        $paymentMethodId = $this->getTableFilterState('payment_method')['value'] ?? null;
        $collectedByFilter = $this->getTableFilterState('collected_by');
        $collectedByIds = null;
        if (isset($collectedByFilter['value']) && is_array($collectedByFilter['value'])) {
            $collectedByIds = [];
            foreach ($collectedByFilter['value'] as $item) {
                if (is_array($item)) {
                    $collectedByIds = array_merge($collectedByIds, $item);
                } else {
                    $collectedByIds[] = $item;
                }
            }
            $collectedByIds = ! empty($collectedByIds) ? $collectedByIds : null;
        }
        $paymentStatus = $this->getTableFilterState('payment_status')['value'] ?? null;
        $invoiceNumberFilter = $this->getTableFilterState('invoice_number');
        $invoiceAmountMin = $this->getTableFilterState('invoice_amount_min')['value'] ?? null;
        $invoiceAmountMax = $this->getTableFilterState('invoice_amount_max')['value'] ?? null;

        $query = Invoice::query()
            ->withoutGlobalScope(BranchScope::class)
            ->with(['customer:id,business_name', 'branch:id,name', 'paymentStatus:id,code,name'])
            ->when($reportType === 'daily', fn ($q) => $q->whereDate('created_at', today()))
            ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->where('created_at', '<=', $endDate))
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->when($collectedByIds, fn ($q) => $q->whereHas('employees', fn ($q) => $q->whereIn('employees.id', $collectedByIds)))
            ->when($paymentStatus, function ($q, $status) {
                if ($status === 'paid') {
                    $q->where('balance', '<=', 0);
                } elseif ($status === 'partial') {
                    $q->where('balance', '>', 0)->where('paid_amount', '>', 0);
                } elseif ($status === 'unpaid') {
                    $q->where('paid_amount', 0);
                }
            })
            ->when($invoiceNumberFilter['value'] ?? null, fn ($q, $value) => $q->where('invoice_number', 'like', "%{$value}%"))
            ->when($invoiceAmountMin, fn ($q) => $q->where('net_total', '>=', $invoiceAmountMin))
            ->when($invoiceAmountMax, fn ($q) => $q->where('net_total', '<=', $invoiceAmountMax))
            ->limit(1000);

        if ($reportType === 'history') {
            $query->orderBy('created_at', 'asc');
        } else {
            $query->orderByDesc('created_at');
        }

        return $query;
    }

    protected function tableFilters(): array
    {
        if ($this->viewMode === 'customer') {
            return [
                ReportDateRange::filter('created_at', allowAll: true),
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
                SelectFilter::make('customer')
                    ->label('Customer')
                    ->options(Customer::query()->pluck('business_name', 'id')->toArray())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $customerId) => $q->where('id', $customerId),
                    )),
                SelectFilter::make('credit_balance_range')
                    ->label('Credit Balance')
                    ->options([
                        'positive' => 'Has Credit Balance',
                        'zero' => 'Zero Balance',
                        'negative' => 'No Credit',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => match ($value) {
                            'positive' => $q->whereHas('creditBalance', fn ($q) => $q->where('balance', '>', 0)),
                            'zero' => $q->whereHas('creditBalance', fn ($q) => $q->where('balance', 0)),
                            'negative' => $q->whereHas('creditBalance', fn ($q) => $q->where('balance', '<', 0)),
                            default => $q,
                        },
                    )),
                SelectFilter::make('has_transactions')
                    ->label('Has Transactions')
                    ->options([
                        'yes' => 'With Transactions',
                        'no' => 'No Transactions',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => match ($value) {
                            'yes' => $q->whereHas('invoices'),
                            'no' => $q->whereDoesntHave('invoices'),
                            default => $q,
                        },
                    )),
            ];
        }

        // Invoice/Payment view filters
        return [
            ReportDateRange::filter('created_at', allowAll: true),
            SelectFilter::make('report_type')
                ->label('Report Type')
                ->options([
                    'daily' => 'Daily Customer Payments',
                    'history' => 'Customer Payment History',
                ])
                ->query(fn ($query) => $query),
            SelectFilter::make('customer')
                ->label('Customer')
                ->options(Customer::query()->pluck('business_name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('payment_method')
                ->label('Payment Method')
                ->options(PaymentMethod::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('collected_by')
                ->label('Collected By')
                ->visible(fn (): bool => Employee::tenantHasEmployees())
                ->options(Employee::options())
                ->searchable()
                ->multiple()
                ->query(fn ($query) => $query),
            SelectFilter::make('payment_status')
                ->label('Payment Status')
                ->options([
                    'paid' => 'Paid',
                    'partial' => 'Partial',
                    'unpaid' => 'Unpaid',
                ])
                ->query(fn ($query) => $query),
            Filter::make('invoice_number')
                ->label('Invoice Number')
                ->form([
                    TextInput::make('value')
                        ->label('Invoice Number')
                        ->placeholder('Search invoice number...'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('invoice_amount_min')
                ->label('Min Invoice Amount')
                ->form([
                    TextInput::make('value')
                        ->label('Min Amount')
                        ->numeric()
                        ->placeholder('0.00'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('invoice_amount_max')
                ->label('Max Invoice Amount')
                ->form([
                    TextInput::make('value')
                        ->label('Max Amount')
                        ->numeric()
                        ->placeholder('0.00'),
                ])
                ->query(fn ($query) => $query),
        ];
    }

    public function table(Table $table): Table
    {
        if ($this->viewMode === 'customer') {
            return $this->baseTable($table)
                ->columns([
                    TextColumn::make('business_name')->label('Name')->searchable()->sortable(),
                    TextColumn::make('phone')->label('Phone')->searchable()->placeholder('—'),
                    TextColumn::make('email')->label('Email')->searchable()->placeholder('—'),
                    TextColumn::make('creditBalance.balance')->label('Credit Balance')
                        ->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—'),
                    TextColumn::make('total_purchases')->label('Total Purchases')
                        ->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—')->sortable(),
                    TextColumn::make('total_paid')->label('Total Paid')
                        ->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—')->sortable(),
                    TextColumn::make('total_due')->label('Total Due')
                        ->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—')->sortable(),
                    TextColumn::make('last_transaction_date')->label('Last Transaction')->date()->placeholder('—'),
                    TextColumn::make('invoice_count')->label('Invoice Count')->numeric()->sortable(),
                ])
                ->recordActions([
                    Action::make('view')
                        ->label('View')
                        ->icon('heroicon-m-eye')
                        ->color('gray')
                        ->url(fn (Customer $record): string => ViewCustomer::getUrl(['record' => $record]))
                        ->visible(fn (): bool => Perm::can('isms_customers', 'view') && $this->viewMode === 'customer'),
                ]);
        }

        // Invoice/Payment view table
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('created_at')->label('Date')->date()->sortable(),
                TextColumn::make('customer.business_name')->label('Customer')->placeholder('Walk-in Customer')->searchable(),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—')->searchable(),
                TextColumn::make('invoice_number')->label('Invoice #')->searchable()->sortable(),
                TextColumn::make('subtotal')->label('Subtotal')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('discount')->label('Discount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('vat_total')->label('VAT')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('net_total')->label('Total')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('paid_amount')->label('Paid')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('balance')->label('Balance')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('paymentStatus.code')->label('Payment Status')
                    ->badge()
                    ->color(fn (string $state): ?string => StatusLookup::colorOf(Status::CTX_INVOICE_PAYMENT, $state))
                    ->formatStateUsing(fn (string $state): string => StatusLookup::nameOf(Status::CTX_INVOICE_PAYMENT, $state)),
            ]);
    }

    protected function exportRow(Model $record): array
    {
        if ($this->viewMode === 'customer') {
            $customer = $record;

            return [
                'name' => $customer->business_name,
                'phone' => $customer->phone ?? '—',
                'email' => $customer->email ?? '—',
                'credit_balance' => (float) ($customer->creditBalance?->balance ?? 0),
                'total_purchases' => (float) ($customer->total_purchases ?? 0),
                'total_paid' => (float) ($customer->total_paid ?? 0),
                'total_due' => (float) ($customer->total_due ?? 0),
                'last_transaction_date' => $customer->last_transaction_date
                    ? Carbon::parse($customer->last_transaction_date)->toDateString()
                    : null,
                'invoice_count' => (int) ($customer->invoice_count ?? 0),
            ];
        }

        // Invoice/Payment view export
        return [
            'date' => $record->created_at?->toDateString() ?? '—',
            'customer' => $record->customer?->business_name ?? '—',
            'branch' => $record->branch?->name ?? '—',
            'invoice_number' => $record->invoice_number ?? '—',
            'subtotal' => (float) ($record->subtotal ?? 0),
            'discount' => (float) ($record->discount ?? 0),
            'vat' => (float) ($record->vat_total ?? 0),
            'total' => (float) ($record->net_total ?? 0),
            'paid' => (float) ($record->paid_amount ?? 0),
            'balance' => (float) ($record->balance ?? 0),
            'payment_status' => $record->paymentStatus?->code ?? '—',
        ];
    }

    public function summary(): array
    {
        $query = $this->filteredQuery();

        if ($this->viewMode === 'customer') {
            $totalPurchases = Customer::query()
                ->where('is_active', true)
                ->whereHas('invoices')
                ->where('tenant_id', app(CurrentContext::class)->tenantId())
                ->when($this->getTableFilterState('date'), function ($q, $date) {
                    $bounds = ReportDateRange::bounds($date);
                    if ($bounds !== null) {
                        [$from, $to] = $bounds;
                        if ($from->year > 1 || $to->year < 9999) {
                            $q->whereHas('invoices', function ($s) use ($from, $to) {
                                if ($from->year > 1) {
                                    $s->where('created_at', '>=', $from);
                                }
                                if ($to->year < 9999) {
                                    $s->where('created_at', '<=', $to);
                                }
                            });
                        }
                    }
                })
                ->withSum('invoices as total_purchases', 'net_total')
                ->get()
                ->sum('total_purchases');

            $totalPaid = Customer::query()
                ->where('is_active', true)
                ->whereHas('transactions')
                ->where('tenant_id', app(CurrentContext::class)->tenantId())
                ->when($this->getTableFilterState('date'), function ($q, $date) {
                    $bounds = ReportDateRange::bounds($date);
                    if ($bounds !== null) {
                        [$from, $to] = $bounds;
                        if ($from->year > 1 || $to->year < 9999) {
                            $q->whereHas('transactions', function ($s) use ($from, $to) {
                                if ($from->year > 1) {
                                    $s->where('taken_on', '>=', $from);
                                }
                                if ($to->year < 9999) {
                                    $s->where('taken_on', '<=', $to);
                                }
                            });
                        }
                    }
                })
                ->withSum('transactions as total_paid', 'amount')
                ->get()
                ->sum('total_paid');

            $totalDue = Customer::query()
                ->where('is_active', true)
                ->whereHas('invoices')
                ->where('tenant_id', app(CurrentContext::class)->tenantId())
                ->when($this->getTableFilterState('date'), function ($q, $date) {
                    $bounds = ReportDateRange::bounds($date);
                    if ($bounds !== null) {
                        [$from, $to] = $bounds;
                        if ($from->year > 1 || $to->year < 9999) {
                            $q->whereHas('invoices', function ($s) use ($from, $to) {
                                if ($from->year > 1) {
                                    $s->where('created_at', '>=', $from);
                                }
                                if ($to->year < 9999) {
                                    $s->where('created_at', '<=', $to);
                                }
                            });
                        }
                    }
                })
                ->withSum('invoices as total_due', 'balance')
                ->get()
                ->sum('total_due');

            return [
                'Total customers' => (string) $query->clone()->count(),
                'Total purchases' => app(CurrentContext::class)->currencySymbol().number_format((float) ($totalPurchases ?? 0), 2),
                'Total paid' => app(CurrentContext::class)->currencySymbol().number_format((float) ($totalPaid ?? 0), 2),
                'Total due' => app(CurrentContext::class)->currencySymbol().number_format((float) ($totalDue ?? 0), 2),
            ];
        }

        // Invoice/Payment view summary
        $rows = $this->rows();
        $totalPaid = array_sum(array_column($rows, 'paid'));
        $totalBalance = array_sum(array_column($rows, 'balance'));

        return [
            'Total Invoices' => (string) count($rows),
            'Total Paid' => app(CurrentContext::class)->currencySymbol().number_format($totalPaid, 2),
            'Total Balance' => app(CurrentContext::class)->currencySymbol().number_format($totalBalance, 2),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        if ($this->viewMode === 'customer') {
            $customer = $record;

            return [
                'label' => $customer->business_name.($customer->phone ? ' · '.$customer->phone : ''),
                'value' => $this->formatAmount($customer->total_due ?? 0).' due',
            ];
        }

        $date = $record->created_at?->format('d/m/y') ?? '—';
        $invoice = $record->invoice_number ?? '—';
        $amount = $this->formatAmount((float) ($record->paid_amount ?? 0));

        return ['label' => $date.' '.$invoice, 'value' => $amount];
    }

    protected function receiptTotals(): array
    {
        if ($this->viewMode === 'customer') {
            $totalPurchases = Customer::query()
                ->where('is_active', true)
                ->whereHas('invoices')
                ->where('tenant_id', app(CurrentContext::class)->tenantId())
                ->when($this->getTableFilterState('date'), function ($q, $date) {
                    $bounds = ReportDateRange::bounds($date);
                    if ($bounds !== null) {
                        [$from, $to] = $bounds;
                        if ($from->year > 1 || $to->year < 9999) {
                            $q->whereHas('invoices', function ($s) use ($from, $to) {
                                if ($from->year > 1) {
                                    $s->where('created_at', '>=', $from);
                                }
                                if ($to->year < 9999) {
                                    $s->where('created_at', '<=', $to);
                                }
                            });
                        }
                    }
                })
                ->withSum('invoices as total_purchases', 'net_total')
                ->get()
                ->sum('total_purchases');

            $totalPaid = Customer::query()
                ->where('is_active', true)
                ->whereHas('transactions')
                ->where('tenant_id', app(CurrentContext::class)->tenantId())
                ->when($this->getTableFilterState('date'), function ($q, $date) {
                    $bounds = ReportDateRange::bounds($date);
                    if ($bounds !== null) {
                        [$from, $to] = $bounds;
                        if ($from->year > 1 || $to->year < 9999) {
                            $q->whereHas('transactions', function ($s) use ($from, $to) {
                                if ($from->year > 1) {
                                    $s->where('taken_on', '>=', $from);
                                }
                                if ($to->year < 9999) {
                                    $s->where('taken_on', '<=', $to);
                                }
                            });
                        }
                    }
                })
                ->withSum('transactions as total_paid', 'amount')
                ->get()
                ->sum('total_paid');

            $totalDue = Customer::query()
                ->where('is_active', true)
                ->whereHas('invoices')
                ->where('tenant_id', app(CurrentContext::class)->tenantId())
                ->when($this->getTableFilterState('date'), function ($q, $date) {
                    $bounds = ReportDateRange::bounds($date);
                    if ($bounds !== null) {
                        [$from, $to] = $bounds;
                        if ($from->year > 1 || $to->year < 9999) {
                            $q->whereHas('invoices', function ($s) use ($from, $to) {
                                if ($from->year > 1) {
                                    $s->where('created_at', '>=', $from);
                                }
                                if ($to->year < 9999) {
                                    $s->where('created_at', '<=', $to);
                                }
                            });
                        }
                    }
                })
                ->withSum('invoices as total_due', 'balance')
                ->get()
                ->sum('total_due');

            return [
                ['label' => 'Total purchases', 'value' => $this->formatAmount($totalPurchases ?? 0)],
                ['label' => 'Total paid', 'value' => $this->formatAmount($totalPaid ?? 0)],
                ['label' => 'Total due', 'value' => $this->formatAmount($totalDue ?? 0)],
            ];
        }

        $rows = $this->rows();
        $totalPaid = array_sum(array_column($rows, 'paid'));

        return [
            ['label' => 'Total Paid', 'value' => $this->formatAmount($totalPaid)],
        ];
    }

    public function toggleViewMode(): void
    {
        $this->viewMode = $this->viewMode === 'customer' ? 'invoice' : 'customer';

        // Sort, search, filters and page belong to the previous view
        $this->tableSortColumn = null;
        $this->tableSortDirection = null;
        $this->tableSearch = '';
        $this->tableColumnSearches = [];
        $this->tableFilters = null;
        $this->resetPage();

        // Force table re-render
        $this->resetTable();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggle_view')
                ->label(fn (): string => $this->getToggleViewLabel())
                ->icon(fn (): string => $this->getToggleViewIcon())
                ->color('gray')
                ->action(fn () => $this->toggleViewMode()),
        ];
    }
}
