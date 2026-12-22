<?php

namespace App\Filament\Resources\BinCardResource\Pages;

use App\Filament\Resources\BinCardResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Export (CSV/Excel/PDF) is the table's own standardExportActions() —
 * see BinCardResource::table() — not a page-level action. It used to be a
 * hand-rolled CSV-only `export` action here; StockMovementExporter now
 * carries the same SKU/Direction columns that button added, so nothing was
 * lost by switching to the standard one.
 */
class ListBinCard extends ListRecords
{
    protected static string $resource = BinCardResource::class;
}
