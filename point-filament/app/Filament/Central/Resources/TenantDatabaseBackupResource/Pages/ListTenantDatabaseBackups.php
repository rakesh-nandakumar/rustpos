<?php

namespace App\Filament\Central\Resources\TenantDatabaseBackupResource\Pages;

use App\Filament\Central\Resources\TenantDatabaseBackupResource;
use Filament\Resources\Pages\ListRecords;

class ListTenantDatabaseBackups extends ListRecords
{
    protected static string $resource = TenantDatabaseBackupResource::class;
}
