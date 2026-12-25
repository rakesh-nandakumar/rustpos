<?php

/**
 * Writes what each exporter of the tenant's panel makes of the demo data, as CSV, for
 * `cargo test --test panels exports`. KIT_ROOT picks a work copy to write into.
 */

use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Models\Export;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

require __DIR__.'/boot.php';

$root = str_replace('\\', '/', realpath(getenv('KIT_ROOT') ?: __DIR__.'/../../..'));
$target = "{$root}/tests/panels/exports";
@mkdir($target, recursive: true);
boot_kit(__DIR__.'/../../../../point-filament');

// Approved to retire: nothing uses them.
$retired = ['MainCategoryExporter', 'SubCategoryExporter', 'ProductBundleExporter', 'ProductSerialExporter', 'StockTransferExporter',
    'StockAdjustmentExporter', 'StockBatchExporter', 'LoyaltyProgramExporter', 'CashMovementExporter', 'ReturnDocExporter'];

DB::beginTransaction();
as_admin(function () use ($root, $target, $retired): void {
    if (is_file($seed = "{$root}/tests/panels/screens/seed.sql")) {
        DB::unprepared(file_get_contents($seed));
    }
    Filament::setCurrentPanel(Filament::getPanel('app'));
    app(App\Services\CurrentContext::class)->setAllBranches();
    foreach (glob(app_path('Filament/Exports/*.php')) as $file) {
        $name = basename($file, '.php');
        $class = "App\\Filament\\Exports\\{$name}";
        if (in_array($name, $retired, true) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }
        try {
            $columns = $class::getVisibleColumns();
            $exporter = new $class(new Export, array_fill_keys(array_map(fn (ExportColumn $column) => $column->getName(), $columns), ''), []);
            // As the export's job asks for its rows.
            $query = $class::modifyQuery($name === 'TillSessionExporter' ? App\Filament\Resources\TillSessionResource::getEloquentQuery() : $class::getModel()::query());
            foreach ($columns as $column) {
                $column->applyRelationshipAggregates($query);
                $column->applyEagerLoading($query);
            }
            $rows = $query->orderBy($query->getModel()->getQualifiedKeyName())->limit(150)->get();
            $csv = fopen('php://temp', 'r+');
            fputcsv($csv, array_map(fn (ExportColumn $column) => $column->getLabel(), $columns));
            foreach ($rows as $row) {
                fputcsv($csv, array_map(fn ($value) => (string) $value, $exporter($row)));
            }
            rewind($csv);
            file_put_contents("{$target}/{$name}.csv", stream_get_contents($csv));
            echo "{$name} {$rows->count()}\n";
        } catch (Throwable $error) {
            fwrite(STDERR, "{$name}: {$error->getMessage()} @ {$error->getFile()}:{$error->getLine()}\n");
        }
    }
});
DB::rollBack();
