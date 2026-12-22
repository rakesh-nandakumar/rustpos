<?php

namespace App\Filament\Resources\QueuedSaleResource\Pages;

use App\Filament\Resources\QueuedSaleResource;
use Filament\Resources\Pages\ListRecords;

class ListQueuedSales extends ListRecords
{
    protected static string $resource = QueuedSaleResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
