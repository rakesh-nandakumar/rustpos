<?php

namespace App\Filament\Resources;

use App\Filament\Exports\InvoiceExporter;
use App\Filament\Resources\Concerns\AssertsBranchAccess;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\CreateLegacyInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Support\Chip;
use App\Filament\Support\Perm;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Filament\Support\TillFilter;
use App\Models\Catalog\Product;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Returns\CreditNote;
use App\Models\Sales\CardMachine;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use App\Services\VatSettings;
use App\Support\Quantity;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Ported from App\Http\Controllers\Isms\InvoiceController + InvoiceService
 * (docs/migration-plan.md Phase 5).
 *
 * Behaviour preserved from the source controller:
 *  - index scoping: without `isms_invoices.view_all` a user only sees invoices
 *    they created themselves (`created_by`); the listing includes soft-deleted
 *    rows (`withTrashed()`), which the detail pages do not.
 *  - show/edit/delete/applyCredit all run assertOwnershipOrViewAll() — expressed
 *    here as record-level canView()/canEdit()/canDelete() overrides, so a
 *    non-owner gets the same 403 rather than a silent 404.
 *  - the create page reproduces checkoutComplete() (the path the source UI
 *    actually drives), not store(). See the Decisions Log: `POST /isms/invoices`
 *    (store()) is routed but called by nothing in resources/js — dead code, so
 *    no separate surface was built for it.
 *  - a line's price is never trusted from the client; InvoiceService::create()
 *    reprices every product line from the catalog itself.
 */
class InvoiceResource extends Resource
{
    use AssertsBranchAccess;
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Invoice::class;

    protected static string $permissionModuleKey = 'isms_invoices';

    protected static string $exporter = InvoiceExporter::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'invoice_number';

    /**
     * The source's `isms_invoices.view_all` gate: without it, a user is limited
     * to the invoices they created.
     */
    public static function canViewAll(): bool
    {
        return Auth::user()?->hasPermissionTo('isms_invoices.view_all') ?? false;
    }

    /**
     * InvoiceController::assertOwnershipOrViewAll() — reps may only act on
     * invoices they created themselves.
     */
    public static function ownsOrViewAll(Model $record): bool
    {
        return static::canViewAll() || $record->created_by === Auth::id();
    }

    public static function canView(Model $record): bool
    {
        return static::hasModulePermission('view') && static::ownsOrViewAll($record);
    }

    /**
     * Producing the printed invoice document (InvoicePrintController, the A4 /
     * 80mm actions on ViewInvoice, and the POS receipt modal). Two ways in,
     * because two modules legitimately put the same paper on the counter:
     *
     *   - the invoice module's own print actions — `isms_invoices.print` on an
     *     invoice the actor is allowed to see at all;
     *   - the receipt handed over at the register — `pos.checkout` on an invoice
     *     the cashier rang up themselves.
     *
     * The second clause is why this method exists. The print route used to
     * require `isms_invoices.view`, which POS-only roles deliberately do not
     * hold (the seeded Manager role has `pos.checkout` and no `isms_invoices.*`
     * at all), so a cashier could take the money and then be handed
     * `can_print: false` instead of a receipt. `isms_invoices.print` itself was
     * meanwhile declared in the catalog and granted to the Sales Person role but
     * checked by nothing.
     */
    public static function canPrint(Model $record): bool
    {
        if (Perm::can('isms_invoices', 'print') && static::canView($record)) {
            return true;
        }

        return Perm::can('pos', 'checkout') && $record->created_by === Auth::id();
    }

    /**
     * Printing a sale's receipt at the till: anyone who works the POS, for
     * any sale of the branch the till sells from (the Invoice branch scope
     * already keeps other branches' sales out). The receipt is part of the
     * sale, so it is never held back by an invoice-module permission — the
     * cashier prints it the moment the sale completes, and reprints it later.
     * The back office keeps canPrint().
     */
    public static function canPrintAtTill(Model $record): bool
    {
        return Perm::can('pos', 'access');
    }

    public static function canEdit(Model $record): bool
    {
        return static::hasModulePermission('edit') && static::ownsOrViewAll($record);
    }

    public static function canDelete(Model $record): bool
    {
        return static::hasModulePermission('delete') && static::ownsOrViewAll($record);
    }

