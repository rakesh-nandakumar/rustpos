<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ApprovalPasswordResource\Pages\ManageApprovalPasswords;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Support\TableFilters;
use App\Models\Settings\ApprovalPassword;
use App\Models\User;
use App\Services\ApprovalPasswords;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Administration → Approval Passwords: every user's approval passwords. Each
 * belongs to one user, so whoever's password approves something is recorded,
 * and has a category that decides what it approves
 * ({@see ApprovalPasswords::categories()}).
 *
 * Passwords are created, changed and removed through ApprovalPasswords, which
 * checks the same permissions this screen does.
 */
class ApprovalPasswordResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = ApprovalPassword::class;

    protected static string $permissionModuleKey = ApprovalPasswords::MODULE;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedLockClosed;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'Approval Passwords';

    protected static ?string $modelLabel = 'approval password';

    protected static ?string $pluralModelLabel = 'Approval Passwords';

    protected static ?string $slug = 'administration/approval-passwords';

    protected static ?int $navigationSort = 15;

    /**
     * In the menu only for a business that uses approval passwords (Master
     * Control → POS → "Approval passwords"; the sidebar itself is MenuRenderer).
     * While it does not, no password is asked for or accepted anywhere.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny() && app(ApprovalPasswords::class)->enabled();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(null)
            ->emptyStateHeading('No approval passwords yet')
            ->emptyStateDescription('Create a password for each person who may approve what others cannot do alone.')
            ->description(static::tableInfoBox('Each password belongs to one person, so every approval is recorded against them. Assign each password to the active tills where it may be used. Administrator passwords approve all operations except opening or closing a till; only a Till management password assigned to that till can do that. Till management and Administrator passwords can approve cash and stock withdrawals. Passwords are 4 digits and must be unique within their category, but the same digits may be reused in another category. Passwords cannot be shown again: change one if it has been forgotten.'))
            ->columns([
                TextColumn::make('user.name')->label('Person')->searchable()->sortable(),
                TextColumn::make('category')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ApprovalPasswords::categoryLabel($state))
                    ->color(fn (string $state): string => $state === ApprovalPasswords::ADMINISTRATOR ? 'danger' : 'primary'),
                TextColumn::make('works_for')
                    ->label('Approves')
                    ->state(fn (ApprovalPassword $record): string => ApprovalPasswords::worksFor($record->category))
                    ->wrap(),
                TextColumn::make('tills.name')->label('Active tills')->listWithLineBreaks()->placeholder('None assigned'),
                TextColumn::make('setter.name')->label('Set by')->placeholder('—'),
                TextColumn::make('updated_at')->label('Set')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('last_used_at')->label('Last used')->dateTime('d M Y, H:i')->placeholder('Never')->sortable(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'user',
                'setter',
                'tills' => fn (BelongsToMany $tills): BelongsToMany => $tills->where('tills.is_active', true),
            ]))
            ->defaultSort('updated_at', 'desc')
            ->filters([
                SelectFilter::make('category')->options(fn (): array => array_map(fn (array $c): string => $c['label'], ApprovalPasswords::categories())),
                TableFilters::user('user_id', 'user', 'Belongs to'),
                TableFilters::toggle('never_used', 'Never used', fn (Builder $query) => $query->whereNull('last_used_at')),
            ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                Action::make('setTills')
                    ->label('Set active tills')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->color('gray')
                    ->authorize(fn (ApprovalPassword $record): bool => static::canEdit($record))
                    ->modalHeading(fn (ApprovalPassword $record): string => 'Set active tills for '.$record->categoryLabel().' password')
                    ->modalSubmitActionLabel('Save tills')
                    ->schema([static::tillField()])
                    ->fillForm(fn (ApprovalPassword $record): array => [
                        'till_ids' => $record->tills()
                            ->where('tills.is_active', true)
                            ->pluck('tills.id')
                            ->map(fn ($id): int => (int) $id)
                            ->all(),
                    ])
                    ->action(function (ApprovalPassword $record, array $data): void {
                        app(ApprovalPasswords::class)->setTills($record, $data['till_ids'] ?? []);

                        Notification::make()->title('Active tills updated')->success()->send();
                    }),
                Action::make('changePassword')
                    ->label('Change password')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->authorize(fn (ApprovalPassword $record): bool => static::canEdit($record))
                    ->modalHeading(fn (ApprovalPassword $record): string => 'Change the '.$record->categoryLabel().' password of '.$record->user?->name)
                    ->modalSubmitActionLabel('Save password')
                    ->schema(static::passwordFields())
                    ->action(function (ApprovalPassword $record, array $data): void {
                        app(ApprovalPasswords::class)->changePassword($record, (string) $data['password']);

                        Notification::make()->title('Password changed')->success()->send();
                    }),
                Action::make('remove')
                    ->label('Remove')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->authorize(fn (ApprovalPassword $record): bool => static::canDelete($record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (ApprovalPassword $record): string => 'Remove the '.$record->categoryLabel().' password of '.$record->user?->name.'?')
                    ->modalDescription('It stops working at once.')
                    ->modalSubmitActionLabel('Remove')
                    ->action(function (ApprovalPassword $record): void {
                        app(ApprovalPasswords::class)->remove($record);

                        Notification::make()->title('Password removed')->success()->send();
                    }),
            ]);
    }

    public static function createAction(): Action
    {
        return Action::make('createPassword')
            ->label('Create password')
            ->icon(Heroicon::OutlinedPlus)
            ->authorize(fn (): bool => static::canCreate())
            ->modalHeading('Create an approval password')
            ->modalDescription('Give it only to the person it is for. Every approval made with it is recorded against them.')
            ->modalSubmitActionLabel('Create password')
            ->schema([
                Select::make('user_id')
                    ->label('Person')
                    ->options(fn (): array => User::query()->where('status', User::STATUS_ACTIVE)->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required(),
                Select::make('category')
                    ->options(fn (): array => array_map(fn (array $c): string => $c['label'], ApprovalPasswords::categories()))
                    ->default(ApprovalPasswords::DISCOUNT)
                    ->native(false)
                    ->live()
                    ->required()
                    ->helperText(fn (Get $get): ?string => ApprovalPasswords::categories()[$get('category')]['description'] ?? null),
                static::tillField()->default(fn (): array => array_keys(static::tillOptions())),
                ...static::passwordFields(),
            ])
            ->action(function (array $data): void {
                app(ApprovalPasswords::class)->create($data);

                Notification::make()->title('Password created')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageApprovalPasswords::route('/'),
        ];
    }

    /** @return array<int, TextInput> */
    private static function passwordFields(): array
    {
        $length = ApprovalPasswords::MIN_LENGTH === ApprovalPasswords::MAX_LENGTH
            ? ApprovalPasswords::MAX_LENGTH.' digits'
            : ApprovalPasswords::MIN_LENGTH.' to '.ApprovalPasswords::MAX_LENGTH.' digits';

        return [
            TextInput::make('password')
                ->label('Password')
                ->password()
                ->revealable()
                ->autocomplete('new-password')
                ->inputMode('numeric')
                ->maxLength(ApprovalPasswords::MAX_LENGTH)
                ->required()
                ->regex('/^\d{'.ApprovalPasswords::MIN_LENGTH.','.ApprovalPasswords::MAX_LENGTH.'}$/')
                ->validationMessages(['regex' => 'Use '.$length.', so it can be keyed on the till.'])
                ->helperText($length.'.'),
            TextInput::make('password_confirmation')
                ->label('Repeat it')
                ->password()
                ->revealable()
                ->autocomplete('new-password')
                ->inputMode('numeric')
                ->required()
                ->same('password')
                ->validationMessages(['same' => 'The two passwords are not the same.']),
        ];
    }

    private static function tillField(): Select
    {
        return Select::make('till_ids')
            ->label('Active tills')
            ->multiple()
            ->searchable()
            ->options(static::tillOptions())
            ->helperText('Choose the active tills where this password may be used. Leave none selected to disable it at every till.');
    }

    /** @return array<int, string> */
    private static function tillOptions(): array
    {
        return app(ApprovalPasswords::class)->availableActiveTills()
            ->mapWithKeys(fn ($till): array => [$till->id => $till->identifier.' — '.$till->name])
            ->all();
    }
}
