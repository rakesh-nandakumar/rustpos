<?php

namespace App\Filament\Resources;

use App\Filament\Exports\VoucherExporter;
use App\Filament\Resources\Concerns\AssertsBranchAccess;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\VoucherResource\Pages\CreateVoucher;
use App\Filament\Resources\VoucherResource\Pages\EditVoucher;
use App\Filament\Resources\VoucherResource\Pages\ListVouchers;
use App\Filament\Support\Chip;
use App\Filament\Support\Perm;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Models\Branch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\Status;
use App\Models\Lookups\VoucherType;
use App\Models\Vouchers\Voucher;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\VoucherService;
use App\Support\ReasonOptions;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ported from App\Http\Controllers\Isms\VoucherController + VoucherService
 * (docs/migration-plan.md Phase 7).
 *
 * Creation goes through VoucherService::generate(), which owns code generation
 * and the initial status; the source then overwrites the generated code when
 * the operator supplied their own, and that two-step is reproduced exactly.
 */
class VoucherResource extends Resource
{
    use AssertsBranchAccess;
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Voucher::class;

    protected static string $permissionModuleKey = 'isms_vouchers';

    protected static string $exporter = VoucherExporter::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|\UnitEnum|null $navigationGroup = 'Promotions & Loyalty';

    protected static ?int $navigationSort = 0;

