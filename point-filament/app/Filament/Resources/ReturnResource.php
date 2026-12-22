<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\AssertsBranchAccess;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\ReturnResource\Pages\CreateReturn;
use App\Filament\Resources\ReturnResource\Pages\ListReturns;
use App\Filament\Resources\ReturnResource\Pages\ViewReturn;
use App\Filament\Support\Chip;
use App\Filament\Support\Perm;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TillFilter;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Lookups\ReturnReason;
use App\Models\Lookups\Status;
use App\Models\Returns\ReturnDoc;
use App\Models\Returns\ReturnItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PosSettings;
use App\Services\Returns\ReturnableSale;
use App\Services\ReturnService;
use App\Support\ProductSearch;
use App\Support\Quantity;
use App\Support\Returns\InvoiceSearchRange;
use App\Support\Returns\RefundOptions;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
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
use Illuminate\Support\Str;

/**
 * Ported from App\Http\Controllers\Isms\ReturnController + ReturnService
 * (docs/migration-plan.md Phase 6).
 *
 * Lifecycle matches the source exactly: a return is created and credited in one
 * step (ReturnService::create() posts the stock movements, issues the credit
 * note or refunds cash, and sets the status to CREDITED) — there is no
 * pending→approve workflow, which is why the module has no approve/cancel verb.
 * There is no edit route in the source either, so no EditRecord page exists.
 * Delete reverses stock and voids the credit note via ReturnService::delete().
 */
class ReturnResource extends Resource
{
    use AssertsBranchAccess;
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = ReturnDoc::class;

    protected static string $permissionModuleKey = 'isms_returns';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?string $navigationLabel = 'Returns';

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'return_number';

    /** ReturnController's `isms_returns.view_all` gate. */
    public static function canViewAll(): bool
    {
        return Auth::user()?->hasPermissionTo('isms_returns.view_all') ?? false;
    }

    public static function ownsOrViewAll(Model $record): bool
    {
        return static::canViewAll() || $record->created_by === Auth::id();
    }

    public static function canView(Model $record): bool
    {
        return static::hasModulePermission('view') && static::ownsOrViewAll($record);
    }

    public static function canEdit(Model $record): bool
    {
        // No update route exists in the source.
        return false;
    }

    public const BASIS_SALE = 'invoice';

    public const BASIS_CUSTOMER = 'customer';

