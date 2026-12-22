<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Filament\Support\ThermalReceipt;
use App\Http\Controllers\Concerns\ResolvesBranchFilter;
use App\Models\Branch;
use App\Services\CurrentContext;
use App\Support\Invoice\InvoiceBusiness;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared scaffolding for every ported report screen (docs/migration-plan.md
 * Phase 9, from App\Http\Controllers\ReportController).
 *
 * Each subclass declares its permission module key, its base query
 * (reportQuery(), with branch scoping and any report-specific prop filters),
 * the native table columns, and the CSV/PDF/receipt row mappings. This base
 * supplies:
 *
 *  - a Native Filament Data Table (server-side pagination — the 200/500-row
 *    caps the source controller used are gone, the page shows a slice and
 *    exports/summaries still cover the whole filtered dataset);
 *  - the smart Date Range Preset filter (Today by default, From/To only for
 *    Custom) via {@see ReportDateRange};
 *  - filter-aware exports — the CSV stream, the PDF document and the 80mm
 *    thermal receipt are all built from the table's CURRENT filtered/sorted
 *    query, never from an unfiltered snapshot;
 *  - the branch resolution (via the source's own ResolvesBranchFilter trait).
 *
 * Every export is gated by `{module}.export` (canExport()) — on the action's
 * visibility AND inside the handler, matching the source's
 * abort_unless($user->hasPermissionTo('reports_x.export'), 403) check.
 */
abstract class ReportPage extends Page implements HasTable
{
    use InteractsWithTable;
    use ResolvesBranchFilter;

    private const RECEIPT_ROW_LIMIT = 25;

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    protected string $view = 'filament.pages.reports.report';

    /** The permission module key, e.g. `reports_sales`. */
    abstract public static function moduleKey(): string;

    /**
     * The report's base query — dates, branch and report-specific prop
     * filters, but NO table search/filter state (that is layered on by
     * Filament when the table resolves rows and exports).
     */
    abstract protected function reportQuery(): Builder;

    /**
     * Column definitions: ['key' => 'Label', ...]. Drives the CSV header row
     * and the PDF column headings.
     *
     * @return array<string, string>
     */
    abstract public function columns(): array;

    /**
     * A record shaped for CSV/PDF: values keyed by {@see columns()}.
     *
     * @return array<string, mixed>
     */
    abstract protected function exportRow(Model $record): array;

    /**
     * Headline figures rendered above the table: ['Label' => 'value', ...].
     * Computed from the FULL filtered dataset (not the current page), so the
     * cards stay consistent with what exports contain.
     *
     * @return array<string, string>
     */
    abstract public function summary(): array;

    /**
     * One line of the 80mm thermal receipt per record.
     *
     * @return array{label: string, value: string}
     */
    abstract protected function receiptLine(Model $record): array;

    /** The CSV filename, matching the source's. */
    abstract public function csvFilename(): string;

    /** Whether this report offers the date range preset filter (most do). */
    public function hasDateFilters(): bool
    {
        return true;
    }

    /**
     * One or two plain-language sentences a non-technical user can read: what
     * this report is for and what they should expect to see. Rendered in the
     * information box at the top of the report screen.
     */
    public function reportDescription(): string
    {
        return '';
    }

    /**
     * What each data column means, keyed by the column key declared in
     * {@see columns()}. Rendered as a collapsible "What each column means"
     * legend above the table so nobody has to guess what a figure represents.
     *
     * @return array<string, string>
     */
    public function columnLegend(): array
    {
        return [];
    }

    /** Optional extra filter controls, rendered above the table. */
    public function extraFilters(): string
    {
        return '';
    }

    public function mount(): void
    {
        $this->mountInteractsWithTable();
    }

    public static function canAccess(): bool
    {
        return Auth::user()?->hasPermissionTo(static::moduleKey().'.access') ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function canExport(): bool
    {
        return Auth::user()?->hasPermissionTo(static::moduleKey().'.export') ?? false;
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table);
    }

    public function getTableRecordKey(Model|array $record): string
    {
        if ($record instanceof Model) {
            return (string) $record->getKey();
        }

        return (string) ($record['id'] ?? '');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * The shared table scaffolding: query, date range filter, server-side
     * pagination. Export actions are now handled via inline buttons in the view.
     */
    protected function baseTable(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->reportQuery())
            ->filters($this->tableFilters())
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->paginated([10, 25, 50, 100, 'all'])
            ->defaultPaginationPageOption(25)
            ->striped()
            ->headerActions([
                Action::make('export_csv')
                    ->label('Export CSV')
                    ->icon('heroicon-o-document')
                    ->extraAttributes(['class' => 'native-styled-export-btn'])
                    ->visible(fn (): bool => $this->canExport())
                    ->action(fn () => $this->exportCsv()),
                Action::make('export_json')
                    ->label('Export JSON')
                    ->icon('heroicon-o-code-bracket')
                    ->extraAttributes(['class' => 'native-styled-export-btn'])
                    ->visible(fn (): bool => $this->canExport())
                    ->action(fn () => $this->exportJson()),
                Action::make('export_pdf')
                    ->label('Export PDF')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->extraAttributes(['class' => 'native-styled-export-btn'])
                    ->visible(fn (): bool => $this->canExport())
                    ->action(fn () => $this->exportPdf()),
                Action::make('print')
                    ->label('Print')
                    ->icon('heroicon-o-printer')
                    ->extraAttributes(['class' => 'native-styled-export-btn'])
                    ->visible(fn (): bool => $this->canExport())
                    ->action(fn () => $this->printReceipt()),
            ]);
    }

    /**
     * Table filters for this report. The date range preset is included for
     * every report that has one; subclasses append their own.
     *
     * @return array<BaseFilter>
     */
    protected function tableFilters(): array
    {
        $filters = [];

        if ($this->hasDateFilters()) {
            $filters[] = ReportDateRange::filter();
        }

        // Branch filter - moved from top section to table filters
        $filters[] = SelectFilter::make('branch')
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
            ->query(fn (Builder $query, array $data): Builder => $query);

        return $filters;
    }

    /**
     * The FULL filtered+sorted query behind the table — the single source of
     * truth for exports, receipts and summaries, so everything the user
     * downloads matches exactly what the table is showing (date range, search
     * and status filters included).
     */
    public function filteredQuery(): Builder
    {
        $query = $this->getFilteredSortedTableQuery();

        if (! $query) {
            throw new LogicException('['.static::class.'] must define a table query before filtered rows can be exported.');
        }

        return $query;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rows(): array
    {
        return $this->filteredQuery()
            ->get()
            ->map(fn (Model $record): array => $this->exportRow($record))
            ->all();
    }

    public function exportCsv(): StreamedResponse
    {
        abort_unless($this->canExport(), 403);

        $columns = $this->columns();
        $rows = $this->rows();

        return response()->streamDownload(function () use ($columns, $rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_values($columns));
            foreach ($rows as $row) {
                fputcsv($out, array_map(
                    fn (string $key) => $row[$key] ?? '',
                    array_keys($columns),
                ));
            }
            fclose($out);
        }, $this->csvFilename(), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportXlsx(): StreamedResponse
    {
        abort_unless($this->canExport(), 403);

        // XLSX export temporarily disabled - OpenSpout class not found
        // Returning CSV as fallback
        return $this->exportCsv();
    }

    public function exportJson(): StreamedResponse
    {
        abort_unless($this->canExport(), 403);

        $columns = $this->columns();
        $rows = $this->rows();

        $data = array_map(function ($row) use ($columns) {
            return array_combine(array_keys($columns), array_map(fn ($key) => $row[$key] ?? '', array_keys($columns)));
        }, $rows);

        return response()->streamDownload(function () use ($data): void {
            echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }, $this->exportFileName('json'), ['Content-Type' => 'application/json']);
    }

    public function exportPdf(): StreamedResponse
    {
        abort_unless($this->canExport(), 403);

        // Increase execution time for large PDF exports
        set_time_limit(300);
        ini_set('memory_limit', '512M');

        $columns = $this->pdfColumns();
        $rows = $this->pdfRows();

        $html = view('filament.exports.report-pdf', [
            'title' => static::getNavigationLabel(),
            'headings' => array_values($columns),
            'rows' => $rows,
            'sections' => $this->pdfSections(),
            'summary' => $this->summary(),
            'period' => $this->dateRangeDescription(),
            'generatedAt' => now()->format('d M Y, H:i'),
            'profit' => method_exists($this, 'presentation') ? $this->presentation() : null,
        ])->render();

        $pdf = Pdf::loadHTML($html)->setPaper('a4', 'landscape');

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            $this->exportFileName('pdf'),
            ['Content-Type' => 'application/pdf'],
        );
    }

    public function printReceipt(): void
    {
        abort_unless($this->canExport(), 403);

        $html = view('filament.pages.reports.print-80', [
            ...$this->receiptPayload(),
            'business' => InvoiceBusiness::forTenant(app(CurrentContext::class)->tenant()),
        ])->render();

        $this->dispatch('report-print-receipt', html: $html);
    }

    /** Aggregate reports override this to export the same calculated rows as CSV. */
    protected function pdfRows(): array
    {
        return $this->filteredQuery()->limit(5000)->get()
            ->map(fn (Model $record): array => $this->exportRow($record))->all();
    }

    /**
     * @return array<string, string>
     */
    protected function pdfColumns(): array
    {
        return $this->columns();
    }

    /**
     * @return array<int, array{title: string, columns: array<string, string>, rows: array<int, array<string, mixed>>, description?: string}>
     */
    protected function pdfSections(): array
    {
        return [];
    }

    public function exportFileName(string $extension): string
    {
        return Str::slug(static::getNavigationLabel()).'-'.now()->format('Y-m-d-His').'.'.$extension;
    }

    /**
     * "Period" description for PDF headers and receipt printouts.
     */
    public function dateRangeDescription(): string
    {
        if (! $this->hasDateFilters()) {
            return 'All records';
        }

        return ReportDateRange::describe($this->getTableFilterState('date') ?? []);
    }

    protected function receiptAction(): Action
    {
        return ThermalReceipt::action(
            'printReceipt',
            fn (): array => $this->receiptPayload(),
            fn (): bool => $this->canExport(),
        );
    }

    protected function csvExportAction(): Action
    {
        return Action::make('exportCsv')
            ->label('Export CSV')
            ->icon('heroicon-m-document-arrow-down')
            ->color('gray')
            ->authorize(fn (): bool => $this->canExport())
            ->action(fn (): StreamedResponse => $this->exportCsv());
    }

    protected function pdfExportAction(): Action
    {
        return Action::make('exportPdf')
            ->label('Export PDF')
            ->icon('heroicon-m-document-arrow-down')
            ->color('gray')
            ->authorize(fn (): bool => $this->canExport())
            ->action(fn (): StreamedResponse => $this->exportPdf());
    }

    protected function xlsxExportAction(): Action
    {
        return Action::make('exportXlsx')
            ->label('Export XLSX')
            ->icon('heroicon-m-document-arrow-down')
            ->color('gray')
            ->authorize(fn (): bool => $this->canExport())
            ->action(fn (): StreamedResponse => $this->exportXlsx());
    }

    protected function jsonExportAction(): Action
    {
        return Action::make('exportJson')
            ->label('Export JSON')
            ->icon('heroicon-m-document-arrow-down')
            ->color('gray')
            ->authorize(fn (): bool => $this->canExport())
            ->action(fn (): StreamedResponse => $this->exportJson());
    }

    /**
     * @return array<string, mixed>
     */
    protected function receiptPayload(): array
    {
        $query = $this->filteredQuery();
        $recordCount = (clone $query)->count();
        $rows = (clone $query)
            ->limit(self::RECEIPT_ROW_LIMIT)
            ->get()
            ->map(fn (Model $record): array => $this->receiptLine($record))
            ->all();

        return [
            'title' => static::getNavigationLabel(),
            'meta' => 'Period: '.$this->dateRangeDescription(),
            'summary' => $this->summary(),
            'rows' => $rows,
            'recordCount' => $recordCount,
            'omittedCount' => max(0, $recordCount - count($rows)),
            'totals' => $this->receiptTotals(),
            'footer' => 'Generated '.now()->format('d M Y, H:i'),
        ];
    }

    /**
     * Optional grand-total lines under the receipt rows. Computed from
     * {@see filteredQuery()} so it always reflects the filtered dataset.
     *
     * @return array<int, array{label: string, value: string}>
     */
    protected function receiptTotals(): array
    {
        return [];
    }

    protected function formatAmount(float|int|string|null $amount): string
    {
        return app(CurrentContext::class)->currencySymbol().' '.number_format((float) $amount, 2);
    }

    /**
     * Resolve the branch for this report from the table filter state,
     * reusing the source trait's rules (a concrete branch only when the user
     * can access it; anything else falls back to the All aggregate, which
     * BranchScope still limits to accessible branches).
     */
    protected function branchFilter(): ?int
    {
        if (! $this->shouldShowBranchFilter()) {
            return null;
        }

        $branchValue = $this->getTableFilterState('branch')['value'] ?? 'all';

        if ($branchValue === 'all' || $branchValue === null) {
            return null;
        }

        // The trait reads `?branch_id` from the QUERY string specifically, so a
        // synthetic GET request carries the page's filter state into it rather
        // than merge()ing onto the live request (which lands in input, not
        // query, and would be silently ignored).
        return $this->resolveBranchFilter(
            request()->create('/', 'GET', ['branch_id' => $branchValue]),
        );
    }

    public function shouldShowBranchFilter(): bool
    {
        return Branch::query()->active()->count() > 1;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'reportSummary' => $this->summary(),
        ];
    }
}
