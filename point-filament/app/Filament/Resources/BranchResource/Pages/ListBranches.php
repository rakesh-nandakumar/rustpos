<?php

namespace App\Filament\Resources\BranchResource\Pages;

use App\Filament\Resources\BranchResource;
use Filament\Resources\Pages\ListRecords;

class ListBranches extends ListRecords
{
    protected static string $resource = BranchResource::class;

    protected function getHeaderActions(): array
    {
        // No create action: matches the source app, which does not expose
        // branch creation on the tenant panel (see BranchResource docblock).
        return [];
    }
}
