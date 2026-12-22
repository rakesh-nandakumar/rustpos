<?php

namespace App\Filament\Resources;

use App\Filament\Exports\CardMachineExporter;
use App\Filament\Resources\CardMachineResource\Pages\CreateCardMachine;
use App\Filament\Resources\CardMachineResource\Pages\EditCardMachine;
use App\Filament\Resources\CardMachineResource\Pages\ListCardMachines;
use App\Filament\Resources\CardMachineResource\Pages\ViewCardMachine;
use App\Filament\Resources\CardMachineResource\RelationManagers\MovementsRelationManager;
use App\Filament\Resources\CardMachineResource\RelationManagers\SettlementsRelationManager;
use App\Filament\Resources\Concerns\AssertsBranchAccess;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Support\Perm;
use App\Filament\Support\RelationSelect;
use App\Models\Sales\CardMachine;
use App\Models\Sales\CardMachineMovement;
use App\Services\AuditLog;
use App\Services\CardMachineService;
use App\Services\CurrentContext;
use App\Support\ReasonOptions;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The bank card terminals at the counter, kept like the tills keep their cash
 * drawers — see App\Services\CardMachineService and docs/card-machines.md.
 *
 * Each machine shows the balance it is expected to hold (card payments taken
 * on it, less reversals, refunds and settlements). "Settle" takes a
 * batch settled to the bank (or money withdrawn) off it against what was
 * expected, with a reason for any difference; "Adjust balance" corrects it by
 * hand, also with a reason.
 *
 * Permissions (module `pos_card_machines`): access / view the machines and
 * their statements, create / edit / delete the machines, settle, adjust,
 * export.
 */
class CardMachineResource extends Resource
{
    use AssertsBranchAccess;
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = CardMachine::class;

    protected static string $permissionModuleKey = 'pos_card_machines';

    protected static string $exporter = CardMachineExporter::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|\UnitEnum|null $navigationGroup = 'Point of Sale';

    protected static ?string $navigationLabel = 'Card Machines';

    protected static ?string $modelLabel = 'Card Machine';

    protected static ?string $pluralModelLabel = 'Card Machines';