    /**
     * The full checkout form — the Filament expression of the source's
     * two-step create.tsx → checkout.tsx flow (which only split across two
     * pages because Inertia needed a session hand-off between them; the
     * submitted payload and the resulting InvoiceService::create() call are
     * identical).
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Order')
                ->description('Who the invoice is for, which branch sold the goods, and any discount on the whole bill. The invoice is the document that records the sale.')
                ->schema([
                    RelationSelect::make(
                        name: 'customer_id',
                        relationship: 'customer',
                        titleAttribute: 'business_name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                        createPermission: 'isms_customers.create',
                    )->label('Customer')->required()
                        ->helperText('Search by name, phone or NIC — or add a new customer with the + button.'),
                    RelationSelect::make(
                        name: 'branch_id',
                        relationship: 'branch',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )->label('Branch')->required()
                        ->helperText('The branch that sold the goods — stock is deducted and the sale is reported there.'),
                    TextInput::make('discount')
                        ->label('Order discount')
                        ->numeric()->minValue(0)->maxValue(99999999.99)
                        ->default(0)->prefix('Rs.')
                        ->helperText('A set amount off the whole invoice, on top of any line discounts.')
                        ->visible(fn (): bool => Perm::can('isms_invoices', 'discount')),
                    Textarea::make('note')->maxLength(500)->columnSpanFull(),
                ])->columns(3),

            Section::make('Items')
                ->description('The goods being sold — one line per product. Prices are re-checked against the catalog when the invoice is saved.')
                ->schema([
                    Repeater::make('items')
                        ->schema([
                            ProductSelect::standalone(
                                modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                            )->label('Product')->required()->live()->columnSpanFull(),
                            TextInput::make('quantity')
                                ->numeric()->required()
                                ->minValue(0.01)->maxValue(1000000)
                                ->default(1)
                                ->suffix(fn (Get $get): ?string => Quantity::unitLabel(Product::find($get('product_id'))?->baseUnit)),
                            TextInput::make('unit_price')
                                ->numeric()->required()
                                ->minValue(0)->maxValue(99999999.99)
                                ->prefix('Rs.')
                                ->helperText('Repriced from the catalog on save.'),
                            TextInput::make('vat_rate')
                                ->numeric()->minValue(0)->maxValue(100)
                                ->default(0)->suffix('%')
                                ->helperText('The VAT charged on this line, usually filled in from the product. Change it only if this sale is different.')
                                ->visible(fn (): bool => app(VatSettings::class)->enabled()),
                        ])
                        ->columns(3)
                        ->minItems(1)
                        ->addActionLabel('Add item')
                        ->columnSpanFull(),
                ]),

            Section::make('Payments')
                ->description('How the customer is paying — add one entry per payment method. A payment can never exceed the invoice total.')
                ->schema([
                    Repeater::make('payments')
                        ->schema([
                            Select::make('method')
                                ->options(fn (): array => static::paymentMethodOptions())
                                ->required()
                                ->helperText('How the money is paid — cash, card, bank transfer or cheque.')
                                ->live()
                                ->afterStateUpdated(fn ($state, Set $set) => static::clearPaymentFields($set)),
                            TextInput::make('amount')
                                ->numeric()->required()
                                ->minValue(0.01)->prefix('Rs.')
                                // A payment can never exceed what the invoice is
                                // worth — the service enforces the same cap
                                // authoritatively on save.
                                ->maxValue(fn (Get $get): float => max(0.01, static::estimatePayable($get)))
                                ->helperText(fn (Get $get): string => 'Invoice total: Rs. '.number_format(static::estimatePayable($get), 2)),
                            // Shown only when the chosen method needs it — same
                            // rule as sales orders and the POS checkout.
                            TextInput::make('reference')->maxLength(100)
                                ->helperText('The transaction reference — e.g. the card slip number or bank transfer ID.')
                                ->visible(fn (Get $get): bool => static::shouldShowReferenceField($get))
                                ->required(fn (Get $get): bool => static::selectedMethodRequiresReference($get)),
                            TextInput::make('cheque_number')->maxLength(50)
                                ->visible(fn (Get $get): bool => static::selectedMethodRequiresChequeFields($get))
                                ->required(fn (Get $get): bool => static::selectedMethodRequiresChequeFields($get)),
                            TextInput::make('cheque_bank')->maxLength(100)
                                ->visible(fn (Get $get): bool => static::selectedMethodRequiresChequeFields($get))
                                ->required(fn (Get $get): bool => static::selectedMethodRequiresChequeFields($get)),
                            TextInput::make('cheque_branch')->maxLength(100)
                                ->visible(fn (Get $get): bool => static::selectedMethodRequiresChequeFields($get)),
                            DatePicker::make('cheque_date')
                                ->visible(fn (Get $get): bool => static::selectedMethodRequiresChequeFields($get))
                                ->required(fn (Get $get): bool => static::selectedMethodRequiresChequeFields($get)),
                            ...static::paymentCustomFieldComponents(),
                        ])
                        // This Section is one of two side by side on the page, so 3
                        // columns of fields (some with longer labels like "Cheque
                        // bank") only had roughly half the viewport to work with.
                        ->columns(2)
                        ->defaultItems(0)
                        ->addActionLabel('Add payment')
                        ->columnSpanFull(),
                ])->collapsed(),

            Section::make('Credit, vouchers & loyalty')
                ->description('Ways to reduce the bill without changing the items — the customer\'s credit notes, vouchers and loyalty points.')
                ->schema([
                    Select::make('credit_note_ids')
                        ->label('Apply credit notes')
                        ->multiple()
                        ->options(fn (): array => static::issuedCreditNoteOptions())
                        ->helperText('Money the customer is owed from a previous return, applied to this bill. Only notes belonging to the selected customer are offered.'),
                    TextInput::make('voucher_codes')
                        ->label('Voucher codes')
                        ->helperText('Voucher codes the customer wants to use on this bill — separate multiple with commas.')
                        ->maxLength(255),
                    TextInput::make('redeem_points')
                        ->label('Redeem loyalty points')
                        ->numeric()->minValue(0)->default(0)
                        ->helperText('Loyalty points the customer is spending on this bill — they come off the customer\'s balance and reduce the total.'),
                ])->columns(3)->collapsed(),
        ]);
    }

    /**
     * The active built-in methods (whatever the tenant hasn't toggled off in
     * master control) plus any active tenant-defined custom method.
     *
     * @return array<string, string>
     */
    public static function paymentMethodOptions(): array
    {
        return PaymentMethod::checkoutOptions();
    }

