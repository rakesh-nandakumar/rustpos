<?php

namespace App\Filament\Pages\Hris;

use App\Filament\Actions\CommissionSettingsAction;
use App\Filament\Pages\Reports\ReportPage;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Support\Perm;
use App\Filament\Support\ReportDateRange;
use App\Filament\Support\TillFilter;
use App\Models\Branch;
use App\Models\People\Employee;
use App\Models\People\InvoiceEmployee;
use App\Services\CurrentContext;
use App\Services\PosSettings;
use App\Support\EmployeeCommission;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * HRIS → Employee Invoices: every sale each employee was on, one row per
 * employee per invoice, with their share of it and the commission it earned
 * them at the rate kept on the sale (Master Control → POS sets the rate).
 * Voided invoices are left out. See App\Support\EmployeeCommission.
 */
class EmployeeInvoices extends ReportPage
{
    protected static string|\UnitEnum|null $navigationGroup = 'HRIS';

    protected static ?int $navigationSort = 10;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $navigationLabel = 'Employee Invoices';

    protected static ?string $slug = 'hris/employee-invoices';

    protected static ?string $title = 'Employee Invoices';

    /** Whether the viewer may open invoices, worked out once per request. */
    private ?array $invoiceAccess = null;

    public static function moduleKey(): string
    {
        return 'hris_employee_invoices';
    }

    public function csvFilename(): string
    {
        return 'employee-invoices.csv';
    }

    public function reportDescription(): string
    {
        $rate = app(PosSettings::class)->employeeCommissionRate();

        return 'Every invoice each employee was on at the till, with their share of it and the commission it earned them. '
            .'When several employees are on one sale they share it equally. Each sale earns at the commission rate in force when it was made'
            .($rate > 0 ? ' - '.self::percent($rate).' now' : ' - no commission is given now')
            .'. Voided invoices are left out.';
    }

    protected function getHeaderActions(): array
    {
        return [CommissionSettingsAction::make()];
    }

    public function columns(): array
    {
        return [
            'date' => 'Date',
            'invoice_number' => 'Invoice',
            'branch' => 'Branch',
            'employee_id' => 'Employee ID',
            'employee' => 'Employee',
            'invoice_total' => 'Invoice Total',
            'employees_on_sale' => 'Employees on Sale',
            'share' => 'Their Share',
            'rate' => 'Commission Rate',
            'commission' => 'Commission',
        ];
    }

