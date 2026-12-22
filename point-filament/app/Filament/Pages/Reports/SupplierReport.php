<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\Lookups\PaymentTerm;
use App\Models\Lookups\Status;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Supplier Report - Shows supplier information including contact details.
 * Displays supplier name, business name, phone, email, payment terms, credit limit, and status.
 */
class SupplierReport extends ReportPage
{
    protected static ?int $navigationSort = 16;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $navigationLabel = 'Supplier Report';

    protected static ?string $slug = 'reports/suppliers';

    protected static ?string $title = 'Supplier Report';

    public static function moduleKey(): string
    {
        return 'reports_suppliers';
    }

    public function csvFilename(): string
    {
        return 'supplier-report.csv';
    }

    public function hasDateFilters(): bool
    {
        return true;
    }

    public function reportDescription(): string
    {
        return 'This report shows your supplier information, including contact details, payment terms, credit limits, and current status. Use it to review your supplier portfolio and their contact information.';
    }

    public function columns(): array
    {
        return [
            'name' => 'Contact Name',
            'business_name' => 'Business Name',
            'phone' => 'Phone',
            'email' => 'Email',
            'payment_terms' => 'Payment Terms',
            'credit_limit' => 'Credit Limit',
            'outstanding_balance' => 'Outstanding Balance',
            'status' => 'Status',
            'is_blacklisted' => 'Blacklisted',
        ];
    }

    public function columnLegend(): array
    {
        return [
            'name' => 'The contact person\'s name.',
            'business_name' => 'The supplier\'s business name.',
            'phone' => 'The supplier\'s phone number.',
            'email' => 'The supplier\'s email address.',
            'payment_terms' => 'The agreed payment terms.',
            'credit_limit' => 'The maximum credit allowed.',
            'outstanding_balance' => 'The current outstanding balance.',
            'status' => 'The supplier\'s current status.',
            'is_blacklisted' => 'Whether the supplier is blacklisted.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $statusId = $this->getTableFilterState('status')['value'] ?? null;
        $paymentTermId = $this->getTableFilterState('payment_terms')['value'] ?? null;
        $minCreditLimit = $this->getTableFilterState('min_credit_limit')['value'] ?? null;
        $maxCreditLimit = $this->getTableFilterState('max_credit_limit')['value'] ?? null;
        $minOutstanding = $this->getTableFilterState('min_outstanding')['value'] ?? null;
        $maxOutstanding = $this->getTableFilterState('max_outstanding')['value'] ?? null;

        return Supplier::query()
            ->when($statusId, fn ($q) => $q->where('status_id', $statusId))
            ->when($paymentTermId, fn ($q) => $q->where('payment_term_id', $paymentTermId))
            ->when($minCreditLimit, fn ($q) => $q->where('credit_limit', '>=', $minCreditLimit))
            ->when($maxCreditLimit, fn ($q) => $q->where('credit_limit', '<=', $maxCreditLimit))
            ->when($minOutstanding, fn ($q) => $q->where('outstanding_balance', '>=', $minOutstanding))
            ->when($maxOutstanding, fn ($q) => $q->where('outstanding_balance', '<=', $maxOutstanding))
            ->with(['paymentTerms:id,name', 'status:id,name'])
            ->orderBy('business_name');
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
            SelectFilter::make('status')
                ->label('Status')
                ->options(Status::query()->where('context', Status::CTX_SUPPLIER)->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('payment_terms')
                ->label('Payment Terms')
                ->options(PaymentTerm::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            Filter::make('min_credit_limit')
                ->label('Min Credit Limit')
                ->form([
                    TextInput::make('value')
                        ->label('Min Credit Limit')
                        ->numeric()
                        ->placeholder('No minimum'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('max_credit_limit')
                ->label('Max Credit Limit')
                ->form([
                    TextInput::make('value')
                        ->label('Max Credit Limit')
                        ->numeric()
                        ->placeholder('No maximum'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('min_outstanding')
                ->label('Min Outstanding Balance')
                ->form([
                    TextInput::make('value')
                        ->label('Min Outstanding Balance')
                        ->numeric()
                        ->placeholder('No minimum'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('max_outstanding')
                ->label('Max Outstanding Balance')
                ->form([
                    TextInput::make('value')
                        ->label('Max Outstanding Balance')
                        ->numeric()
                        ->placeholder('No maximum'),
                ])
                ->query(fn ($query) => $query),
        ];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('name')->label('Contact Name')->searchable()->sortable(),
                TextColumn::make('business_name')->label('Business Name')->searchable()->sortable(),
                TextColumn::make('phone')->label('Phone')->searchable(),
                TextColumn::make('email')->label('Email')->searchable(),
                TextColumn::make('paymentTerms.name')->label('Payment Terms')->placeholder('—'),
                TextColumn::make('credit_limit')->label('Credit Limit')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('outstanding_balance')->label('Outstanding Balance')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('status.name')->label('Status')->badge(),
            ]);
    }

    public function getTableRecordKey(Model|array $record): string
    {
        return (string) ($record['id'] ?? $record->id ?? '');
    }

    protected function exportRow(Model $record): array
    {
        return [
            'name' => $record->name ?? '—',
            'business_name' => $record->business_name ?? '—',
            'phone' => $record->phone ?? '—',
            'email' => $record->email ?? '—',
            'payment_terms' => $record->paymentTerms?->name ?? '—',
            'credit_limit' => round((float) ($record->credit_limit ?? 0), 2),
            'outstanding_balance' => round((float) ($record->outstanding_balance ?? 0), 2),
            'status' => $record->status?->name ?? '—',
            'is_blacklisted' => $record->is_blacklisted ?? false,
        ];
    }

    public function summary(): array
    {
        $rows = $this->rows();

        $totalCreditLimit = array_sum(array_column($rows, 'credit_limit'));
        $totalOutstanding = array_sum(array_column($rows, 'outstanding_balance'));
        $activeCount = count(array_filter($rows, fn ($r) => ($r['status'] ?? '') === 'Active'));
        $blacklistedCount = count(array_filter($rows, fn ($r) => ($r['is_blacklisted'] ?? false)));

        return [
            'Total Suppliers' => (string) count($rows),
            'Active Suppliers' => (string) $activeCount,
            'Blacklisted Suppliers' => (string) $blacklistedCount,
            'Total Credit Limit' => app(CurrentContext::class)->currencySymbol().number_format($totalCreditLimit, 2),
            'Total Outstanding' => app(CurrentContext::class)->currencySymbol().number_format($totalOutstanding, 2),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        return [
            'label' => $record->business_name ?? $record->name ?? '—',
            'value' => $record->phone ?? '—',
        ];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->rows();

        return [
            ['label' => 'Total Suppliers', 'value' => (string) count($rows)],
        ];
    }
}