    /**
     * Same per-method field rules as sales orders and the POS checkout —
     * reference / cheque / custom fields only appear for methods that need them.
     *
     * @return array<string, array{requires_reference: bool, requires_cheque_fields: bool, fields: array<int, array<string, mixed>>}>
     */
    public static function paymentMethodConfig(): array
    {
        return PaymentMethod::active()
            ->mapWithKeys(fn (PaymentMethod $method): array => [$method->code => [
                'requires_reference' => (bool) $method->requires_reference,
                'requires_cheque_fields' => (bool) $method->requires_cheque_fields,
                'fields' => $method->fields ?? [],
            ]])
            ->all();
    }

    private static function selectedMethodConfig(Get $get): ?array
    {
        $code = (string) $get('method');

        return $code === '' ? null : (static::paymentMethodConfig()[$code] ?? null);
    }

    private static function selectedMethodRequiresChequeFields(Get $get): bool
    {
        return (bool) (static::selectedMethodConfig($get)['requires_cheque_fields'] ?? false);
    }

    private static function selectedMethodRequiresReference(Get $get): bool
    {
        return (bool) (static::selectedMethodConfig($get)['requires_reference'] ?? false);
    }

    private static function shouldShowReferenceField(Get $get): bool
    {
        return in_array((string) $get('method'), [PaymentMethod::CARD, PaymentMethod::BANK_TRANSFER], true)
            || static::selectedMethodRequiresReference($get);
    }

    /** @return array<int, string> */
    private static function selectedMethodFieldKeys(Get $get): array
    {
        $config = static::selectedMethodConfig($get);

        return $config ? array_column($config['fields'], 'key') : [];
    }

    /** @return array<int, Component> */
    public static function paymentCustomFieldComponents(): array
    {
        $byKey = [];

        foreach (PaymentMethod::active() as $method) {
            foreach ($method->fields ?? [] as $field) {
                if (($field['type'] ?? 'text') === 'file') {
                    continue;
                }

                $key = (string) ($field['key'] ?? '');

                if ($key === '') {
                    continue;
                }

                $current = $byKey[$key] ?? null;

                if ($current === null || (empty($current['required']) && ! empty($field['required']))) {
                    $byKey[$key] = [
                        'label' => (string) ($field['label'] ?? ucwords(str_replace('_', ' ', $key))),
                        'type' => (string) ($field['type'] ?? 'text'),
                        'required' => ! empty($field['required']),
                        'options' => array_values($field['options'] ?? []),
                    ];
                }
            }
        }

        $components = [];

        foreach ($byKey as $key => $field) {
            $belongsToMethod = fn (Get $get): bool => in_array($key, static::selectedMethodFieldKeys($get), true);

            $component = match ($field['type']) {
                'dropdown' => Select::make("custom_fields.{$key}")
                    ->options(array_combine($field['options'], $field['options'])),
                'number' => TextInput::make("custom_fields.{$key}")->numeric(),
                default => TextInput::make("custom_fields.{$key}"),
            };

            $components[] = $component
                ->label($field['label'])
                ->visible($belongsToMethod)
                ->required(fn (Get $get): bool => $field['required'] && $belongsToMethod($get))
                ->live();
        }

        return $components;
    }

