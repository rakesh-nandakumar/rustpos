<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Filament\Support\StatusLookup;
use App\Models\Branch;
use App\Models\Lookups\Status;
use App\Models\Lookups\VoucherType;
use App\Models\Sales\Invoice;
use App\Models\Sales\Till;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\NullableBranchScope;
use App\Models\Vouchers\Voucher;
use App\Models\Vouchers\VoucherRedemption;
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
 * Every voucher applied to a sale: which voucher, on which invoice, at which
 * till, by whom, for how much and what it had left — filterable down to the
 * minute (date range plus an optional time of day), by type, till, branch,
 * batch and code. Reversed applications (the sale was cancelled or returned)
 * stay listed and are marked, but are left out of the totals.
 */
class VoucherSalesReport extends ReportPage
{
    protected static ?int $navigationSort = 21;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static ?string $navigationLabel = 'Voucher Sales Report';

    protected static ?string $slug = 'reports/vouchers';

    protected static ?string $title = 'Voucher Sales Report';

    public static function moduleKey(): string
    {
        return 'reports_vouchers';
    }

    public function csvFilename(): string
    {
        return 'voucher-sales-report.csv';
    }

    public function reportDescription(): string
    {
        return 'Every voucher that was applied to a sale: the voucher code, the invoice it was used on, the till and cashier, the amount it took off, and the voucher\'s state now. Narrow it by date and time, voucher type, till, batch or code. Reversed uses (the sale was cancelled or returned) are shown but not counted in the totals.';
    }

