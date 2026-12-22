<?php

namespace App\Filament\Resources;

use App\Filament\Exports\TillSessionExporter;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\TillSessionResource\Pages\ListTillSessions;
use App\Filament\Resources\TillSessionResource\Pages\ViewTillSession;
use App\Filament\Support\ReportDateRange;
use App\Filament\Support\ThermalReceipt;
use App\Models\Branch;
use App\Models\Lookups\Status;
use App\Models\Sales\CashMovement;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\CashMovementService;
use App\Support\TillCash;
use App\Services\TillHistoryService;
use App\Support\Invoice\InvoiceBusiness;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ExportAction;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Till History: every shift a till has run, open or closed, with its
 * open-to-close cash story. Each row is one POS session. The detail page
 * shows the full activity log, and every session prints as the same 80mm
 * Z-report the POS prints at close, or as an A4 report / PDF. The list
 * itself exports as Excel/CSV and as a date-range A4 activity report.
 *
 * Read-only, like the cash-movement ledger it sits beside: sessions are only
 * ever opened and closed from the POS terminal (PosSessionService). It
 * shares that ledger's permission module (`pos_cash_movements`): `access`
 * lets a user see till cash history, `export` lets them take it away in
 * bulk. There is no separate `view` verb in that module, so viewing and
 * printing one session ride on `access` as well.
 *
 * Rows follow the branch switcher like every other branch-scoped list
 * (PosSession is BranchScoped), and are further limited to the user's
 * assigned tills when they have explicit till assignments, as on the Tills
 * screen.
 */
class TillSessionResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = PosSession::class;

    protected static ?string $slug = 'till-sessions';

    protected static string $permissionModuleKey = 'pos_cash_movements';

    protected static string $exporter = TillSessionExporter::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|\UnitEnum|null $navigationGroup = 'Point of Sale';

    protected static ?string $navigationLabel = 'Till History';

    protected static ?string $modelLabel = 'till session';

    protected static ?string $pluralModelLabel = 'till sessions';

    protected static ?int $navigationSort = 11;

    /**
     * Beyond this many sessions the date-range report has to leave the
     * per-session activity logs out: DomPDF renders a few thousand table rows
     * slowly enough for the request to time out.
     */
    public const REPORT_DETAIL_LIMIT = 100;

    /** Beyond this many sessions the date-range report is refused outright. */
    public const REPORT_LIMIT = 1000;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
    {
        return static::hasModulePermission('access');
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['till:id,name,identifier,branch_id', 'branch:id,name', 'status:id,code,name', 'openedBy:id,name', 'closedBy:id,name']);

        app(CurrentContext::class)->restrictToAccessibleTills($query, 'pos_sessions.till_id');

        return static::withCashTotals($query);
    }

    /**
     * Adds each session's cash-flow totals, invoice count and sales total as
     * subselects, so the list, the export and the summary printouts get them
     * in the one query instead of loading every cash movement per row.
     *
     * The invoice subselects bypass Invoice's BranchScope on purpose: the
     * session already fixes the branch.
     */
    public static function withCashTotals(Builder $query): Builder
    {
        $movements = fn (): QueryBuilder => DB::table('cash_movements')
            ->whereColumn('cash_movements.pos_session_id', 'pos_sessions.id');

        $invoices = fn (): QueryBuilder => DB::table('invoices')
            ->whereColumn('invoices.pos_session_id', 'pos_sessions.id')
            ->whereNull('invoices.deleted_at');

        return $query
            ->select('pos_sessions.*')
            ->selectSub($movements()->selectRaw('COALESCE(SUM(amount), 0)')->where('source', CashMovement::SOURCE_SALE), 'sales_cash_total')
            ->selectSub($movements()->selectRaw('COALESCE(SUM(amount), 0)')->where('source', CashMovement::SOURCE_REFUND), 'refunds_total')
            ->selectSub($movements()->selectRaw('COALESCE(SUM(amount), 0)')->where('source', CashMovement::SOURCE_MANUAL)->where('type', CashMovement::IN), 'cash_in_total')
            ->selectSub($movements()->selectRaw('COALESCE(SUM(amount), 0)')->where('source', CashMovement::SOURCE_MANUAL)->where('type', CashMovement::OUT), 'cash_out_total')
            ->selectSub($movements()->selectRaw('COALESCE(SUM(amount), 0)')->where('source', CashMovement::SOURCE_VOUCHER)->where('type', CashMovement::OUT), 'voucher_payout_total')
            // Same arithmetic as CashMovementService::expectedBalance(): in
            // adds, out and cash refunds subtract, whatever the source.
            ->selectSub($movements()->selectRaw(
                "COALESCE(SUM(CASE WHEN type = '".CashMovement::IN."' THEN amount ELSE -amount END), 0)"
            ), 'movement_net')
            ->selectSub($invoices()->selectRaw('COUNT(*)'), 'invoice_count')
            ->selectSub($invoices()->selectRaw('COALESCE(SUM(net_total), 0)'), 'sales_total');
    }

    /**
     * The cash that should be in the drawer: frozen at close for a closed
     * session, running (opening float + net movements) for an open one.
     */
    public static function expectedFor(PosSession $session): float
    {
        if (TillCash::normalOnly()) {
            return app(CashMovementService::class)->normalExpectedBalance($session);
        }

        if ($session->expected_balance !== null) {
            return round((float) $session->expected_balance, 2);
        }

        return round((float) $session->opening_balance + (float) ($session->movement_net ?? 0), 2);
    }

    public static function table(Table $table): Table
    {
        $money = fn () => app(CurrentContext::class)->currencyCode();

        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No till sessions found')
            ->emptyStateDescription('A session starts when a till is opened on the POS and ends when it is closed.')
            ->description(static::tableInfoBox('Every time a till was opened and closed, newest first: who opened it, the opening float, cash taken and paid out during the shift, what the drawer should have held, what was counted, and any shortage or overage. Open tills show their running figures. All sessions are listed; pick a date range to narrow it to a day, a week or a month. Click a row for the full open-to-close activity, or print any session on the 80mm printer or on A4, or download it as a PDF. Export the list to Excel/CSV, or download the activity report for what the list is showing as a PDF.'))
            ->columns([
                TextColumn::make('opened_at')
                    ->label('Opened')
                    ->dateTime('d M Y, H:i')
                    ->sortable(),
                TextColumn::make('till.name')
                    ->label('Till')
                    ->searchable()
                    ->description(fn (PosSession $record): ?string => $record->branch?->name),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->state(fn (PosSession $record): string => $record->closed_at === null ? 'Open' : 'Closed')
                    ->color(fn (string $state): string => $state === 'Open' ? 'warning' : 'success'),
                TextColumn::make('openedBy.name')->label('Opened by')->placeholder('—')->searchable(),
                TextColumn::make('closed_at')
                    ->label('Closed')
                    ->dateTime('d M Y, H:i')
                    ->placeholder('Still open')
                    ->sortable(),
                TextColumn::make('closedBy.name')->label('Closed by')->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('opening_balance')
                    ->label('Opening')
                    ->state(fn (PosSession $record): float => TillCash::normalOnly()
                        ? app(CashMovementService::class)->normalOpeningBalance($record)
                        : (float) $record->opening_balance)
                    ->money($money)
                    ->sortable(),
                TextColumn::make('sales_cash_total')->label('Cash sales')->money($money),
                TextColumn::make('refunds_total')->label('Refunds')->money($money)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('cash_in_total')->label('Cash in')->money($money)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('cash_out_total')->label('Cash out')->money($money)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('voucher_payout_total')->label('Voucher cash-outs')->money($money)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('expected')
                    ->label('Expected')
                    ->state(fn (PosSession $record): float => static::expectedFor($record))
                    ->money($money),
                TextColumn::make('closing_balance')->label('Counted')->money($money)->placeholder('—'),
                TextColumn::make('variance')
                    ->money($money)
                    ->placeholder('—')
                    ->sortable()
                    ->weight(fn ($state): ?string => $state !== null && abs((float) $state) > 0.001 ? 'bold' : null)
                    ->color(fn ($state): ?string => match (true) {
                        $state === null => null,
                        (float) $state < -0.001 => 'danger',
                        (float) $state > 0.001 => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('invoice_count')->label('Invoices')->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sales_total')->label('Total sales')->money($money)
                    ->toggleable(),
            ])
            // Newest shift first; the date range below opens on "All Time", so
            // the list is the whole history, not just today.
            ->defaultSort('opened_at', 'desc')
            ->filters([
                ReportDateRange::filter('pos_sessions.opened_at', allowAll: true),
                SelectFilter::make('till_id')->label('Till')->relationship('till', 'name'),
                SelectFilter::make('branch_id')->label('Branch')->relationship('branch', 'name'),
                SelectFilter::make('opened_by')->label('Opened by')->relationship('openedBy', 'name'),
                SelectFilter::make('state')
                    ->label('Status')
                    ->options([Status::SESSION_OPEN => 'Open', Status::SESSION_CLOSED => 'Closed'])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $code) => $q->where(
                            'pos_sessions.status_id',
                            Status::idOf(Status::CTX_POS_SESSION, $code),
                        ),
                    )),
                SelectFilter::make('variance_state')
                    ->label('Variance')
                    ->options([
                        'any' => 'Short or over',
                        'short' => 'Short (less cash than expected)',
                        'over' => 'Over (more cash than expected)',
                        'balanced' => 'Balanced',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'any' => $query->where('pos_sessions.variance', '!=', 0),
                        'short' => $query->where('pos_sessions.variance', '<', 0),
                        'over' => $query->where('pos_sessions.variance', '>', 0),
                        'balanced' => $query->where('pos_sessions.variance', '=', 0),
                        default => $query,
                    }),
            ])
            ->headerActions([])
            ->toolbarActions(static::standardExportBulkActions())
            ->recordActions([
                ActionGroup::make(static::sessionPrintActions())
                    ->label('Print')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->button()
                    ->color('gray')
                    ->size('sm'),
            ]);
    }

    /**
     * Print 80mm / Print A4 / Download PDF for one session. Shared by the
     * list rows and the detail page header.
     *
     * @return array<Action>
     */
    public static function sessionPrintActions(): array
    {
        return [
            Action::make('print80')
                ->label('Print 80mm')
                ->icon(Heroicon::OutlinedPrinter)
                ->url(fn (PosSession $record): string => route('till-sessions.print', ['session' => $record->getKey(), 'paper' => 'thermal80']))
                ->openUrlInNewTab()
                ->authorize(fn (PosSession $record): bool => static::canView($record)),
            Action::make('printA4')
                ->label('Print A4')
                ->icon(Heroicon::OutlinedDocumentText)
                ->url(fn (PosSession $record): string => route('till-sessions.print', ['session' => $record->getKey(), 'paper' => 'a4']))
                ->openUrlInNewTab()
                ->authorize(fn (PosSession $record): bool => static::canView($record)),
            Action::make('downloadPdf')
                ->label('Download PDF')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->url(fn (PosSession $record): string => route('till-sessions.pdf', ['session' => $record->getKey()]))
                ->authorize(fn (PosSession $record): bool => static::canView($record)),
        ];
    }

    /**
     * The A4 till activity report for everything the list currently shows:
     * period totals, one summary row per session, then each session in full
     * on its own page. Downloaded as a PDF.
     */
    public static function activityReportAction(): Action
    {
        return Action::make('activityReport')
            ->label('Activity report (PDF)')
            ->icon(Heroicon::OutlinedDocumentArrowDown)
            ->color('gray')
            ->modalHeading('Till activity report')
            ->modalDescription('An A4 PDF of every till session the list is showing now, using the date range and filters you have applied: period totals, one line per session, then each session from open to close on its own page.')
            ->modalSubmitActionLabel('Download PDF')
            ->modalWidth(Width::Large)
            ->schema([
                Toggle::make('include_activity')
                    ->label('Include each session\'s full activity log')
                    ->helperText('Lists every cash sale, refund, pay-in and pay-out with the drawer balance after it. Leave off for a shorter report with just the totals and the reconciliation of each session. Left out automatically above '.self::REPORT_DETAIL_LIMIT.' sessions.')
                    ->default(true),
            ])
            ->authorize(fn (): bool => static::canExport())
            ->action(function (HasTable $livewire, array $data): ?StreamedResponse {
                abort_unless(static::canExport(), 403);

                $query = $livewire->getTableQueryForExport();
                $count = (clone $query)->toBase()->getCountForPagination();

                if ($count > self::REPORT_LIMIT) {
                    Notification::make()
                        ->title('Too many sessions for one report')
                        ->body("The list has {$count} till sessions. Narrow the date range or filters to ".self::REPORT_LIMIT.' or fewer and try again.')
                        ->danger()
                        ->send();

                    return null;
                }

                // The report reads oldest first, like a ledger.
                $sessions = $query->reorder('pos_sessions.opened_at')->orderBy('pos_sessions.id')->get();
                $showActivity = ($data['include_activity'] ?? true) && $count <= self::REPORT_DETAIL_LIMIT;

                $context = app(CurrentContext::class);
                $period = ReportDateRange::describe($livewire->getTableFilterState('date') ?? []);

                $html = view('pos.print.till-pdf', [
                    'content' => 'pos.print.till-history-a4',
                    'documentTitle' => 'Till activity report — '.$period,
                    'business' => InvoiceBusiness::forTenant($context->tenant()),
                    'report' => app(TillHistoryService::class)->report($sessions),
                    'currencySymbol' => $context->currencySymbol(),
                    'period' => $period,
                    'filters' => static::describeFilters($livewire),
                    'showActivity' => $showActivity,
                    'forPdf' => true,
                ])->render();

                $pdf = Pdf::loadHTML($html)->setPaper('a4', 'portrait')
                    // Embed only the glyphs used; the full DejaVu font is ~800 KB.
                    ->setOption('isFontSubsettingEnabled', true);
                $filename = 'till-activity-report-'.now()->format('Y-m-d-His').'.pdf';

                return response()->streamDownload(
                    fn () => print ($pdf->output()),
                    $filename,
                    ['Content-Type' => 'application/pdf'],
                );
            });
    }

    /**
     * The shared 80mm thermal printout of the list as filtered: one line per
     * session and the period totals.
     */
    public static function printSummaryAction(): Action
    {
        return ThermalReceipt::action(
            'printReceipt',
            fn (HasTable $livewire): array => static::receiptPayload($livewire),
            fn (): bool => static::canExport(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected static function receiptPayload(HasTable $livewire): array
    {
        $sessions = $livewire->getTableQueryForExport()->get();
        $symbol = app(CurrentContext::class)->currencySymbol();
        $money = fn (float $v): string => $symbol.' '.number_format($v, 2);

        $rows = $sessions->map(function (PosSession $s) use ($money): array {
            $variance = $s->variance !== null ? (float) $s->variance : null;

            return [
                'label' => $s->opened_at?->format('d/m/y H:i').' '.($s->till?->name ?? 'Till')
                    .($s->openedBy?->name ? ' · '.$s->openedBy->name : ''),
                'value' => match (true) {
                    $s->closed_at === null => 'Open',
                    $variance === null || abs($variance) < 0.001 => 'Balanced',
                    default => ($variance > 0 ? '+' : '').$money($variance),
                },
            ];
        })->all();

        return [
            'title' => 'Till History',
            'meta' => 'Period: '.ReportDateRange::describe($livewire->getTableFilterState('date') ?? []),
            'rows' => $rows,
            'totals' => [
                ['label' => 'Sessions', 'value' => (string) $sessions->count()],
                ['label' => 'Cash sales', 'value' => $money((float) $sessions->sum('sales_cash_total'))],
                ['label' => 'Cash refunds', 'value' => $money((float) $sessions->sum('refunds_total'))],
                ['label' => 'Cash in', 'value' => $money((float) $sessions->sum('cash_in_total'))],
                ['label' => 'Cash out', 'value' => $money((float) $sessions->sum('cash_out_total'))],
                ['label' => 'Net variance', 'value' => $money((float) $sessions->sum('variance'))],
                ['label' => 'Total sales', 'value' => $money((float) $sessions->sum('sales_total'))],
            ],
            'footer' => 'Generated '.now()->format('d M Y, H:i'),
        ];
    }

    /**
     * The filters (other than the date range, which has its own line) the
     * report was built with, so the printout says what it covers.
     *
     * @return array<int, string>
     */
    protected static function describeFilters(HasTable $livewire): array
    {
        $describe = [
            'till_id' => ['Till', fn ($id): ?string => Till::query()->whereKey($id)->value('name')],
            'branch_id' => ['Branch', fn ($id): ?string => Branch::query()->whereKey($id)->value('name')],
            'opened_by' => ['Opened by', fn ($id): ?string => User::query()->whereKey($id)->value('name')],
            'state' => ['Status', fn ($code): string => $code === Status::SESSION_OPEN ? 'Open' : 'Closed'],
            'variance_state' => ['Variance', fn ($value): string => ucfirst((string) $value)],
        ];

        $lines = [];

        foreach ($describe as $name => [$label, $resolve]) {
            $value = $livewire->getTableFilterState($name)['value'] ?? null;

            if (! blank($value)) {
                $lines[] = $label.': '.($resolve($value) ?? $value);
            }
        }

        return $lines;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTillSessions::route('/'),
            'view' => ViewTillSession::route('/{record}'),
        ];
    }
}
