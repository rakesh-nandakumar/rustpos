<?php

namespace App\Filament\Resources\ApprovalPasswordResource\Pages;

use App\Filament\Resources\ApprovalPasswordResource;
use Filament\Resources\Pages\ManageRecords;

class ManageApprovalPasswords extends ManageRecords
{
    protected static string $resource = ApprovalPasswordResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ApprovalPasswordResource::createAction(),
        ];
    }
}
