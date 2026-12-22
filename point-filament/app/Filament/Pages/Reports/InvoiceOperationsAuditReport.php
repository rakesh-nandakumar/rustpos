<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Filament\Support\TillFilter;
use App\Models\Branch;
use App\Models\People\Employee;
use App\Models\Sales\HeldSale;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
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
 * Invoice Operations & Audit Report - Covers Hold Bills, Generic Sold Items,
 * and Deleted/Cancelled Invoices with full audit trail.
 */
class InvoiceOperationsAuditReport extends ReportPage
{
    protected static ?int $navigationSort = 19;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Invoice Operations & Audit';

    protected static ?string $slug = 'reports/invoice-operations-audit';

    protected static ?string $title = 'Invoice Operations & Audit';

    public static function moduleKey(): string
    {
        return 'reports_invoice_operations_audit';
    }

    public function csvFilename(): string
    {
        return 'invoice-operations-audit-report.csv';
    }

    public function reportDescription(): string
    {
        return 'This report provides audit trails for invoice operations including hold bills, generic sold items, and deleted/cancelled invoices. Track who performed actions, when they occurred, and the invoice details for operational oversight.';
    }

    public function columnLegend(): array
    {
        return [
            'date' => 'The date the action occurred.',
            'reference' => 'The invoice or held sale reference number.',
            'status' => 'The current status of the held sale (held, resumed, discarded).',
            'invoice_number' => 'The invoice number if the held sale was converted to an invoice.',
            'duration' => 'How long the sale was held before being completed.',
            'cashier' => 'The cashier who performed the action.',
            'branch' => 'The branch where the action occurred.',
            'total' => 'The total value of the invoice.',
            'actioned_by' => 'The user who performed the action.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $reportType = $this->getTableFilterState('report_type')['value'] ?? null;
        $branchId = $this->branchFilter();

        $dateFilter = $this->getTableFilterState('date');
        $startDate = $dateFilter['startDate'] ?? null;
        $endDate = $dateFilter['endDate'] ?? null;

        $cashierFilter = $this->getTableFilterState('cashier');
        $cashierIds = null;
        if (isset($cashierFilter['value']) && is_array($cashierFilter['value'])) {
            $cashierIds = [];
            foreach ($cashierFilter['value'] as $item) {
                if (is_array($item)) {
                    $cashierIds = array_merge($cashierIds, $item);
                } else {
                    $cashierIds[] = $item;
                }
            }
            $cashierIds = ! empty($cashierIds) ? $cashierIds : null;
        }

        return match ($reportType) {
            'hold_bills' => HeldSale::query()
                ->with(['branch:id,name', 'creator:id,first_name,last_name', 'invoice:id,invoice_number', 'items'])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($startDate, fn ($q) => $q->where('held_at', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->where('held_at', '<=', $endDate))
                ->when($cashierIds, fn ($q) => $q->whereIn('created_by', $cashierIds))
                ->orderByDesc('held_at'),
            'deleted' => Invoice::query()
                ->onlyTrashed()
                ->with(['branch:id,name', 'auditLogs.changer:id,first_name,last_name'])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($startDate, fn ($q) => $q->where('deleted_at', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->where('deleted_at', '<=', $endDate))
                ->orderByDesc('deleted_at'),
            'cancelled' => Invoice::query()
                ->with(['branch:id,name', 'auditLogs.changer:id,first_name,last_name'])
                ->whereHas('orderStatus', fn ($q) => $q->where('code', 'cancelled'))
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->where('created_at', '<=', $endDate))
                ->orderByDesc('created_at'),
            'generic_items' => Invoice::query()
                ->with(['branch:id,name', 'auditLogs.changer:id,first_name,last_name'])
                ->whereHas('items', fn ($q) => $q->whereNull('product_id'))
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->where('created_at', '<=', $endDate))
                ->orderByDesc('created_at'),
            default => Invoice::query()
                ->with(['branch:id,name', 'auditLogs.changer:id,first_name,last_name'])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->where('created_at', '<=', $endDate))
                ->orderByDesc('created_at'),
        };
    }