    public const BASIS_PRODUCT = 'product';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Hidden::make('request_key')->default(fn (): string => (string) Str::uuid()),
            Hidden::make('customer_id'),
            Hidden::make('branch_id'),
            Hidden::make('invoice_summary')->dehydrated(false),
            Section::make('Find the invoice')
                ->schema([
                    ToggleButtons::make('return_basis')
                        ->label('Find by')
                        ->options([
                            static::BASIS_SALE => 'Invoice number',
                            static::BASIS_PRODUCT => 'Product and date',
                            static::BASIS_CUSTOMER => 'Customer',
                        ])
                        ->icons([
                            static::BASIS_SALE => 'heroicon-o-document-text',
                            static::BASIS_CUSTOMER => 'heroicon-o-user',
                            static::BASIS_PRODUCT => 'heroicon-o-magnifying-glass',
                        ])
                        ->inline()
                        ->default(static::BASIS_SALE)
                        ->required()
                        // Switching search modes only changes local form state.
                        ->afterStateUpdatedJs(fn (): string => '
                            for (const field of ["sale_invoice_id", "customer_id", "branch_id", "name_customer_id", "invoice_summary",
                                "search_customer_id", "product_id", "product_code", "invoice_from", "invoice_until", "invoice_code"]) {
                                $set(field, null);
                            }
                            $set("items", []);
                            $set("add_back_to_stock", true);
                            $set("stock_reason", null);
                            $set("refund_method", '.json_encode(RefundOptions::default(false)).');
                        ')
                        ->columnSpanFull(),
                    TextInput::make('invoice_code')
                        ->label('Scan or enter invoice number')
                        ->placeholder('Invoice number or receipt reference')
                        ->maxLength(255)
                        ->dehydrated(false)
                        ->visibleJs('$get("return_basis") === "invoice"')
                        ->extraInputAttributes([
                            'data-scan-ignore' => true,
                            'x-on:keydown.enter.prevent' => '$wire.findInvoice()',
                            'x-effect' => 'if ($wire.data.return_basis === "invoice") $nextTick(() => $el.focus())',
                        ])
                        ->suffixAction(Action::make('findInvoice')
                            ->label('Find')
                            ->button()
                            ->icon('heroicon-o-magnifying-glass')
                            ->action(fn (CreateReturn $livewire) => $livewire->findInvoice()))
                        ->columnSpanFull(),
                    RelationSelect::standalone(
                        name: 'search_customer_id',
                        modelClass: Customer::class,
                        titleAttribute: 'business_name',
                        searchColumns: ['business_name', 'phone'],
                    )->label('Customer')
                        ->placeholder('Search by name or phone')
                        ->visibleJs('$get("return_basis") === "customer"')
                        ->required(fn (Get $get): bool => $get('return_basis') === static::BASIS_CUSTOMER)
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => static::clearInvoice($set))
                        ->columnSpanFull(),
                    TextInput::make('product_code')
                        ->label('Scan product QR code or barcode')
                        ->placeholder('Scan or enter a product code')
                        ->maxLength(255)
                        ->dehydrated(false)
                        ->visibleJs('$get("return_basis") === "product"')
                        ->extraInputAttributes([
                            'data-scan-ignore' => true,
                            'x-on:keydown.enter.prevent' => '$wire.findProduct()',
                            'x-effect' => 'if ($wire.data.return_basis === "product") $nextTick(() => $el.focus())',
                        ])
                        ->suffixAction(Action::make('findProduct')
                            ->label('Find product')->button()->icon('heroicon-o-qr-code')
                            ->action(fn (CreateReturn $livewire) => $livewire->findProduct()))
                        ->columnSpanFull(),
                    ProductSelect::standalone(
                        modifyQueryUsing: fn (Builder $query) => $query->withTrashed()->whereIn('id', InvoiceItem::query()
                            ->select('product_id')->whereHas('invoice')),
                    )->label('Product')
                        ->getSearchResultsUsing(function (string $search): array {
                            if ($product = ReturnableSale::productByCode($search)) {
                                return [$product->id => $product->name];
                            }

                            return ProductSearch::optionsFor(Product::withTrashed()->whereIn('id', InvoiceItem::query()
                                ->select('product_id')->whereHas('invoice')), $search);
                        })
                        ->getOptionLabelUsing(fn ($value): ?string => Product::withTrashed()->find($value)?->name)
                        ->placeholder('Search by product name, SKU or barcode')
                        ->visibleJs('$get("return_basis") === "product"')
                        ->required(fn (Get $get): bool => $get('return_basis') === static::BASIS_PRODUCT)
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => static::clearInvoice($set))
                        ->columnSpanFull(),
                    DateTimePicker::make('invoice_from')
                        ->label('Invoice date and time from')
                        ->seconds(false)
                        ->native(false)
                        ->displayFormat('d M Y H:i')
                        ->visibleJs('$get("return_basis") === "product"')
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => static::clearInvoice($set)),
                    DateTimePicker::make('invoice_until')
                        ->label('Invoice date and time to')
                        ->seconds(false)
                        ->helperText('Includes the selected minute.')
                        ->native(false)
                        ->displayFormat('d M Y H:i')
                        ->afterOrEqual('invoice_from')
                        ->visibleJs('$get("return_basis") === "product"')
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => static::clearInvoice($set)),
                    Select::make('sale_invoice_id')
                        ->label('Select invoice')
                        ->placeholder('Choose a matching invoice')
                        ->searchable()
                        ->visibleJs('$get("return_basis") !== "invoice"')
                        ->dehydratedWhenHidden()
                        ->required()
                        ->disabled(fn (Get $get): bool => ! static::lookupReady($get))
                        ->options(fn (Get $get): array => static::matchingInvoiceOptions($get))
                        ->getSearchResultsUsing(fn (Get $get, string $search): array => static::matchingInvoiceOptions($get, $search))
                        ->getOptionLabelUsing(fn ($value): ?string => Invoice::query()->find($value)?->invoice_number)
                        ->noOptionsMessage('No returnable invoices match these filters.')
                        ->noSearchResultsMessage('No returnable invoices match these filters.')
                        ->live()
                        ->afterStateUpdated(fn (Set $set, $state) => static::loadInvoice($set, $state ? (int) $state : null))
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make('Invoice')
                ->schema([
                    Placeholder::make('selected_invoice')
                        ->hiddenLabel()
                        ->content(fn (Get $get): string => $get('invoice_summary') ?? '')
                        ->columnSpanFull(),
                ])
                ->visible(fn (Get $get): bool => filled($get('sale_invoice_id')))
                ->visibleJs('Boolean($get("sale_invoice_id"))')
                ->columnSpanFull(),
            Section::make('Items to return')
                ->description('Enter a quantity for each item coming back. Leave the others at zero.')
                ->schema([
                    Placeholder::make('nothing_returnable')
                        ->hiddenLabel()
                        ->content('All items on this invoice have already been returned.')
                        ->visible(fn (Get $get): bool => ! collect($get('items') ?? [])->contains(fn (array $item): bool => (float) ($item['returnable'] ?? 0) > 0)),
                    Actions::make([
                        Action::make('returnAll')
                            ->label('Return all remaining items')
                            ->link()
                            ->action(fn (CreateReturn $livewire) => $livewire->setReturnQuantities(true)),
                        Action::make('clearQuantities')
                            ->label('Clear quantities')
                            ->link()
                            ->color('gray')
                            ->action(fn (CreateReturn $livewire) => $livewire->setReturnQuantities(false)),
                    ]),
                    Repeater::make('items')
                        ->hiddenLabel()
                        ->defaultItems(0)
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false)
                        ->table([
                            TableColumn::make('Item')->width('30%'),
                            TableColumn::make('Sold'),
                            TableColumn::make('Returned'),
                            TableColumn::make('Available'),
                            TableColumn::make('Return quantity')->width('140px'),
                            TableColumn::make('Return amount'),
                        ])
                        ->schema([
                            Hidden::make('invoice_item_id'),
                            Hidden::make('product_id'),
                            Hidden::make('unit_id'),
                            Hidden::make('unit_price'),
                            Hidden::make('name')->dehydrated(false),
                            Hidden::make('unit')->dehydrated(false),
                            Hidden::make('sold')->dehydrated(false),
                            Hidden::make('returned')->dehydrated(false),
                            Hidden::make('returnable')->dehydrated(false),
                            Group::make([
                                Placeholder::make('product')
                                    ->hiddenLabel()
                                    ->content(fn (Get $get): string => ($get('name') ?? 'Item').' / Rs. '.number_format((float) $get('unit_price'), 2)),
                                Section::make('Discount')
                                    ->compact()
                                    ->collapsible()
                                    ->collapsed()
                                    ->visible(fn (Get $get): bool => Perm::can('isms_returns', 'discount') && (float) $get('quantity') > 0)
                                    ->schema([
                                        Select::make('discount_type')
                                            ->label('Discount type')
                                            ->options(['fixed' => 'Fixed per unit', 'percentage' => 'Percentage'])
                                            ->live(),
                                        TextInput::make('discount_value')
                                            ->label('Discount')
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(fn (Get $get): float => $get('discount_type') === 'percentage' ? 100 : (float) $get('unit_price'))
                                            ->default(0)
                                            ->live(onBlur: true),
                                    ]),
                            ]),
                            Placeholder::make('sold_quantity')->hiddenLabel()->content(fn (Get $get): string => Quantity::format($get('sold'), null)),
                            Placeholder::make('returned_quantity')->hiddenLabel()->content(fn (Get $get): string => Quantity::format($get('returned'), null)),
                            Placeholder::make('available_quantity')->hiddenLabel()->content(fn (Get $get): string => Quantity::format($get('returnable'), null)),
                            TextInput::make('quantity')
                                ->hiddenLabel()
                                ->numeric()
                                ->required()
                                ->default(0)
                                ->minValue(0)
                                ->maxValue(fn (Get $get): float => (float) $get('returnable'))
                                ->step(0.0001)
                                ->suffix(fn (Get $get): ?string => $get('unit'))
                                ->disabled(fn (Get $get): bool => (float) $get('returnable') <= 0)
                                ->dehydrated()
                                ->live(debounce: 400),
                            Placeholder::make('line_total')
                                ->hiddenLabel()
                                ->content(fn (Get $get): string => 'Rs. '.number_format(static::lineTotal($get), 2)),
                        ])
                        ->columnSpanFull(),
                    Placeholder::make('return_total')
                        ->label('Return total')
                        ->content(fn (Get $get): string => 'Rs. '.number_format(collect($get('items') ?? [])->sum(fn (array $item): float => static::itemTotal($item)), 2)),
                ])
                ->visible(fn (Get $get): bool => filled($get('sale_invoice_id')))
                ->visibleJs('Boolean($get("sale_invoice_id"))')
                ->columnSpanFull(),
            Section::make('Refund details')
                ->description('Saving the return processes the refund and stock movement immediately.')
                ->schema([
                    Select::make('return_reason_id')
                        ->label('Return reason')
                        ->options(fn (): array => ReturnReason::query()->pluck('name', 'id')->all())
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Set $set, $state): void {
                            $reason = ReturnReason::find($state);
                            if ($reason?->triggers_damage) {
                                $set('add_back_to_stock', false);
                                $set('stock_reason', $reason->name);
                            }
                        }),
                    Checkbox::make('add_back_to_stock')
                        ->label('Add back to stock')
                        ->default(true)
                        ->disabled(fn (Get $get): bool => (bool) ReturnReason::find($get('return_reason_id'))?->triggers_damage)
                        ->dehydrated()
                        ->helperText(fn (Get $get): ?string => ReturnReason::find($get('return_reason_id'))?->triggers_damage
                            ? 'Damaged goods are recorded as damage and kept out of saleable stock.' : null),
                    Textarea::make('stock_reason')
                        ->label('Why are these goods not being added back to stock?')
                        ->visibleJs('! $get("add_back_to_stock")')
                        ->required(fn (Get $get): bool => ! $get('add_back_to_stock'))
                        ->maxLength(500)
                        ->rows(2)
                        ->extraInputAttributes(['x-bind:required' => '! $wire.data.add_back_to_stock'])
                        ->helperText('The goods and this reason will appear in Return Box.')
                        ->columnSpanFull(),
                    RelationSelect::standalone(
                        name: 'name_customer_id',
                        modelClass: Customer::class,
                        titleAttribute: 'business_name',
                        modifyQueryUsing: fn (Builder $query) => $query->where('is_active', true),
                    )->label('Customer for this walk-in invoice (optional)')
                        ->visible(fn (Get $get): bool => ! $get('customer_id') && ! app(PosSettings::class)->walkinOnly())
                        ->live()
                        ->afterStateUpdated(function (Get $get, Set $set): void {
                            if (! RefundOptions::allows((string) $get('refund_method'), static::knowsCustomer($get))) {
                                $set('refund_method', RefundOptions::default(static::knowsCustomer($get)));
                            }
                        })
                        ->helperText('Assigning a customer also makes a credit note available.'),
                    Select::make('refund_method')
                        ->label('Refund with')
                        ->options(fn (Get $get): array => RefundOptions::selectOptions(static::knowsCustomer($get)))
                        ->default(fn (): ?string => RefundOptions::default(false))
                        ->live()
                        ->required(),
                    // A refund to the card goes back through one of the
                    // branch's card machines, and comes off its expected
                    // balance (CardMachineService). Only asked once the branch
                    // has a machine.
                    Select::make('card_machine_id')
                        ->label('Card machine')
                        ->options(fn (Get $get): array => filled($get('branch_id'))
                            ? \App\Models\Sales\CardMachine::activeForBranch((int) $get('branch_id'))
                                ->mapWithKeys(fn (\App\Models\Sales\CardMachine $machine): array => [$machine->id => $machine->label()])
                                ->all()
                            : [])
                        ->visible(fn (Get $get): bool => $get('refund_method') === \App\Models\Lookups\PaymentMethod::CARD
                            && filled($get('branch_id'))
                            && \App\Models\Sales\CardMachine::activeForBranch((int) $get('branch_id'))->isNotEmpty())
                        ->required()
                        ->helperText('The machine the refund was given back on.'),
                    Textarea::make('note')
                        ->label(fn (Get $get): string => ReturnReason::find($get('return_reason_id'))?->requires_note ? 'Reason details' : 'Note')
                        ->required(fn (Get $get): bool => (bool) ReturnReason::find($get('return_reason_id'))?->requires_note)
                        ->maxLength(500)
                        ->rows(2)
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->visible(fn (Get $get): bool => filled($get('sale_invoice_id')))
                ->visibleJs('Boolean($get("sale_invoice_id"))')
                ->columnSpanFull(),
        ]);
    }

    public static function knowsCustomer(Get $get): bool
    {
        return filled($get('customer_id')) || filled($get('name_customer_id'));
    }

    protected static function lookupReady(Get $get): bool
    {
        return match ($get('return_basis')) {
            static::BASIS_CUSTOMER => filled($get('search_customer_id')),
            static::BASIS_PRODUCT => filled($get('product_id')),
            default => true,
        };
    }

    protected static function matchingInvoiceOptions(Get $get, ?string $search = null): array
    {
        if (! static::lookupReady($get)) {
            return [];
        }

        return static::invoiceOptionsFor(
            $get('return_basis') === static::BASIS_PRODUCT ? (int) $get('product_id') : null,
            $get('return_basis') === static::BASIS_CUSTOMER ? (int) $get('search_customer_id') : null,
            $search,
            $get('return_basis') === static::BASIS_PRODUCT ? $get('invoice_from') : null,
            $get('return_basis') === static::BASIS_PRODUCT ? $get('invoice_until') : null,
        );
    }

    public static function clearInvoice(Set $set): void
    {
        $set('sale_invoice_id', null);
        $set('customer_id', null);
        $set('branch_id', null);
        $set('name_customer_id', null);
        $set('invoice_summary', null);
        $set('items', []);
        $set('refund_method', RefundOptions::default(false));
        $set('add_back_to_stock', true);
        $set('stock_reason', null);
    }

    public static function loadInvoice(Set $set, ?int $invoiceId): void
    {
        static::clearInvoice($set);
        $invoice = $invoiceId ? static::invoiceQuery()->find($invoiceId) : null;

        if (! $invoice) {
            return;
        }

        $sale = ReturnableSale::payload($invoice);
        $set('sale_invoice_id', $invoice->id);
        $set('customer_id', $invoice->customer_id);
        $set('branch_id', $invoice->branch_id);
        $set('invoice_summary', $invoice->invoice_number.' | '.$invoice->created_at?->format('d M Y H:i')
            .' | '.($sale['customer'] ?? 'Walk-in').' | Paid Rs. '.number_format($sale['paid_amount'], 2)
            .' | Refundable Rs. '.number_format($sale['refundable'], 2));
        $set('refund_method', RefundOptions::default($invoice->customer_id !== null));
        $set('items', collect($sale['lines'])->map(function (array $line) use ($invoice): array {
            $returned = static::alreadyReturnedQuantity((int) $line['invoice_item_id'], (int) $invoice->id, $line['product_id']);

            return [
                'invoice_item_id' => $line['invoice_item_id'],
                'product_id' => $line['product_id'],
                'unit_id' => $line['unit_id'],
                'name' => $line['name'],
                'unit' => $line['unit'],
                'sold' => $line['quantity'],
                'returned' => $returned,
                'returnable' => max(0, round($line['quantity'] - $returned, 4)),
                'quantity' => 0,
                'unit_price' => $line['unit_price'],
                'discount_type' => null,
                'discount_value' => 0,
            ];
        })->all());
    }

    public static function invoiceQuery(): Builder
    {
        return Invoice::query()->whereDoesntHave('orderStatus', fn (Builder $query) => $query->whereIn('code', [Status::CANCELLED, Status::VOID]));
    }

    /** @return array<int, string> */
    public static function invoiceOptionsFor(?int $productId, ?int $customerId, ?string $search = null, ?string $from = null, ?string $until = null): array
    {
        $search = trim((string) $search);

        $invoices = static::invoiceQuery()
            ->when($customerId, fn (Builder $query) => $query->where('customer_id', $customerId))
            ->when($productId, fn (Builder $query) => $query->whereHas('items', fn (Builder $items) => $items->where('product_id', $productId)))
            ->when($from, fn (Builder $query) => $query->where('created_at', '>=', InvoiceSearchRange::from($from)))
            ->when($until, fn (Builder $query) => $query->where('created_at', '<', InvoiceSearchRange::untilExclusive($until)))
            // A scanned receipt is digits only: read back into the invoice or
            // bill number it was (InvoiceCode).
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->where('invoice_number', 'like', '%'.$search.'%')
                ->orWhereIn('invoice_number', \App\Support\Invoice\InvoiceCode::valuesFor($search, 'invoice_number'))
                ->orWhereIn('offline_reference', \App\Support\Invoice\InvoiceCode::valuesFor($search, 'offline_reference'))
                ->orWhere('physical_reference', $search)))
            ->with(['items', 'customer'])
            ->latest()
            ->limit(200)
            ->get();

        $returnedByItem = ReturnItem::fromActiveReturn()
            ->whereIn('invoice_id', $invoices->modelKeys())
            ->whereNotNull('invoice_item_id')
            ->selectRaw('invoice_item_id, SUM(quantity) as quantity')
            ->groupBy('invoice_item_id')
            ->pluck('quantity', 'invoice_item_id');
        $legacyReturns = ReturnItem::fromActiveReturn()
            ->whereIn('invoice_id', $invoices->modelKeys())
            ->whereNull('invoice_item_id')
            ->selectRaw('invoice_id, product_id, SUM(quantity) as quantity')
            ->groupBy('invoice_id', 'product_id')
            ->get()
            ->keyBy(fn (ReturnItem $item): string => $item->invoice_id.':'.$item->product_id);

        return $invoices
            ->filter(fn (Invoice $invoice): bool => $invoice->items->contains(fn (InvoiceItem $item): bool => (float) $item->quantity
                > (float) ($returnedByItem[$item->id] ?? 0) + (float) ($legacyReturns->get($invoice->id.':'.$item->product_id)?->quantity ?? 0)))
            ->mapWithKeys(fn (Invoice $invoice): array => [$invoice->id => $invoice->invoice_number.' | '.$invoice->created_at?->format('d M Y H:i')
                .' | '.($invoice->customer?->business_name ?? 'Walk-in').' | Rs. '.number_format((float) $invoice->net_total, 2)])
            ->all();
    }

    public static function alreadyReturnedQuantity(int $invoiceItemId, int $invoiceId, ?int $productId): float
    {
        return (float) ReturnItem::fromActiveReturn()->where('invoice_item_id', $invoiceItemId)->sum('quantity')
            + (float) ReturnItem::fromActiveReturn()->where('invoice_id', $invoiceId)->where('product_id', $productId)
                ->whereNull('invoice_item_id')->sum('quantity');
    }

    protected static function lineTotal(Get $get): float
    {
        return static::itemTotal([
            'quantity' => $get('quantity'),
            'unit_price' => $get('unit_price'),
            'discount_type' => $get('discount_type'),
            'discount_value' => $get('discount_value'),
        ]);
    }

    protected static function itemTotal(array $item): float
    {
        $quantity = (float) ($item['quantity'] ?? 0);
        $total = $quantity * (float) ($item['unit_price'] ?? 0);
        $discount = match ($item['discount_type'] ?? null) {
            'percentage' => round($total * (float) ($item['discount_value'] ?? 0) / 100, 2),
            'fixed' => min($total, (float) ($item['discount_value'] ?? 0) * $quantity),
            default => 0,
        };

        return round($total - $discount, 2);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No returns yet')
            ->emptyStateDescription('Returns logged at the till will appear here.')
            ->description(static::tableInfoBox('Customer returns, raised and credited in one step. Each return shows what was taken back, how the customer was refunded (cash or credit note), and whether the goods went back to stock. Search by return number or customer, filter by status or who processed it, and click a row to view the detail. Deleting a return reverses the stock movement and the credit issued.'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withTrashed()
                ->withCount('items as total_items')
                ->withCount(['items as stocked_items' => fn ($q) => $q->where('is_add_back_to_stock', true)])
                ->when(! static::canViewAll(), fn (Builder $q) => $q->where('created_by', Auth::id())))
            ->columns([
                Chip::documentNumber('return_number', 'Return #')->searchable()->sortable(),
                TextColumn::make('customer.business_name')->label('Customer')->searchable()->placeholder('Walk-in'),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('status.name')
                    ->label('Status')
                    ->badge()
                    ->color(fn (ReturnDoc $record): string => StatusLookup::colorOf(Status::CTX_RETURN, $record->status?->code ?? '')),
                TextColumn::make('refundMethod.name')->label('Refund')->placeholder('—'),
                TextColumn::make('total')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('refund_amount')->label('Refunded')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('total_items')->label('Items'),
                TextColumn::make('stocked_items')->label('Restocked'),
                TextColumn::make('creator.name')->label('Processed by')->placeholder('—')->toggleable(),
                TextColumn::make('deleted_at')->label('Deleted')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(fn (): array => StatusLookup::options(Status::CTX_RETURN))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $code) => $q->whereHas('status', fn ($qq) => $qq->where('code', $code)),
                    )),
                // Only offered when the user can see everyone's returns, matching
                // the source's $representatives payload.
                SelectFilter::make('rep')
                    ->label('Processed by')
                    ->visible(fn (): bool => static::canViewAll())
                    ->options(fn (): array => User::query()
                        ->whereIn('id', ReturnDoc::query()->whereNotNull('created_by')->distinct()->pluck('created_by'))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $rep) => $q->where('created_by', $rep),
                    )),
                TillFilter::make(fn (Builder $q, int $till) => $q->whereIn('id', TillFilter::returnIds($till))),
                SelectFilter::make('customer_id')
                    ->label('Customer')
                    ->relationship('customer', 'business_name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('branch_id')
                    ->label('Branch')
                    ->relationship('branch', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('refund_method_id')
                    ->label('Refund method')
                    ->relationship('refundMethod', 'name')
                    ->searchable()
                    ->preload(),
                Filter::make('created_at')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('from')->label('From')->inlineLabel(false),
                        DatePicker::make('to')->label('To')->inlineLabel(false),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['to'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->headerActions([
                Action::make('export_csv')
                    ->label('Export CSV')
                    ->icon('heroicon-o-document')
                    ->extraAttributes(['class' => 'native-styled-export-btn']),
                Action::make('export_json')
                    ->label('Export JSON')
                    ->icon('heroicon-o-code-bracket')
                    ->extraAttributes(['class' => 'native-styled-export-btn']),
                Action::make('export_pdf')
                    ->label('Export PDF')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->extraAttributes(['class' => 'native-styled-export-btn']),
                Action::make('print')
                    ->label('Print')
                    ->icon('heroicon-o-printer')
                    ->extraAttributes(['class' => 'native-styled-export-btn', 'onclick' => 'window.print()']),
            ])
            ->recordActions([
                Action::make('view')
                    ->url(fn (ReturnDoc $record): string => ViewReturn::getUrl(['record' => $record]))
                    ->visible(fn (ReturnDoc $record): bool => static::canView($record) && ! $record->trashed()),
                Action::make('delete')
                    ->label('Delete')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (ReturnDoc $record): bool => static::canDelete($record) && ! $record->trashed())
                    ->action(function (ReturnDoc $record): void {
                        try {
                            app(ReturnService::class)->delete($record);
                            Notification::make()->title('Return deleted and stock/credit reversed.')->success()->send();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReturns::route('/'),
            'create' => CreateReturn::route('/create'),
            'view' => ViewReturn::route('/{record}'),
        ];
    }
}
