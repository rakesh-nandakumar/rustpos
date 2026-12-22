<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\DiscountAuthorizationResource\Pages\ManageDiscountAuthorizations;
use App\Filament\Support\Perm;
use App\Filament\Support\TableFilters;
use App\Models\Catalog\Product;
use App\Models\Promotions\DiscountAuthorization;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\DiscountAuthorizationService;
use App\Services\DiscountLimits;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The generated discount passwords: a manager issues a code, a cashier enters
 * it at the till to sell below the Cashier Discount Limit, and it can never
 * take a price below the Minimum Selling Price.
 *
 * Codes are issued, shown and cancelled through DiscountAuthorizationService,
 * which checks the same permissions this screen does.
 */
class DiscountAuthorizationResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    /** @var array<string, string> */
    private const VALIDITY = [
        '15' => '15 minutes',
        '60' => '1 hour',
        '240' => '4 hours',
        'today' => 'The end of today',
        '1440' => '24 hours',
        '10080' => '7 days',
        'custom' => 'A date and time…',
        'none' => 'It is used or cancelled',
    ];

    protected static ?string $model = DiscountAuthorization::class;

    protected static string $permissionModuleKey = DiscountAuthorization::MODULE;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|\UnitEnum|null $navigationGroup = 'Point of Sale';

    protected static ?string $navigationLabel = 'Discount Authorization Codes';

    protected static ?string $modelLabel = 'discount authorization code';

    protected static ?string $pluralModelLabel = 'Discount Authorization Codes';

    protected static ?int $navigationSort = 30;

    /** Shown to whoever may issue codes, while this workspace's tills ask for them. */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny() && app(DiscountLimits::class)->enabled();
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(null)
            ->emptyStateHeading('No codes yet')
            ->emptyStateDescription('Generate a code and give it to the cashier who needs to go below their discount limit.')
            ->description(static::tableInfoBox('A cashier may discount an item down to its Cashier Discount Limit on their own. Below that the till asks for a code from here, which lets that one sale go as low as the item\'s Minimum Selling Price (its cost plus markup) - and never lower. Generate a code, give it to the cashier, and it stops working once it is used, expires, or you cancel it. Every use is listed against its invoice.'))
            ->columns([
                TextColumn::make('code_hint')
                    ->label('Code')
                    ->formatStateUsing(fn (string $state): string => '•••• •'.$state)
                    ->fontFamily('mono')
                    ->description(fn (DiscountAuthorization $record): ?string => $record->reason),
                TextColumn::make('status')
                    ->state(fn (DiscountAuthorization $record): string => $record->status())
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === DiscountAuthorization::REVOKED ? 'Cancelled' : ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        DiscountAuthorization::ACTIVE => 'success',
                        DiscountAuthorization::USED => 'gray',
                        DiscountAuthorization::EXPIRED => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('used_count')
                    ->label('Used')
                    ->formatStateUsing(fn (int $state, DiscountAuthorization $record): string => "{$state} of {$record->max_uses}"),
                TextColumn::make('expires_at')->label('Valid until')->dateTime('d M Y, H:i')->placeholder('No expiry')->sortable(),
                TextColumn::make('branch.name')->placeholder('Any branch'),
                TextColumn::make('cashier.name')->label('Cashier')->placeholder('Any cashier'),
                TextColumn::make('product.name')->label('Product')->placeholder('Any product')->toggleable(),
                TextColumn::make('creator.name')->label('Issued by')->placeholder('—'),
                TextColumn::make('created_at')->label('Issued')->dateTime('d M Y, H:i')->sortable(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['branch', 'cashier', 'product', 'creator']))
            ->defaultSort('created_at', 'desc')
            ->filters([
                TableFilters::date('created_at', 'Date'),
                SelectFilter::make('status')
                    ->options([
                        DiscountAuthorization::ACTIVE => 'Active',
                        DiscountAuthorization::USED => 'Used',
                        DiscountAuthorization::EXPIRED => 'Expired',
                        DiscountAuthorization::REVOKED => 'Cancelled',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $status) => $q->withStatus($status),
                    )),
                SelectFilter::make('user_id')->label('Cashier')->options(fn (): array => static::cashiers())->searchable(),
                TableFilters::branch(),
            ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                Action::make('reveal')
                    ->label('Show code')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->visible(fn (DiscountAuthorization $record): bool => $record->isUsable())
                    ->authorize(fn (): bool => Perm::can(DiscountAuthorization::MODULE, 'reveal'))
                    ->action(function (DiscountAuthorization $record): void {
                        $code = app(DiscountAuthorizationService::class)->reveal($record);

                        $code === null
                            ? Notification::make()
                                ->title('This code cannot be shown here')
                                ->body('It was issued on another installation. Cancel it and generate a new one.')
                                ->warning()
                                ->send()
                            : static::notifyCodes('Discount authorization code', [$code]);
                    }),
                Action::make('uses')
                    ->label('Uses')
                    ->icon(Heroicon::OutlinedClock)
                    ->color('gray')
                    ->visible(fn (DiscountAuthorization $record): bool => $record->used_count > 0)
                    ->modalHeading('Where this code was used')
                    ->modalWidth('3xl')
                    ->modalContent(fn (DiscountAuthorization $record) => view('filament.partials.discount-authorization-uses', [
                        'uses' => $record->uses()->with(['invoice', 'cashier', 'branch'])->get(),
                        'currency' => app(CurrentContext::class)->currencySymbol(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('revoke')
                    ->label('Cancel code')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (DiscountAuthorization $record): bool => $record->isUsable())
                    ->authorize(fn (): bool => Perm::can(DiscountAuthorization::MODULE, 'revoke'))
                    ->requiresConfirmation()
                    ->modalHeading('Cancel this code?')
                    ->modalDescription('It stops working straight away. Sales it has already been used on are not affected.')
                    ->schema([TextInput::make('reason')->label('Reason (optional)')->maxLength(200)])
                    ->action(function (DiscountAuthorization $record, array $data): void {
                        app(DiscountAuthorizationService::class)->revoke($record, $data['reason'] ?? null);
                        Notification::make()->title('Code cancelled.')->success()->send();
                    }),
            ]);
    }

    public static function generateAction(): Action
    {
        return Action::make('generate')
            ->label('Generate code')
            ->icon(Heroicon::OutlinedPlus)
            ->authorize(fn (): bool => static::canCreate())
            ->modalHeading('Generate a discount authorization code')
            ->modalDescription('Lets a cashier sell below their discount limit, down to the minimum selling price. Give it to them however you like; it can be shown again from the list until it is used.')
            ->modalSubmitActionLabel('Generate')
            ->modalWidth('2xl')
            ->schema([
                Select::make('validity')
                    ->label('Works until')
                    ->options(self::VALIDITY)
                    ->default('today')
                    ->required()
                    ->live()
                    ->native(false),
                DateTimePicker::make('custom_expiry')
                    ->label('Date and time')
                    ->seconds(false)
                    ->required()
                    ->visible(fn (Get $get): bool => $get('validity') === 'custom'),
                TextInput::make('max_uses')
                    ->label('Number of sales')
                    ->numeric()->integer()->minValue(1)->maxValue(1000)->default(1)->required()
                    ->helperText('How many sales one code may be used on. One is safest.'),
                TextInput::make('quantity')
                    ->label('How many codes')
                    ->numeric()->integer()->minValue(1)->maxValue(50)->default(1)->required(),
                Select::make('branch_id')
                    ->label('Branch')
                    ->options(fn (): array => app(CurrentContext::class)->branches()->pluck('name', 'id')->all())
                    ->default(fn (): ?int => app(CurrentContext::class)->soleBranchId())
                    ->placeholder(fn (): ?string => app(CurrentContext::class)->accessibleBranchIds() === null ? 'Any branch' : null)
                    ->required(fn (): bool => app(CurrentContext::class)->accessibleBranchIds() !== null)
                    ->native(false),
                Select::make('user_id')
                    ->label('Cashier')
                    ->options(fn (): array => static::cashiers())
                    ->placeholder('Any cashier')
                    ->searchable(),
                Select::make('product_id')
                    ->label('Product')
                    ->placeholder('Any product')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Product::query()
                        ->where('is_active', true)
                        ->where(fn (Builder $query) => $query->where('name', 'like', "%{$search}%")
                            ->orWhere('sku', 'like', "%{$search}%")->orWhere('barcode', 'like', "%{$search}%"))
                        ->orderBy('name')->limit(30)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => Product::find($value)?->name)
                    ->helperText('Leave blank to cover every item on the sale and a discount on the bill.'),
                TextInput::make('reason')->label('What it is for')->maxLength(200)->placeholder('e.g. Damaged box, loyal customer'),
            ])
            ->action(function (array $data): void {
                $service = app(DiscountAuthorizationService::class);

                $codes = $service->issued($service->generate([
                    'quantity' => $data['quantity'] ?? 1,
                    'max_uses' => $data['max_uses'] ?? 1,
                    'expires_at' => static::expiry($data['validity'] ?? 'today', $data['custom_expiry'] ?? null),
                    'branch_id' => $data['branch_id'] ?? null,
                    'user_id' => $data['user_id'] ?? null,
                    'product_id' => $data['product_id'] ?? null,
                    'reason' => $data['reason'] ?? null,
                ]));

                static::notifyCodes(count($codes) === 1 ? 'Code generated' : count($codes).' codes generated', $codes);
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDiscountAuthorizations::route('/'),
        ];
    }

    /**
     * Shows codes to the person who asked for them, until they dismiss them.
     *
     * @param  array<int, string>  $codes
     */
    private static function notifyCodes(string $title, array $codes): void
    {
        Notification::make()
            ->title($title)
            ->body('<span class="font-mono text-lg font-bold tracking-widest">'.implode('<br>', array_map('e', $codes)).'</span>')
            ->success()
            ->persistent()
            ->send();
    }

    private static function expiry(string $validity, mixed $custom): ?CarbonInterface
    {
        return match ($validity) {
            'none' => null,
            'today' => now()->endOfDay(),
            'custom' => filled($custom) ? Carbon::parse($custom) : null,
            default => now()->addMinutes(max(1, (int) $validity)),
        };
    }

    /** @return array<int, string> the people who can ring up a sale */
    private static function cashiers(): array
    {
        return User::query()
            ->where('status', User::STATUS_ACTIVE)
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $user->hasPermissionTo('pos.checkout'))
            ->pluck('name', 'id')
            ->all();
    }
}
