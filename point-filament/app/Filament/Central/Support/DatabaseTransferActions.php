<?php

namespace App\Filament\Central\Support;

use App\Filament\Central\Pages\DatabaseExportProgress;
use App\Filament\Central\Resources\TenantResource;
use App\Models\Central\Tenant;
use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseExportService;
use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseService;
use App\Services\Tenancy\DatabaseTransfer\TestServerMigrationService;
use App\Services\Tenancy\DatabaseTransfer\TransferCapacity;
use App\Services\Tenancy\DatabaseTransfer\TransferException;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class DatabaseTransferActions
{
    public static function upload(string $name = 'database_file'): FileUpload
    {
        return FileUpload::make($name)
            ->label('Business database (.sql)')
            // SQL dumps have no consistent MIME type across browser/libmagic
            // versions. Check the original extension here; inspect() verifies
            // the archive format and integrity before any import is allowed.
            ->rules(['extensions:sql'])
            ->extraInputAttributes(['accept' => '.sql'])
            ->maxSize((int) config('tenant-database.max_bytes') / 1024)
            ->storeFiles(false)
            ->live()
            ->afterStateUpdated(function ($state, Set $set): void {
                try {
                    $manifest = app(TenantDatabaseService::class)->inspect(self::readUpload($state));
                    $set('database_preview', sprintf('Business: %s | Exported: %s | %s rows across %s tables', $manifest['business'], $manifest['created_at'], number_format(array_sum($manifest['counts'])), count($manifest['counts'])));
                } catch (TransferException $e) {
                    $set('database_preview', 'Cannot import: '.$e->getMessage());
                }
            })
            ->required()
            ->helperText('Use an unchanged Master Control SQL export from the same application schema. Includes all business database rows and settings. Uploaded images/documents are separate files and are not bundled. This file contains confidential data, password hashes and MFA secrets.');
    }

    public static function preview(): Textarea
    {
        return Textarea::make('database_preview')->label('Selected database')->disabled()->dehydrated(false)->rows(2)->columnSpanFull();
    }

    public static function readUpload(mixed $upload): string
    {
        if (is_array($upload)) {
            $upload = array_values($upload)[0] ?? null;
        }
        if (! $upload instanceof UploadedFile || ! $upload->isValid() || strtolower($upload->getClientOriginalExtension()) !== 'sql') {
            throw new TransferException('Select a valid .sql export.');
        }
        if ($upload->getSize() > config('tenant-database.max_bytes')) {
            throw new TransferException('The SQL upload exceeds the size limit.');
        }
        TransferCapacity::reserve((int) $upload->getSize() * 6);
        try {
            // Livewire uploads may be on S3. Their local-looking path is not
            // readable by PHP; get() reads through the upload's storage disk.
            $sql = $upload->get();
        } catch (Throwable $e) {
            throw new TransferException('The SQL upload could not be read. Select the file again and retry.', previous: $e);
        }
        if (! is_string($sql) || $sql === '') {
            throw new TransferException('The SQL upload is empty or unreadable.');
        }
        if (strlen($sql) > config('tenant-database.max_bytes')) {
            throw new TransferException('The SQL upload exceeds the size limit.');
        }

        return $sql;
    }

    public static function export(): Action
    {
        return Action::make('exportDatabase')->label('Export database')->icon('heroicon-o-arrow-down-tray')
            ->requiresConfirmation()
            ->modalHeading('Export business database')->modalSubmitActionLabel('Start export')
            ->modalDescription('Prepare a private SQL backup in the background. You can follow progress, continue working, or cancel while it runs. The file contains confidential business and authentication data. Uploaded images and documents are not bundled.')
            ->action(function (Tenant $record, $livewire) {
                try {
                    $operation = app(TenantDatabaseExportService::class)->start($record, Auth::guard('central')->user());
                    $livewire->redirect(DatabaseExportProgress::getUrl(['export' => $operation->id], panel: 'central'), navigate: false);
                } catch (TransferException $e) {
                    Notification::make()->title('Export refused')->body($e->getMessage())->danger()->persistent()->send();
                }
            });
    }

    /**
     * Replaces this one tenant's data on the test server with its live data.
     * Other tenants and platform data on the test server are not touched.
     * Only on the live instance ({@see TestServerMigrationService::available()}).
     * The confirm button is locked for a few seconds (the shared countdown in
     * tenant/data/confirm-countdown), and the server refuses a confirmation
     * that arrives sooner than that after the modal opened.
     */
    public static function migrateToTestServer(): Action
    {
        $seconds = TestServerMigrationService::CONFIRM_SECONDS;
        $openedKey = fn (Tenant $record): string => 'test-server-migration-opened:'.Auth::guard('central')->id().':'.$record->id;

        return Action::make('migrateToTestServer')
            ->label('Migrate to test server')
            ->icon('heroicon-o-server-stack')
            ->color('danger')
            ->visible(fn (): bool => app(TestServerMigrationService::class)->available())
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('danger')
            ->modalHeading(fn (Tenant $record): string => "Migrate {$record->name} to the test server?")
            ->modalDescription(fn (): string => 'This tenant\'s data in the test server database ('.app(TestServerMigrationService::class)->testDatabaseName().') — its business records, users, access rules and settings — is permanently deleted and replaced by a copy of its live data. Every other tenant on the test server, and the test server\'s own settings, permissions and Master Control admins, stay exactly as they are. Live is only read, never changed. This tenant\'s users sign in to the test server again afterwards. Uploaded images and documents are not copied.')
            ->modalContent(view('filament.central.tenant.data.confirm-countdown', ['seconds' => $seconds]))
            ->mountUsing(function (?Schema $schema, Tenant $record) use ($openedKey): void {
                $schema?->fill();
                Cache::put($openedKey($record), now()->getTimestamp(), 3600);
            })
            ->schema([
                Toggle::make('confirm_wipe')
                    ->label('I understand this tenant\'s data on the test server is replaced')
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel('Replace on test server')
            ->modalSubmitAction(fn (Action $action) => $action->extraAttributes(['x-bind:disabled' => '($store.confirmCountdown ?? 0) > 0']))
            ->action(function (Tenant $record, Action $action) use ($openedKey, $seconds): void {
                $opened = Cache::get($openedKey($record));
                if (! is_int($opened) || now()->getTimestamp() - $opened < $seconds) {
                    Notification::make()->title('Confirmed too quickly')->body("Wait for the {$seconds}-second countdown, then confirm.")->warning()->send();
                    $action->halt();
                }
                Cache::forget($openedKey($record));

                try {
                    $result = app(TestServerMigrationService::class)->migrate($record);
                } catch (TransferException $e) {
                    Notification::make()->title('Migration to the test server failed')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                TenantResource::audit($record, 'tenant.migrated_to_test_server', $result + [
                    'test_database' => app(TestServerMigrationService::class)->testDatabaseName(),
                ]);

                Notification::make()
                    ->title('Migrated to the test server')
                    ->body(sprintf('%s on the test server was replaced with its live data: %s rows across %d tables. Other tenants on the test server were not touched.', $record->name, number_format($result['rows']), $result['tables']))
                    ->success()
                    ->persistent()
                    ->send();
            });
    }

    public static function import(): Action
    {
        return Action::make('importDatabase')->label('Import database')->icon('heroicon-o-arrow-up-tray')->color('warning')
            ->modalHeading('Replace this business database')
            ->modalDescription('This replaces all business data, users, access rules and settings. The destination name, address and live/test identity stay the same. A downloadable backup is saved first. Users must sign in again; imported passwords and MFA apply. Device tokens are invalidated and conflicting passkeys require registration again.')
            ->schema([
                self::upload(),
                self::preview(),
                TextInput::make('confirm_name')->label('Type the destination business name')->required()->rule(fn (Tenant $record) => Rule::in([$record->name])),
                Toggle::make('confirm_replace')->label('I understand this replaces the entire business database')->accepted()->required(),
            ])
            ->modalSubmitActionLabel('Validate, back up & replace')
            ->action(function (Tenant $record, array $data, $livewire): void {
                if (($data['confirm_name'] ?? '') !== $record->name) {
                    throw ValidationException::withMessages(['confirm_name' => 'The destination business name does not match.']);
                }
                try {
                    $sql = self::readUpload($data['database_file'] ?? null);
                    app(TenantDatabaseService::class)->import($record, $sql, Auth::guard('central')->user());
                } catch (TransferException $e) {
                    $schema = $livewire->getSchema($livewire->getMountedActionSchemaName());
                    throw ValidationException::withMessages([
                        $schema->getStatePath().'.database_file' => $e->getMessage(),
                    ]);
                }
                Notification::make()->title('Database imported')->body('The previous database is available in Database Backups. Imported user credentials now apply.')->success()->persistent()->send();
                $livewire->redirect($livewire->getResource()::getUrl('edit', ['record' => $record]), navigate: false);
            });
    }
}
