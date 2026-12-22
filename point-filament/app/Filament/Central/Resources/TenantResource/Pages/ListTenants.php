<?php

namespace App\Filament\Central\Resources\TenantResource\Pages;

use App\Filament\Central\Pages\StorageSettings;
use App\Filament\Central\Resources\TenantResource;
use App\Services\Platform\PlatformCopy;
use App\Services\Platform\PlatformLink;
use App\Services\Platform\PlatformLinkException;
use App\Services\Storage\StorageConfig;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

class ListTenants extends ListRecords
{
    protected static string $resource = TenantResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),

            // The storage columns read cached counters, so a stale figure looks
            // identical to an accurate one. Recalculating belongs next to the
            // numbers it corrects rather than on the settings page.
            Action::make('recalculateStorage')
                ->label('Recalculate storage')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Re-scans the bucket and refreshes every tenant\'s usage figures. On a large bucket this can take a while.')
                ->action(function (): void {
                    Artisan::call('storage:recalculate-usage');

                    Notification::make()
                        ->title('Storage usage recalculated')
                        ->success()
                        ->send();
                }),

            Action::make('storageSettings')
                ->label('Storage settings')
                ->icon(Heroicon::OutlinedCircleStack)
                ->color('gray')
                ->url(StorageSettings::getUrl()),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getTabsContentComponent(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            Actions::make([$this->copyToTestInstanceAction()])->key('platform-actions'),
        ]);
    }

    private function copyToTestInstanceAction(): Action
    {
        return Action::make('copyToTestInstance')
            ->label('Copy database to the test instance')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('warning')
            // Absent on the test instance itself, which runs this same code.
            ->visible(fn (): bool => app(PlatformLink::class)->canPush())
            ->requiresConfirmation()
            ->modalDescription(fn (): string => 'Everything in the test instance is deleted and replaced with a copy of this database. This database is only read. Test instance users are signed out. Keep this page open until it finishes.'.$this->lastCopySummary())
            ->schema([
                Checkbox::make('confirm_replace')
                    ->label('I understand all test instance data will be replaced')
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel('Copy now')
            ->action(function (): void {
                try {
                    $result = app(PlatformCopy::class)->run((int) Auth::guard('central')->id());
                } catch (PlatformLinkException $e) {
                    Notification::make()->title('Copy failed')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                Notification::make()
                    ->title('Database copied to the test instance')
                    ->body(sprintf('%s rows across %s tables.', number_format($result['rows']), number_format($result['tables'])))
                    ->success()
                    ->persistent()
                    ->send();
            });
    }

    /** A proxy can time out before a long copy ends, so the outcome is shown here too. */
    private function lastCopySummary(): string
    {
        $last = app(PlatformCopy::class)->lastRun();

        return $last === null ? '' : sprintf(
            ' Last copy: %s %s.',
            $last['status'] === 'running' ? 'started' : $last['status'],
            Carbon::parse($last['at'])->diffForHumans(),
        );
    }

    /**
     * Total consumption against the platform quota — the shared figure the
     * per-tenant rows are shares of.
     */
    public function getSubheading(): ?string
    {
        $used = StorageSettings::totalUsedBytes();
        $quota = app(StorageConfig::class)->quotaBytes();

        $total = TenantResource::formatBytes($used);

        if ($quota === null) {
            return $total.' of file storage used across all tenants (no platform quota set).';
        }

        return sprintf(
            '%s of %s platform storage used (%s%%).',
            $total,
            TenantResource::formatBytes($quota),
            number_format($quota > 0 ? $used / $quota * 100 : 0, 1),
        );
    }
}