    protected function tableFilters(): array
    {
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
                ->query(fn ($query) => $query),
            TillFilter::make(fn (Builder $q, int $till) => $q->where('till_id', $till)),
            SelectFilter::make('report_type')
                ->label('Report Type')
                ->options([
                    'hold_bills' => 'Hold Bills',
                    'generic_items' => 'Generic Sold Items',
                    'deleted' => 'Deleted Invoices',
                    'cancelled' => 'Cancelled Invoices',
                ])
                ->query(fn ($query) => $query),
            SelectFilter::make('cashier')
                ->label('Cashier')
                ->visible(fn (): bool => Employee::tenantHasEmployees())
                ->options(Employee::options())
                ->searchable()
                ->multiple()
                ->query(function ($query, $state) {
                    // Only apply for invoices, not held sales (held sales use created_by in reportQuery)
                    // Check if the query is for Invoice model, not HeldSale
                    if ($query->getModel() instanceof Invoice && ! empty($state) && is_array($state)) {
                        $ids = [];
                        foreach ($state as $item) {
                            if (is_array($item)) {
                                $ids = array_merge($ids, $item);
                            } else {
                                $ids[] = $item;
                            }
                        }
                        if (! empty($ids)) {
                            $query->whereHas('employees', fn ($q) => $q->whereIn('employees.id', $ids));
                        }
                    }

                    return $query;
                }),
            Filter::make('invoice_number')
                ->label('Invoice Number')
                ->form([
                    TextInput::make('value')
                        ->label('Invoice Number')
                        ->placeholder('Search invoice number...'),
                ])
                ->query(fn ($query, array $data) => $query->when($data['value'] ?? null, fn ($q, $value) => $q->where('invoice_number', 'like', "%{$value}%"))),
            SelectFilter::make('actioned_by')
                ->label('Action Performed By')
                ->visible(fn (): bool => Employee::tenantHasEmployees())
                ->options(Employee::options())
                ->searchable()
                ->multiple()
                ->query(function ($query, $state) {
                    if (! empty($state) && is_array($state)) {
                        $ids = [];
                        foreach ($state as $item) {
                            if (is_array($item)) {
                                $ids = array_merge($ids, $item);
                            } else {
                                $ids[] = $item;
                            }
                        }
                        if (! empty($ids)) {
                            $query->whereHas('auditLogs', fn ($q) => $q->whereIn('changed_by', $ids));
                        }
                    }

                    return $query;
                }),
        ];
    }

    public function extraFilters(): string
    {
        return '';
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns($this->getColumnsForReportType($this->getTableFilterState('report_type')['value'] ?? 'hold_bills'));
    }

    protected function getColumnsForReportType(string $reportType): array
    {
        $reportType = $this->getTableFilterState('report_type')['value'] ?? null;

        return [
            TextColumn::make('created_at')->label('Date')->date()->sortable(),
            TextColumn::make('branch.name')->label('Branch')->placeholder('—')->searchable(),
            TextColumn::make('reference')->label('Reference')->state(fn ($record) => $record->reference ?? $record->invoice_number ?? '—')->searchable()->sortable(),
            TextColumn::make('status')->label('Status')->state(fn ($record) => $record->status ?? '—')->badge()->color(fn ($state) => match ($state) {
                'held' => 'warning',
                'resumed' => 'success',
                'discarded' => 'danger',
                default => 'gray',
            })->sortable()->visible(fn () => $reportType === 'hold_bills'),
            TextColumn::make('invoice.invoice_number')->label('Invoice Number')->placeholder('—')->searchable()->visible(fn () => $reportType === 'hold_bills'),
            TextColumn::make('duration')->label('Duration')->state(fn ($record) => $record->duration ?? '—')->sortable()->visible(fn () => $reportType === 'hold_bills'),
            TextColumn::make('actioned_by')->label('Actioned By')->state(fn ($record) => optional($record->auditLogs)->last()?->changer ? ($record->auditLogs->last()->changer->first_name.' '.$record->auditLogs->last()->changer->last_name) : '—')->searchable()->visible(fn () => $reportType !== 'hold_bills'),
            TextColumn::make('deleted_at')->label('Deleted At')->date()->sortable()->visible(fn () => $reportType === 'deleted'),
            TextColumn::make('total')->label('Total')->state(fn ($record) => $record instanceof HeldSale ? $record->items->sum(fn ($item) => $item->quantity * $item->unit_price) : ($record->net_total ?? 0))->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
        ];
    }

    public function columns(): array
    {
        return [
            'date' => 'Date',
            'branch' => 'Branch',
            'reference' => 'Reference',
            'status' => 'Status',
            'invoice_number' => 'Invoice Number',
            'duration' => 'Duration',
            'cashier' => 'Cashier',
            'actioned_by' => 'Actioned By',
            'total' => 'Total',
        ];
    }

    protected function exportRow(Model $record): array
    {
        $row = [
            'date' => $record->created_at?->toDateString() ?? $record->held_at?->toDateString() ?? $record->deleted_at?->toDateString() ?? '—',
            'branch' => $record->branch?->name ?? '—',
        ];

        if ($record instanceof HeldSale) {
            $row['reference'] = $record->reference ?? '—';
            $row['status'] = $record->status ?? '—';
            $row['invoice_number'] = $record->invoice?->invoice_number ?? '—';
            $row['duration'] = $record->duration ?? '—';
            $row['cashier'] = $record->creator ? ($record->creator->first_name.' '.$record->creator->last_name) : '—';
            $row['total'] = $record->items->sum(fn ($item) => $item->quantity * $item->unit_price);
        } else {
            $row['reference'] = $record->invoice_number ?? '—';
            $row['status'] = '—';
            $row['invoice_number'] = '—';
            $row['duration'] = '—';
            $row['cashier'] = '—';
            $row['actioned_by'] = optional($record->auditLogs)->last()?->changer ? ($record->auditLogs->last()->changer->first_name.' '.$record->auditLogs->last()->changer->last_name) : '—';
            $row['total'] = (float) ($record->net_total ?? 0);
        }

        return $row;
    }

    public function summary(): array
    {
        $rows = $this->rows();
        $totalValue = array_sum(array_column($rows, 'total'));

        return [
            'Total Records' => (string) count($rows),
            'Total Value' => app(CurrentContext::class)->currencySymbol().number_format($totalValue, 2),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        $reference = $record->invoice_number ?? '—';
        $date = $record->created_at?->format('d/m/y') ?? '—';
        $value = $this->formatAmount((float) ($record->net_total ?? 0));

        return ['label' => $date.' '.$reference, 'value' => $value];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->rows();
        $totalValue = array_sum(array_column($rows, 'total'));

        return [
            ['label' => 'Total Value', 'value' => $this->formatAmount($totalValue)],
        ];
    }

    protected function getHeaderActions(): array
    {
        $hasAnalyticsAccess = $this->hasAnalyticsAccess();
        $actions = parent::getHeaderActions();

        if ($hasAnalyticsAccess) {
            array_unshift($actions, Action::make('view_visualization')
                ->label('View Visualization')
                ->icon('heroicon-o-chart-bar')
                ->url('/wasana/app/analysis.outstanding')
                ->color('primary'));
        }

        return $actions;
    }

    protected function hasAnalyticsAccess(): bool
    {
        // Check if user has access to outstanding analysis
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        // Check user permission for outstanding analysis
        if (! $user->hasPermissionTo('analysis_outstanding.access')) {
            return false;
        }

        // Check tenant entitlement for analytics
        $tenant = app(CurrentContext::class)->tenant();
        if (! $tenant) {
            return false;
        }

        // Check if tenant has analytics permission entitlement
        $entitledPermissions = $tenant->entitledPermissionNames();
        $hasAnalyticsEntitlement = in_array('analysis_outstanding.access', $entitledPermissions);

        return $hasAnalyticsEntitlement;
    }
}
