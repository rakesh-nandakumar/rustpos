<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\Lookups\VoucherType;
use App\Models\Sales\PosSession;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\NullableBranchScope;
use App\Models\Vouchers\VoucherEncashment;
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
 * Vouchers bought back for cash at the till (school vouchers and any other
 * type set up as "can be cashed out"): the voucher, its value, the commission
 * the shop kept and the cash handed over. The voucher value column is what the
 * shop is owed by the voucher's issuer; the cash paid already came out of the
 * till drawer (a "voucher" cash movement on that shift).
 */
class VoucherCashoutReport extends ReportPage
{
    protected static ?int $navigationSort = 22;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static ?string $navigationLabel = 'Voucher Cash-out Report';

    protected static ?string $slug = 'reports/voucher-cash-outs';

    protected static ?string $title = 'Voucher Cash-out Report';

    public static function moduleKey(): string
    {
        return 'reports_vouchers';
    }

    public function csvFilename(): string
    {
        return 'voucher-cash-out-report.csv';
    }

    public function reportDescription(): string
    {
        return 'Every voucher (such as a school voucher) that was cashed out at a till: the voucher value, the commission the shop kept and the cash paid to the holder. The voucher value total is what to claim back from the voucher issuer; the cash paid came out of the till drawer on that shift.';
    }

