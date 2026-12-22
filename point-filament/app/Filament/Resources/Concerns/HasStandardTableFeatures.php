<?php

namespace App\Filament\Resources\Concerns;

use App\Filament\Support\LiveTableFilters;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every Resource using this trait declares:
 *
 *   protected static string $exporter = \App\Filament\Exports\XxxExporter::class;
 *
 * and adds standardExportActions()/standardExportBulkActions() to its own
 * table()'s ->headerActions()/->toolbarActions() (see ProductResource for the
 * pattern). Excel/CSV go through Filament's own queued export system (hence
 * the Exporter class). PDF is a separate, synchronous action here — Filament's
 * native exporter does not produce PDF — reusing the SAME Exporter's declared
 * columns (name + label) rather than a third, independent column list, and
 * rendering through one shared Blade view
 * (resources/views/filament/exports/table-pdf.blade.php) instead of a bespoke
 * template per Resource.
 *
 * All three exports (Excel/CSV header action, Excel/CSV bulk action, PDF) are
 * gated by {@see canExport()} — `{module}.export` by default. Bulk data
 * extraction is a materially different capability from reading a listing, so
 * `access` alone must never be enough: without this gate any user who could
 * open a listing could download the whole table (and the modules that DID
 * define an `.export` permission only enforced it on their own hand-rolled CSV
 * button, leaving these three as an open side door around it).
 */
trait HasStandardTableFeatures
{
    /**
     * The global table ergonomics every listing shares — applied by the
     * resource's table() so a cashier's filters and search survive a reload,
     * and zebra striping keeps the eye on the row. When filters apply is set
     * for every table at once: {@see LiveTableFilters}.
     */
    public static function standardTableDefaults(Table $table): Table
    {
        return $table
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->striped();
    }

    /**
     * The small explanation box shown at the top of a listing table, under the
     * heading. Every data table should say what it contains, where the data
     * comes from and what the user can do there — see the table's
     * `->description(static::tableInfoBox(...))` call.
     */
    public static function tableInfoBox(string $text): View
    {
        return view('filament.partials.table-info-box', ['text' => $text]);
    }

    /**
     * The row-wide click target: the whole row navigates to the View page when
     * the resource has one, else to Edit where no View exists. Kills the
     * hunt-for-the-eye-icon problem globally. A resource whose rows must not
     * navigate (e.g. rows that carry destructive quick actions) simply omits
     * this from its table().
     *
     * @return Closure(Model): ?string
     */
    public static function standardRecordUrl(?string $preferredPage = null): Closure
    {
        return function (Model $record) use ($preferredPage): ?string {
            $page = $preferredPage ?? (static::hasPage('view') ? 'view' : 'edit');

            // A resource with neither a View nor an Edit page (read-only
            // listings like Bin Card) simply has no clickable rows.
            if (! static::hasPage($page)) {
                return null;
            }

            return match ($page) {
                'view' => static::canView($record) ? static::getUrl('view', ['record' => $record]) : null,
                'edit' => static::canEdit($record) ? static::getUrl('edit', ['record' => $record]) : null,
                default => null,
            };
        };
    }

    /**
     * @return array<Action>
     */
    public static function standardExportActions(): array
    {
        $actions = [];
        $hasExporter = false;

        // Only add export actions if the resource has an exporter defined
        try {
            $exporter = static::exporter();
            if ($exporter && class_exists($exporter)) {
                $hasExporter = true;
                $actions[] = ExportAction::make('export_json')
                    ->label('Export JSON')
                    ->exporter($exporter)
                    ->icon('heroicon-o-code-bracket')
                    ->extraAttributes(['class' => 'native-styled-export-btn'])
                    ->authorize(fn (): bool => static::canExport());
                $actions[] = static::pdfExportAction()->extraAttributes(['class' => 'native-styled-export-btn']);
                $actions[] = static::csvExportAction()->extraAttributes(['class' => 'native-styled-export-btn']);
            }
        } catch (\Throwable $e) {
            // Resource doesn't have an exporter, skip export actions
        }

        // Always add Print button - doesn't require export permission for resources without exporters
        $actions[] = Action::make('print')
            ->label('Print')
            ->icon('heroicon-o-printer')
            ->extraAttributes(['class' => 'native-styled-export-btn', 'onclick' => 'window.print()'])
            ->authorize(fn (): bool => $hasExporter ? static::canExport() : true);

        return $actions;
    }

