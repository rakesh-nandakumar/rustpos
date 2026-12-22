<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ChequeAccountResource\Pages\ManageChequeAccounts;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Models\Cheques\ChequeAccount;
use App\Services\AuditLog;
use App\Services\ChequeService;
use App\Support\Cheque\SriLankanBanks;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

/**
 * The bank accounts cheques are written on. An account that has cheques is
 * switched off, not deleted.
 */
class ChequeAccountResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = ChequeAccount::class;

    protected static string $permissionModuleKey = ChequeAccount::MODULE;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    protected static string|\UnitEnum|null $navigationGroup = 'Cheque Writer';

    protected static ?string $navigationLabel = 'Bank Accounts';

    protected static ?string $modelLabel = 'bank account';

    protected static ?string $pluralModelLabel = 'Bank Accounts';

    protected static ?string $slug = 'cheque-accounts';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'account_number';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('bank_key')->label('Bank')->required()->live()
                ->options(SriLankanBanks::groupedOptions())
                ->afterStateUpdated(fn (?string $state, Set $set) => $set('century_printed', SriLankanBanks::layout((string) $state)['century']))
                ->columnSpanFull(),
            TextInput::make('bank_name')->label('Name of the bank')->maxLength(100)->columnSpanFull()
                ->visible(fn (Get $get): bool => $get('bank_key') === SriLankanBanks::OTHER)
                ->required(fn (Get $get): bool => $get('bank_key') === SriLankanBanks::OTHER),
            TextInput::make('account_number')->label('Account number')->required()->maxLength(40),
            TextInput::make('branch_name')->label('Branch')->maxLength(100),
            TextInput::make('account_name')->label('Account name')->maxLength(100),
            TextInput::make('last_cheque_number')->label('Last cheque number used')->rule('digits_between:1,12')
                ->helperText('The next cheque is numbered from here. Change it when you start a new cheque book.'),
            Textarea::make('seal_text')->label('Company seal')->rows(3)->maxLength(200)->columnSpanFull()
                ->placeholder(fn (): string => ChequeAccount::defaultSeal())
                ->helperText('Printed above the signature when Company Seal is ticked. Up to four lines.'),
            Toggle::make('century_printed')->label('The leaf already has “20” printed in the year boxes')->columnSpanFull()
                ->helperText('Then only the last two figures of the year are printed. Look at a leaf to be sure: banks change them.'),
            Toggle::make('is_active')->label('Active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->description(static::tableInfoBox('The accounts your cheques are drawn on. The bank decides where each part is printed on its cheque; use Printer setup on the Write Cheque page to line it up with your printer.'))
            ->columns([
                TextColumn::make('account_number')->label('Account number')->searchable()->sortable(),
                TextColumn::make('bank_name')->label('Bank')->searchable()->sortable(),
                TextColumn::make('branch_name')->label('Branch')->searchable()->placeholder('-'),
                TextColumn::make('account_name')->label('Account name')->searchable()->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_cheque_number')->label('Last print no.')->placeholder('-'),
                TextColumn::make('cheques_count')->label('Cheques written')->counts('cheques')->sortable(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(fn (ChequeAccount $record, array $data): ChequeAccount => app(ChequeService::class)->saveAccount($record, $data)),
                DeleteAction::make()
                    ->before(function (ChequeAccount $record, DeleteAction $action): void {
                        if ($record->cheques()->exists()) {
                            Notification::make()->danger()->title('This account has cheques written on it')
                                ->body('Switch it off instead, so its cheques stay in Cheque Details.')->send();
                            $action->cancel();
                        }
                    })
                    ->after(fn (ChequeAccount $record) => AuditLog::record('cheque_account.deleted', $record, ['account' => $record->label()])),
            ])
            ->filters([
                SelectFilter::make('bank_name')
                    ->label('Bank')
                    ->options(fn (): array => ChequeAccount::query()->whereNotNull('bank_name')->distinct()->orderBy('bank_name')->pluck('bank_name', 'bank_name')->all())
                    ->searchable(),
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->defaultSort('bank_name')
            ->emptyStateHeading('No bank accounts yet')
            ->emptyStateDescription('Add the account your cheque book belongs to.');
    }

    public static function getPages(): array
    {
        return ['index' => ManageChequeAccounts::route('/')];
    }
}
