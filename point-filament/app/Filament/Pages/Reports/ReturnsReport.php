<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TillFilter;
use App\Models\Branch;
use App\Models\Customers\Customer;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Returns\ReturnDoc;
use App\Services\CurrentContext;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Ported from ReportController::purchases().
 *
 * Named "Returns Report" because that is what it actually reports on: despite
 * the controller method and route being called `purchases`, the query is over
 * `returns`, the CSV is written as `returns-report.csv`, and MenuDefinition
 * labels the `reports_purchases` module "Returns Report". The module key is
 * kept as `reports_purchases` so existing permission grants keep working.
 *
 * The row action opens a read-only modal with the return's header and line
 * items (the "View on Returns report" requirement).
 */
class ReturnsReport extends ReportPage
{
    protected static ?int $navigationSort = 12;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static ?string $navigationLabel = 'Returns Report';

    protected static ?string $slug = 'reports/purchases';

    protected static ?string $title = 'Returns Report';

    public static function moduleKey(): string
    {
        return 'reports_purchases';
    }

    public function csvFilename(): string
    {
        return 'returns-report.csv';
    }

    public function columns(): array
    {
        return [
            'date' => 'Date',
            'reference' => 'Reference',
            'customer' => 'Customer',
            'branch' => 'Branch',
            'items' => 'Items',
            'total' => 'Total',
            'status' => 'Status',
        ];
    }

    public function reportDescription(): string
    {
        return 'This report shows every returned order in the period you choose — the return reference, the customer, the branch, how many items came back and the refund value. The summary cards show the total value of all returns, how many returns there were and how many items were returned. Use the date range at the top to narrow it down.';
    }

    public function columnLegend(): array
    {
        return [
            'date' => 'The day the return was created.',
            'reference' => 'The return reference number.',
            'customer' => 'The customer who returned the items.',
            'branch' => 'Which branch handled the return.',
            'items' => 'How many separate items were returned.',
            'total' => 'The value of the returned items.',
            'status' => 'Where the return stands — for example pending, processed or refunded.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $customerId = $this->getTableFilterState('customer')['value'] ?? null;
        $statusId = $this->getTableFilterState('status')['value'] ?? null;
        $refundMethodId = $this->getTableFilterState('refund_method')['value'] ?? null;
        $minItems = $this->getTableFilterState('min_items')['value'] ?? null;
        $minTotal = $this->getTableFilterState('min_total')['value'] ?? null;
        $maxTotal = $this->getTableFilterState('max_total')['value'] ?? null;

        return ReturnDoc::query()
            ->when($this->branchFilter(), fn ($q, $branchId) => $q->where('branch_id', $branchId))
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->when($statusId, fn ($q) => $q->where('status_id', $statusId))
            ->when($refundMethodId, fn ($q) => $q->where('refund_method_id', $refundMethodId))
            ->when($minItems, fn ($q) => $q->has('items', '>=', $minItems))
            ->when($minTotal, fn ($q) => $q->where('total', '>=', $minTotal))
            ->when($maxTotal, fn ($q) => $q->where('total', '<=', $maxTotal))
            ->with(['customer:id,business_name', 'branch:id,name', 'status:id,code,name'])
            ->withCount('items')
            ->orderByDesc('created_at');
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
            TillFilter::make(fn (Builder $q, int $till) => $q->whereIn('id', TillFilter::returnIds($till))),
            SelectFilter::make('customer')
                ->label('Customer')
                ->options(Customer::query()->pluck('business_name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('status')
                ->label('Status')
                ->options(Status::query()->where('context', Status::CTX_RETURN)->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('refund_method')
                ->label('Refund Method')
                ->options(PaymentMethod::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            Filter::make('min_items')
                ->label('Minimum Items')
                ->form([
                    TextInput::make('value')
                        ->label('Minimum Items')
                        ->numeric()
                        ->minValue(1)
                        ->placeholder('No minimum'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('min_total')
                ->label('Min Total')
                ->form([
                    TextInput::make('value')
                        ->label('Min Total')
                        ->numeric()
                        ->placeholder('No minimum'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('max_total')
                ->label('Max Total')
                ->form([
                    TextInput::make('value')
                        ->label('Max Total')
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
                TextColumn::make('created_at')->label('Date')->date()->sortable(),
                TextColumn::make('return_number')->label('Reference')->searchable()->sortable(),
                TextColumn::make('customer.business_name')->label('Customer')->placeholder('—')->searchable(),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('items_count')->label('Items')->sortable(),
                TextColumn::make('total')->label('Total')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('status.code')->label('Status')
                    ->badge()
                    ->color(fn (string $state): ?string => StatusLookup::colorOf(Status::CTX_RETURN, $state))
                    ->formatStateUsing(fn (string $state): string => StatusLookup::nameOf(Status::CTX_RETURN, $state)),
            ])
            ->recordActions([$this->returnViewAction()]);
    }

    protected function returnViewAction(): Action
    {
        return Action::make('view')
            ->label('View')
            ->icon('heroicon-m-eye')
            ->color('gray')
            ->schema([
                Section::make()->columns(4)->schema([
                    TextEntry::make('return_number')->label('Reference'),
                    TextEntry::make('created_at')->label('Date')->dateTime(),
                    TextEntry::make('customer.business_name')->label('Customer')->placeholder('—'),
                    TextEntry::make('branch.name')->label('Branch')->placeholder('—'),
                    TextEntry::make('status.name')->label('Status')->badge()
                        ->color(fn (ReturnDoc $record): ?string => StatusLookup::colorOf(Status::CTX_RETURN, (string) ($record->status?->code ?? ''))),
                    TextEntry::make('refundMethod.name')->label('Refund method')->placeholder('—'),
                    TextEntry::make('refund_amount')->label('Refunded')
                        ->money(fn (): string => app(CurrentContext::class)->currencyCode())->placeholder('—'),
                    TextEntry::make('total')->label('Total')
                        ->money(fn (): string => app(CurrentContext::class)->currencyCode()),
                    TextEntry::make('note')->label('Note')->placeholder('—')->columnSpanFull(),
                ]),

                Section::make('Items')->schema([
                    View::make('filament.pages.reports.partials.return-items')
                        ->viewData(fn (ReturnDoc $record): array => [
                            'items' => $record->items()->with(['product:id,name,sku', 'reason:id,name', 'unit:id,code,name'])->get(),
                        ]),
                ]),
            ]);
    }

    protected function exportRow(Model $record): array
    {
        $return = $record;

        return [
            'date' => $return->created_at->toDateString(),
            'reference' => $return->return_number,
            'customer' => $return->customer?->business_name ?? '—',
            'branch' => $return->branch?->name ?? '—',
            'items' => $return->items_count,
            'total' => (float) $return->total,
            'status' => $return->status?->code ?? '',
        ];
    }

    public function summary(): array
    {
        $rows = $this->rows();

        return [
            'Total returns' => 'Rs. '.number_format(array_sum(array_column($rows, 'total')), 2),
            'Count' => (string) count($rows),
            'Total items' => (string) array_sum(array_column($rows, 'items')),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        $return = $record;

        return [
            'label' => $return->created_at->format('d/m/y').' '.$return->return_number.' — '.($return->customer?->business_name ?? '—'),
            'value' => $this->formatAmount($return->total),
        ];
    }

    protected function receiptTotals(): array
    {
        $query = $this->filteredQuery();

        return [
            ['label' => 'Total returns', 'value' => $this->formatAmount($query->clone()->sum('total'))],
            ['label' => 'Returns', 'value' => (string) $query->clone()->count()],
        ];
    }
}
