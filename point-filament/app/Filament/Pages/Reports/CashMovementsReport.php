<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Till;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CashMovementsReport extends ReportPage
{
    protected static ?int $navigationSort = 6;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Cash Movements Report';

    protected static ?string $slug = 'isms.cash-movements.index';

    protected static ?string $title = 'Cash Movements Report';

    public static function moduleKey(): string
    {
        return 'pos_cash_movements';
    }

    public function csvFilename(): string
    {
        return 'cash-movements-report.csv';
    }

    public function reportDescription(): string
    {
        return 'This report tracks all cash movements in and out of tills. View cash added or removed by operators, sales and refunds, with amounts, reasons, till and branch information.';
    }

    public function columnLegend(): array
    {
        return [
            'date' => 'The date and time the cash movement occurred.',
            'type' => 'The type of movement: Cash In, Cash Out, or Cash Refund.',
            'source' => 'The source of the movement (e.g., sale, refund, manual).',
            'amount' => 'The amount moved.',
            'reason' => 'The reason for the movement.',
            'till' => 'The till where the movement occurred.',
            'branch' => 'The branch where the movement occurred.',
            'by' => 'The employee who recorded the movement.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $accessibleBranchIds = app(CurrentContext::class)->branches()->pluck('id');

        return CashMovement::query()
            ->whereHas('session', fn (Builder $query): Builder => $query
                ->withoutGlobalScope(BranchScope::class)
                ->whereIn('pos_sessions.branch_id', $accessibleBranchIds)
            )
            ->with(['session.till:id,name', 'session.branch:id,name', 'reason:id,name', 'creator:id,name'])
            ->orderByDesc('created_at');
    }

    protected function tableFilters(): array
    {
        return [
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
            SelectFilter::make('type')->options([
                CashMovement::IN => 'Cash In',
                CashMovement::OUT => 'Cash Out',
                CashMovement::CASH_REFUND => 'Cash Refund',
            ]),
            SelectFilter::make('till_id')
                ->label('Till')
                ->options(function (): array {
                    $context = app(CurrentContext::class);
                    $query = Till::withoutGlobalScope(BranchScope::class)
                        ->whereIn('branch_id', $context->branches()->pluck('id'))
                        ->with('branch:id,name')
                        ->orderBy('name');

                    $context->restrictToAccessibleTills($query, 'tills.id');

                    return $query->get()
                        ->mapWithKeys(fn (Till $till) => [
                            $till->id => $till->name.($till->branch?->name ? ' — '.$till->branch->name : ''),
                        ])
                        ->all();
                })
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $tillId) => $q->whereHas('session', fn ($s) => $s->where('till_id', $tillId)),
                )),
            ReportDateRange::filter('created_at'),
            SelectFilter::make('reason_id')->label('Reason')->relationship('reason', 'name'),
            Filter::make('amount_from')
                ->form([
                    TextInput::make('from')->label('Amount from')->numeric()->prefix('Rs.'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['from'] ?? null, fn (Builder $q, $v) => $q->where('amount', '>=', $v))),
            Filter::make('amount_to')
                ->form([
                    TextInput::make('to')->label('Amount to')->numeric()->prefix('Rs.'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['to'] ?? null, fn (Builder $q, $v) => $q->where('amount', '<=', $v))),
        ];
    }

    public function extraFilters(): string
    {
        return '';
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('created_at')->label('Date')->dateTime()->sortable(),
                TextColumn::make('type')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        CashMovement::IN => 'success',
                        CashMovement::OUT => 'warning',
                        CashMovement::CASH_REFUND => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('source')->badge()->color('gray'),
                TextColumn::make('amount')->label('Amount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('reason.name')->label('Reason')->placeholder('—'),
                TextColumn::make('note')->placeholder('—')->wrap(),
                TextColumn::make('session.till.name')->label('Till')->placeholder('—'),
                TextColumn::make('session.branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('creator.name')->label('By')->placeholder('—'),
            ]);
    }

    public function columns(): array
    {
        return [
            'date' => 'Date',
            'type' => 'Type',
            'source' => 'Source',
            'amount' => 'Amount',
            'reason' => 'Reason',
            'till' => 'Till',
            'branch' => 'Branch',
            'by' => 'By',
        ];
    }

    protected function exportRow(Model $record): array
    {
        return [
            'date' => $record->created_at?->toDateTimeString() ?? '—',
            'type' => $record->type ?? '—',
            'source' => $record->source ?? '—',
            'amount' => (float) ($record->amount ?? 0),
            'reason' => $record->reason?->name ?? '—',
            'till' => $record->session?->till?->name ?? '—',
            'branch' => $record->session?->branch?->name ?? '—',
            'by' => $record->creator?->name ?? '—',
        ];
    }

    public function summary(): array
    {
        $rows = $this->rows();
        $cashIn = array_sum(array_column(array_filter($rows, fn ($r) => ($r['type'] ?? '') === CashMovement::IN), 'amount'));
        $cashOut = array_sum(array_column(array_filter($rows, fn ($r) => ($r['type'] ?? '') === CashMovement::OUT), 'amount'));
        $cashRefund = array_sum(array_column(array_filter($rows, fn ($r) => ($r['type'] ?? '') === CashMovement::CASH_REFUND), 'amount'));

        return [
            'Total Movements' => (string) count($rows),
            'Cash In' => app(CurrentContext::class)->currencySymbol().number_format($cashIn, 2),
            'Cash Out' => app(CurrentContext::class)->currencySymbol().number_format($cashOut, 2),
            'Cash Refunds' => app(CurrentContext::class)->currencySymbol().number_format($cashRefund, 2),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        $date = $record->created_at?->format('d/m/y H:i') ?? '—';
        $type = ucfirst(str_replace('_', ' ', $record->type ?? ''));
        $reason = $record->reason?->name ? ' · '.$record->reason->name : '';
        $till = $record->session?->till?->name ? ' · '.$record->session->till->name : '';
        $amount = ($record->type === CashMovement::IN ? '+' : '-').$this->formatAmount((float) ($record->amount ?? 0));

        return ['label' => $date.' '.$type.$reason.$till, 'value' => $amount];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->rows();
        $cashIn = array_sum(array_column(array_filter($rows, fn ($r) => ($r['type'] ?? '') === CashMovement::IN), 'amount'));
        $cashOut = array_sum(array_column(array_filter($rows, fn ($r) => ($r['type'] ?? '') === CashMovement::OUT), 'amount'));
        $cashRefund = array_sum(array_column(array_filter($rows, fn ($r) => ($r['type'] ?? '') === CashMovement::CASH_REFUND), 'amount'));
        $currencySymbol = app(CurrentContext::class)->currencySymbol();

        return [
            ['label' => 'Cash In', 'value' => $currencySymbol.' '.number_format($cashIn, 2)],
            ['label' => 'Cash Out', 'value' => $currencySymbol.' '.number_format($cashOut, 2)],
            ['label' => 'Cash Refunds', 'value' => $currencySymbol.' '.number_format($cashRefund, 2)],
        ];
    }
}
