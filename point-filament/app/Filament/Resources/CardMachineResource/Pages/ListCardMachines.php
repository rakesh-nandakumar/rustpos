<?php

namespace App\Filament\Resources\CardMachineResource\Pages;

use App\Filament\Resources\CardMachineResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCardMachines extends ListRecords
{
    protected static string $resource = CardMachineResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New card machine'),
        ];
    }
}
