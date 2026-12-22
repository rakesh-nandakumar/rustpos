<?php

namespace App\Filament\Resources;

use App\Filament\Exports\GrnExporter;
use App\Filament\Resources\Concerns\AssertsBranchAccess;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\GrnResource\Pages\EditGrn;
use App\Filament\Resources\GrnResource\Pages\ListGrns;
use App\Filament\Resources\GrnResource\Pages\ViewGrn;
use App\Filament\Support\Perm;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Inventory\Grn;
use App\Models\Inventory\GrnItem;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Purchasing\PurchaseOrderItem;
use App\Models\Purchasing\Supplier;
use App\Services\ApprovalPasswords;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\DocumentNumberService;
use App\Services\GrnDiscountCalculator;
use App\Services\GrnPrnCreditService;
use App\Services\GrnService;
use App\Services\PriceSettings;
use App\Services\SupplierPricing;
use App\Support\Quantity;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

/**
 * Ported from App\Http\Controllers\Isms\GrnController + GrnService
 * (docs/migration-plan.md Phase 3). Draft→confirm→(optionally deleted)
 * lifecycle, matching the source exactly:
 *  - create() only ever produces a DRAFT GRN with its line items — no stock
 *    effect yet.
 *  - confirm() (GrnService::confirm) is the only thing that posts stock
 *    movements, creates batches/serials, syncs sale price, debits the
 *    supplier ledger, records receipt payments, and applies PO receipt.
 *  - delete() is a STATUS change (grn_status_id → DELETED via saveQuietly()),
 *    not an Eloquent delete/soft-delete — Grn has no SoftDeletes trait. If
 *    the GRN was confirmed, deleting it reverses every stock movement and
 *    credits the supplier back. Only draft GRNs may be edited.
 *
 * The source's "pick an existing product OR fill in new_product.* to create
 * one inline" per-line toggle is expressed here as a plain product picker —
 * no inline create option. New products are created exclusively through the
 * Product resource, keeping the create permission gate in one place and
 * avoiding per-GRN product creation under partial permission grants.
 */
class GrnResource extends Resource
{
    use AssertsBranchAccess;
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Grn::class;

    protected static string $permissionModuleKey = 'isms_grn';

    protected static string $exporter = GrnExporter::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedInbox;

    protected static string|\UnitEnum|null $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'GRN';

    protected static ?int $navigationSort = 0;

    private static function defaultChequeMaturityDate(mixed $supplierId): ?string
    {
        if (blank($supplierId)) {
            return null;
        }

        return Supplier::query()
            ->find((int) $supplierId)
            ?->chequeMaturityDateFor(today()->addDay());
    }

    private static function netPurchaseTotal(array $items, array $discounts, mixed $freeGoods, array $expenses, mixed $adjustment = 0): ?float
    {
        try {
            return max(0, app(GrnDiscountCalculator::class)->calculate(
                array_map(static::receivedLine(...), array_values($items)),
                array_values($discounts),
                $freeGoods ?? GrnDiscountCalculator::FREE_GOODS_ITEM,
                array_values($expenses),
            )['header']['net_total'] - max(0, (float) $adjustment));
        } catch (ValidationException) {
            return null;
        }
    }

    private static function netPurchaseTotalWithoutExpenses(array $items, array $discounts, mixed $freeGoods, mixed $adjustment = 0): ?float
    {
        try {
            return max(0, app(GrnDiscountCalculator::class)->calculate(
                array_map(static::receivedLine(...), array_values($items)),
                array_values($discounts),
                $freeGoods ?? GrnDiscountCalculator::FREE_GOODS_ITEM,
                [],
            )['header']['net_total'] - max(0, (float) $adjustment));
        } catch (ValidationException) {
            return null;
        }
    }

    private static function remainingSplitPaymentAmount(Get $get): ?float
    {
        $netTotal = static::netPurchaseTotal(
            (array) $get('../../items'),
            (array) $get('../../discounts'),
            $get('../../free_goods_allocation'),
            [],
            $get('../../supplier_adjustment_amount'),
        );
        if ($netTotal === null) {
            return null;
        }

        $allocatedCents = 0;
        foreach ((array) $get('../../payment_allocations') as $allocation) {
            if (is_array($allocation) && is_numeric($allocation['amount'] ?? null)) {
                $allocatedCents += (int) round((float) $allocation['amount'] * 100);
            }
        }

        $remainingCents = (int) round($netTotal * 100) - $allocatedCents - static::prnCreditCents((array) $get('../../prn_credit_details'));

        return $remainingCents > 0 ? $remainingCents / 100 : null;
    }

    private static function prnCreditCents(array $credits): int
    {
        return array_sum(array_map(
            fn ($credit): int => is_array($credit) && is_numeric($credit['amount'] ?? null)
                ? (int) round((float) $credit['amount'] * 100) : 0,
            $credits,
        ));
    }

    private static function prnUnitCost(mixed $value): string
    {
        $cost = (float) $value;

        return round($cost, 2) === $cost
            ? number_format($cost, 2)
            : rtrim(number_format($cost, 6), '0');
    }

    private static function paymentMethodRequiresReference(string $code): bool
    {
        return (bool) PaymentMethod::query()
            ->where('code', $code)
            ->value('requires_reference');
    }

    private static function paymentAmountDisplay(Get $get): string
    {
        $total = static::netPurchaseTotal(
            (array) $get('items'),
            (array) $get('discounts'),
            $get('free_goods_allocation'),
            [],
            $get('supplier_adjustment_amount'),
        );
        if ($total === null) {
            return '—';
        }
        $prnCredits = static::prnCreditCents((array) $get('prn_credit_details')) / 100;
        $paymentAmount = max(0, $total - $prnCredits);

        return 'Rs. '.number_format($paymentAmount, 2);
    }

    public static function canEdit(Model $record): bool
    {
        // GRNs have no separate edit permission: users who can create drafts
        // may also correct them until they are confirmed.
        return $record instanceof Grn && $record->isDraft() && static::hasModulePermission('create');
    }

    /**
     * Whether the GRN's Cost Price and Selling Price boxes are open to this user
     * without an approval password (the editor's `hasApprovalPasswordAccess`).
     *
     * They are for everyone unless the business uses approval passwords
     * (Master Control → POS), and always for whoever manages them
     * (ApprovalPasswords::asks()).
     */
    public static function hasApprovalPasswordAccess(): bool
    {
        if (! auth()->user()) {
            return false;
        }

        return ! app(ApprovalPasswords::class)->asks(ApprovalPasswords::GRN_PRICE_EDIT);
    }

