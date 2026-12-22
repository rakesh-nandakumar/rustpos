<?php

namespace App\Filament\Resources;

use App\Filament\Exports\SupplierPaymentExporter;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\SupplierPaymentResource\Pages\CreateSupplierPayment;
use App\Filament\Resources\SupplierPaymentResource\Pages\ManageSupplierPayments;
use App\Models\Lookups\PaymentMethod;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierPayment;
use App\Services\CurrentContext;
use App\Services\Storage\TenantStorage;
use App\Services\SupplierPaymentService;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class SupplierPaymentResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = SupplierPayment::class;

    protected static string $permissionModuleKey = SupplierPayment::MODULE;

    protected static string $exporter = SupplierPaymentExporter::class;

    protected static ?string $navigationLabel = 'Supply Payments';

    protected static ?string $modelLabel = 'supply payment';

    protected static ?string $pluralModelLabel = 'Supply Payments';

    protected static string|\UnitEnum|null $navigationGroup = 'Purchasing';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'payment_number';

    protected static function hasModulePermission(string $action): bool
    {
        return (Auth::user()?->hasPermissionTo(static::$permissionModuleKey.'.access') ?? false)
            && (Auth::user()?->hasPermissionTo(static::$permissionModuleKey.'.'.$action) ?? false);
    }

    public static function canView(Model $record): bool
    {
        return static::hasModulePermission('view');
    }

    public static function canExport(): bool
    {
        return static::hasModulePermission('export');
    }

    public static function selectedMethod(Get $get): ?PaymentMethod
    {
        return PaymentMethod::find($get('payment_method_id'));
    }

    public static function isCheque(Get $get): bool
    {
        $method = static::selectedMethod($get);

        return $method?->code === PaymentMethod::CHEQUE || (bool) $method?->requires_cheque_fields;
    }

    private static function setDefaultChequeDate(Get $get, Set $set): void
    {
        if (! static::isCheque($get)) {
            $set('cheque_date', null);

            return;
        }

        $supplierId = $get('supplier_id');
        $supplier = filled($supplierId) ? Supplier::query()->find($supplierId) : null;
        $set('cheque_date', $supplier?->chequeMaturityDateFor($get('payment_date')));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Payment record')
                ->description('Keep a reference of payments made to suppliers, including advances and part payments. This register does not move till cash or change supplier ledger balances.')
                ->schema([
                    Select::make('supplier_id')->label('Supplier')->required()->searchable()
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set) => static::setDefaultChequeDate($get, $set))
                        ->options(fn (?SupplierPayment $record): array => Supplier::withTrashed()
                            ->where(fn ($query) => $query->whereNull('deleted_at')->when($record, fn ($query) => $query->orWhere('id', $record->supplier_id)))
                            ->orderBy('name')->pluck('name', 'id')->all()),
                    Select::make('branch_id')->label('Branch')->required()
                        ->options(fn (): array => app(CurrentContext::class)->branches()->pluck('name', 'id')->all())
                        ->default(fn (): ?int => app(CurrentContext::class)->branchId()),
                    TextInput::make('amount')->required()->numeric()->minValue(0.01)->maxValue(9999999999.99)->rule('decimal:0,2')
                        ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol()),
                    DatePicker::make('payment_date')->label('Payment / issue date')->required()->default(today())->maxDate(today())
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set) => static::setDefaultChequeDate($get, $set)),
                    Select::make('payment_method_id')->label('Payment method')->required()->searchable()->live()
                        ->options(fn (?SupplierPayment $record): array => PaymentMethod::query()
                            ->whereNotIn('code', PaymentMethod::SYSTEM)
                            ->where(fn ($query) => $query->where('is_active', true)->when($record, fn ($query) => $query->orWhere('id', $record->payment_method_id)))
                            ->orderBy('sort_order')->pluck('name', 'id')->all())
                        ->afterStateUpdated(function (Get $get, Set $set): void {
                            foreach (['reference', 'cheque_number', 'cheque_bank', 'cheque_branch', 'cheque_date', 'status_reason'] as $key) {
                                $set($key, null);
                            }
                            $set('custom_fields', []);
                            $set('custom_uploads', []);
                            $pending = static::isCheque($get) || ! static::selectedMethod($get)?->auto_approve;
                            $set('status', $pending ? 'pending' : 'paid');
                            $set('settled_date', $pending ? null : $get('payment_date'));
                            static::setDefaultChequeDate($get, $set);
                        }),
                    Select::make('status')->required()->live()->default('pending')
                        ->options(fn (Get $get): array => static::isCheque($get) ? SupplierPayment::STATUSES : array_diff_key(SupplierPayment::STATUSES, ['bounced' => true]))
                        ->afterStateUpdated(fn (Get $get, Set $set, $state) => $set('settled_date', $state === 'paid' ? $get('payment_date') : null)),
                    DatePicker::make('settled_date')->label('Paid / clearance date')->maxDate(today())
                        ->visible(fn (Get $get): bool => $get('status') === 'paid')->required(fn (Get $get): bool => $get('status') === 'paid')
                        ->helperText('For a cheque, enter the actual bank clearance date, on or after its maturity date.'),
                    TextInput::make('reference')->label('Transaction / receipt reference')->maxLength(200)
                        ->required(fn (Get $get): bool => (bool) static::selectedMethod($get)?->requires_reference),
                    TextInput::make('invoice_reference')->label('Supplier invoice / purchase reference')->maxLength(200)
                        ->helperText('Invoice numbers, GRN or purchase order covered by this payment.'),
                    TextInput::make('payee')->label('Payee / received by')->maxLength(150),
                    TextInput::make('bank_name')->label('Paying bank')->maxLength(100),
                    TextInput::make('bank_account')->label('Paying account reference')->maxLength(100)
                        ->helperText('Account name or last four digits only. Do not enter full card details.'),
                    Textarea::make('status_reason')->label('Bounce / cancellation reason')->maxLength(2000)->columnSpanFull()
                        ->visible(fn (Get $get): bool => in_array($get('status'), ['bounced', 'cancelled'], true))
                        ->required(fn (Get $get): bool => in_array($get('status'), ['bounced', 'cancelled'], true)),
                ])->columns(2)->columnSpanFull(),
            Section::make('Cheque details')->visible(fn (Get $get): bool => static::isCheque($get))
                ->description('An issued cheque remains pending until it clears. Use the date on the cheque as its maturity date; record a bounce or stop-payment with a reason.')
                ->schema([
                    TextInput::make('cheque_number')->required()->maxLength(50),
                    TextInput::make('cheque_bank')->label('Bank drawn on')->required()->maxLength(100),
                    TextInput::make('cheque_branch')->label('Bank branch')->maxLength(100),
                    DatePicker::make('cheque_date')->label('Cheque maturity date')->required()
                        ->helperText('Prefilled from the supplier’s default maturity period when configured. You can adjust it for this cheque.'),
                ])->columns(2)->columnSpanFull(),
            Section::make('Payment method details')->schema(fn (Get $get, ?SupplierPayment $record): array => static::customFieldComponents(static::selectedMethod($get), $record))
                ->visible(fn (Get $get): bool => ! empty(static::selectedMethod($get)?->fields))->columns(2)->columnSpanFull(),
            Section::make('Evidence and notes')->schema([
                FileUpload::make('attachment_upload')->label('Receipt / bank advice / cheque copy')->storeFiles(false)->maxSize(10240)
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp']),
                Placeholder::make('current_attachment')->label('Saved evidence')
                    ->visible(fn (?SupplierPayment $record): bool => filled($record?->attachment_path))
                    ->content(fn (?SupplierPayment $record): HtmlString => static::attachmentLink($record?->attachment_path)),
                Toggle::make('remove_attachment')->label('Remove saved evidence')->visible(fn (?SupplierPayment $record): bool => filled($record?->attachment_path)),
                Textarea::make('notes')->maxLength(5000)->columnSpanFull(),
            ])->columns(2)->columnSpanFull(),
        ]);
    }

    public static function customFieldComponents(?PaymentMethod $method, ?SupplierPayment $record): array
    {
        $components = [];
        foreach ($method?->isCustom() ? ($method->fields ?? []) : [] as $field) {
            $key = $field['key'];
            $component = match ($field['type'] ?? 'text') {
                'dropdown' => Select::make("custom_fields.{$key}")->options(array_combine($field['options'] ?? [], $field['options'] ?? [])),
                'number' => TextInput::make("custom_fields.{$key}")->numeric(),
                'file' => FileUpload::make("custom_uploads.{$key}")->storeFiles(false)->maxSize(10240)
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp']),
                default => TextInput::make("custom_fields.{$key}")->maxLength(2000),
            };
            $savedFile = ($field['type'] ?? '') === 'file' && $record?->payment_method_id == $method->id ? ($record?->custom_fields[$key] ?? null) : null;
            $components[] = $component->label($field['label'])->required(! empty($field['required']) && ! $savedFile);
            if ($savedFile) {
                $components[] = Placeholder::make('saved_'.$key)->label('Saved '.$field['label'])->content(static::attachmentLink($savedFile));
            }
        }

        return $components;
    }

    public static function attachmentLink(?string $path): HtmlString
    {
        $url = app(TenantStorage::class)->resolveUrl($path);

        return new HtmlString($url ? '<a href="'.e($url).'" target="_blank" rel="noopener">Open evidence</a>' : 'Evidence unavailable');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Payment')->schema([
                TextEntry::make('payment_number'), TextEntry::make('supplier.name')->label('Supplier'),
                TextEntry::make('branch.name')->label('Branch'), TextEntry::make('paymentMethod.name')->label('Payment method'),
                TextEntry::make('amount')->money(fn (): string => app(CurrentContext::class)->currencyCode()),
                TextEntry::make('status')->badge()->formatStateUsing(fn (string $state): string => SupplierPayment::STATUSES[$state]),
                TextEntry::make('payment_date')->date(), TextEntry::make('settled_date')->date()->placeholder('Awaiting settlement'),
                TextEntry::make('reference')->placeholder('-'), TextEntry::make('invoice_reference')->placeholder('-'),
                TextEntry::make('payee')->placeholder('-'), TextEntry::make('bank_name')->placeholder('-'), TextEntry::make('bank_account')->placeholder('-'),
            ])->columns(2)->columnSpanFull(),
            Section::make('Cheque')->visible(fn (SupplierPayment $record): bool => $record->isCheque())->schema([
                TextEntry::make('cheque_number'), TextEntry::make('cheque_bank'), TextEntry::make('cheque_branch')->placeholder('-'),
                TextEntry::make('cheque_date')->label('Maturity date')->date(),
            ])->columns(2)->columnSpanFull(),
            Section::make('Payment method details')->schema(function (SupplierPayment $record): array {
                $fields = collect($record->paymentMethod?->fields ?? [])->keyBy('key');

                return collect($record->custom_fields ?? [])->map(function ($value, $key) use ($fields): TextEntry {
                    $entry = TextEntry::make('custom_fields.'.$key)->label($fields[$key]['label'] ?? str_replace('_', ' ', $key))->placeholder('-');

                    return ($fields[$key]['type'] ?? null) === 'file'
                        ? $entry->formatStateUsing(fn (?string $state): HtmlString => static::attachmentLink($state))
                        : $entry;
                })->values()->all();
            })->visible(fn (SupplierPayment $record): bool => ! empty($record->custom_fields))->columns(2)->columnSpanFull(),
            Section::make('Evidence and audit')->schema([
                TextEntry::make('status_reason')->placeholder('-'), TextEntry::make('notes')->placeholder('-'),
                TextEntry::make('attachment_path')->label('Payment evidence')->formatStateUsing(fn (?string $state): HtmlString => static::attachmentLink($state))->placeholder('No evidence attached'),
                TextEntry::make('creator.name')->label('Recorded by'), TextEntry::make('created_at')->dateTime(),
                TextEntry::make('updater.name')->label('Last updated by'), TextEntry::make('updated_at')->dateTime(),
            ])->columns(2)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();

        return static::standardTableDefaults($table)
            ->description(static::tableInfoBox('References for outgoing supplier payments. Pending cheques are commitments; only Paid / cleared records are settled. Use the filters to review maturity dates and payment history.'))
            ->columns([
                TextColumn::make('payment_number')->label('Payment no.')->searchable()->sortable(),
                TextColumn::make('supplier.name')->label('Supplier')->searchable()->sortable(),
                TextColumn::make('payment_date')->label('Payment date')->date()->sortable(),
                TextColumn::make('amount')->money($currency)->sortable()->summarize(Sum::make()->money($currency)->label('Filtered amount')),
                TextColumn::make('paymentMethod.name')->label('Method'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => SupplierPayment::STATUSES[$state])
                    ->color(fn (string $state): string => match ($state) {
                        'paid' => 'success', 'pending' => 'warning', 'bounced' => 'danger', default => 'gray'
                    }),
                TextColumn::make('cheque_number')->searchable()->placeholder('-'),
                TextColumn::make('cheque_date')->label('Maturity')->date()->sortable()
                    ->color(fn (SupplierPayment $record): string => $record->status === 'pending' && $record->cheque_date?->lte(today()) ? 'danger' : 'gray'),
                TextColumn::make('reference')->searchable()->toggleable(),
                TextColumn::make('invoice_reference')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('branch.name')->toggleable(),
                TextColumn::make('settled_date')->date()->toggleable(isToggledHiddenByDefault: true),
            ])->filters([
                SelectFilter::make('supplier_id')->label('Supplier')->options(fn (): array => Supplier::withTrashed()->orderBy('name')->pluck('name', 'id')->all())->searchable(),
                SelectFilter::make('status')->options(SupplierPayment::STATUSES),
                SelectFilter::make('payment_method_id')->label('Payment method')->options(fn (): array => PaymentMethod::orderBy('sort_order')->pluck('name', 'id')->all()),
                SelectFilter::make('branch_id')->label('Branch')->options(fn (): array => app(CurrentContext::class)->branches()->pluck('name', 'id')->all()),
                Filter::make('payment_date')->schema([DatePicker::make('from'), DatePicker::make('to')->afterOrEqual('from')])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('payment_date', '>=', $date))
                        ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('payment_date', '<=', $date))),
                Filter::make('maturity')->label('Cheque maturity')->schema([DatePicker::make('from'), DatePicker::make('to')->afterOrEqual('from')])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('cheque_date', '>=', $date))
                        ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('cheque_date', '<=', $date))),
                Filter::make('due_cheques')->label('Pending cheques due / overdue')->query(fn (Builder $query): Builder => $query->where('status', 'pending')->whereDate('cheque_date', '<=', today())),
                Filter::make('upcoming_cheques')->label('Pending cheques due in next 7 days')->query(fn (Builder $query): Builder => $query->where('status', 'pending')->whereBetween('cheque_date', [today(), today()->addDays(7)])),
            ])->headerActions(static::standardExportActions())
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->using(fn (SupplierPayment $record, array $data): SupplierPayment => app(SupplierPaymentService::class)->save($record, $data)),
                DeleteAction::make()->modalDescription('Remove this payment from the register? Its audit history and saved evidence are retained.')
                    ->using(function (SupplierPayment $record): bool {
                        app(SupplierPaymentService::class)->delete($record);

                        return true;
                    }),
            ])->defaultSort('payment_date', 'desc')->emptyStateHeading('No supplier payments recorded')->emptyStateDescription('Record a supplier payment to start your payment history.');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['supplier', 'paymentMethod', 'branch']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSupplierPayments::route('/'),
            'create' => CreateSupplierPayment::route('/create'),
        ];
    }
}
