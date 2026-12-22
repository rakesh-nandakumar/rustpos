<?php

namespace App\Filament\Resources\TillSessionResource\Pages;

use App\Filament\Resources\TillSessionResource;
use Filament\Resources\Pages\ListRecords;

class ListTillSessions extends ListRecords
{
    protected static string $resource = TillSessionResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getTableRecordsPerPageSelectOptions(): array
    {
        return [10, 25, 50, 100];
    }

    protected function getPollingInterval(): ?int
    {
        return 5000; // Auto-refresh every 5 seconds
    }
}