    /**
     * @return array<ExportBulkAction>
     */
    public static function standardExportBulkActions(): array
    {
        try {
            $exporter = static::exporter();
            if ($exporter && class_exists($exporter)) {
                return [
                    ExportBulkAction::make()
                        ->exporter($exporter)
                        ->authorize(fn (): bool => static::canExport()),
                ];
            }
        } catch (\Throwable $e) {
            // Resource doesn't have an exporter, skip bulk export
        }

        return [];
    }

    /**
     * The permission every export on this Resource requires. Resources whose
     * module has no `export` action of its own override this to point at the
     * verb that does govern the module (see TillResource).
     */
    public static function canExport(): bool
    {
        return Auth::user()?->hasPermissionTo(static::$permissionModuleKey.'.export') ?? false;
    }

    /**
     * @return class-string<Exporter>
     */
    protected static function exporter(): string
    {
        return static::$exporter;
    }

    public static function pdfExportAction(): Action
    {
        return Action::make('exportPdf')
            ->label('Export PDF')
            ->icon('heroicon-m-document-arrow-down')
            ->color('gray')
            // ->authorize() rather than ->visible(): both hide the button, but
            // only authorize() also makes Filament refuse to mount the action,
            // so a crafted Livewire call cannot reach ->action() either.
            ->authorize(fn (): bool => static::canExport())
            ->action(function (HasTable $livewire): StreamedResponse {
                // Belt and braces at the point the file is actually produced.
                abort_unless(static::canExport(), 403);

                $columns = static::exporter()::getVisibleColumns();
                $records = $livewire->getFilteredSortedTableQuery()->get();
                $columnMap = array_fill_keys(array_map(
                    fn (ExportColumn $column): string => $column->getName(),
                    $columns,
                ), '');
                $exporterClass = static::exporter();
                $exporter = new $exporterClass(new Export, $columnMap, []);

                $headings = array_map(
                    fn (ExportColumn $column): string => $column->getLabel() ?? $column->getName(),
                    $columns,
                );

                $rows = $records->map(fn ($record): array => array_map(
                    static::formatPdfCellValue(...),
                    $exporter($record),
                ))->all();

                $html = view('filament.exports.table-pdf', [
                    'title' => static::getPluralModelLabel(),
                    'headings' => $headings,
                    'rows' => $rows,
                ])->render();

                $pdf = Pdf::loadHTML($html)->setPaper('a4', 'landscape');
                $filename = Str::slug(static::getPluralModelLabel()).'-'.now()->format('Y-m-d-His').'.pdf';

                return response()->streamDownload(
                    fn () => print ($pdf->output()),
                    $filename,
                    ['Content-Type' => 'application/pdf'],
                );
            });
    }

    public static function csvExportAction(): Action
    {
        return Action::make('exportCsv')
            ->label('Export CSV')
            ->icon('heroicon-o-document')
            ->color('gray')
            ->authorize(fn (): bool => static::canExport())
            ->action(function (HasTable $livewire): StreamedResponse {
                abort_unless(static::canExport(), 403);

                $columns = static::exporter()::getVisibleColumns();
                $records = $livewire->getFilteredSortedTableQuery()->get();
                $columnMap = array_fill_keys(array_map(
                    fn (ExportColumn $column): string => $column->getName(),
                    $columns,
                ), '');
                $exporterClass = static::exporter();
                $exporter = new $exporterClass(new Export, $columnMap, []);

                $headings = array_map(
                    fn (ExportColumn $column): string => $column->getLabel() ?? $column->getName(),
                    $columns,
                );

                $rows = $records->map(fn ($record): array => array_map(
                    static::formatCsvCellValue(...),
                    $exporter($record),
                ))->all();

                $csv = fopen('php://temp', 'r+');
                fputcsv($csv, $headings);
                foreach ($rows as $row) {
                    fputcsv($csv, $row);
                }
                rewind($csv);
                $content = stream_get_contents($csv);
                fclose($csv);

                $filename = Str::slug(static::getPluralModelLabel()).'-'.now()->format('Y-m-d-His').'.csv';

                return Response::streamDownload(
                    function () use ($content) {
                        echo $content;
                    },
                    $filename,
                    ['Content-Type' => 'text/csv'],
                );
            });
    }

    protected static function formatCsvCellValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if ($value instanceof CarbonInterface) {
            return $value->format('Y-m-d H:i');
        }

        if ($value === null || $value === '') {
            return '';
        }

        return (string) $value;
    }

    protected static function formatPdfCellValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if ($value instanceof CarbonInterface) {
            return $value->format('Y-m-d H:i');
        }

        if ($value === null || $value === '') {
            return '—';
        }

        return (string) $value;
    }
}
