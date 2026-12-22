<?php

namespace App\Filament\Central\Pages;

use App\Filament\Central\Resources\TenantDatabaseBackupResource;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDatabaseExport;
use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseExportService;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

class DatabaseExportProgress extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'database-exports/{export}';

    protected string $view = 'filament.central.database-export-progress';

    protected static ?string $title = 'Database export';

    #[Locked]
    public TenantDatabaseExport $operation;

    public function mount(string $export): void
    {
        $this->operation = TenantDatabaseExport::query()->useWritePdo()->findOrFail($export);
    }

    public function refreshProgress(): void
    {
        $this->operation->refresh();
    }

    public function getSubheading(): ?string
    {
        $name = Tenant::withTrashed()->useWritePdo()->whereKey($this->operation->tenant_id)->value('name');

        return $name ? "Business: {$name}" : 'Business database export';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cancelExport')->label('Cancel export')->color('danger')
                ->visible(fn () => in_array($this->operation->status, ['queued', 'running'], true))
                ->requiresConfirmation()->modalHeading('Quit this export?')
                ->modalDescription('The export will stop at the next safe checkpoint and its partial files will be removed. Your business data stays unchanged.')
                ->modalSubmitActionLabel('Quit export')->modalCancelActionLabel('Keep processing')
                ->action(function (): void {
                    app(TenantDatabaseExportService::class)->cancel($this->operation);
                    $this->refreshProgress();
                }),
            Action::make('download')->label('Download SQL')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn () => $this->operation->status === 'completed' && $this->operation->backup_id)
                ->url(fn () => route('filament.central.database-backups.download', ['backup' => $this->operation->backup_id ?? 0])),
            Action::make('backups')->label('Database Backups')->url(TenantDatabaseBackupResource::getUrl('index')),
        ];
    }
}
