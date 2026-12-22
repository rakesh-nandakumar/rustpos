<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\RepairResource\Pages\CreateRepair;
use App\Filament\Resources\RepairResource\Pages\ListRepairs;
use App\Filament\Support\Chip;
use App\Filament\Support\Perm;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Lookups\Status;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Sales\Repair;
use App\Models\User;
use App\Services\RepairService;
use App\Services\Returns\ReturnableSale;
use App\Support\Invoice\InvoiceCode;
use App\Support\ProductSearch;
use App\Support\Returns\InvoiceSearchRange;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class RepairResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Repair::class;

    protected static string $permissionModuleKey = 'isms_repairs';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?string $navigationLabel = 'Repairs';

    protected static ?int $navigationSort = 45;

    protected static ?string $recordTitleAttribute = 'repair_number';

    public const BASIS_INVOICE = 'invoice';

    public const BASIS_CUSTOMER = 'customer';

    public const BASIS_PRODUCT = 'product';

    public static function canViewAll(): bool
    {
        return Auth::user()?->hasPermissionTo('isms_repairs.view_all') ?? false;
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

    public static function canPrint(Repair $record): bool
    {
        return static::canView($record) && Perm::can('isms_repairs', 'print');
    }

    public static function canComplete(Repair $record): bool
    {
        return static::canView($record)
            && Perm::can('isms_repairs', 'complete')
            && $record->status?->code === Status::REPAIR_PENDING;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Find the invoice')
                ->schema([
                    ToggleButtons::make('repair_basis')
                        ->label('Find by')
                        ->options([
                            static::BASIS_INVOICE => 'Invoice number',
                            static::BASIS_PRODUCT => 'Product and date',
                            static::BASIS_CUSTOMER => 'Customer',
                        ])
                        ->icons([
                            static::BASIS_INVOICE => 'heroicon-o-document-text',
                            static::BASIS_PRODUCT => 'heroicon-o-magnifying-glass',
                            static::BASIS_CUSTOMER => 'heroicon-o-user',
                        ])
                        ->inline()
                        ->default(static::BASIS_INVOICE)
                        ->required()
                        ->live()
                        ->afterStateUpdatedJs(fn (): string => '
                            for (const field of ["invoice_id", "invoice_item_id", "search_customer_id",
                                "search_invoice_id", "product_id", "product_code", "invoice_from", "invoice_until", "invoice_code"]) {
                                $set(field, null);
                            }
                        ')
                        ->columnSpanFull(),
                    TextInput::make('invoice_code')
                        ->label('Scan or enter invoice number')
                        ->placeholder('Invoice number or receipt reference')
                        ->maxLength(255)
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => ($get('repair_basis') ?? static::BASIS_INVOICE) === static::BASIS_INVOICE)
                        ->visibleJs('$get("repair_basis") === "invoice"')
                        ->extraInputAttributes([
                            'data-scan-ignore' => true,
                            'x-on:keydown.enter.prevent' => '$wire.findInvoice()',
                        ])
                        ->suffixAction(Action::make('findInvoice')
                            ->label('Find')
                            ->button()
                            ->icon('heroicon-o-magnifying-glass')
                            ->action(fn (CreateRepair $livewire) => $livewire->findInvoice()))
                        ->columnSpanFull(),
                    Placeholder::make('selected_invoice')
                        ->label('Selected invoice')
                        ->content(function (Get $get): string {
                            $invoice = filled($get('invoice_id')) ? static::invoiceQuery()->find($get('invoice_id')) : null;

                            return $invoice ? static::invoiceOptionLabel($invoice) : 'Find an invoice to continue.';
                        })
                        ->visible(fn (Get $get): bool => ($get('repair_basis') ?? static::BASIS_INVOICE) === static::BASIS_INVOICE
                            && filled($get('invoice_id')))
                        ->visibleJs('$get("repair_basis") === "invoice" && Boolean($get("invoice_id"))')
                        ->columnSpanFull(),
                    RelationSelect::standalone(
                        name: 'search_customer_id',
                        modelClass: Customer::class,
                        titleAttribute: 'business_name',
                        searchColumns: ['business_name', 'phone'],
                    )
                        ->label('Customer')
                        ->placeholder('Search by name or phone')
                        ->visible(fn (Get $get): bool => $get('repair_basis') === static::BASIS_CUSTOMER)
                        ->visibleJs('$get("repair_basis") === "customer"')
                        ->required(fn (Get $get): bool => $get('repair_basis') === static::BASIS_CUSTOMER)
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => static::clearInvoice($set))
                        ->columnSpanFull(),
                    TextInput::make('product_code')
                        ->label('Scan product QR code or barcode')
                        ->placeholder('Scan or enter a product code')
                        ->maxLength(255)
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => $get('repair_basis') === static::BASIS_PRODUCT)
                        ->visibleJs('$get("repair_basis") === "product"')
                        ->extraInputAttributes([
                            'data-scan-ignore' => true,
                            'x-on:keydown.enter.prevent' => '$wire.findProduct()',
                        ])
                        ->suffixAction(Action::make('findProduct')
                            ->label('Find product')
                            ->button()
                            ->icon('heroicon-o-qr-code')
                            ->action(fn (CreateRepair $livewire) => $livewire->findProduct()))
                        ->columnSpanFull(),
                    ProductSelect::standalone(
                        modifyQueryUsing: fn (Builder $query) => $query->withTrashed()->whereIn('id', InvoiceItem::query()
                            ->select('product_id')
                            ->whereNotNull('product_id')
                            ->whereHas('invoice', fn (Builder $invoice) => static::constrainValidInvoice($invoice))),
                    )
                        ->label('Product')
                        ->visible(fn (Get $get): bool => $get('repair_basis') === static::BASIS_PRODUCT)
                        ->getSearchResultsUsing(function (string $search): array {
                            if ($product = ReturnableSale::productByCode($search)) {
                                if (static::productQuery()->whereKey($product->id)->exists()) {
                                    return [$product->id => $product->name];
                                }
                            }

                            return ProductSearch::optionsFor(static::productQuery(), $search);
                        })
                        ->getOptionLabelUsing(fn ($value): ?string => static::productQuery()->find($value)?->name)
                        ->placeholder('Search by product name, SKU or barcode')
                        ->visibleJs('$get("repair_basis") === "product"')
                        ->required(fn (Get $get): bool => $get('repair_basis') === static::BASIS_PRODUCT)
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => static::clearInvoice($set))
                        ->columnSpanFull(),
                    DateTimePicker::make('invoice_from')
                        ->label('Invoice date and time from')
                        ->seconds(false)
                        ->native(false)
                        ->displayFormat('d M Y H:i')
                        ->visible(fn (Get $get): bool => $get('repair_basis') === static::BASIS_PRODUCT)
                        ->visibleJs('$get("repair_basis") === "product"')
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => static::clearInvoice($set)),
                    DateTimePicker::make('invoice_until')
                        ->label('Invoice date and time until')
                        ->seconds(false)
                        ->helperText('Includes the selected minute.')
                        ->native(false)
                        ->displayFormat('d M Y H:i')
                        ->afterOrEqual('invoice_from')
                        ->visible(fn (Get $get): bool => $get('repair_basis') === static::BASIS_PRODUCT)
                        ->visibleJs('$get("repair_basis") === "product"')
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => static::clearInvoice($set)),
                    Hidden::make('invoice_id')
                        ->required(),
                    Select::make('search_invoice_id')
                        ->label('Select invoice')
                        ->placeholder('Choose a matching invoice')
                        ->searchable()
                        ->visible(fn (Get $get): bool => $get('repair_basis') !== static::BASIS_INVOICE)
                        ->visibleJs('$get("repair_basis") !== "invoice"')
                        ->dehydratedWhenHidden()
                        ->required(fn (Get $get): bool => ($get('repair_basis') ?? static::BASIS_INVOICE) !== static::BASIS_INVOICE)
                        ->disabled(fn (Get $get): bool => ! static::lookupReady($get))
                        ->options(fn (Get $get): array => static::matchingInvoiceOptions($get))
                        ->getSearchResultsUsing(fn (Get $get, string $search): array => static::matchingInvoiceOptions($get, $search))
                        ->getOptionLabelUsing(fn ($value): ?string => static::invoiceQuery()->find($value)?->invoice_number)
                        ->noOptionsMessage('No invoices match these filters.')
                        ->noSearchResultsMessage('No invoices match these filters.')
                        ->live()
                        ->afterStateUpdated(function (Set $set, $state): void {
                            $set('invoice_id', filled($state) ? (int) $state : null);
                            static::clearInvoiceItem($set);
                        })
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make('Product to repair')
                ->schema([
                    Select::make('invoice_item_id')
                        ->label('Product from invoice')
                        ->placeholder('Select the product being repaired')
                        ->options(fn (Get $get): array => static::invoiceItemOptions($get('invoice_id')))
                        ->getOptionLabelUsing(fn ($value, Get $get): ?string => static::invoiceItemOptions($get('invoice_id'))[$value] ?? null)
                        ->searchable()
                        ->disabled(fn (Get $get): bool => blank($get('invoice_id')))
                        ->required()
                        ->columnSpanFull(),
                ])
                ->visible(fn (Get $get): bool => filled($get('invoice_id')))
                ->visibleJs('Boolean($get("invoice_id"))')
                ->columnSpanFull(),
            Section::make('Repair details')
                ->schema([
                    Textarea::make('repair_note')
                        ->label('Reported issue / repair details')
                        ->rows(4)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ])
                ->visible(fn (Get $get): bool => filled($get('invoice_id')))
                ->visibleJs('Boolean($get("invoice_id"))')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(null)
            ->emptyStateHeading('No repairs yet')
            ->emptyStateDescription('Repair jobs recorded by your team will appear here.')
            ->description(static::tableInfoBox('Repair notes are linked to the original sales invoice and product. Print a note when an item is received, then mark the job completed when the repair is finished. Repairs do not process returns, refunds, or stock movements.'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['customer', 'branch', 'status'])
                ->when(! static::canViewAll(), fn (Builder $q) => $q->where('created_by', Auth::id())))
            ->columns([
                Chip::documentNumber('repair_number', 'Repair #')->searchable()->sortable(),
                TextColumn::make('invoice_number')->label('Invoice #')->searchable(),
                TextColumn::make('product_name')->label('Product')->searchable(),
                TextColumn::make('customer.business_name')->label('Customer')->placeholder('Walk-in')->searchable(),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('status.name')
                    ->label('Status')
                    ->badge()
                    ->color(fn (Repair $record): string => StatusLookup::colorOf(Status::CTX_REPAIR, $record->status?->code ?? '')),
                TextColumn::make('received_at')->dateTime()->sortable(),
                TextColumn::make('completed_at')->label('Completed')->dateTime()->placeholder('—')->toggleable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TableFilters::text('repair_number', 'Repair #', 'repair_number', 'Repair number'),
                TableFilters::date('received_at', 'Received'),
                SelectFilter::make('status')
                    ->options(fn (): array => StatusLookup::options(Status::CTX_REPAIR))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $code): Builder => $q->whereHas('status', fn (Builder $status): Builder => $status->where('code', $code)),
                    )),
                SelectFilter::make('branch_id')->label('Branch')->relationship('branch', 'name')->searchable()->preload(),
                SelectFilter::make('created_by')
                    ->label('Received by')
                    ->visible(fn (): bool => static::canViewAll())
                    ->options(fn (): array => User::query()->whereIn('id', Repair::query()->whereNotNull('created_by')->distinct()->pluck('created_by'))
                        ->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $userId): Builder => $q->where('created_by', $userId),
                    )),
                TableFilters::customer(),
                TableFilters::toggle('not_completed', 'Not completed yet', fn (Builder $query) => $query->whereNull('completed_at')),
            ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                Action::make('print')
                    ->label('Print Repair Note')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->url(fn (Repair $record): string => route('repairs.print', ['repair' => $record]))
                    ->openUrlInNewTab()
                    ->visible(fn (Repair $record): bool => static::canPrint($record)),
                Action::make('complete')
                    ->label('Mark completed')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Mark this repair as completed?')
                    ->visible(fn (Repair $record): bool => static::canComplete($record))
                    ->action(function (Repair $record): void {
                        abort_unless(static::canComplete($record), 403);

                        app(RepairService::class)->complete((int) $record->id);

                        Notification::make()->title('Repair marked as completed.')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRepairs::route('/'),
            'create' => CreateRepair::route('/create'),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected static function lookupReady(Get $get): bool
    {
        return match ($get('repair_basis')) {
            static::BASIS_CUSTOMER => filled($get('search_customer_id')),
            static::BASIS_PRODUCT => filled($get('product_id')),
            default => false,
        };
    }

    protected static function matchingInvoiceOptions(Get $get, ?string $search = null): array
    {
        $basis = $get('repair_basis') ?? static::BASIS_INVOICE;

        if ($basis === static::BASIS_INVOICE) {
            $invoice = filled($get('invoice_id'))
                ? static::invoiceQuery()->find($get('invoice_id'))
                : null;

            return $invoice ? [$invoice->id => static::invoiceOptionLabel($invoice)] : [];
        }

        if (! static::lookupReady($get)) {
            return [];
        }

        return static::invoiceOptionsFor(
            productId: $basis === static::BASIS_PRODUCT ? (int) $get('product_id') : null,
            customerId: $basis === static::BASIS_CUSTOMER ? (int) $get('search_customer_id') : null,
            search: $search,
            from: $basis === static::BASIS_PRODUCT ? $get('invoice_from') : null,
            until: $basis === static::BASIS_PRODUCT ? $get('invoice_until') : null,
        );
    }

    public static function clearInvoice(Set $set): void
    {
        static::clearInvoiceItem($set);
        $set('invoice_id', null);
        $set('search_invoice_id', null);
    }

    public static function clearInvoiceItem(Set $set): void
    {
        $set('invoice_item_id', null);
    }

    /**
     * @return array<int, string>
     */
    public static function invoiceOptionsFor(?int $productId, ?int $customerId, ?string $search = null, ?string $from = null, ?string $until = null): array
    {
        $search = mb_substr(trim($search), 0, 100);

        return static::invoiceQuery()
            ->when($customerId, fn (Builder $query) => $query->where('customer_id', $customerId))
            ->when($productId, fn (Builder $query) => $query->whereHas('items', fn (Builder $items) => $items->where('product_id', $productId)))
            ->when($from, fn (Builder $query) => $query->where('created_at', '>=', InvoiceSearchRange::from($from)))
            ->when($until, fn (Builder $query) => $query->where('created_at', '<', InvoiceSearchRange::untilExclusive($until)))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->where('invoice_number', 'like', '%'.$search.'%')
                ->orWhereIn('invoice_number', InvoiceCode::valuesFor($search, 'invoice_number'))
                ->orWhereIn('offline_reference', InvoiceCode::valuesFor($search, 'offline_reference'))
                ->orWhere('physical_reference', $search)))
            ->with('customer')
            ->latest()
            ->limit(200)
            ->get()
            ->mapWithKeys(fn (Invoice $invoice): array => [
                $invoice->id => static::invoiceOptionLabel($invoice),
            ])
            ->all();
    }

    protected static function invoiceOptionLabel(Invoice $invoice): string
    {
        $invoice->loadMissing('customer');

        return $invoice->invoice_number.' | '.$invoice->created_at?->format('d M Y H:i')
            .' | '.($invoice->customer?->business_name ?? 'Walk-in').' | Rs. '.number_format((float) $invoice->net_total, 2);
    }

    /**
     * @return array<int, string>
     */
    protected static function invoiceItemOptions(mixed $invoiceId): array
    {
        if (! filled($invoiceId) || ! static::invoiceQuery()->whereKey((int) $invoiceId)->exists()) {
            return [];
        }

        return InvoiceItem::query()
            ->where('invoice_id', (int) $invoiceId)
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'product_name', 'quantity'])
            ->mapWithKeys(fn (InvoiceItem $item): array => [
                $item->id => $item->product_name.' | Qty '.$item->quantity,
            ])
            ->all();
    }

    public static function invoiceQuery(): Builder
    {
        return static::constrainValidInvoice(Invoice::query());
    }

    public static function constrainValidInvoice(Builder $query): Builder
    {
        return $query->whereDoesntHave('orderStatus', fn (Builder $status) => $status->whereIn('code', [Status::CANCELLED, Status::VOID]));
    }

    public static function productQuery(): Builder
    {
        return Product::withTrashed()->whereIn('id', InvoiceItem::query()
            ->select('product_id')
            ->whereNotNull('product_id')
            ->whereHas('invoice', fn (Builder $invoice) => static::constrainValidInvoice($invoice)));
    }

    public static function productByCode(string $code): ?Product
    {
        $code = trim($code);

        if ($code === '') {
            return null;
        }

        $products = static::productQuery();

        return (clone $products)->where('barcode', $code)->first()
            ?? (clone $products)->where('sku', $code)->first();
    }
}