    public function columnLegend(): array
    {
        return [
            'invoice_total' => 'The invoice\'s net total.',
            'employees_on_sale' => 'How many employees were selected on the sale; they share it equally.',
            'share' => 'Invoice Total divided by Employees on Sale.',
            'rate' => 'The commission rate in force when the sale was made. "—" for sales made before commission was set up.',
            'commission' => 'Their Share x Commission Rate: what this sale added to the employee\'s commission balance.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $branchId = $this->branchFilter();

        $query = InvoiceEmployee::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_employees.invoice_id')
            ->join('employees', 'employees.id', '=', 'invoice_employees.employee_id')
            // Branches live in the legacy `warehouses` table.
            ->leftJoin('warehouses', 'warehouses.id', '=', 'invoices.branch_id')
            ->whereNull('invoices.deleted_at')
            ->select('invoice_employees.*')
            ->addSelect([
                'invoices.invoice_number', 'invoices.created_at as invoice_date', 'invoices.net_total', 'invoices.branch_id',
                'invoices.created_by as invoice_created_by',
                'warehouses.name as branch_name',
                'employees.employee_id as employee_code', 'employees.first_name', 'employees.middle_name', 'employees.last_name',
            ])
            ->selectRaw(EmployeeCommission::SHARE_SQL.' AS sale_share')
            ->selectRaw(EmployeeCommission::COMMISSION_SQL.' AS commission');

        app(CurrentContext::class)->restrictToAccessibleBranches($query, 'invoices.branch_id');

        if ($branchId !== null) {
            $query->where('invoices.branch_id', $branchId);
        }

        return $query;
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('invoices.created_at', allowAll: true),
            SelectFilter::make('branch')
                ->label('Branch')
                ->options(fn (): array => ['all' => 'All branches'] + Branch::query()->orderBy('name')->pluck('name', 'id')->all())
                ->default('all')
                ->query(fn (Builder $query): Builder => $query),
            TillFilter::make(fn (Builder $query, int $till) => $query->where('invoices.till_id', $till)),
            SelectFilter::make('employee')
                ->label('Employee')
                ->visible(fn (): bool => Employee::tenantHasEmployees())
                ->options(fn (): array => Employee::query()->orderBy('first_name')->orderBy('last_name')->get()
                    ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->employee_id.' - '.$employee->full_name])
                    ->all())
                ->searchable()
                ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                    ? $query->where('invoice_employees.employee_id', (int) $data['value'])
                    : $query),
        ];
    }

    public function table(Table $table): Table
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();

        return $this->baseTable($table)
            ->columns([
                TextColumn::make('invoice_date')->label('Date')->dateTime()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('invoices.created_at', $direction)),
                TextColumn::make('invoice_number')->label('Invoice')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('invoices.invoice_number', 'like', "%{$search}%"))
                    ->url(fn (InvoiceEmployee $record): ?string => $this->invoiceUrl($record)),
                TextColumn::make('branch_name')->label('Branch')->placeholder('—'),
                TextColumn::make('employee_code')->label('Employee')
                    ->description(fn (InvoiceEmployee $record): string => self::name($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $match) => $match
                        ->where('employees.employee_id', 'like', "%{$search}%")
                        ->orWhere('employees.first_name', 'like', "%{$search}%")
                        ->orWhere('employees.last_name', 'like', "%{$search}%"))),
                TextColumn::make('net_total')->label('Invoice Total')->money($currency)->alignEnd(),
                TextColumn::make('contributor_count')->label('Employees on Sale')->alignEnd(),
                TextColumn::make('sale_share')->label('Their Share')->money($currency)->alignEnd(),
                TextColumn::make('commission_rate')->label('Rate')
                    ->formatStateUsing(fn ($state): string => $state === null ? '—' : self::percent((float) $state))
                    ->placeholder('—')->alignEnd(),
                TextColumn::make('commission')->label('Commission')
                    ->formatStateUsing(fn ($state): string => self::money((float) $state))
                    ->alignEnd(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('invoices.created_at')->orderByDesc('invoice_employees.id'));
    }

    protected function exportRow(Model $record): array
    {
        return [
            'date' => $record->invoice_date ? (string) $record->invoice_date : '',
            'invoice_number' => $record->invoice_number,
            'branch' => $record->branch_name,
            'employee_id' => $record->employee_code,
            'employee' => self::name($record),
            'invoice_total' => round((float) $record->net_total, 2),
            'employees_on_sale' => (int) $record->contributor_count,
            'share' => round((float) $record->sale_share, 2),
            'rate' => $record->commission_rate === null ? '' : (float) $record->commission_rate,
            'commission' => round((float) $record->commission, 4),
        ];
    }

    public function summary(): array
    {
        $rows = $this->filteredQuery()->get();
        $symbol = app(CurrentContext::class)->currencySymbol();

        return [
            'Invoices' => number_format($rows->pluck('invoice_id')->unique()->count()),
            'Employees' => number_format($rows->pluck('employee_id')->unique()->count()),
            'Employee sales' => $symbol.number_format((float) $rows->sum('sale_share'), 2),
            'Commission earned' => $symbol.self::money((float) $rows->sum('commission')),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        return ['label' => $record->invoice_number.' '.$record->employee_code, 'value' => self::money((float) $record->commission)];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->filteredQuery()->get();

        return [
            ['label' => 'Employee sales', 'value' => number_format((float) $rows->sum('sale_share'), 2)],
            ['label' => 'Commission earned', 'value' => self::money((float) $rows->sum('commission'))],
        ];
    }

    /** A commission to the cent, or to 4 places when it is smaller than a cent's worth of detail. */
    public static function money(float $amount): string
    {
        $places = round($amount, 2) === round($amount, 4) ? 2 : 4;

        return number_format($amount, $places);
    }

    /** A rate as a percent, without trailing zeros past two places (0.01%, 0.0125%). */
    public static function percent(float $rate): string
    {
        $text = rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');

        return (str_contains($text, '.') ? $text : $text.'.00').'%';
    }

    private static function name(Model $record): string
    {
        return trim(implode(' ', array_filter([$record->first_name, $record->middle_name, $record->last_name])));
    }

    /**
     * The invoice's page, when the viewer may open it - the same rule as
     * InvoiceResource::canView(), read from the row so a page of results
     * costs no query per invoice.
     */
    private function invoiceUrl(InvoiceEmployee $record): ?string
    {
        $access = $this->invoiceAccess ??= ['view' => Perm::can('isms_invoices', 'view'), 'all' => InvoiceResource::canViewAll()];

        if (! $access['view'] || (! $access['all'] && (int) $record->invoice_created_by !== (int) Auth::id())) {
            return null;
        }

        return InvoiceResource::getUrl('view', ['record' => $record->invoice_id]);
    }
}
