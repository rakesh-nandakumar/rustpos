<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\ProductSerialResource\Pages\ListProductSerials;
use App\Filament\Resources\ProductSerialResource\Pages\ViewProductSerial;
use App\Filament\Support\Chip;
use App\Filament\Support\Perm;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\SerialRepairHistory;
use App\Models\Lookups\Status;
use App\Services\AuditLog;
use App\Services\SerialService;
use App\Support\ReasonOptions;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ported from App\Http\Controllers\Isms\ProductSerialController +
 * SerialService (docs/migration-plan.md Phase 4). Read-only + status-change
 * actions — serials are only ever created via GRN confirmation, matching the
 * source (no create/edit route). "Complete Repair" resolves the serial's
 * most recent open (completed_at null) repair record, since the source's
 * route takes an explicit {repair} id from its own repair-history UI, which
 * this simpler action list doesn't reproduce 1:1 — same end effect
 * (SerialService::completeRepair() unchanged), simpler selection UI.
 */
class ProductSerialResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = ProductSerial::class;

    protected static string $permissionModuleKey = 'inventory_serials';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedHashtag;

    protected static string|\UnitEnum|null $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'Serial Numbers';

    protected static ?int $navigationSort = 50;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No serial numbers yet')
            ->emptyStateDescription('Serial-tracked products will appear here once received.')
            ->description(static::tableInfoBox('One row per serial number — each serial is a single physical item tracked from receipt to sale, return, repair or write-off. Filter by product or status, search by serial number, open a row for its history, or use row actions to mark a unit lost or damaged, write it off, or begin and complete a repair.'))
            ->columns([
                Chip::documentNumber('serial_number', 'Serial #')->searchable(),
                TextColumn::make('product.name')->searchable(),
                TextColumn::make('branch.name')->placeholder('—'),
                TextColumn::make('status.name')
                    ->badge()
                    ->color(fn (ProductSerial $record): string => StatusLookup::colorOfStatus($record->status)),
            ])
            ->filters([
                TableFilters::text('serial', 'Serial #', 'serial_number', 'Serial number'),
                SelectFilter::make('product_id')
                    ->relationship('product', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('status_id')
                    ->label('Status')
                    ->options(fn () => StatusLookup::forContext(Status::CTX_PRODUCT_SERIAL)->pluck('name', 'id'))
                    ->searchable()
                    ->preload(),
                SelectFilter::make('branch_id')
                    ->label('Branch')
                    ->relationship('branch', 'name')
                    ->searchable()
                    ->preload(),
                Filter::make('created_at')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('from')->label('From')->inlineLabel(false),
                        DatePicker::make('to')->label('To')->inlineLabel(false),
                    ])
                    ->columns(2)
                    ->query(fn ($query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                Action::make('view')
                    ->url(fn (ProductSerial $record): string => ViewProductSerial::getUrl(['record' => $record]))
                    ->visible(fn (ProductSerial $record): bool => static::canView($record)),
                Action::make('mark_lost')
                    ->label('Mark Lost')
                    ->visible(fn (): bool => Perm::can('inventory_serials', 'manage'))
                    ->requiresConfirmation()
                    ->schema([Textarea::make('notes')->maxLength(500)->helperText('Optional — what happened and any details worth remembering.')])
                    ->action(function (ProductSerial $record, array $data): void {
                        app(SerialService::class)->markLost($record, $data['notes'] ?? '');
                        AuditLog::record('serial.lost', $record, ['serial_number' => $record->serial_number, 'notes' => $data['notes'] ?? null]);
                        Notification::make()->title('Serial marked as lost.')->success()->send();
                    }),
                Action::make('mark_damaged')
                    ->label('Mark Damaged')
                    ->visible(fn (): bool => Perm::can('inventory_serials', 'manage'))
                    ->requiresConfirmation()
                    ->schema([Textarea::make('notes')->maxLength(500)->helperText('Optional — what is wrong with this unit and any details worth remembering.')])
                    ->action(function (ProductSerial $record, array $data): void {
                        app(SerialService::class)->markDamaged($record, $data['notes'] ?? '');
                        AuditLog::record('serial.damaged', $record, ['serial_number' => $record->serial_number, 'notes' => $data['notes'] ?? null]);
                        Notification::make()->title('Serial marked as damaged.')->success()->send();
                    }),
                Action::make('write_off')
                    ->label('Write Off')
                    ->color('danger')
                    ->visible(fn (): bool => Perm::can('inventory_serials', 'manage'))
                    ->requiresConfirmation()
                    ->schema([
                        Select::make('reason')
                            ->label('Reason')
                            ->options(ReasonOptions::serialWriteOff())
                            ->required()
                            ->live()
                            ->helperText('Why this unit is being written off — recorded permanently on the serial.'),
                        Textarea::make('reason_detail')
                            ->label(fn (Get $get): string => $get('reason') === ReasonOptions::OTHER ? 'Describe the reason (required)' : 'Details (optional)')
                            ->maxLength(500)
                            ->visible(fn (Get $get): bool => blank($get('reason')) || $get('reason') === ReasonOptions::OTHER)
                            ->required(fn (Get $get): bool => $get('reason') === ReasonOptions::OTHER),
                    ])
                    ->action(function (ProductSerial $record, array $data): void {
                        $reason = ReasonOptions::combine($data['reason'] ?? null, $data['reason_detail'] ?? null, ReasonOptions::serialWriteOff()) ?? '';
                        app(SerialService::class)->writeOff($record, $reason);
                        AuditLog::record('serial.written_off', $record, ['serial_number' => $record->serial_number, 'reason' => $reason]);
                        Notification::make()->title('Serial written off.')->success()->send();
                    }),
                Action::make('begin_repair')
                    ->label('Begin Repair')
                    ->visible(fn (ProductSerial $record): bool => Perm::can('inventory_serials', 'repair') && $record->status?->code !== Status::SERIAL_UNDER_REPAIR)
                    ->schema([
                        Textarea::make('description')->required()->maxLength(1000)->helperText('What is wrong with the unit — recorded on the repair record.'),
                        DatePicker::make('started_at')->required()->default(now()),
                        TextInput::make('repaired_by')->maxLength(100)->helperText('Who is doing the repair (name or staff).'),
                        Textarea::make('notes')->maxLength(500)->helperText('Optional — extra details for the repair.'),
                    ])
                    ->action(function (ProductSerial $record, array $data): void {
                        app(SerialService::class)->beginRepair($record, $data);
                        AuditLog::record('serial.repair_started', $record, ['serial_number' => $record->serial_number, 'description' => $data['description']]);
                        Notification::make()->title('Repair started.')->success()->send();
                    }),
                Action::make('complete_repair')
                    ->label('Complete Repair')
                    ->visible(fn (ProductSerial $record): bool => Perm::can('inventory_serials', 'repair') && $record->status?->code === Status::SERIAL_UNDER_REPAIR)
                    ->schema([
                        Select::make('outcome')->options([
                            'repaired' => 'Repaired',
                            'unrepairable' => 'Unrepairable',
                            'returned_to_customer' => 'Returned to Customer',
                        ])
                            ->required()
                            ->helperText('What happened to the unit: it works again, it cannot be fixed, or it goes back to the customer.'),
                        Textarea::make('notes')->maxLength(500)->helperText('Optional — details about how the repair went.'),
                    ])
                    ->action(function (ProductSerial $record, array $data): void {
                        $repair = SerialRepairHistory::where('product_serial_id', $record->id)
                            ->whereNull('completed_at')
                            ->latest('started_at')
                            ->first();

                        if (! $repair) {
                            Notification::make()->title('No open repair found for this serial.')->danger()->send();

                            return;
                        }

                        app(SerialService::class)->completeRepair($repair, $data['outcome'], $data['notes'] ?? null, (int) ($repair->branch_id ?? $record->branch_id ?? 0));
                        AuditLog::record('serial.repair_completed', $record, ['serial_number' => $record->serial_number, 'outcome' => $data['outcome']]);
                        Notification::make()->title('Repair completed.')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductSerials::route('/'),
            'view' => ViewProductSerial::route('/{record}'),
        ];
    }
}