    public function columnLegend(): array
    {
        return [
            'date' => 'When the voucher was applied to the sale.',
            'code' => 'The voucher code that was presented.',
            'type' => 'The voucher type (gift voucher, school voucher, ...).',
            'batch' => 'The batch the voucher was created in, when it was bulk created.',
            'invoice' => 'The invoice the voucher was applied to.',
            'customer' => 'The customer on that invoice.',
            'till' => 'The till that made the sale.',
            'branch' => 'The branch that made the sale.',
            'cashier' => 'Who applied the voucher.',
            'amount' => 'The amount the voucher took off the sale.',
            'balance_after' => 'What was left on the voucher after this use (balance vouchers only).',
            'state' => 'Applied, or Reversed when the sale was later cancelled or returned.',
            'voucher_status' => 'The voucher\'s status now: active, exhausted, expired or void.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $accessibleBranchIds = app(CurrentContext::class)->branches()->pluck('id');

        return VoucherRedemption::query()
            ->whereIn('voucher_redemptions.invoice_id', Invoice::query()
                ->withoutGlobalScope(BranchScope::class)
                ->withTrashed()
                ->whereIn('branch_id', $accessibleBranchIds)
                ->when($this->branchFilter(), fn (Builder $q, int $branchId) => $q->where('branch_id', $branchId))
                ->select('id'))
            ->with([
                'voucher' => fn ($q) => $q->withoutGlobalScope(NullableBranchScope::class)->withTrashed()->with(['type:id,name', 'status']),
                'invoice' => fn ($q) => $q->withoutGlobalScope(BranchScope::class)->withTrashed()
                    ->select(['id', 'invoice_number', 'branch_id', 'till_id', 'customer_id'])
                    ->with(['till:id,name', 'branch:id,name']),
                'customer:id,business_name',
                'redeemedBy:id,name',
            ])
            ->orderByDesc('redeemed_at')
            ->orderByDesc('id');
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('redeemed_at', withTime: true),
            SelectFilter::make('branch')
                ->label('Branch')
                ->visible(fn (): bool => $this->shouldShowBranchFilter())
                ->options(fn (): array => ['all' => 'All branches'] + Branch::query()->orderBy('name')->pluck('name', 'id')->all())
                ->default('all')
                ->query(fn (Builder $query): Builder => $query),
            SelectFilter::make('till_id')
                ->label('Till')
                ->options(fn (): array => self::tillOptions())
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $tillId) => $q->whereIn('voucher_redemptions.invoice_id', Invoice::query()
                        ->withoutGlobalScope(BranchScope::class)
                        ->withTrashed()
                        ->where('till_id', $tillId)
                        ->select('id')),
                )),
            SelectFilter::make('voucher_type_id')
                ->label('Voucher type')
                ->options(fn (): array => VoucherType::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all())
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $typeId) => $q->whereIn('voucher_redemptions.voucher_id', self::vouchers()
                        ->where('voucher_type_id', $typeId)
                        ->select('id')),
                )),
            SelectFilter::make('batch_reference')
                ->label('Batch')
                ->options(fn (): array => self::vouchers()
                    ->whereNotNull('batch_reference')
                    ->distinct()
                    ->orderByDesc('batch_reference')
                    ->pluck('batch_reference', 'batch_reference')
                    ->all())
                ->searchable()
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $batch) => $q->whereIn('voucher_redemptions.voucher_id', self::vouchers()
                        ->where('batch_reference', $batch)
                        ->select('id')),
                )),
            Filter::make('code')
                ->schema([
                    TextInput::make('code')->label('Voucher code'),
                ])
                ->indicateUsing(fn (array $data): ?string => filled($data['code'] ?? null) ? 'Code: '.$data['code'] : null)
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    trim((string) ($data['code'] ?? '')),
                    fn (Builder $q, string $code) => $q->whereIn('voucher_redemptions.voucher_id', self::vouchers()
                        ->where('code', 'like', '%'.mb_strtoupper($code).'%')
                        ->select('id')),
                )),
            SelectFilter::make('state')
                ->label('State')
                ->options(['applied' => 'Applied', 'reversed' => 'Reversed'])
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'applied' => $query->where('voucher_redemptions.is_reversed', false),
                    'reversed' => $query->where('voucher_redemptions.is_reversed', true),
                    default => $query,
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();

        return $this->baseTable($table)
            ->columns([
                TextColumn::make('redeemed_at')->label('Date & time')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('voucher.code')
                    ->label('Voucher')
                    ->weight('bold')
                    ->fontFamily('mono')
                    ->copyable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn(
                        'voucher_redemptions.voucher_id',
                        self::vouchers()->where('code', 'like', '%'.$search.'%')->select('id'),
                    )),
                TextColumn::make('voucher.type.name')->label('Type')->badge()->color('gray')->placeholder('—'),
                TextColumn::make('voucher.batch_reference')->label('Batch')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('invoice.invoice_number')->label('Invoice')->placeholder('—'),
                TextColumn::make('customer.business_name')->label('Customer')->placeholder('Walk-in')->toggleable(),
                TextColumn::make('invoice.till.name')->label('Till')->placeholder('—'),
                TextColumn::make('invoice.branch.name')->label('Branch')->placeholder('—')->toggleable(),
                TextColumn::make('redeemedBy.name')->label('Cashier')->placeholder('—'),
                TextColumn::make('redeemed_amount')->label('Amount')->money($currency)->alignEnd()->sortable(),
                TextColumn::make('balance_after')->label('Balance left')->money($currency)->alignEnd()->placeholder('—'),
                TextColumn::make('is_reversed')
                    ->label('State')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Reversed' : 'Applied')
                    ->color(fn (bool $state): string => $state ? 'danger' : 'success'),
                TextColumn::make('voucher.status.name')
                    ->label('Voucher now')
                    ->badge()
                    ->placeholder('—')
                    ->color(fn (VoucherRedemption $record): string => StatusLookup::colorOf(Status::CTX_VOUCHER, $record->voucher?->status?->code ?? '')),
            ]);
    }

    public function columns(): array
    {
        return [
            'date' => 'Date & time',
            'code' => 'Voucher',
            'type' => 'Type',
            'batch' => 'Batch',
            'invoice' => 'Invoice',
            'customer' => 'Customer',
            'till' => 'Till',
            'branch' => 'Branch',
            'cashier' => 'Cashier',
            'amount' => 'Amount',
            'balance_after' => 'Balance left',
            'state' => 'State',
            'voucher_status' => 'Voucher now',
        ];
    }

    protected function exportRow(Model $record): array
    {
        /** @var VoucherRedemption $record */
        return [
            'date' => $record->redeemed_at?->format('Y-m-d H:i:s') ?? '—',
            'code' => $record->voucher?->code ?? '—',
            'type' => $record->voucher?->type?->name ?? '—',
            'batch' => $record->voucher?->batch_reference ?? '',
            'invoice' => $record->invoice?->invoice_number ?? '—',
            'customer' => $record->customer?->business_name ?? 'Walk-in',
            'till' => $record->invoice?->till?->name ?? '—',
            'branch' => $record->invoice?->branch?->name ?? '—',
            'cashier' => $record->redeemedBy?->name ?? '—',
            'amount' => round((float) $record->redeemed_amount, 2),
            'balance_after' => $record->balance_after !== null ? round((float) $record->balance_after, 2) : '',
            'state' => $record->is_reversed ? 'Reversed' : 'Applied',
            'voucher_status' => $record->voucher?->status?->name ?? '—',
        ];
    }

    public function summary(): array
    {
        $applied = (clone $this->filteredQuery())->reorder()->where('voucher_redemptions.is_reversed', false);
        $reversed = (clone $this->filteredQuery())->reorder()->where('voucher_redemptions.is_reversed', true);

        return [
            'Vouchers applied' => (string) (clone $applied)->count(),
            'Distinct vouchers' => (string) (clone $applied)->distinct()->count('voucher_redemptions.voucher_id'),
            'Total applied' => $this->formatAmount((float) (clone $applied)->sum('voucher_redemptions.redeemed_amount')),
            'Reversed' => (string) $reversed->count(),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        /** @var VoucherRedemption $record */
        $label = ($record->redeemed_at?->format('d/m H:i') ?? '—')
            .' '.($record->voucher?->code ?? '—')
            .($record->invoice?->invoice_number ? ' · '.$record->invoice->invoice_number : '')
            .($record->is_reversed ? ' (reversed)' : '');

        return ['label' => $label, 'value' => $this->formatAmount((float) $record->redeemed_amount)];
    }

    protected function receiptTotals(): array
    {
        $applied = (clone $this->filteredQuery())->reorder()->where('voucher_redemptions.is_reversed', false);

        return [
            ['label' => 'Vouchers applied', 'value' => (string) (clone $applied)->count()],
            ['label' => 'Total applied', 'value' => $this->formatAmount((float) $applied->sum('voucher_redemptions.redeemed_amount'))],
        ];
    }

    /** Vouchers as the report sees them: every branch's, void/deleted included. */
    public static function vouchers(): Builder
    {
        return Voucher::query()->withoutGlobalScope(NullableBranchScope::class)->withTrashed();
    }

    /** @return array<int, string> */
    public static function tillOptions(): array
    {
        $context = app(CurrentContext::class);
        $query = Till::withoutGlobalScope(BranchScope::class)
            ->whereIn('branch_id', $context->branches()->pluck('id'))
            ->with('branch:id,name')
            ->orderBy('name');

        $context->restrictToAccessibleTills($query, 'tills.id');

        return $query->get()
            ->mapWithKeys(fn (Till $till): array => [
                $till->id => $till->name.($till->branch?->name ? ' — '.$till->branch->name : ''),
            ])
            ->all();
    }
}
