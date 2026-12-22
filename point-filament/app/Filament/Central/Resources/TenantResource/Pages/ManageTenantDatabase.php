<?php

namespace App\Filament\Central\Resources\TenantResource\Pages;

use App\Filament\Central\Resources\TenantDatabaseBackupResource;
use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Support\DatabaseTransferActions;
use Filament\Actions\Action;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;

class ManageTenantDatabase extends Page
{
    use InteractsWithRecord;

    protected static string $resource = TenantResource::class;

    protected static ?string $navigationLabel = 'Database';

    protected string $view = 'filament.central.tenant.database';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getTitle(): string
    {
        return 'Database — '.$this->record->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            DatabaseTransferActions::export(),
            DatabaseTransferActions::import(),
            DatabaseTransferActions::migrateToTestServer(),
            Action::make('backups')->label('Database Backups')->url(TenantDatabaseBackupResource::getUrl('index', ['filters' => ['tenant_id' => ['value' => $this->record->id]]])),
        ];
    }
}
