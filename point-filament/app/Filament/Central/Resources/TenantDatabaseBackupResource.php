<?php

namespace App\Filament\Central\Resources;

use App\Filament\Central\Resources\TenantDatabaseBackupResource\Pages\ListTenantDatabaseBackups;
use App\Filament\Support\TableFilters;
use App\Models\Central\TenantDatabaseBackup;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class TenantDatabaseBackupResource extends Resource
{
    protected static ?string $model = TenantDatabaseBackup::class;

    protected static ?string $navigationLabel = 'Database Backups';

    protected static ?string $modelLabel = 'Database Backup';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->description('Complete business database exports and automatic recovery points saved before imports. Backups are retained until removed by an operator from private storage. Download a SQL file and import it into the selected live or test workspace to restore it. Files contain confidential data. Uploaded images and documents are not bundled.')
            ->columns([
                TextColumn::make('tenant_name')->label('Business')->searchable()->sortable(),
                TextColumn::make('tenant_slug')->label('Workspace')->searchable(),
                TextColumn::make('created_at')->label('Saved at')->dateTime('M j, Y H:i T')->sortable(),
                TextColumn::make('uuid')->label('Backup ID')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reason')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('source_name')->label('Imported business')->placeholder('—'),
                TextColumn::make('operator.email')->label('Operator'),
                TextColumn::make('bytes')->formatStateUsing(fn ($state) => TenantResource::formatBytes((int) $state)),
                TextColumn::make('summary')->label('Rows')->formatStateUsing(fn ($state, $record) => number_format(array_sum($record->summary ?? []))),
                TextColumn::make('sha256')->label('SHA-256')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('tenant_id')->label('Business')->relationship('tenant', 'name')->searchable()->preload(),
                SelectFilter::make('reason')->options(['export' => 'Export', 'before_import' => 'Before import']),
                SelectFilter::make('status')->options(['completed' => 'Completed', 'restored' => 'Restored', 'expired' => 'Expired']),
                TableFilters::date('created_at', 'Created'),
            ])
            ->recordActions([
                Action::make('download')->label('Download SQL')->icon('heroicon-o-arrow-down-tray')
                    ->url(fn (TenantDatabaseBackup $record) => route('filament.central.database-backups.download', $record)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListTenantDatabaseBackups::route('/')];
    }
}
