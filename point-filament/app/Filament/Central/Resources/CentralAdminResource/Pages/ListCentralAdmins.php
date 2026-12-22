<?php

namespace App\Filament\Central\Resources\CentralAdminResource\Pages;

use App\Filament\Central\Resources\CentralAdminResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCentralAdmins extends ListRecords
{
    protected static string $resource = CentralAdminResource::class;

    public function getSubheading(): ?string
    {
        return 'Who can operate this master control panel. Every admin here can manage tenants and platform settings — there is no lower permission level — so keep this list to people who need full access.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