    protected static ?string $recordTitleAttribute = 'code';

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
        return $schema->components([
            Section::make('Voucher')
                ->description('A voucher is a code a customer types in at checkout to get money off, or a balance to spend like gift money. Vouchers are never edited or deleted after issue — they are only voided or switched off from the list.')
                ->schema([
                    TextInput::make('code')
                        ->label('Voucher code (optional)')
                        ->maxLength(50)
                        ->regex(VoucherService::CODE_PATTERN)
                        ->validationMessages(['regex' => 'The code may only use letters, numbers, -, _ and /.'])
                        // Codes are saved in capitals, so "sv6000" is the
                        // same code as "SV6000" — checked across every
                        // branch, deleted vouchers included (the column is
                        // unique per business).
                        ->rules([
                            fn (?Voucher $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                                $code = VoucherService::normaliseCode(is_string($value) ? $value : null);

                                if ($code !== null && app(VoucherService::class)->codeExists($code, $record?->getKey())) {
                                    $fail("The code {$code} is already used by another voucher.");
                                }
                            },
                        ])
                        ->placeholder('Generated automatically')
                        ->extraInputAttributes(['class' => 'font-mono uppercase'])
                        ->helperText('Type the code printed on the voucher (e.g. the number on a school or gift voucher), or leave blank and one is generated. The code customers give at checkout.'),
                    RelationSelect::standalone(
                        name: 'voucher_type_id',
                        modelClass: VoucherType::class,
                        titleAttribute: 'name',
                        // Active types only, but an existing voucher keeps
                        // showing the (possibly since deactivated) type it has.
                        modifyQueryUsing: fn ($query, ?Voucher $record) => $query->where(
                            fn ($q) => $q->where('is_active', true)->when($record?->voucher_type_id, fn ($qq, $id) => $qq->orWhere('id', $id)),
                        )->orderBy('sort_order'),
                    )->label('Voucher type')->required()->live()
                        ->afterStateUpdated(fn (mixed $state, Set $set) => static::fillTypeDefaults($state, $set))
                        ->helperText('This type is the voucher name and controls its behavior. Picking one fills in its defaults (Promotions & Loyalty → Voucher Types).'),
                    RelationSelect::standalone(
                        name: 'discount_type_id',
                        modelClass: DiscountType::class,
                        titleAttribute: 'name',
                    )->label('Discount type')
                        ->helperText('Percentage takes a % off the purchase. Fixed takes the same amount off, e.g. Rs. 200 off.'),
                    TextInput::make('discount_value')->numeric()->minValue(0)->default(0)
                        ->helperText('The amount (or %) this voucher takes off. Not used by balance-based types like gift cards.'),
                    // Only balance-based voucher types carry an opening balance —
                    // the source nulls it out for every other type.
                    TextInput::make('initial_balance')
                        ->numeric()->minValue(0)
                        ->prefix('Rs.')
                        ->visible(fn (Get $get): bool => static::isBalanceBased($get('voucher_type_id')))
                        ->helperText('The starting value loaded on this voucher, e.g. the Rs. 500 a gift card is sold with.'),
                    TextInput::make('minimum_purchase')->numeric()->minValue(0)->default(0)->prefix('Rs.')
                        ->helperText('Optional. The purchase must reach at least this much before the voucher can be used; 0 or blank means no minimum.'),
                    TextInput::make('maximum_discount')->numeric()->minValue(0)->prefix('Rs.')
                        ->helperText('Optional. The most this voucher can take off one purchase; blank means no cap.'),
                    TextInput::make('usage_limit')->numeric()->integer()->minValue(1)
                        ->helperText('Optional. How many times the voucher can be used in total; blank means unlimited.'),
                    Toggle::make('is_partial_redemption')->default(false)
                        ->helperText('On: a balance voucher can be spent a little at a time and keeps the rest. Off: the whole balance must be used in one purchase.'),
                    Toggle::make('is_stackable')->default(false)
                        ->helperText('On: this voucher can be combined with other vouchers and discounts in the same sale. Off: it cannot be used with anything else.'),
                    // Manual kill switch: a deactivated voucher stops validating
                    // immediately (VoucherService::validate()), independently of
                    // its lifecycle status — useful to halt a code without voiding
                    // its redemption history.
                    Toggle::make('is_active')->default(true)
                        ->helperText('On: the code is accepted at checkout right now. Off: it stops working immediately, but its usage history is kept — handy for halting a leaked code.'),
                ])->columns(3),

            Section::make('Restrictions')
                ->description('Optional limits on who may use the voucher and when. Leave everything blank and any customer at any branch can use it within its validity window.')
                ->schema([
                    RelationSelect::make(
                        name: 'customer_id',
                        relationship: 'customer',
                        titleAttribute: 'business_name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )->label('Customer (optional)')
                        ->helperText('Leave blank to let any customer use this voucher; pick one to restrict it to that customer only.'),
                    RelationSelect::make(
                        name: 'branch_id',
                        relationship: 'branch',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )->label('Branch (optional)')
                        ->helperText('Leave blank to let this voucher be used at any branch; pick one to restrict it to that branch only.'),
                    DatePicker::make('valid_from')
                        ->helperText('Optional. The voucher cannot be used before this day; leave blank for no start date.'),
                    DatePicker::make('valid_until')
                        ->afterOrEqual('valid_from')
                        ->helperText('Optional. The voucher stops working after this day; leave blank for no end date.'),
                    Textarea::make('notes')->maxLength(1000)->columnSpanFull(),
                ])->columns(3),
        ]);
    }

    /** Fill the voucher form from the picked type's defaults. */
    public static function fillTypeDefaults(mixed $voucherTypeId, Set $set): void
    {
        $type = $voucherTypeId ? VoucherType::find($voucherTypeId) : null;

        if (! $type) {
            return;
        }

        foreach ($type->defaults() as $field => $value) {
            $set($field, $value);
        }
    }

    public static function isBalanceBased(mixed $voucherTypeId): bool
    {
        return $voucherTypeId
            ? (bool) VoucherType::find($voucherTypeId)?->is_balance_based
            : false;
    }