    /**
     * The GRN entry desk: built to be keyed in at the speed of a till.
     *
     * Full-width layout: receipt details and product grid at the top,
     * followed by the payment section below. The save bar sticks to the foot
     * of the screen.
     *
     * Field explanations sit behind each label's (?) rather than under every
     * field, so the form is one glance tall.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                static::receiptSection(),
                static::productFilterSection(),
                static::itemsGroup(),
                ...static::settlementComponents(),
            ]);
    }

    private static function hint(string|\Closure $text): array
    {
        return [Heroicon::OutlinedQuestionMarkCircle, $text];
    }

    public static function supplierEntitled(): bool
    {
        $tenant = app(CurrentContext::class)->tenant();

        return $tenant === null
            ? true
            : $tenant->hasEntitlement('isms_suppliers.access');
    }

    public static function supplierAvailable(): bool
    {
        return static::supplierEntitled()
            && Perm::can('isms_suppliers', 'access');
    }

    private static function hasAvailablePrnCredit(Get $get): bool
    {
        $supplierId = (int) $get('supplier_id');
        $branchId = (int) $get('branch_id');

        return static::supplierAvailable()
            && app(CostTracking::class)->enabled()
            && $supplierId > 0
            && $branchId > 0
            && app(CurrentContext::class)->canAccessBranch($branchId)
            && app(GrnPrnCreditService::class)->available($supplierId, $branchId)->isNotEmpty();
    }

    /** One slim row: into which branch the goods came, and when. */
    private static function receiptSection(): Section
    {
        return Section::make()
            ->compact()
            ->extraAttributes(['class' => 'grn-receipt'])
            ->columns(['default' => 1, 'sm' => 2, 'lg' => 3, '2xl' => 5])
            ->schema([
                // Unsaved-draft keeper: the form's state is mirrored into
                // localStorage and restored after a refresh. Renders nothing
                // until it has restored something (see items-draft.blade.php).
                // Kept INSIDE a section (not at the form root) so it never
                // takes up a cell in the two-column page grid.
                View::make('filament.forms.items-draft')
                    ->visible(fn (string $operation): bool => $operation === 'create')
                    ->columnSpanFull(),

                RelationSelect::make(
                    name: 'branch_id',
                    relationship: 'branch',
                    titleAttribute: 'name',
                    modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                )
                    ->label('Branch')
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('prn_credit_details', []))
                    // The branch being worked in, so a receipt is
                    // ready to scan into the moment the page opens.
                    ->default(fn (): ?int => app(CurrentContext::class)->soleBranchId() ?? app(CurrentContext::class)->branchId())
                    ->hintIcon(...static::hint('The branch receiving the goods — stock, costs and the supplier ledger are all booked to this branch only.')),
                RelationSelect::make(
                    name: 'purchase_order_id',
                    relationship: 'purchaseOrder',
                    titleAttribute: 'po_number',
                    // Only RECEIVABLE purchase orders of the picked supplier
                    // are offered — a still-draft PO (possibly holding
                    // unreviewed Vellix AI quantities) must be confirmed
                    // first, and a cancelled PO is dead. Sent/partial (and
                    // even received, which simply pre-fills no outstanding
                    // lines) stay selectable. See PurchaseOrder::isReceivable(),
                    // enforced again server-side in GrnService::confirm().
                    modifyQueryUsing: fn ($query, Get $get) => $query
                        ->where('supplier_id', $get('supplier_id'))
                        ->whereHas('status', fn ($q) => $q->whereIn('code', [
                            Status::PO_CONFIRMED, Status::PO_SENT, Status::PO_PARTIAL, Status::PO_RECEIVED,
                        ])),
                )
                    ->label('Purchase Order')
                    ->placeholder(fn (Get $get): string => blank($get('supplier_id')) ? 'Choose the supplier first' : 'None')
                    ->hintIcon(...static::hint('Optional. Only confirmed orders can be received. Picking one fills the items below with what is still outstanding — every line stays editable, so you can receive exactly what arrived.'))
                    ->visible(fn (): bool => static::supplierAvailable() && Perm::can('isms_purchase_orders', 'access'))
                    // A PO belongs to a supplier: the selector stays locked
                    // until one is chosen, so the option list can never be
                    // read against a null supplier.
                    ->disabled(fn (Get $get): bool => blank($get('supplier_id')))
                    ->live()
                    ->reactive()
                    // Selecting a PO drops its outstanding lines into the items
                    // repeater (product, unit, quantity, cost). Neither the rows
                    // nor their values are locked — rates, quantities and even
                    // the products themselves stay editable, so a GRN can always
                    // diverge from what was ordered. The selling price isn't
                    // part of a PO, so it comes from the supplier's price list,
                    // else the product's most recent lot: an untouched line then
                    // re-confirms the price that is already in force rather than
                    // moving it.
                    ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                        if (! $state) {
                            return;
                        }

                        $lines = PurchaseOrderItem::where('purchase_order_id', (int) $state)
                            ->get()
                            ->filter(fn (PurchaseOrderItem $line): bool => $line->remainingQuantity() > 0);
                        $prefill = app(SupplierPricing::class)->prefill(
                            $lines->pluck('product_id')->all(),
                            (int) $get('supplier_id') ?: null,
                            (int) $get('branch_id') ?: null,
                        );

                        $set('items', $lines
                            ->map(fn (PurchaseOrderItem $line): array => [
                                'product_id' => $line->product_id,
                                'unit_id' => $line->unit_id,
                                'quantity' => (float) $line->remainingQuantity(),
                                'unit_cost' => $line->unit_cost !== null ? (float) $line->unit_cost : ($prefill[$line->product_id]['unit_cost'] ?? null),
                                'sale_price' => $prefill[$line->product_id]['sale_price'] ?? null,
                                ...array_filter(
                                    [
                                        'discount_limit_price' => $prefill[$line->product_id]['discount_limit_price'] ?? null,
                                        'min_sale_price' => $prefill[$line->product_id]['min_sale_price'] ?? null,
                                    ],
                                    fn (?float $level): bool => $level !== null,
                                ),
                            ])
                            ->values()
                            ->all());
                    }),
                // grns.reference: the number the business knows the GRN by.
                // The system's own DOC-00001 (grn_number) is separate.
                TextInput::make('reference')
                    ->label('GRN Number')
                    ->maxLength(100)
                    // The number a blank one gets, as a suggestion: typing
                    // another (the supplier's, say) is fine.
                    ->placeholder(fn (): string => app(DocumentNumberService::class)->preview('grn_reference'))
                    ->dehydrateStateUsing(fn (mixed $state): ?string => filled(trim((string) $state)) ? trim((string) $state) : null)
                    ->unique(
                        table: 'grns',
                        column: 'reference',
                        ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('tenant_id', app(CurrentContext::class)->tenantId()),
                    )
                    ->validationMessages(['unique' => 'This GRN number is already used by another GRN. Leave it blank for the next free number.'])
                    ->hintIcon(...static::hint('Optional: left blank, the GRN gets the number shown. No two GRNs can share one.')),
                DatePicker::make('grn_date')
                    ->label('GRN Date')
                    ->required()
                    ->default(fn (): string => now()->toDateString())
                    ->maxDate(fn (): string => now()->toDateString())
                    ->rule('before_or_equal:today')
                    ->validationMessages(['before_or_equal' => 'The GRN date cannot be in the future: use today or an earlier day.'])
                    ->hintIcon(...static::hint('The day the goods were received: today or an earlier day, never a future one.')),
                Textarea::make('note')
                    ->rows(1)
                    ->autosize()
                    ->maxLength(500)
                    ->placeholder('Optional'),
            ]);
    }

    /**
     * The filters above the goods grid: supplier, department, main category
     * and sub category, all optional and kept in step — each lists only what
     * has products matching the other three. The supplier is the GRN's own
     * supplier; without supplier access it is a filter only (names to narrow
     * the search by, nothing saved). The other three only narrow the item
     * search. A scanned code is found whatever the categories say.
     */
    private static function productFilterSection(): Section
    {
        return Section::make()
            ->compact()
            ->extraAttributes(['class' => 'grn-product-filters'])
            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
            ->schema([
                RelationSelect::make(
                    name: 'supplier_id',
                    relationship: 'supplier',
                    titleAttribute: 'name',
                    createPermission: 'isms_suppliers.create',
                    modifyQueryUsing: function ($query, Get $get) {
                        $query->whereNull('deleted_at');
                        $products = static::filterProducts($get, 'supplier_id');

                        // Only the suppliers of what the other filters name;
                        // the one already chosen always stays listed.
                        return $products === null ? $query : $query->where(fn ($q) => $q
                            ->whereIn('suppliers.id', $products)
                            ->orWhere('suppliers.id', (int) $get('supplier_id')));
                    },
                )
                    ->label('Supplier')
                    ->placeholder('All suppliers')
                    ->visible(fn (): bool => static::supplierAvailable())
                    ->extraFieldWrapperAttributes(['data-grn-field' => 'supplier'])
                    ->hintIcon(...static::hint(fn (): string => static::costCalculated()
                        ? 'F3. The supplier the goods were bought from. Their prices on each product fill in its Supplier Price, Selling Price and Cashier Discount Limit (Selling Price - their Max. Cashier Discount). Optional — a receipt can be recorded without one, but then no supplier credit is applied.'
                        : 'F3. The supplier the goods were bought from. Optional — a receipt can be recorded without one, but then no supplier credit is applied.'))
                    // Re-query the PO options (and drop any stale selection)
                    // the moment the supplier changes.
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                        static::dropFiltersTheSupplierLacks($set, $get, (int) $state);
                        $set('payment_type', null);
                        $set('prn_credit_details', []);
                        $set('payment_allocations', []);
                        $set('payment_reference', null);
                        $set('cheque_number', null);
                        $set('cheque_bank', null);

                        if (! $state) {
                            $set('purchase_order_id', null);
                            $set('cheque_date', null);

                            return;
                        }

                        $set('cheque_date', static::defaultChequeMaturityDate($state));
                    }),
                Select::make('filter_supplier_id')
                    ->label('Supplier')
                    ->visible(fn (): bool => ! static::supplierAvailable())
                    ->placeholder('All suppliers')
                    ->options(function (Get $get): array {
                        $products = static::filterProducts($get, 'supplier_id');

                        return Supplier::query()
                            ->when($products, fn ($q) => $q->where(fn ($q) => $q
                                ->whereIn('id', $products)
                                ->orWhere('id', (int) $get('filter_supplier_id'))))
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all();
                    })
                    ->searchable()
                    ->dehydrated(false)
                    ->live()
                    ->afterStateUpdated(fn (Set $set, Get $get, $state) => static::dropFiltersTheSupplierLacks($set, $get, (int) $state)),
                Select::make('filter_department_id')
                    ->label('Department')
                    ->placeholder('All departments')
                    ->options(fn (Get $get): array => static::filterOptions($get, Department::query(), 'department_id'))
                    ->searchable()
                    ->dehydrated(false)
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                        if (! $state) {
                            return;
                        }
                        $main = MainCategory::find($get('filter_main_category_id'));
                        if ($main !== null && (int) $main->department_id !== (int) $state) {
                            $set('filter_main_category_id', null);
                            $set('filter_sub_category_id', null);
                        }
                    }),
                Select::make('filter_main_category_id')
                    ->label('Main Category')
                    ->placeholder('All main categories')
                    ->options(fn (Get $get): array => static::filterOptions($get, MainCategory::query(), 'main_category_id'))
                    ->searchable()
                    ->dehydrated(false)
                    ->live()
                    // Choosing one fills in the department it belongs to.
                    ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                        if (! $state) {
                            return;
                        }
                        if ($department = MainCategory::find($state)?->department_id) {
                            $set('filter_department_id', $department);
                        }
                        $sub = SubCategory::find($get('filter_sub_category_id'));
                        if ($sub !== null && (int) $sub->main_category_id !== (int) $state) {
                            $set('filter_sub_category_id', null);
                        }
                    }),
                Select::make('filter_sub_category_id')
                    ->label('Sub Category')
                    ->placeholder('All sub categories')
                    ->options(fn (Get $get): array => static::filterOptions($get, SubCategory::query(), 'sub_category_id'))
                    ->searchable()
                    ->dehydrated(false)
                    ->live()
                    // Choosing one fills in its main category and department.
                    ->afterStateUpdated(function (Set $set, $state): void {
                        $main = MainCategory::find(SubCategory::find($state)?->main_category_id);
                        if ($main === null) {
                            return;
                        }
                        $set('filter_main_category_id', $main->id);
                        if ($main->department_id) {
                            $set('filter_department_id', $main->department_id);
                        }
                    }),
            ]);
    }

    /** @return array<string, string> the filters' form fields, by the products column each one names */
    private static function productFilterFields(): array
    {
        return [
            'supplier_id' => static::supplierAvailable() ? 'supplier_id' : 'filter_supplier_id',
            'department_id' => 'filter_department_id',
            'main_category_id' => 'filter_main_category_id',
            'sub_category_id' => 'filter_sub_category_id',
        ];
    }

    /**
     * The `$column` of the active products matching every filter except that
     * column's own, as a subquery; null when no other filter is chosen. A
     * supplier's products are its own only, as in the item search.
     */
    private static function filterProducts(Get $get, string $column): ?Builder
    {
        $chosen = [];
        foreach (static::productFilterFields() as $other => $field) {
            if ($other !== $column && ($id = (int) $get($field))) {
                $chosen[$other] = $id;
            }
        }

        if ($chosen === []) {
            return null;
        }

        $query = Product::query()->where('is_active', true)->select("products.{$column}");
        foreach ($chosen as $other => $id) {
            $query->where($other, $id);
        }

        return $query;
    }

    /** @return array<int, string> a category filter's options: id => name */
    private static function filterOptions(Get $get, Builder $query, string $column): array
    {
        $products = static::filterProducts($get, $column);

        return $query->where('is_active', true)
            ->when($products, fn ($q) => $q->whereIn('id', $products))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** A category chosen before the supplier, that the supplier has nothing in, is cleared. */
    private static function dropFiltersTheSupplierLacks(Set $set, Get $get, int $supplierId): void
    {
        if (! $supplierId) {
            return;
        }

        foreach (static::productFilterFields() as $column => $field) {
            $id = $column === 'supplier_id' ? 0 : (int) $get($field);
            if ($id && ! Product::query()->where('is_active', true)->where($column, $id)->where('supplier_id', $supplierId)->exists()) {
                $set($field, null);
            }
        }
    }

    /**
     * The goods grid. Its rows, bill discounts, free-goods choice and expenses
     * live in the browser (grn-items-table.blade.php); these schemas keep
     * Filament's nested server validation of what it sends.
     */
    private static function itemsGroup(): Group
    {
        return Group::make()
            ->schema([
                // These schemas retain Filament's nested server validation.
                // The table owns their deferred Alpine state and rendering.
                static::discountRepeater(false)
                    ->view('filament.forms.grn-discount-state')
                    ->visible(fn (): bool => app(CostTracking::class)->enabled()),
                // Chosen beside the totals in the editor; starts at the
                // workspace's own choice (Master Control → Inventory).
                Hidden::make('free_goods_allocation')
                    ->default(fn (): string => app(PriceSettings::class)->freeGoodsAllocation()),
                // Expenses are managed in the Blade template but need to be in the form
                Hidden::make('expenses')->default([]),
                Repeater::make('items')
                    // One grid for both ways of costing: entered costs
                    // (Master Control → Inventory) simply show fewer
                    // price columns.
                    ->view('filament.forms.grn-items-table')
                    ->viewData(fn (): array => [
                        'calculated' => static::costCalculated(),
                        'costsEnabled' => app(CostTracking::class)->enabled(),
                        'cashierShare' => app(PriceSettings::class)->cashierDiscountShare(),
                        'lastPrices' => static::lastPrices(),
                        'hasApprovalPasswordAccess' => static::hasApprovalPasswordAccess(),
                    ])
                    ->hiddenLabel()
                    ->schema([
                        Hidden::make('source_item_id')->visible(fn (string $operation): bool => $operation === 'edit'),
                        ProductSelect::standalone(
                            modifyQueryUsing: fn ($query, Get $get) => $query
                                ->where('is_active', true)
                                ->whereNull('deleted_at'),
                        )
                            ->label('Product')
                            ->helperText('What is arriving. The product is always received in its own base unit.')
                            ->required()
                            ->columnSpanFull()
                            ->live()
                            // Seed the prices from the supplier's price list,
                            // else from the product's last receipt, so the
                            // operator edits a real number rather than guessing,
                            // and an untouched line re-confirms the price that
                            // is already in force instead of silently leaving it
                            // out. Blank when there is neither.
                            ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                                $set('source_item_id', null);
                                $set('expiry_date', null);
                                $set('manufacture_date', null);
                                $set('batch_cost', null);
                                $set('serial_numbers', []);
                                $set('free_quantity', 0);
                                $set('discounts', []);
                                if (! $state) {
                                    return;
                                }

                                $pricing = app(SupplierPricing::class)->prefill(
                                    [(int) $state],
                                    (int) $get('../../supplier_id') ?: null,
                                    (int) $get('../../branch_id') ?: null,
                                )[(int) $state] ?? null;
                                $set('unit_cost', $pricing['unit_cost'] ?? null);
                                $set('sale_price', $pricing['sale_price'] ?? null);
                                $set('discount_limit_price', $pricing['discount_limit_price'] ?? null);
                                $set('min_sale_price', $pricing['min_sale_price'] ?? null);
                            }),
                        // No unit picker — the product's own base unit applies
                        // automatically (HasDefaultUnitFromProduct); a cake
                        // configured in kilograms can only ever be received in
                        // kilograms. The suffix just echoes that unit back so
                        // whoever is receiving goods can see what they're
                        // confirming.
                        TextInput::make('quantity')
                            ->numeric()->required()
                            // A line that is wholly free has nothing paid for.
                            ->minValue(fn (Get $get): float => (float) $get('free_quantity') > 0 ? 0 : 0.01)
                            ->helperText('The quantity you pay for, in the product\'s own unit. Free units are not counted here: enter them as the free quantity. Both go into stock on confirm.')
                            // Live so the serials repeater's min/max items can
                            // track it: a serial-tracked line must name exactly
                            // as many serials as units.
                            ->live()
                            ->suffix(fn (Get $get): ?string => Quantity::unitLabel(Product::find($get('product_id'))?->baseUnit)),
                        // What the supplier charges. The Cost Price — what the
                        // goods are worth in stock — is worked out from it
                        // (GrnDiscountCalculator), and on confirm becomes the
                        // lot's batch_cost. With entered costs it is the cost
                        // price, as it was before.
                        TextInput::make('unit_cost')
                            ->label(fn (): string => static::costCalculated() ? 'Supplier Price' : 'Cost Price')
                            ->required(fn (): bool => app(CostTracking::class)->mode() === 'required')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('Rs.')
                            ->live(onBlur: true)
                            ->helperText(fn (): string => static::costCalculated()
                                ? 'What the supplier charges per unit, before any discount. The Cost Price is worked out from it. Leave blank if you do not know it.'
                                : 'Price per charged unit before supplier discounts. The net cost after discounts and free goods values your stock. Leave blank if you do not know it.'),
                        TextInput::make('sale_price')
                            ->label('Selling Price')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->prefix('Rs.')
                            ->helperText('What you will sell each unit for. It becomes the lot\'s price on confirm — a lot with no selling price cannot be sold at the POS.'),
                        TextInput::make('discount_limit_price')
                            ->label(fn (): string => static::lastPrices() ? 'Last Price' : 'Cashier Discount Limit')
                            ->visible(fn (): bool => static::costCalculated() || static::lastPrices())
                            ->numeric()
                            ->minValue(0)
                            ->prefix('Rs.')
                            ->helperText('The lowest price a cashier may give on their own. Below it the till asks for a discount authorization code. Leave blank for the workspace\'s usual share of the room down to the Minimum Selling Price.'),
                        TextInput::make('min_sale_price')
                            ->label('Minimum Selling Price')
                            ->visible(fn (): bool => static::costCalculated())
                            ->numeric()
                            ->minValue(0)
                            ->prefix('Rs.')
                            ->helperText('The lowest price this can be sold at, even with a discount authorization code. Leave blank for the Cost Price + the product\'s markup.'),
                        // The expiry switch on the product decides whether this
                        // field exists at all: expiry-tracked products must
                        // strictly carry an expiry date (FEFO needs one to
                        // pick from), products without the flag have no expiry
                        // field here — their lots sell FIFO instead.
                        DatePicker::make('expiry_date')
                            ->dehydratedWhenHidden()
                            ->helperText('The date this lot goes bad. Required for expiry-tracked products so the system can sell soonest-expiry-first (FEFO).')
                            ->visible(fn (Get $get): bool => (bool) (($p = Product::find($get('product_id'))) && $p->is_batch_tracked && $p->is_expiry_tracked))
                            ->required(fn (Get $get): bool => (bool) (($p = Product::find($get('product_id'))) && $p->is_batch_tracked && $p->is_expiry_tracked)),
                        DatePicker::make('manufacture_date')
                            ->dehydratedWhenHidden()
                            ->helperText('When the batch was made, as printed on the product label. For reference only.')
                            ->visible(fn (Get $get): bool => (bool) (($p = Product::find($get('product_id'))) && $p->is_batch_tracked && $p->is_expiry_tracked)),
                        // One row per serial number, only for products flagged
                        // serial-tracked: the line must name exactly as many
                        // serials as it has units (the same count GrnService
                        // enforces on confirm). Rows are plain values, not
                        // keyed items, so the service reads them as-is.
                        Repeater::make('serial_numbers')
                            ->dehydratedWhenHidden()
                            ->label('Serial numbers')
                            ->simple(TextInput::make('serial')->required())
                            ->helperText('One serial number for every unit received — each serial is one individual item you can track, return or repair. The count must match the quantity plus the free quantity exactly.')
                            ->visible(fn (Get $get): bool => (bool) Product::find($get('product_id'))?->is_serial_tracked)
                            ->minItems(fn (Get $get): int => Product::find($get('product_id'))?->is_serial_tracked ? (int) static::receivedQuantity($get('quantity'), $get('free_quantity')) : 0)
                            ->maxItems(fn (Get $get): ?int => Product::find($get('product_id'))?->is_serial_tracked ? (int) static::receivedQuantity($get('quantity'), $get('free_quantity')) : null)
                            ->columnSpanFull(),
                        Section::make('Supplier discounts (optional)')
                            ->description(fn (): string => static::costCalculated()
                                ? 'Quantity above is what you pay for; free units are entered here. Discounts below come off the Supplier Price of the charged units, in the order listed, then the bill discounts; free goods are spread in last.'
                                : 'Quantity above is what you pay for; free units are entered here. Discounts below apply to charged units, in the order listed, before bill discounts.')
                            ->collapsible()->collapsed()->columnSpanFull()
                            ->visible(fn (): bool => app(CostTracking::class)->enabled())
                            ->schema([
                                TextInput::make('free_quantity')->label('Free quantity')
                                    ->numeric()->default(0)->minValue(0)
                                    ->live(onBlur: true)
                                    ->helperText('Units received free, on top of the quantity. Received 12 but charged for 10? Enter quantity 10 above and free quantity 2 here.'),
                                static::discountRepeater(true),
                            ]),
                    ])
                    ->minItems(1)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The side column: what the receipt comes to (grn-summary.blade.php, drawn
     * from the goods grid as it is typed), then how it is paid.
     *
     * @return array<int, Component|Field>
     */
    private static function settlementComponents(): array
    {
        return [
            View::make('filament.forms.grn-summary')
                ->viewData(fn (): array => [
                    'calculated' => static::costCalculated(),
                    'costsEnabled' => app(CostTracking::class)->enabled(),
                ]),
            Section::make('Supplier adjustment')
                ->compact()
                ->visible(fn (string $operation, Get $get): bool => $operation === 'edit' && static::supplierAvailable() && filled($get('supplier_id')))
                ->description('Deduct an agreed amount from the supplier payable.')
                ->schema([
                    Select::make('supplier_adjustment_reason')
                        ->label('Reason')
                        ->options([
                            'shortage' => 'Shortage',
                            'return' => 'Return',
                            'damage' => 'Damage',
                            'other' => 'Other',
                        ])
                        ->live()
                        ->required(fn (Get $get): bool => (float) $get('supplier_adjustment_amount') > 0),
                    TextInput::make('supplier_adjustment_other_reason')
                        ->label('Specify reason')
                        ->maxLength(200)
                        ->visible(fn (Get $get): bool => $get('supplier_adjustment_reason') === 'other')
                        ->required(fn (Get $get): bool => $get('supplier_adjustment_reason') === 'other'),
                    TextInput::make('supplier_adjustment_amount')
                        ->label('Deduction')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(9999999999.99)
                        ->rule('decimal:0,2')
                        ->prefix('Rs.')
                        ->default(0)
                        ->live(onBlur: true),
                ])->columns(1),
            Section::make('PRN credits')
                ->compact()
                ->visible(fn (Get $get): bool => static::hasAvailablePrnCredit($get))
                ->description('Apply available confirmed PRNs from this supplier and branch. Credit is only used when the GRN is confirmed.')
                ->schema([
                    Repeater::make('prn_credit_details')
                        ->label('Apply PRN credits')
                        ->schema([
                            Select::make('return_grn_id')
                                ->label('PRN')
                                ->options(function (Get $get): array {
                                    $supplierId = (int) $get('../../supplier_id');
                                    $branchId = (int) $get('../../branch_id');
                                    if (! $supplierId || ! $branchId) {
                                        return [];
                                    }

                                    $service = app(GrnPrnCreditService::class);

                                    return $service->available($supplierId, $branchId)->mapWithKeys(fn ($prn): array => [
                                        $prn->id => $prn->return_grn_number.' — available Rs. '.number_format($service->availableCents($prn) / 100, 2),
                                    ])->all();
                                })
                                ->required()
                                ->searchable()
                                ->live()
                                ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                                    $service = app(GrnPrnCreditService::class);
                                    $supplierId = (int) $get('../../supplier_id');
                                    $branchId = (int) $get('../../branch_id');
                                    $prn = $supplierId && $branchId
                                        ? $service->available($supplierId, $branchId)->firstWhere('id', (int) $state)
                                        : null;
                                    $set('items', $prn ? $service->selectionItems($prn) : []);
                                    $set('amount', 0);
                                }),
                            Hidden::make('amount')->default(0),
                            Repeater::make('items')
                                ->label('Returned products')
                                ->schema([
                                    Hidden::make('return_grn_item_id'),
                                    Hidden::make('product'),
                                    Hidden::make('unit'),
                                    Hidden::make('unit_cost'),
                                    Hidden::make('returned_quantity'),
                                    Hidden::make('line_cents'),
                                    Hidden::make('used'),
                                    Hidden::make('used_cents'),
                                    Hidden::make('available'),
                                    Placeholder::make('product_details')
                                        ->label('Product')
                                        ->content(fn (Get $get): string => ($get('product') ?? 'Product unavailable')
                                            .' — Rs. '.static::prnUnitCost($get('unit_cost'))
                                            .' / '.($get('unit') ?? 'unit')
                                            .' — '.(int) $get('available').' available'),
                                    TextInput::make('quantity')
                                        ->label('Quantity to use')
                                        ->integer()
                                        ->required()
                                        ->default(0)
                                        ->minValue(0)
                                        ->maxValue(fn (Get $get): int => (int) $get('available'))
                                        ->live(onBlur: true)
                                        ->afterStateUpdated(fn (Get $get, Set $set) => $set('../../amount',
                                            app(GrnPrnCreditService::class)->previewAmount((array) $get('../../items')))),
                                ])
                                ->columns(2)
                                ->defaultItems(0)
                                ->addable(false)
                                ->deletable(false)
                                ->reorderable(false)
                                ->visible(fn (Get $get): bool => filled($get('return_grn_id'))),
                            Placeholder::make('reselect_credit')
                                ->hiddenLabel()
                                ->content('Remove this earlier selection and add the PRN again to choose product quantities.')
                                ->visible(fn (Get $get): bool => filled($get('return_grn_id')) && blank($get('items'))),
                            Placeholder::make('credit_total')
                                ->label('Credit to apply')
                                ->content(fn (Get $get): string => 'Rs. '.number_format((float) $get('amount'), 2)),
                        ])
                        ->defaultItems(0)
                        ->addActionLabel('Add PRN credit')
                        ->reorderable(false)
                        ->columnSpanFull(),
                ]),
            Section::make('Earlier PRN credit needs review')
                ->compact()
                ->description('A PRN has credit previously applied by amount. Its remaining products cannot be identified safely, so it cannot be selected until the earlier allocation is resolved.')
                ->visible(function (Get $get): bool {
                    $supplierId = (int) $get('supplier_id');
                    $branchId = (int) $get('branch_id');

                    return static::supplierAvailable() && app(CostTracking::class)->enabled()
                        && $supplierId > 0 && $branchId > 0
                        && app(CurrentContext::class)->canAccessBranch($branchId)
                        && app(GrnPrnCreditService::class)->hasLegacyCredit($supplierId, $branchId);
                }),
            Section::make('Selected credit unavailable')
                ->compact()
                ->description('The selected PRN credit is no longer available. Remove it before confirming this GRN.')
                ->visible(fn (Get $get): bool => static::supplierAvailable()
                    && app(CostTracking::class)->enabled()
                    && filled($get('prn_credit_details'))
                    && ! static::hasAvailablePrnCredit($get))
                ->schema([
                    Actions::make([
                        Action::make('clearUnavailablePrnCredits')
                            ->label('Remove unavailable PRN credits')
                            ->color('warning')
                            ->action(fn (Set $set) => $set('prn_credit_details', [])),
                    ])->key('unavailablePrnCredits'),
                ]),
            // Always on screen, so the payment is never forgotten; it is to a
            // supplier, so it stays locked, saying why, until one is chosen.
            // F8 jumps here; Enter walks it (grn-editor.js, kbPayKeys).
            Section::make('Payments')
                ->compact()
                ->extraAttributes(['data-grn-pay' => ''])
                ->visible(fn (): bool => static::supplierAvailable())
                ->description(fn (Get $get): string => filled($get('supplier_id'))
                    ? 'Recorded when the GRN is confirmed; cheques stay pending until cleared. ← → choose, Enter goes on.'
                    : 'Choose the supplier first (F3): a payment is made to a supplier.')
                ->schema([
                    Placeholder::make('payment_amount_display')
                        ->label('Amount to pay')
                        ->content(fn (Get $get): string => static::paymentAmountDisplay($get))
                        ->extraAttributes(['class' => 'payment-amount-highlight'])
                        ->visible(fn (Get $get): bool => filled($get('supplier_id'))),
                    ToggleButtons::make('payment_type')
                        ->label('Payment method')
                        ->hintIcon(...static::hint('F8. Cash, card and bank transfers are paid when the GRN is confirmed; a cheque stays pending until it clears. Leave unpicked to owe the supplier the full amount.'))
                        ->extraFieldWrapperAttributes(['data-grn-field' => 'payment'])
                        ->disabled(fn (Get $get): bool => blank($get('supplier_id')))
                        ->live()
                        ->options([
                            'cash' => 'Cash',
                            'card' => 'Card',
                            'bank_transfer' => 'Bank transfer',
                            'cheque' => 'Cheque',
                            'split' => 'Split payment',
                        ])
                        ->inline()
                        ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                            if ($state === 'cheque' && blank($get('cheque_date'))) {
                                $set('cheque_date', static::defaultChequeMaturityDate($get('supplier_id')));
                            }
                            if (! static::paymentMethodRequiresReference((string) $state)) {
                                $set('payment_reference', null);
                            }
                        }),
                    TextInput::make('payment_reference')
                        ->label('Transaction reference')
                        ->maxLength(200)
                        ->visible(fn (Get $get): bool => static::paymentMethodRequiresReference((string) $get('payment_type')))
                        ->required(fn (Get $get): bool => static::paymentMethodRequiresReference((string) $get('payment_type'))),
                ]),
            Section::make('Split payment allocations')
                ->compact()
                ->extraAttributes(['data-grn-pay' => ''])
                ->description('One row per method; together they must equal the total after PRN credits.')
                ->visible(fn (Get $get): bool => filled($get('supplier_id')) && $get('payment_type') === 'split')
                ->schema([
                    Repeater::make('payment_allocations')
                        ->label('Payment allocations')
                        ->schema([
                            Select::make('method')
                                ->label('Payment method')
                                ->options([
                                    'cash' => 'Cash',
                                    'card' => 'Card',
                                    'bank_transfer' => 'Bank transfer',
                                    'cheque' => 'Cheque',
                                ])
                                ->required()
                                ->live()
                                ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                                    if (blank($get('amount'))) {
                                        $remaining = static::remainingSplitPaymentAmount($get);
                                        if ($remaining !== null) {
                                            $set('amount', $remaining);
                                        }
                                    }

                                    if (! static::paymentMethodRequiresReference((string) $state)) {
                                        $set('reference', null);
                                    }

                                    if ($state === 'cheque') {
                                        if (blank($get('cheque_date'))) {
                                            $set('cheque_date', static::defaultChequeMaturityDate($get('../../supplier_id')));
                                        }

                                        return;
                                    }

                                    foreach (['cheque_number', 'cheque_bank', 'cheque_date'] as $field) {
                                        $set($field, null);
                                    }
                                }),
                            TextInput::make('amount')
                                ->numeric()
                                ->required()
                                ->minValue(0.01)
                                ->maxValue(9999999999.99)
                                ->rule('decimal:0,2')
                                ->prefix('Rs.')
                                ->default(fn (Get $get): ?float => static::remainingSplitPaymentAmount($get))
                                ->hintIcon(...static::hint('Prefilled with the unallocated balance.'))
                                ->live(onBlur: true),
                            TextInput::make('reference')
                                ->label('Transaction reference')
                                ->maxLength(200)
                                ->visible(fn (Get $get): bool => static::paymentMethodRequiresReference((string) $get('method')))
                                ->required(fn (Get $get): bool => static::paymentMethodRequiresReference((string) $get('method'))),
                            TextInput::make('cheque_number')
                                ->label('Cheque number')
                                ->maxLength(50)
                                ->visible(fn (Get $get): bool => $get('method') === 'cheque')
                                ->required(fn (Get $get): bool => $get('method') === 'cheque'),
                            TextInput::make('cheque_bank')
                                ->label('Bank drawn on')
                                ->maxLength(100)
                                ->visible(fn (Get $get): bool => $get('method') === 'cheque')
                                ->required(fn (Get $get): bool => $get('method') === 'cheque'),
                            DatePicker::make('cheque_date')
                                ->label('Cheque maturity date')
                                ->visible(fn (Get $get): bool => $get('method') === 'cheque')
                                ->required(fn (Get $get): bool => $get('method') === 'cheque')
                                ->hintIcon(...static::hint('Prefilled using the supplier’s default maturity period from tomorrow. You can adjust it for this cheque.')),
                        ])
                        // Side by side when the payment spans the page;
                        // stacked in the side column of a wide screen.
                        ->columns(['default' => 1, 'md' => 2, '2xl' => 1])
                        ->defaultItems(0)
                        ->addActionLabel('Add payment')
                        ->reorderable(false)
                        ->rule(function (Get $get): \Closure {
                            return function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                if ($get('payment_type') !== 'split') {
                                    return;
                                }

                                $netTotal = static::netPurchaseTotalWithoutExpenses(
                                    (array) $get('items'),
                                    (array) $get('discounts'),
                                    $get('free_goods_allocation'),
                                    $get('supplier_adjustment_amount'),
                                );

                                if ($netTotal === null) {
                                    $fail('Complete valid GRN pricing and all required cost prices before allocating split payments.');

                                    return;
                                }

                                $allocatedCents = 0;
                                foreach (is_array($value) ? $value : [] as $allocation) {
                                    if (is_array($allocation) && is_numeric($allocation['amount'] ?? null)) {
                                        $allocatedCents += (int) round((float) $allocation['amount'] * 100);
                                    }
                                }

                                $dueCents = (int) round((float) $netTotal * 100) - static::prnCreditCents((array) $get('prn_credit_details'));
                                if ($allocatedCents !== $dueCents) {
                                    $fail('Split payment amounts must exactly equal the total after PRN credits.');
                                }
                            };
                        })
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            Section::make('Cheque details')
                ->compact()
                ->extraAttributes(['data-grn-pay' => ''])
                ->visible(fn (Get $get): bool => filled($get('supplier_id')) && $get('payment_type') === 'cheque')
                ->schema([
                    TextInput::make('cheque_number')
                        ->label('Cheque number')
                        ->maxLength(50)
                        ->required(fn (Get $get): bool => $get('payment_type') === 'cheque'),
                    TextInput::make('cheque_bank')
                        ->label('Bank drawn on')
                        ->maxLength(100)
                        ->required(fn (Get $get): bool => $get('payment_type') === 'cheque'),
                    DatePicker::make('cheque_date')
                        ->label('Cheque maturity date')
                        ->required(fn (Get $get): bool => $get('payment_type') === 'cheque')
                        ->hintIcon(...static::hint('Prefilled using the supplier’s default maturity period from tomorrow. You can adjust it for this cheque.')),
                    TextInput::make('payment_amount')
                        ->label('Amount')
                        ->numeric()
                        ->prefix('Rs.')
                        ->readOnly()
                        ->hintIcon(...static::hint('The total after PRN credits, worked out from the goods above.'))
                        ->dehydrated(false),
                ])
                ->columns(['default' => 1, 'md' => 2, '2xl' => 1]),
        ];
    }

    private static function discountRepeater(bool $line): Repeater
    {
        return Repeater::make('discounts')
            ->label($line ? 'Unit and line discounts' : 'Bill discounts')
            ->defaultItems(0)->addActionLabel('Add discount')
            ->reorderableWithButtons()
            ->itemLabel(fn (array $state): string => filled($state['label'] ?? null) ? $state['label'] : 'Discount')
            ->schema([
                TextInput::make('label')->label('Description')->maxLength(100)
                    ->placeholder($line ? 'Supplier promotion' : 'Cash payment / volume discount')
                    ->columnSpanFull(),
                ...($line ? [Select::make('scope')->label('Apply to')
                    ->options(['unit' => 'Per charged unit', 'line' => 'Whole line'])
                    ->default('line')->required()] : []),
                Select::make('type')->options(['percentage' => 'Percentage (%)', 'fixed' => 'Fixed amount (Rs.)'])
                    ->default('fixed')->required(),
                TextInput::make('value')->label('Discount')->numeric()->required()->minValue(0)
                    ->maxValue(fn (Get $get): float => $get('type') === 'percentage' ? 100 : 9e15)
                    ->suffix(fn (Get $get): string => $get('type') === 'percentage' ? '%' : 'Rs.'),
                ...($line ? [] : [
                    TextInput::make('minimum_amount')->label('Minimum bill subtotal (optional)')
                        ->numeric()->minValue(0)->prefix('Rs.')
                        ->helperText('After free and line discounts, before any bill discounts.'),
                    TextInput::make('minimum_quantity')->label('Minimum received quantity (optional)')
                        ->numeric()->minValue(0)
                        ->helperText('Total received quantity across all lines, including free units.'),
                ]),
            ])->columns(2)->columnSpanFull();
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No GRNs received yet')
            ->emptyStateDescription('Goods received against purchase orders will appear here.')
            ->description(static::tableInfoBox('Every goods received note is listed here — what arrived, from which supplier, into which branch, and on which day. Draft notes have no effect on stock until they are confirmed. Filter by branch, GRN number or status, search by GRN number or document number, sort, export, or confirm and delete a note from its row actions.'))
            ->columns([
                TextColumn::make('reference')->label('GRN Number')->placeholder('—')->searchable()->sortable(),
                TextColumn::make('grn_date')->label('GRN Date')->date()->placeholder('—')->sortable(),
                TextColumn::make('supplier.name')->label('Supplier Name')->searchable()->sortable(),
                TextColumn::make('branch.name'),
                TextColumn::make('items_count')->label('Items')->counts('items'),
                TextColumn::make('grnStatus.name')
                    ->label('Status')
                    ->badge()
                    ->color(fn (Grn $record): string => StatusLookup::colorOfStatus($record->grnStatus)),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TableFilters::date('grn_date', 'GRN date'),
                Filter::make('grn_number')
                    ->schema([TextInput::make('value')->label('Doc #')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => $q->where('grn_number', 'like', "%{$value}%"),
                    )),
                SelectFilter::make('branch_id')->relationship('branch', 'name'),
                Filter::make('reference')
                    ->schema([TextInput::make('value')->label('GRN Number')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => $q->where('reference', 'like', "%{$value}%"),
                    )),
                SelectFilter::make('grn_status_id')->label('Status')->relationship('grnStatus', 'name'),
                TableFilters::supplier(),
                TableFilters::user('created_by', 'creator', 'Created by'),
            ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions(static::transitionActions());
    }

    /**
     * Confirm / delete transitions, shared by the table row actions and the
     * view page's header actions so both behave identically.
     *
     * @return array<int, Action>
     */
    public static function transitionActions(): array
    {
        return [
            Action::make('view')
                ->url(fn (Grn $record): string => ViewGrn::getUrl(['record' => $record]))
                ->visible(fn (Grn $record): bool => static::canView($record)),
            Action::make('confirm')
                ->visible(fn (Grn $record): bool => Perm::can('isms_grn', 'confirm') && $record->isDraft())
                ->requiresConfirmation()
                ->modalContent(fn (Grn $record) => view('filament.grns.payment-details', ['grn' => $record]))
                ->action(function (Grn $record): void {
                    try {
                        app(GrnService::class)->confirm($record, auth()->id());
                        Notification::make()->title('GRN confirmed. Stock and costs have been updated.')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Failed to confirm GRN: '.$e->getMessage())->danger()->send();
                    }
                }),
            Action::make('delete')
                ->label('Delete')
                ->color('danger')
                ->visible(fn (Grn $record): bool => Perm::can('isms_grn', 'delete') && ! $record->isDeleted())
                ->requiresConfirmation()
                ->action(function (Grn $record): void {
                    try {
                        $wasConfirmed = $record->isConfirmed();
                        app(GrnService::class)->delete($record, auth()->id());
                        Notification::make()
                            ->title($wasConfirmed
                                ? "GRN {$record->grn_number} deleted. Stock quantities have been reversed."
                                : "Draft GRN {$record->grn_number} deleted.")
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Failed to delete GRN: '.$e->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGrns::route('/'),
            'create' => CreateGrn::route('/create'),
            'view' => ViewGrn::route('/{record}'),
            'edit' => EditGrn::route('/{record}/edit'),
        ];
    }

    /**
     * Ported from GrnController::store()'s main_category_id cross-check —
     * when a GRN is scoped to a main category, every line's product must
     * belong to it.
     *
     * @param  array<int, array{product_id?: int}>  $items
     */
    public static function assertItemsMatchCategory(?int $mainCategoryId, array $items): void
    {
        if (! $mainCategoryId) {
            return;
        }

        $existingIds = collect($items)->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->unique();
        if ($existingIds->isEmpty()) {
            return;
        }

        $inCategoryCount = Product::whereIn('id', $existingIds)->where('main_category_id', $mainCategoryId)->count();

        if ($inCategoryCount !== $existingIds->count()) {
            throw ValidationException::withMessages([
                'items' => 'Every product must belong to the selected main category.',
            ]);
        }
    }

    public static function assertItemsMatchDepartment(?int $departmentId, array $items): void
    {
        if (! $departmentId) {
            return;
        }

        $existingIds = collect($items)->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->unique();
        if ($existingIds->isEmpty()) {
            return;
        }

        $inDepartmentCount = Product::whereIn('id', $existingIds)
            ->whereHas('mainCategory', fn ($q) => $q->where('department_id', $departmentId))
            ->count();

        if ($inDepartmentCount !== $existingIds->count()) {
            throw ValidationException::withMessages([
                'items' => 'Every product must belong to the selected department.',
            ]);
        }
    }

    /** Whether this workspace calculates its costs, or enters them as before. */
    public static function costCalculated(): bool
    {
        return app(PriceSettings::class)->costCalculated();
    }

    /** Whether entered-cost lines carry a Last Price (PriceSettings::lastPrices()). */
    public static function lastPrices(): bool
    {
        return app(PriceSettings::class)->lastPrices();
    }

    /**
     * Everything received: the quantity paid for plus the free units entered
     * beside it. Anything that is not a valid amount is left for validation.
     */
    private static function receivedQuantity(mixed $paid, mixed $free): mixed
    {
        return is_numeric($paid) && is_numeric($free) && (float) $paid >= 0 && (float) $free > 0
            ? round((float) $paid + (float) $free, 4) : $paid;
    }

    /**
     * A line of the form as it is priced and saved. The form's quantity is
     * what is paid for; grn_items.quantity is everything received, free units
     * included, which stock, serial numbers, returns and costs go by.
     * paidLine() is the way back.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function receivedLine(array $line): array
    {
        return array_merge($line, ['quantity' => static::receivedQuantity($line['quantity'] ?? null, $line['free_quantity'] ?? null)]);
    }

    /**
     * A saved line's quantities as the form takes them. Without cost tracking
     * the form has no free quantity, so the quantity stays all that came in.
     *
     * @return array{quantity: float, free_quantity: float}
     */
    public static function paidLine(GrnItem $item): array
    {
        return app(CostTracking::class)->enabled()
            ? ['quantity' => $item->paidQuantity(), 'free_quantity' => (float) $item->free_quantity]
            : ['quantity' => (float) $item->quantity, 'free_quantity' => 0.0];
    }

    /**
     * A submitted line as the pricing reads it: its quantity everything
     * received (see receivedLine()), the retired batch cost and a
     * typed-over Cost Price never count, a Cashier Discount Limit and Minimum
     * Selling Price only with calculated costs, and a blank is blank rather
     * than zero. A submitted minimum is always one that was entered.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public static function cleanLine(array $line): array
    {
        $value = fn (string $field): mixed => filled($line[$field] ?? null) ? $line[$field] : null;

        unset($line['min_sale_price_entered']);

        return array_merge(static::receivedLine($line), [
            'batch_cost' => null,
            'cost_override' => $line['cost_override'] ?? null,
            'discount_limit_price' => static::costCalculated() || static::lastPrices() ? $value('discount_limit_price') : null,
            'min_sale_price' => static::costCalculated() ? $value('min_sale_price') : null,
        ]);
    }

    public static function assertPricingValid(array $data): void
    {
        try {
            // Anything that is not this supplier's own is refused here, on the form.
            app(GrnService::class)->assertSupplierProducts(
                filled($data['supplier_id'] ?? null) ? (int) $data['supplier_id'] : null,
                array_values($data['items']),
                ownOnly: true,
            );
            // Priced as saving will price them, so a selling price below its
            // minimum is shown on the form rather than refused on confirm.
            app(GrnService::class)->assertPricing($data, array_values($data['items']));
        } catch (ValidationException $e) {
            // Repeater keys may be UUIDs in Livewire. Keep service validation
            // visible on the relevant repeater regardless of its client keys.
            $errors = [];
            foreach ($e->errors() as $key => $messages) {
                $field = str_starts_with($key, 'discounts') ? 'data.discounts' : 'data.items';
                $errors[$field] = array_merge($errors[$field] ?? [], $messages);
            }
            throw ValidationException::withMessages($errors);
        }
    }
}