    public static function clearPaymentFields(Set $set): void
    {
        $set('reference', null);
        $set('cheque_number', null);
        $set('cheque_bank', null);
        $set('cheque_branch', null);
        $set('cheque_date', null);
        $set('custom_fields', []);
        $set('card_machine_id', null);
    }

    /**
     * A card payment's card machine, once the branch has any: the branch's
     * active machines to choose from, and required while there are some
     * (CardMachineService). Hidden for every other method.
     *
     * @param  \Closure(Get): ?int  $branchId  the branch the payment is taken at
     * @param  ?\Closure(Get): bool  $isCard  whether the chosen method is card (default: a `method` code field)
     */
    public static function cardMachineField(\Closure $branchId, ?\Closure $isCard = null): Select
    {
        $isCard ??= fn (Get $get): bool => (string) $get('method') === PaymentMethod::CARD;
        $machines = fn (Get $get): array => ($id = $branchId($get))
            ? CardMachine::activeForBranch((int) $id)
                ->mapWithKeys(fn (CardMachine $machine): array => [$machine->id => $machine->label()])
                ->all()
            : [];

        return Select::make('card_machine_id')
            ->label('Card machine')
            ->helperText('The card machine the card went through — it goes on that machine\'s expected balance.')
            ->options($machines)
            ->visible(fn (Get $get): bool => $isCard($get) && $machines($get) !== [])
            ->required(fn (Get $get): bool => $isCard($get) && $machines($get) !== []);
    }