    /** A gift voucher type: bulk created blank, valued when sold at the till. */
    public static function isGiftType(mixed $voucherTypeId): bool
    {
        return $voucherTypeId
            ? (bool) VoucherType::find($voucherTypeId)?->isGift()
            : false;
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No vouchers yet')
            ->emptyStateDescription('Vouchers issued to customers will appear here.')
            ->description(static::tableInfoBox('Every voucher created here is shown in this list with its remaining balance, usage count and status. Search by code or customer, filter by status, type or batch, sort by any column, and export the list. Use Edit for voucher details, Void to retire a code, or Deactivate/Activate to switch it off and back on. For printed voucher books, "Bulk create" saves a whole run of codes (e.g. SV6000 to SV8000) at once, and "Update a range" activates, deactivates or voids a run; tick rows to do the same for the ones you picked.'))
            ->columns([
                Chip::documentNumber('code', 'Code')->searchable()->sortable(),
                TextColumn::make('type.name')->label('Type')->placeholder('—'),
                TextColumn::make('discountType.name')->label('Discount')->placeholder('—'),
                TextColumn::make('discount_value'),
                TextColumn::make('remaining_balance')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—'),
                TextColumn::make('used_count')->label('Used'),
                TextColumn::make('usage_limit')->label('Limit')->placeholder('∞'),
                TextColumn::make('status.name')
                    ->label('Status')
                    ->badge()
                    ->color(fn (Voucher $record): string => StatusLookup::colorOf(Status::CTX_VOUCHER, $record->status?->code ?? '')),
                TextColumn::make('customer.business_name')->label('Customer')->placeholder('Any')->toggleable(),
                IconColumn::make('is_stackable')->boolean()->toggleable(),
                IconColumn::make('is_active')->boolean()->label('Active')->toggleable(),
                TextColumn::make('valid_until')->date()->placeholder('—'),
                TextColumn::make('batch_reference')->label('Batch')->placeholder('—')->searchable()->toggleable(),
                TextColumn::make('created_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TableFilters::date('valid_until', 'Valid until'),
                SelectFilter::make('status')
                    ->options(fn (): array => StatusLookup::options(Status::CTX_VOUCHER))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $code) => $q->whereHas('status', fn ($qq) => $qq->where('code', $code)),
                    )),
                SelectFilter::make('voucher_type_id')->relationship('type', 'name')->label('Type'),
                SelectFilter::make('batch_reference')
                    ->label('Batch')
                    ->options(fn (): array => Voucher::query()->whereNotNull('batch_reference')
                        ->distinct()->orderBy('batch_reference')->pluck('batch_reference', 'batch_reference')->all()),
                Filter::make('code')
                    ->schema([TextInput::make('value')->label('Code')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => $q->where('code', 'like', "%{$value}%"),
                    )),
                TableFilters::customer(),
                TableFilters::branch(),
            ])
            ->headerActions([])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('activateSelected')
                        ->label('Activate')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->visible(fn (): bool => Perm::can('isms_vouchers', 'toggle_active'))
                        ->requiresConfirmation()
                        ->modalDescription('The picked vouchers are accepted at checkout again (unless they are void, used up or expired).')
                        ->action(function (Collection $records): void {
                            $changed = app(VoucherService::class)->bulkSetActive($records, true, 'picked in the list');
                            Notification::make()->title(number_format($changed).' voucher(s) activated.')->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('deactivateSelected')
                        ->label('Deactivate')
                        ->icon(Heroicon::OutlinedPauseCircle)
                        ->color('warning')
                        ->visible(fn (): bool => Perm::can('isms_vouchers', 'toggle_active'))
                        ->requiresConfirmation()
                        ->modalDescription('The picked vouchers stop working at checkout until they are activated again. Their history is kept.')
                        ->action(function (Collection $records): void {
                            $changed = app(VoucherService::class)->bulkSetActive($records, false, 'picked in the list');
                            Notification::make()->title(number_format($changed).' voucher(s) deactivated.')->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('voidSelected')
                        ->label('Void')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->visible(fn (): bool => Perm::can('isms_vouchers', 'void'))
                        ->requiresConfirmation()
                        ->schema(static::voidReasonFields())
                        ->action(function (Collection $records, array $data): void {
                            $reason = ReasonOptions::combine($data['reason'] ?? null, $data['reason_detail'] ?? null, ReasonOptions::voucherVoid());
                            $changed = app(VoucherService::class)->bulkVoid($records, (string) $reason, 'picked in the list');
                            Notification::make()->title(number_format($changed).' voucher(s) voided.')->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (): bool => Perm::can('isms_vouchers', 'edit')),
                Action::make('void')
                    ->color('danger')
                    ->visible(fn (): bool => Perm::can('isms_vouchers', 'void'))
                    ->requiresConfirmation()
                    ->schema(static::voidReasonFields())
                    ->action(function (Voucher $record, array $data): void {
                        $reason = ReasonOptions::combine($data['reason'] ?? null, $data['reason_detail'] ?? null, ReasonOptions::voucherVoid());
                        $record->update(['status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_VOID)]);
                        AuditLog::record('voucher.voided', $record, [
                            'code' => $record->code,
                            'reason' => $reason,
                        ]);
                        Notification::make()->title('Voucher voided.')->success()->send();
                    }),
                // Toggle the manual kill switch — deactivating stops the code
                // from validating while keeping its redemption history intact.
                Action::make('deactivate')
                    ->color('warning')
                    ->visible(fn (Voucher $record): bool => $record->is_active && Perm::can('isms_vouchers', 'toggle_active'))
                    ->requiresConfirmation()
                    ->action(function (Voucher $record): void {
                        $record->update(['is_active' => false]);
                        AuditLog::record('voucher.deactivated', $record, ['code' => $record->code]);
                        Notification::make()->title('Voucher deactivated.')->success()->send();
                    }),
                Action::make('activate')
                    ->color('success')
                    ->visible(fn (Voucher $record): bool => ! $record->is_active && Perm::can('isms_vouchers', 'toggle_active'))
                    ->requiresConfirmation()
                    ->action(function (Voucher $record): void {
                        $record->update(['is_active' => true]);
                        AuditLog::record('voucher.activated', $record, ['code' => $record->code]);
                        Notification::make()->title('Voucher activated.')->success()->send();
                    }),
            ]);
    }

    /** @return array<int, \Filament\Schemas\Components\Component|\Filament\Forms\Components\Field> */
    public static function voidReasonFields(): array
    {
        return [
            Select::make('reason')
                ->label('Reason')
                ->options(ReasonOptions::voucherVoid())
                ->live(),
            Textarea::make('reason_detail')
                ->label(fn (Get $get): string => $get('reason') === ReasonOptions::OTHER ? 'Describe the reason (required)' : 'Details (optional)')
                ->maxLength(500)
                ->visible(fn (Get $get): bool => blank($get('reason')) || $get('reason') === ReasonOptions::OTHER)
                ->required(fn (Get $get): bool => $get('reason') === ReasonOptions::OTHER),
        ];
    }

    // ── Printed voucher books: a run of codes at once ───────────────────

    /**
     * "Bulk create": saves one voucher for every code of a printed run —
     * a prefix and the numbers from/to (SV + 6000..8000), optionally
     * zero-padded — all of one type and value. All or nothing: a run that
     * overlaps a code already used creates nothing.
     */
    public static function bulkCreateAction(): Action
    {
        return Action::make('bulkCreate')
            ->label('Bulk create')
            ->icon(Heroicon::OutlinedSquare3Stack3d)
            ->color('gray')
            ->visible(fn (): bool => Perm::can('isms_vouchers', 'create'))
            ->modalHeading('Bulk create vouchers')
            ->modalDescription('Save a whole run of printed vouchers at once, e.g. the codes SV6000 to SV8000. Every voucher in the run gets the same type, value and validity, and can be used at checkout as soon as it is active.')
            ->modalSubmitActionLabel('Create vouchers')
            ->modalWidth(Width::FiveExtraLarge)
            ->schema([
                Section::make('Codes')
                    ->schema([
                        TextInput::make('prefix')
                            ->label('Prefix (optional)')
                            ->maxLength(20)
                            ->regex(VoucherService::CODE_PATTERN)
                            ->validationMessages(['regex' => 'The prefix may only use letters, numbers, -, _ and /.'])
                            ->placeholder('e.g. SV')
                            ->extraInputAttributes(['class' => 'font-mono uppercase'])
                            ->live(debounce: 500),
                        TextInput::make('from')
                            ->label('First number')
                            ->required()->numeric()->integer()->minValue(0)
                            ->live(debounce: 500),
                        TextInput::make('to')
                            ->label('Last number')
                            ->required()->numeric()->integer()->minValue(0)
                            ->gte('from')
                            ->validationMessages(['gte' => 'The last number must not be lower than the first.'])
                            ->live(debounce: 500),
                        TextInput::make('digits')
                            ->label('Digits (optional)')
                            ->numeric()->integer()->minValue(1)->maxValue(20)
                            ->helperText('Pad numbers with zeros: 4 turns 600 into 0600.')
                            ->live(debounce: 500),
                        TextEntry::make('range_preview')
                            ->hiddenLabel()
                            ->state(fn (Get $get): string => static::describeRange($get('prefix'), $get('from'), $get('to'), $get('digits')))
                            ->columnSpanFull(),
                        TextInput::make('batch_reference')
                            ->label('Batch name (optional)')
                            ->maxLength(60)
                            ->placeholder('The range, e.g. SV6000-SV8000')
                            ->helperText('Shown on each voucher and used to find the run again (Batch filter).')
                            ->columnSpan(2),
                        Toggle::make('is_active')
                            ->label('Active now')
                            ->default(true)
                            ->helperText('Off: the vouchers are saved switched off, and activated later as they are sold or handed out ("Update a range").')
                            ->columnSpan(2),
                    ])->columns(4),

                Section::make('Every voucher in the run')
                    ->schema([
                        RelationSelect::standalone(
                            name: 'voucher_type_id',
                            modelClass: VoucherType::class,
                            titleAttribute: 'name',
                            modifyQueryUsing: fn ($query) => $query->where('is_active', true)->orderBy('sort_order'),
                        )->label('Voucher type')->required()->live()
                            ->afterStateUpdated(fn (mixed $state, Set $set) => static::fillTypeDefaults($state, $set)),
                        TextEntry::make('gift_note')
                            ->hiddenLabel()
                            ->state('Gift vouchers are saved as "Not issued", and nothing below is required. What you enter is only the default: when each one is sold at the till (Gift voucher), these values are shown pre-filled to confirm or change before it is issued. Each one can then be used once.')
                            ->visible(fn (Get $get): bool => static::isGiftType($get('voucher_type_id')))
                            ->columnSpan(2),
                        RelationSelect::standalone(
                            name: 'discount_type_id',
                            modelClass: DiscountType::class,
                            titleAttribute: 'name',
                        )->label('Discount type')
                            ->required(fn (Get $get): bool => filled($get('voucher_type_id')) && ! static::isBalanceBased($get('voucher_type_id')) && ! static::isGiftType($get('voucher_type_id')))
                            ->visible(fn (Get $get): bool => ! static::isBalanceBased($get('voucher_type_id'))),
                        TextInput::make('discount_value')->label('Discount (amount or %)')
                            ->numeric()->minValue(0)->default(0)
                            ->visible(fn (Get $get): bool => ! static::isBalanceBased($get('voucher_type_id'))),
                        TextInput::make('initial_balance')
                            ->label(fn (Get $get): string => static::isGiftType($get('voucher_type_id')) ? 'Value of each voucher (default)' : 'Value of each voucher')
                            ->numeric()->minValue(fn (Get $get): float => static::isGiftType($get('voucher_type_id')) ? 0 : 0.01)->prefix('Rs.')
                            ->required(fn (Get $get): bool => static::isBalanceBased($get('voucher_type_id')) && ! static::isGiftType($get('voucher_type_id')))
                            ->visible(fn (Get $get): bool => static::isBalanceBased($get('voucher_type_id'))),
                        TextInput::make('minimum_purchase')->numeric()->minValue(0)->default(0)->prefix('Rs.'),
                        TextInput::make('maximum_discount')->numeric()->minValue(0)->prefix('Rs.')
                            ->visible(fn (Get $get): bool => ! static::isBalanceBased($get('voucher_type_id'))),
                        TextInput::make('usage_limit')->label('Uses allowed')->numeric()->integer()->minValue(1)
                            ->placeholder('Unlimited')
                            ->visible(fn (Get $get): bool => ! static::isGiftType($get('voucher_type_id'))),
                        RelationSelect::standalone(
                            name: 'branch_id',
                            modelClass: Branch::class,
                            titleAttribute: 'name',
                            modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                        )->label('Branch (optional)')->placeholder('Any branch'),
                        // A gift voucher is valid from the day it is sold.
                        DatePicker::make('valid_from')
                            ->visible(fn (Get $get): bool => ! static::isGiftType($get('voucher_type_id'))),
                        DatePicker::make('valid_until')->afterOrEqual('valid_from'),
                        Toggle::make('is_partial_redemption')->label('Can be spent a little at a time')
                            ->visible(fn (Get $get): bool => static::isBalanceBased($get('voucher_type_id')) && ! static::isGiftType($get('voucher_type_id'))),
                        Toggle::make('is_stackable')->label('Can be combined with other discounts'),
                        Textarea::make('notes')->maxLength(1000)->rows(2)->columnSpanFull(),
                    ])->columns(3),
            ])
            ->action(function (array $data, Action $action): void {
                if (filled($data['branch_id'] ?? null)) {
                    static::assertBranchAccessible((int) $data['branch_id']);
                }

                $type = VoucherType::findOrFail($data['voucher_type_id']);

                try {
                    $result = app(VoucherService::class)->bulkCreate(
                        attributes: [
                            'name' => $type->name,
                            'voucher_type_id' => $type->id,
                            'discount_type_id' => $type->is_balance_based ? null : ($data['discount_type_id'] ?? null),
                            'discount_value' => $type->is_balance_based ? 0 : (float) ($data['discount_value'] ?? 0),
                            'initial_balance' => $type->is_balance_based && filled($data['initial_balance'] ?? null) ? (float) $data['initial_balance'] : null,
                            'minimum_purchase' => (float) ($data['minimum_purchase'] ?? 0),
                            'maximum_discount' => $type->is_balance_based ? null : ($data['maximum_discount'] ?? null),
                            'usage_limit' => $data['usage_limit'] ?? null,
                            'is_partial_redemption' => $type->is_balance_based && ($data['is_partial_redemption'] ?? false),
                            'is_stackable' => (bool) ($data['is_stackable'] ?? false),
                            'is_active' => (bool) ($data['is_active'] ?? true),
                            'branch_id' => $data['branch_id'] ?? null,
                            'valid_from' => filled($data['valid_from'] ?? null) && ! $type->isGift() ? Carbon::parse($data['valid_from'])->startOfDay() : null,
                            'valid_until' => filled($data['valid_until'] ?? null) ? Carbon::parse($data['valid_until'])->endOfDay() : null,
                            'notes' => $data['notes'] ?? null,
                        ],
                        prefix: (string) ($data['prefix'] ?? ''),
                        from: (int) $data['from'],
                        to: (int) $data['to'],
                        digits: filled($data['digits'] ?? null) ? (int) $data['digits'] : null,
                        batchReference: $data['batch_reference'] ?? null,
                    );
                } catch (\RuntimeException $e) {
                    Notification::make()->title('Nothing was created')->body($e->getMessage())->danger()->persistent()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title(number_format($result['count']).' vouchers created')
                    ->body("{$result['first']} to {$result['last']}, batch {$result['batch']}."
                        .($result['not_issued'] ? ' They are Not issued until each one is sold at the till.' : '')
                        .(($data['is_active'] ?? true) ? '' : ' They are switched off until activated.'))
                    ->success()
                    ->send();
            });
    }

    /**
     * "Update a range": activate, deactivate or void every voucher of a
     * printed run at once — picked by its batch, or by prefix and numbers.
     */
    public static function rangeUpdateAction(): Action
    {
        $operations = fn (): array => array_filter([
            'activate' => Perm::can('isms_vouchers', 'toggle_active') ? 'Activate' : null,
            'deactivate' => Perm::can('isms_vouchers', 'toggle_active') ? 'Deactivate' : null,
            'void' => Perm::can('isms_vouchers', 'void') ? 'Void' : null,
        ]);

        return Action::make('rangeUpdate')
            ->label('Update a range')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->visible(fn (): bool => $operations() !== [])
            ->modalHeading('Activate, deactivate or void a range of vouchers')
            ->modalDescription('Pick the vouchers by their batch, or by the prefix and the first and last number of their codes. Only the vouchers you can see in the list change.')
            ->modalSubmitActionLabel('Apply')
            ->modalWidth(Width::ThreeExtraLarge)
            ->schema([
                Grid::make(3)->schema([
                    Select::make('operation')
                        ->label('Do this')
                        ->options($operations)
                        ->required()
                        ->live(),
                    Select::make('pick_by')
                        ->label('Pick vouchers by')
                        ->options(['range' => 'Code range', 'batch' => 'Batch'])
                        ->default('range')
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live(),
                    Select::make('batch_reference')
                        ->label('Batch')
                        ->options(fn (): array => Voucher::query()->whereNotNull('batch_reference')
                            ->distinct()->orderBy('batch_reference')->pluck('batch_reference', 'batch_reference')->all())
                        ->searchable()
                        ->required(fn (Get $get): bool => $get('pick_by') === 'batch')
                        ->visible(fn (Get $get): bool => $get('pick_by') === 'batch')
                        ->live()
                        ->columnSpanFull(),
                    TextInput::make('prefix')->label('Prefix (optional)')->maxLength(20)->placeholder('e.g. SV')
                        ->extraInputAttributes(['class' => 'font-mono uppercase'])
                        ->visible(fn (Get $get): bool => $get('pick_by') !== 'batch')
                        ->live(debounce: 500),
                    TextInput::make('from')->label('First number')->numeric()->integer()->minValue(0)
                        ->required(fn (Get $get): bool => $get('pick_by') !== 'batch')
                        ->visible(fn (Get $get): bool => $get('pick_by') !== 'batch')
                        ->live(debounce: 500),
                    TextInput::make('to')->label('Last number')->numeric()->integer()->minValue(0)
                        ->required(fn (Get $get): bool => $get('pick_by') !== 'batch')
                        ->gte('from')
                        ->visible(fn (Get $get): bool => $get('pick_by') !== 'batch')
                        ->live(debounce: 500),
                    TextEntry::make('match_preview')
                        ->hiddenLabel()
                        ->state(fn (Get $get): string => static::describeMatches(static::rangeSelection($get('pick_by'), $get('batch_reference'), $get('prefix'), $get('from'), $get('to'))))
                        ->columnSpanFull(),
                    Select::make('reason')
                        ->label('Reason for voiding')
                        ->options(ReasonOptions::voucherVoid())
                        ->visible(fn (Get $get): bool => $get('operation') === 'void')
                        ->live(),
                    Textarea::make('reason_detail')
                        ->label('Details')
                        ->maxLength(500)
                        ->visible(fn (Get $get): bool => $get('operation') === 'void')
                        ->required(fn (Get $get): bool => $get('operation') === 'void' && $get('reason') === ReasonOptions::OTHER)
                        ->columnSpanFull(),
                ]),
            ])
            ->action(function (array $data, Action $action) use ($operations): void {
                abort_unless(array_key_exists($data['operation'] ?? '', $operations()), 403);

                $vouchers = static::rangeSelection($data['pick_by'] ?? 'range', $data['batch_reference'] ?? null, $data['prefix'] ?? null, $data['from'] ?? null, $data['to'] ?? null);

                if ($vouchers === null || $vouchers->isEmpty()) {
                    Notification::make()->title('No vouchers match')->body('Nothing was changed.')->warning()->send();
                    $action->halt();

                    return;
                }

                $selection = ($data['pick_by'] ?? 'range') === 'batch'
                    ? 'batch '.$data['batch_reference']
                    : 'codes '.VoucherService::normaliseCode((string) ($data['prefix'] ?? '')).$data['from'].' to '.$data['to'];
                $service = app(VoucherService::class);

                $changed = match ($data['operation']) {
                    'activate' => $service->bulkSetActive($vouchers, true, $selection),
                    'deactivate' => $service->bulkSetActive($vouchers, false, $selection),
                    'void' => $service->bulkVoid($vouchers, (string) ReasonOptions::combine($data['reason'] ?? null, $data['reason_detail'] ?? null, ReasonOptions::voucherVoid()), $selection),
                };

                $verb = ['activate' => 'activated', 'deactivate' => 'deactivated', 'void' => 'voided'][$data['operation']];
                $unchanged = $vouchers->count() - $changed;

                Notification::make()
                    ->title(number_format($changed).' voucher(s) '.$verb)
                    ->body($unchanged > 0 ? number_format($unchanged).' already were.' : null)
                    ->success()
                    ->send();
            });
    }

    /**
     * The vouchers a range action applies to; null while the picker is
     * incomplete.
     *
     * @return Collection<int, Voucher>|null
     */
    public static function rangeSelection(?string $pickBy, mixed $batch, mixed $prefix, mixed $from, mixed $to): ?Collection
    {
        if ($pickBy === 'batch') {
            return filled($batch) ? Voucher::query()->where('batch_reference', $batch)->get() : null;
        }

        if (! is_numeric($from) || ! is_numeric($to) || (int) $to < (int) $from) {
            return null;
        }

        return app(VoucherService::class)->inRange((string) $prefix, (int) $from, (int) $to);
    }

    /** "2,001 vouchers: SV6000 to SV8000" for the bulk-create preview. */
    public static function describeRange(mixed $prefix, mixed $from, mixed $to, mixed $digits): string
    {
        if (! is_numeric($from) || ! is_numeric($to)) {
            return 'Enter the first and last number to see the codes.';
        }

        $from = (int) $from;
        $to = (int) $to;

        if ($to < $from) {
            return 'The last number must not be lower than the first.';
        }

        $count = $to - $from + 1;
        if ($count > VoucherService::BULK_LIMIT) {
            return number_format($count).' vouchers — at most '.number_format(VoucherService::BULK_LIMIT).' can be created at a time.';
        }

        $digits = is_numeric($digits) && (int) $digits > 0 ? (int) $digits : null;
        [$first] = VoucherService::rangeCodes((string) $prefix, $from, $from, $digits);
        [$last] = VoucherService::rangeCodes((string) $prefix, $to, $to, $digits);

        return $count === 1
            ? "1 voucher: {$first}"
            : number_format($count)." vouchers: {$first}, … {$last}";
    }

    /** "1,250 vouchers match (SV6000 … SV7249): 1,100 active, 150 inactive." */
    public static function describeMatches(?Collection $vouchers): string
    {
        if ($vouchers === null) {
            return 'Pick a batch, or enter the first and last number, to see which vouchers change.';
        }

        if ($vouchers->isEmpty()) {
            return 'No vouchers match.';
        }

        $codes = $vouchers->pluck('code')->sort(SORT_NATURAL)->values();
        $active = $vouchers->where('is_active', true)->count();
        $void = $vouchers->where('status_id', Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_VOID))->count();

        return number_format($vouchers->count()).' voucher(s) match'
            .($codes->count() > 1 ? " ({$codes->first()} … {$codes->last()})" : " ({$codes->first()})")
            .': '.number_format($active).' active, '.number_format($vouchers->count() - $active).' inactive'
            .($void > 0 ? ', '.number_format($void).' void' : '').'.';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVouchers::route('/'),
            'create' => CreateVoucher::route('/create'),
            'edit' => EditVoucher::route('/{record}/edit'),
        ];
    }
}