    protected static ?int $navigationSort = 11;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Card machine')
                ->description('A card machine is a bank card terminal at the counter. Once a branch has one, every card payment at its tills names the machine it was taken on, so each machine\'s takings can be checked against what the bank settles.')
                ->schema([
                    TextInput::make('identifier')
                        ->label('Identifier')
                        ->disabled()
                        ->dehydrated(false)
                        ->placeholder('Generated automatically')
                        ->helperText('A short code for this machine in reports. Assigned when the machine is saved.'),
                    TextInput::make('name')
                        ->required()
                        ->maxLength(100)
                        ->placeholder('Front counter')
                        ->helperText('What the cashier sees when asked which machine a card was paid on.'),
                    RelationSelect::make(
                        name: 'branch_id',
                        relationship: 'branch',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )->label('Branch')
                        ->required()
                        ->helperText('The branch whose tills use this machine.'),
                    TextInput::make('provider')
                        ->label('Bank / provider')
                        ->maxLength(100)
                        ->placeholder('Commercial Bank'),
                    TextInput::make('terminal_id')
                        ->label('Terminal ID (TID)')
                        ->maxLength(50)
                        ->helperText('Printed on every slip — matches a settlement to this machine.'),
                    TextInput::make('merchant_id')
                        ->label('Merchant ID (MID)')
                        ->maxLength(50),
                    Textarea::make('notes')->maxLength(500)->rows(2)->columnSpanFull(),
                    Toggle::make('is_active')
                        ->label('Active')
                        ->default(true)
                        ->helperText('ON: cashiers can pick this machine for a card payment. OFF: it is no longer offered; its balance and history stay.'),
                    Toggle::make('is_ta_machine')
                        ->label('Archive machine')
                        ->default(false)
                        ->helperText('ON: a POS sale paid on this machine is automatically added to Archived Invoices and left out of normal invoice lists and reports.'),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();

        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No card machines yet')
            ->emptyStateDescription('Add the bank card terminals at your counters. Until a branch has one, card payments there are taken without naming a machine.')
            ->description(static::tableInfoBox('The card terminals at your branches and what each is expected to hold: every card payment taken on it, less payments reversed, card refunds and what has been settled to the bank. Click a machine for its statement and settlements, to record a settlement or to adjust its balance.'))
            ->columns([
                TextColumn::make('identifier')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->sortable()
                    ->description(fn (CardMachine $record): ?string => $record->provider),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('terminal_id')->label('TID')->placeholder('—')->toggleable(),
                TextColumn::make('expected_balance')
                    ->label('Expected balance')
                    ->money($currency)
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('last_settled_at')
                    ->label('Last settled')
                    ->dateTime('d M Y, H:i')
                    ->placeholder('Never')
                    ->sortable(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('branch_id')->label('Branch')->relationship('branch', 'name'),
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->headerActions(static::standardExportActions())
            ->recordActions([
                static::settleAction(),
                EditAction::make(),
                DeleteAction::make()
                    ->before(function (CardMachine $record, DeleteAction $action): void {
                        // A machine still holding money the bank has not
                        // settled cannot simply disappear from the books.
                        if (abs(app(CardMachineService::class)->expectedBalance($record)) > 0.001) {
                            Notification::make()
                                ->title('Settle this machine first')
                                ->body('It still has an expected balance. Record its settlement (or adjust it to nothing) before deleting it — or switch it off instead.')
                                ->danger()
                                ->send();
                            $action->halt();
                        }

                        AuditLog::record('card_machine.deleted', $record, [
                            'name' => $record->name,
                            'description' => 'Deleted card machine "'.$record->name.'".',
                        ]);
                    }),
            ]);
    }

    /**
     * Every machine row carries its expected balance and last settlement,
     * worked out in the same query as the list (one subquery each).
     */
    public static function getEloquentQuery(): Builder
    {
        $balance = DB::table('card_machine_movements')
            ->selectRaw("COALESCE(SUM(CASE WHEN type = '".CardMachineMovement::IN."' THEN amount ELSE -amount END), 0)")
            ->whereColumn('card_machine_movements.card_machine_id', 'card_machines.id');

        $lastSettled = DB::table('card_machine_settlements')
            ->selectRaw('MAX(settled_at)')
            ->whereColumn('card_machine_settlements.card_machine_id', 'card_machines.id');

        return parent::getEloquentQuery()
            ->select('card_machines.*')
            ->selectSub($balance, 'expected_balance')
            ->selectSub($lastSettled, 'last_settled_at');
    }

    /**
     * "Settle": a batch settled to the bank (or money withdrawn)
     * off the machine, against what it was expected to hold.
     */
    public static function settleAction(): Action
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();
        $expected = fn (CardMachine $record): float => app(CardMachineService::class)->expectedBalance($record);
        $differs = fn (Get $get, CardMachine $record): bool => is_numeric($get('settled_amount'))
            && abs(round((float) $get('settled_amount'), 2) - $expected($record)) > 0.001;

        return Action::make('settle')
            ->label('Settle')
            ->icon(Heroicon::OutlinedBuildingLibrary)
            ->color('success')
            ->visible(fn (CardMachine $record): bool => Perm::can('pos_card_machines', 'settle') && ! $record->trashed())
            ->modalHeading(fn (CardMachine $record): string => 'Settle '.$record->name)
            ->modalDescription('Record a batch settled to the bank, or money withdrawn off this machine. Enter the total from the terminal\'s settlement slip; any difference from the expected balance needs a reason.')
            ->modalSubmitActionLabel('Record settlement')
            ->fillForm(fn (CardMachine $record): array => [
                'settled_amount' => number_format(max(0, $expected($record)), 2, '.', ''),
                'settled_at' => now(),
            ])
            ->schema(fn (CardMachine $record): array => [
                Text::make(fn (): string => 'Expected balance: '.Number::currency($expected($record), $currency()))
                    ->weight('bold'),
                TextInput::make('settled_amount')
                    ->label('Settled amount')
                    ->helperText('The total the terminal / bank settled.')
                    ->numeric()
                    ->minValue(0)
                    ->required()
                    ->live(onBlur: true),
                Select::make('reason')
                    ->label('Reason for the difference')
                    ->options(ReasonOptions::cardMachineVariance())
                    ->visible(fn (Get $get): bool => $differs($get, $record))
                    ->required(fn (Get $get): bool => $differs($get, $record))
                    ->live(),
                Toggle::make('carry_forward')
                    ->label('Leave the shortfall on the machine for the next settlement')
                    ->helperText('Use this when the missing amount will be in the next batch (a sale after the cut-off). Otherwise it is written off as a variance.')
                    ->visible(fn (Get $get): bool => is_numeric($get('settled_amount'))
                        && round((float) $get('settled_amount'), 2) < $expected($record) - 0.001),
                Textarea::make('note')
                    ->label(fn (Get $get): string => ReasonOptions::isOther($get('reason')) ? 'Describe the reason' : 'Note')
                    ->required(fn (Get $get): bool => ReasonOptions::isOther($get('reason')))
                    ->maxLength(500)
                    ->rows(2),
                TextInput::make('batch_number')->label('Batch number')->maxLength(50),
                TextInput::make('fee_amount')
                    ->label('Bank commission (optional)')
                    ->helperText('The bank\'s charge (MDR) taken off the settlement. It does not change the machine\'s balance.')
                    ->numeric()
                    ->minValue(0),
                TextInput::make('bank_reference')->label('Bank reference')->maxLength(100),
                DateTimePicker::make('settled_at')->label('Settled on')->required()->maxDate(now()->endOfDay()),
            ])
            ->action(function (CardMachine $record, array $data): void {
                try {
                    $settlement = app(CardMachineService::class)->settle($record, $data);
                } catch (RuntimeException $e) {
                    throw ValidationException::withMessages(['mountedActions.0.data.settled_amount' => $e->getMessage()]);
                }

                Notification::make()
                    ->title('Settlement '.$settlement->settlement_number.' recorded')
                    ->body(abs((float) $settlement->variance) > 0.001
                        ? 'Difference of '.number_format((float) $settlement->variance, 2)
                            .((float) $settlement->carried_forward > 0 ? ' left on the machine for the next settlement.' : ' written off.')
                        : 'The machine balanced.')
                    ->success()
                    ->send();
            });
    }

    /** "Adjust balance": a correction by hand, always with a reason. */
    public static function adjustAction(): Action
    {
        return Action::make('adjust')
            ->label('Adjust balance')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->visible(fn (CardMachine $record): bool => Perm::can('pos_card_machines', 'adjust') && ! $record->trashed())
            ->modalHeading(fn (CardMachine $record): string => 'Adjust '.$record->name)
            ->modalDescription('Correct what this machine is expected to hold — for a card sale taken on the terminal but never rung through the POS, one voided on the terminal, or one recorded on the wrong machine.')
            ->schema([
                Select::make('direction')
                    ->label('Adjustment')
                    ->options([
                        CardMachineMovement::IN => 'Add to the machine',
                        CardMachineMovement::OUT => 'Take off the machine',
                    ])
                    ->required(),
                TextInput::make('amount')->numeric()->minValue(0.01)->required(),
                Select::make('reason')
                    ->options(ReasonOptions::cardMachineAdjustment())
                    ->required()
                    ->live(),
                Textarea::make('note')
                    ->label(fn (Get $get): string => ReasonOptions::isOther($get('reason')) ? 'Describe the reason' : 'Note')
                    ->required(fn (Get $get): bool => ReasonOptions::isOther($get('reason')))
                    ->maxLength(500)
                    ->rows(2),
            ])
            ->action(function (CardMachine $record, array $data): void {
                try {
                    app(CardMachineService::class)->adjust($record, $data['direction'], (float) $data['amount'], $data['reason'] ?? null, $data['note'] ?? null);
                } catch (RuntimeException $e) {
                    throw ValidationException::withMessages(['mountedActions.0.data.amount' => $e->getMessage()]);
                }

                Notification::make()->title('Balance adjusted')->success()->send();
            });
    }

    public static function canExport(): bool
    {
        return static::hasModulePermission('export');
    }

    public static function getRelations(): array
    {
        return [
            MovementsRelationManager::class,
            SettlementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCardMachines::route('/'),
            'create' => CreateCardMachine::route('/create'),
            'view' => ViewCardMachine::route('/{record}'),
            'edit' => EditCardMachine::route('/{record}/edit'),
        ];
    }
}