    public function columnLegend(): array
    {
        return [
            'date' => 'When the voucher was cashed out.',
            'code' => 'The voucher code.',
            'type' => 'The voucher type.',
            'holder' => 'The person who brought the voucher in, when recorded.',
            'face_value' => 'The voucher\'s value — the amount to claim from its issuer.',
            'commission' => 'The commission the shop kept.',
            'payout' => 'The cash handed to the holder (value less commission).',
            'till' => 'The till the cash was paid from.',
            'branch' => 'The branch of that till.',
            'by' => 'The cashier who paid it out.',
            'approved_by' => 'The manager who approved it, when an approval password was needed.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $accessibleBranchIds = app(CurrentContext::class)->branches()->pluck('id');

        return VoucherEncashment::query()
            ->whereIn('voucher_encashments.branch_id', $accessibleBranchIds)
            ->when($this->branchFilter(), fn (Builder $q, int $branchId) => $q->where('voucher_encashments.branch_id', $branchId))
            ->with([
                'voucher' => fn ($q) => $q->withoutGlobalScope(NullableBranchScope::class)->withTrashed()->with('type:id,name'),
                'session.till:id,name',
                'branch:id,name',
                'encashedBy:id,name',
                'approvedBy:id,name',
            ])
            ->orderByDesc('encashed_at')
            ->orderByDesc('id');
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('encashed_at', withTime: true),
            SelectFilter::make('branch')
                ->label('Branch')
                ->visible(fn (): bool => $this->shouldShowBranchFilter())
                ->options(fn (): array => ['all' => 'All branches'] + Branch::query()->orderBy('name')->pluck('name', 'id')->all())
                ->default('all')
                ->query(fn (Builder $query): Builder => $query),
            SelectFilter::make('till_id')
                ->label('Till')
                ->options(fn (): array => VoucherSalesReport::tillOptions())
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $tillId) => $q->whereIn('voucher_encashments.pos_session_id', PosSession::query()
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
                    fn (Builder $q, $typeId) => $q->whereIn('voucher_encashments.voucher_id', VoucherSalesReport::vouchers()
                        ->where('voucher_type_id', $typeId)
                        ->select('id')),
                )),
            Filter::make('code')
                ->schema([
                    TextInput::make('code')->label('Voucher code'),
                ])
                ->indicateUsing(fn (array $data): ?string => filled($data['code'] ?? null) ? 'Code: '.$data['code'] : null)
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    trim((string) ($data['code'] ?? '')),
                    fn (Builder $q, string $code) => $q->whereIn('voucher_encashments.voucher_id', VoucherSalesReport::vouchers()
                        ->where('code', 'like', '%'.mb_strtoupper($code).'%')
                        ->select('id')),
                )),
        ];
    }

    public function table(Table $table): Table
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();

        return $this->baseTable($table)
            ->columns([
                TextColumn::make('encashed_at')->label('Date & time')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('voucher.code')
                    ->label('Voucher')
                    ->weight('bold')
                    ->fontFamily('mono')
                    ->copyable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn(
                        'voucher_encashments.voucher_id',
                        VoucherSalesReport::vouchers()->where('code', 'like', '%'.$search.'%')->select('id'),
                    )),
                TextColumn::make('voucher.type.name')->label('Type')->badge()->color('gray')->placeholder('—'),
                TextColumn::make('holder_name')->label('Holder')->placeholder('—')->searchable(),
                TextColumn::make('face_value')->label('Voucher value')->money($currency)->alignEnd()->sortable(),
                TextColumn::make('commission_amount')
                    ->label('Commission')
                    ->money($currency)
                    ->alignEnd()
                    ->description(fn (VoucherEncashment $record): ?string => $record->commission_type === 'percentage'
                        ? rtrim(rtrim(number_format((float) $record->commission_rate, 2), '0'), '.').'%'
                        : null),
                TextColumn::make('payout_amount')->label('Cash paid')->money($currency)->alignEnd()->weight('bold')->sortable(),
                TextColumn::make('session.till.name')->label('Till')->placeholder('—'),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—')->toggleable(),
                TextColumn::make('encashedBy.name')->label('By')->placeholder('—'),
                TextColumn::make('approvedBy.name')->label('Approved by')->placeholder('—')->toggleable(),
                TextColumn::make('note')->placeholder('—')->wrap()->toggleable(isToggledHiddenByDefault: true),
            ]);
    }

    public function columns(): array
    {
        return [
            'date' => 'Date & time',
            'code' => 'Voucher',
            'type' => 'Type',
            'holder' => 'Holder',
            'face_value' => 'Voucher value',
            'commission' => 'Commission',
            'payout' => 'Cash paid',
            'till' => 'Till',
            'branch' => 'Branch',
            'by' => 'By',
            'approved_by' => 'Approved by',
        ];
    }

    protected function exportRow(Model $record): array
    {
        /** @var VoucherEncashment $record */
        return [
            'date' => $record->encashed_at?->format('Y-m-d H:i:s') ?? '—',
            'code' => $record->voucher?->code ?? '—',
            'type' => $record->voucher?->type?->name ?? '—',
            'holder' => $record->holder_name ?? '',
            'face_value' => round((float) $record->face_value, 2),
            'commission' => round((float) $record->commission_amount, 2),
            'payout' => round((float) $record->payout_amount, 2),
            'till' => $record->session?->till?->name ?? '—',
            'branch' => $record->branch?->name ?? '—',
            'by' => $record->encashedBy?->name ?? '—',
            'approved_by' => $record->approvedBy?->name ?? '',
        ];
    }

    /** @return array{count: int, face: float, commission: float, payout: float} */
    private function totals(): array
    {
        $row = (clone $this->filteredQuery())
            ->reorder()
            ->toBase()
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(face_value), 0) as face, COALESCE(SUM(commission_amount), 0) as commission, COALESCE(SUM(payout_amount), 0) as payout')
            ->first();

        return [
            'count' => (int) ($row->n ?? 0),
            'face' => (float) ($row->face ?? 0),
            'commission' => (float) ($row->commission ?? 0),
            'payout' => (float) ($row->payout ?? 0),
        ];
    }

    public function summary(): array
    {
        $totals = $this->totals();

        return [
            'Vouchers cashed out' => (string) $totals['count'],
            'Voucher value (to claim)' => $this->formatAmount($totals['face']),
            'Commission kept' => $this->formatAmount($totals['commission']),
            'Cash paid out' => $this->formatAmount($totals['payout']),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        /** @var VoucherEncashment $record */
        $label = ($record->encashed_at?->format('d/m H:i') ?? '—')
            .' '.($record->voucher?->code ?? '—')
            .' · '.$this->formatAmount((float) $record->face_value);

        return ['label' => $label, 'value' => $this->formatAmount((float) $record->payout_amount)];
    }

    protected function receiptTotals(): array
    {
        $totals = $this->totals();

        return [
            ['label' => 'Voucher value', 'value' => $this->formatAmount($totals['face'])],
            ['label' => 'Commission kept', 'value' => $this->formatAmount($totals['commission'])],
            ['label' => 'Cash paid out', 'value' => $this->formatAmount($totals['payout'])],
        ];
    }
}