    /**
     * @return array<int, string>
     */
    public static function issuedCreditNoteOptions(): array
    {
        return CreditNote::query()
            // Spendable, not merely issued: a part-used note stays issued and
            // must be offered at what is LEFT on it, not its face value.
            ->spendable()
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (CreditNote $cn): array => [$cn->id => $cn->pickerLabel()])
            ->all();
    }

    /**
     * The invoice total as the form can estimate it from the items grid —
     * the same maths InvoiceService applies on save (lines are repriced from
     * the catalog, so this is a UX cap; the service is the authority).
     */
    public static function estimatePayable(Get $get): float
    {
        $vatEnabled = app(VatSettings::class)->enabled();
        $subtotal = 0.0;
        $vatTotal = 0.0;

        foreach ($get('../../items') ?? [] as $item) {
            $gross = (float) ($item['unit_price'] ?? 0) * (float) ($item['quantity'] ?? 0);
            $subtotal += $gross;
            if ($vatEnabled) {
                $vatTotal += $gross * ((float) ($item['vat_rate'] ?? 0) / 100);
            }
        }

        return round(max(0, $subtotal - (float) ($get('../../discount') ?? 0) + $vatTotal), 2);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No invoices yet')
            ->emptyStateDescription('Invoices raised at the till or from sales orders will appear here.')
            ->description(static::tableInfoBox('Every invoice raised at the till, converted from a sales order, or created manually — who bought what, from which branch, what it cost and what has been paid. Search by invoice number or customer, filter by channel, order status, payment status, total or date, sort any column, and export the list to Excel, CSV or PDF. Click a row to view the full invoice, use the row actions to update its order status, or delete an invoice by mistake.'))

            // withTrashed() matches the source index's ->withTrashed(); the
            // ownership filter matches its ->when(! $canViewAll, ...).
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withTrashed()
                ->when(app(CurrentContext::class)->isTaQuarantined() || (auth()->user()?->is_ta_user ?? false), fn (Builder $q) => $q->where('is_ta_invoice', false))
                ->when(! static::canViewAll(), fn (Builder $q) => $q->where('created_by', Auth::id())))
            ->columns([
                // Also searchable by the provisional receipt's reference (OFF-…):
                // a customer who was handed that slip while the till could not
                // reach the server returns with it, not with an invoice number.
                Chip::documentNumber('invoice_number', 'Invoice #')
                    ->searchable(['invoice_number', 'offline_reference'])
                    ->description(fn (Invoice $record): ?string => $record->offline_reference ? 'Receipt '.$record->offline_reference : null)
                    ->sortable(),
                TextColumn::make('customer.business_name')->label('Customer')->searchable()->placeholder('Walk-in'),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('channel')->badge()->color('gray'),
                TextColumn::make('orderStatus.name')
                    ->label('Order status')
                    ->badge()
                    ->color(fn (Invoice $record): string => StatusLookup::colorOf(Status::CTX_INVOICE_ORDER, $record->orderStatus?->code ?? '')),
                TextColumn::make('paymentStatus.name')
                    ->label('Payment')
                    ->badge()
                    ->color(fn (Invoice $record): string => StatusLookup::colorOf(Status::CTX_INVOICE_PAYMENT, $record->paymentStatus?->code ?? '')),
                TextColumn::make('net_total')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('paid_amount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('balance')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('creator.name')->label('Created by')->placeholder('—')->toggleable(),
                TextColumn::make('deleted_at')->label('Deleted')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Filter::make('invoice_number')
                    ->schema([TextInput::make('value')->label('Invoice #')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => $q->where('invoice_number', 'like', "%{$value}%"),
                    )),
                Filter::make('customer')
                    ->schema([TextInput::make('value')->label('Customer')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => $q->whereHas('customer', fn ($qq) => $qq->where('business_name', 'like', "%{$value}%")),
                    )),
                SelectFilter::make('channel')->options([
                    'till' => 'Till',
                    'sales_order' => 'Sales Order',
                    'manual' => 'Manual',
                    'legacy' => 'Legacy',
                ]),
                TillFilter::make(fn (Builder $q, int $till) => $q->where('till_id', $till)),
                SelectFilter::make('order_status')
                    ->label('Order status')
                    ->options(fn (): array => StatusLookup::options(Status::CTX_INVOICE_ORDER))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $code) => $q->whereHas('orderStatus', fn ($qq) => $qq->where('code', $code)),
                    )),
                SelectFilter::make('payment_status')
                    ->label('Payment status')
                    ->options(fn (): array => StatusLookup::options(Status::CTX_INVOICE_PAYMENT))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $code) => $q->whereHas('paymentStatus', fn ($qq) => $qq->where('code', $code)),
                    )),
                Filter::make('net_total')
                    ->schema([
                        TextInput::make('from')->label('Total from')->numeric()->prefix('Rs.'),
                        TextInput::make('to')->label('Total to')->numeric()->prefix('Rs.'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $v) => $q->where('net_total', '>=', $v))
                        ->when($data['to'] ?? null, fn (Builder $q, $v) => $q->where('net_total', '<=', $v))),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('date_from'),
                        DatePicker::make('date_to'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['date_from'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['date_to'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '<=', $d))),
                TableFilters::branch(),
                TableFilters::user('created_by', 'creator', 'Created by'),
                TableFilters::toggle('has_balance', 'Balance still owed', fn (Builder $query) => $query->where('balance', '>', 0)),
                SelectFilter::make('deleted')
                    ->label('Deleted invoices')
                    ->options(['without' => 'Hide deleted', 'only' => 'Only deleted'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'only' => $query->whereNotNull('deleted_at'),
                        'without' => $query->whereNull('deleted_at'),
                        default => $query,
                    }),
            ])
            ->headerActions(static::standardExportActions())
            ->toolbarActions(static::standardExportBulkActions())
            ->recordActions([
                Action::make('view')
                    ->url(fn (Invoice $record): string => ViewInvoice::getUrl(['record' => $record]))
                    ->visible(fn (Invoice $record): bool => static::canView($record) && ! $record->trashed()),
                Action::make('updateStatus')
                    ->label('Update status')
                    ->visible(fn (Invoice $record): bool => Perm::can('isms_invoices', 'update_order_status') && ! $record->trashed())
                    ->schema([
                        Select::make('status_code')
                            ->label('Order status')
                            ->options(fn (): array => StatusLookup::options(Status::CTX_INVOICE_ORDER))
                            ->required(),
                        Textarea::make('note')->maxLength(500),
                    ])
                    ->action(function (Invoice $record, array $data): void {
                        static::updateOrderStatus($record, $data['status_code']);
                    }),
            ]);
    }

    /**
     * Ported from InvoiceController::updateStatus() — the status must exist in
     * the `invoice_order` context (firstOrFail in the source).
     */
    public static function updateOrderStatus(Invoice $invoice, string $statusCode): void
    {
        $status = Status::where('context', Status::CTX_INVOICE_ORDER)
            ->where('code', $statusCode)
            ->firstOrFail();

        $invoice->update(['order_status_id' => $status->id]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
            'create' => CreateInvoice::route('/create'),
            'legacy' => CreateLegacyInvoice::route('/legacy/create'),
            'view' => ViewInvoice::route('/{record}'),
            'edit' => EditInvoice::route('/{record}/edit'),
        ];
    }
}
