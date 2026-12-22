<?php

namespace App\Filament\Resources\SupplierResource\Pages;

use App\Filament\Resources\Concerns\HasKpiHeader;
use App\Filament\Resources\SupplierResource;
use App\Filament\Resources\SupplierResource\Widgets\SupplierOverview;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSuppliers extends ListRecords
{
    use HasKpiHeader;

    protected static string $resource = SupplierResource::class;

    protected static string $kpiWidget = SupplierOverview::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
