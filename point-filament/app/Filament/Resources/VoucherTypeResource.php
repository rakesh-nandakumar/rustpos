<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\VoucherTypeResource\Pages\ManageVoucherTypes;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\VoucherType;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The master of voucher kinds (Promotions & Loyalty → Voucher Types). Each
 * type says how its vouchers behave (a balance to spend, or an amount / % off)
 * and the defaults a new voucher of the type starts from — in the back office
 * and in the till's "Issue voucher" dialog.
 *
 * A type that vouchers already use cannot be deleted (deactivate it instead),
 * and cannot switch between balance-based and rate-based: the vouchers read
 * that from their type.
 */
class VoucherTypeResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = VoucherType::class;

    protected static string $permissionModuleKey = VoucherType::MODULE;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|\UnitEnum|null $navigationGroup = 'Promotions & Loyalty';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canDelete(Model $record): bool
    {
        return static::hasModulePermission('delete') && ! $record->isInUse();
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        $tenantRule = fn ($rule) => $rule->where('tenant_id', app(CurrentContext::class)->tenantId());

        return $schema->components([
            Section::make('Type')
                ->schema([
                    TextInput::make('name')->required()->maxLength(60)
                        ->unique(ignoreRecord: true, modifyRuleUsing: $tenantRule),
                    TextInput::make('code')->maxLength(20)
                        ->alphaDash()
                        ->unique(ignoreRecord: true, modifyRuleUsing: $tenantRule)
                        ->helperText('Leave blank to make one from the name.'),
                    Toggle::make('is_balance_based')
                        ->label('Balance voucher (gift card style)')
                        ->live()
                        ->default(false)
                        ->disabled(fn (?VoucherType $record): bool => (bool) $record?->isInUse())
                        ->dehydrated(fn (?VoucherType $record): bool => ! $record?->isInUse())
                        ->helperText(fn (?VoucherType $record): string => $record?->isInUse()
                            ? 'Vouchers of this type are already issued, so how it works cannot change.'
                            : 'On: the voucher holds a value the customer spends. Off: it takes an amount or a % off the bill.')
                        ->columnSpanFull(),
                    Textarea::make('description')->maxLength(500)->rows(2)->columnSpanFull(),
                ])->columns(2),

            Section::make('Defaults for new vouchers')
                ->description('A new voucher of this type starts with these values; they can still be changed on the voucher. Changing them here never changes vouchers already issued.')
                ->schema([
                    Select::make('discount_type_id')
                        ->label('Discount')
                        ->options(fn (): array => DiscountType::query()->orderBy('sort_order')->pluck('name', 'id')->all())
                        ->required(fn (Get $get): bool => ! $get('is_balance_based'))
                        ->visible(fn (Get $get): bool => ! $get('is_balance_based'))
                        ->live(),
                    TextInput::make('default_value')
                        ->label(fn (Get $get): string => $get('is_balance_based') ? 'Voucher value' : 'Discount value')
                        ->numeric()->minValue(0)->default(0)
                        ->maxValue(fn (Get $get): ?float => static::isPercentage($get) ? 100 : null)
                        ->suffix(fn (Get $get): ?string => static::isPercentage($get) ? '%' : null),
                    TextInput::make('maximum_discount')->label('Maximum discount')
                        ->numeric()->minValue(0)
                        ->visible(fn (Get $get): bool => ! $get('is_balance_based'))
                        ->helperText('Blank: no cap.'),
                    TextInput::make('minimum_purchase')->numeric()->minValue(0)->default(0)
                        ->helperText('0: no minimum.'),
                    TextInput::make('usage_limit')->numeric()->integer()->minValue(1)
                        ->helperText('Blank: unlimited.'),
                    TextInput::make('validity_days')->label('Valid for (days)')->numeric()->integer()->minValue(1)
                        ->helperText('Blank: no end date.'),
                    Toggle::make('is_partial_redemption')->label('Can be spent a little at a time')
                        ->visible(fn (Get $get): bool => (bool) $get('is_balance_based')),
                    Toggle::make('is_stackable')->label('Can be combined with other discounts'),
                ])->columns(3),

            Section::make('Cashing out')
                ->description('For vouchers someone else issued that the holder may bring in for cash instead of goods — a government school voucher, for one. The till pays the value less the commission from the drawer, and the business claims the full value back from the issuer.')
                ->visible(fn (Get $get): bool => (bool) $get('is_balance_based'))
                ->schema([
                    Toggle::make('is_encashable')
                        ->label('Can be cashed out at the till')
                        ->live()
                        ->default(false)
                        ->helperText('On: a cashier with the "Cash out vouchers" permission can pay the holder cash for a voucher of this type (POS → Till → Voucher Cash).')
                        ->columnSpanFull(),
                    Select::make('encashment_commission_type')
                        ->label('Commission')
                        ->options([
                            DiscountType::PERCENTAGE => 'Percentage of the voucher value',
                            DiscountType::FIXED => 'Fixed amount per voucher',
                        ])
                        ->default(DiscountType::PERCENTAGE)
                        ->selectablePlaceholder(false)
                        ->live()
                        ->visible(fn (Get $get): bool => (bool) $get('is_encashable')),
                    TextInput::make('encashment_commission_value')
                        ->label('Commission kept')
                        ->numeric()->minValue(0)->default(0)
                        ->maxValue(fn (Get $get): ?float => $get('encashment_commission_type') === DiscountType::PERCENTAGE ? 100 : null)
                        ->suffix(fn (Get $get): ?string => $get('encashment_commission_type') === DiscountType::PERCENTAGE ? '%' : null)
                        ->helperText('Taken off the value before the cash is paid. 0: the full value is paid out.')
                        ->visible(fn (Get $get): bool => (bool) $get('is_encashable')),
                ])->columns(2),

            Section::make()
                ->schema([
                    Toggle::make('is_active')->label('Active')->default(true)
                        ->helperText('Off: no new vouchers of this type can be issued. Vouchers already issued keep working.'),
                    TextInput::make('sort_order')->numeric()->integer()->minValue(0)->default(0),
                ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->description('The kinds of voucher this business issues. Pick a type when creating a voucher (or issuing one at the till) and its defaults are filled in. A type that is in use can only be deactivated.')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code')->searchable()->toggleable(),
                TextColumn::make('is_balance_based')->label('Works as')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Balance' : 'Discount')
                    ->badge()->color(fn (bool $state): string => $state ? 'info' : 'success'),
                TextColumn::make('default_value')->label('Default')
                    ->formatStateUsing(fn (VoucherType $record): string => static::describeDefault($record)),
                TextColumn::make('validity_days')->label('Valid for')
                    ->formatStateUsing(fn (?int $state): string => $state ? $state.' days' : '—')
                    ->placeholder('—'),
                TextColumn::make('is_encashable')->label('Cash out')
                    ->state(fn (VoucherType $record): ?string => $record->canEncash()
                        ? $record->describeCommission(app(CurrentContext::class)->currencySymbol())
                        : null)
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('vouchers_count')->counts('vouchers')->label('Vouchers')->sortable(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('sort_order')
            ->filters([TernaryFilter::make('is_active')->label('Active'),
                                                                            TernaryFilter::make('is_encashable')->label('Can be cashed out'),
                                                                            TernaryFilter::make('is_balance_based')->label('Balance-based'),
                                                                        ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                EditAction::make()
                    ->after(fn (VoucherType $record) => AuditLog::record('voucher_type.updated', $record, ['name' => $record->name])),
                DeleteAction::make()
                    ->after(fn (VoucherType $record) => AuditLog::record('voucher_type.deleted', $record, ['name' => $record->name])),
            ]);
    }

    public static function describeDefault(VoucherType $type): string
    {
        $value = (float) $type->default_value;

        if ($type->is_balance_based) {
            return 'Value '.number_format($value, 2);
        }

        return $type->isPercentage()
            ? rtrim(rtrim(number_format($value, 2), '0'), '.').'% off'
            : number_format($value, 2).' off';
    }

    private static function isPercentage(Get $get): bool
    {
        return ! $get('is_balance_based')
            && filled($get('discount_type_id'))
            && (int) $get('discount_type_id') === DiscountType::idOf(DiscountType::PERCENTAGE);
    }

    public static function getPages(): array
    {
        return ['index' => ManageVoucherTypes::route('/')];
    }
}
