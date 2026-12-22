<?php

namespace App\Filament\Resources;

use App\Filament\Exports\ProductExporter;
use App\Filament\Forms\Components\BarcodeSlotPicker;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Support\Perm;
use App\Filament\Support\ProductOpeningStock;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\TableFilters;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Services\BarcodeSlots;
use App\Services\BatchService;
use App\Services\CategorySkuService;
use App\Services\CostBreakdown;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\DiscountLimits;
use App\Services\InHouseBarcodes;
use App\Services\NewLotAdjustment;
use App\Services\PosSettings;
use App\Services\PriceSettings;
use App\Services\ProductBarcodes;
use App\Services\ProductTrackingSettings;
use App\Services\Storage\TenantStorage;
use App\Services\SupplierPricing;
use App\Services\VatSettings;
use App\Support\Ai\AiBrand;
use App\Support\Quantity;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/**
 * Ported from App\Http\Controllers\Isms\ProductController
 * (docs/migration-plan.md Phase 2). Key preserved behaviors:
 *  - SKU generated server-side via CategorySkuService::next() (never
 *    user-editable), scoped to the category tree exactly as the source app.
 *  - sub_category_id is required only when the chosen main category actually
 *    has sub-categories, and must belong to that main category.
 *  - image_url goes through TenantStorage (quota-enforced, per-tenant
 *    storage source), not a static Laravel disk.
 *  - attributes are free-form key/value rows, synced wholesale on save
 *    (App\Support\ProductAttributeSync, same delete+reinsert as the source).
 *
 * Excludes the "Packaging & Add-ons" system category end to end (list,
 * create, edit, view, and the category picker here never offers it) — those
 * products are ordinary Product rows too, but are managed on their own,
 * simplified page. See {@see PackagingProductResource}.
 */
class ProductResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Product::class;

    protected static string $permissionModuleKey = 'isms_products';

    protected static string $exporter = ProductExporter::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Products';

    protected static ?int $navigationSort = 0;

    public static function form(Schema $schema): Schema
    {
        $defaultProductAttributes = app(PosSettings::class)->forCurrentTenant()['default_product_attributes'] ?? [];
        // The stored file lives on the platform R2 bucket, a different origin
        // from the app. Keep the current image as a plain preview and the
        // upload as a fresh input so cross-origin preview fetches cannot stall.
        $imageDescriptionSection = Section::make('Image & description')
            ->description('The photo shown at the till and in listings, plus the description.')
            ->schema([
                View::make('filament.products.image-preview')
                    ->viewData(fn (?Model $record, Get $get): array => [
                        'url' => Product::resolveStoredImage($record?->image_url),
                        'removing' => (bool) $get('remove_image'),
                    ])
                    ->visible(fn (?Model $record): bool => filled($record?->image_url))
                    ->columnSpanFull(),

                FileUpload::make('image_upload')
                    ->label(fn (?Model $record): string => filled($record?->image_url) ? 'Replace image' : 'Image')
                    ->image()
                    ->maxSize(10240)
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])
                    // The page sends this temporary upload through TenantStorage on save.
                    ->storeFiles(false)
                    ->helperText('JPEG, PNG, GIF or WEBP, up to 10MB. Shown at the till and in listings.')
                    ->columnSpanFull(),

                Toggle::make('remove_image')
                    ->label('Remove the current image')
                    ->live()
                    ->visible(fn (?Model $record): bool => filled($record?->image_url))
                    ->helperText('The product will show the no-image placeholder until a new one is uploaded.')
                    ->columnSpanFull(),

                Textarea::make('description')->columnSpanFull(),
            ]);
        $attributesSection = Section::make('Attributes')
            ->description('Free-form extra details about this product, e.g. colour, size or brand, saved as name/value pairs.')
            ->columnSpanFull()
            ->schema([
                // Plain array-backed field, NOT ->relationship() — the source
                // app's syncAttributes() does an explicit delete+reinsert on
                // every save (not a per-row diff), replicated identically in
                // CreateProduct/EditProduct via App\Support\ProductAttributeSync,
                // rather than relying on Filament's own relationship-repeater
                // diffing (a different set of DB operations for the same
                // end-state — the source behavior is reproduced exactly instead).
                Repeater::make('attributes')
                    ->schema([
                        TextInput::make('key')->required()->maxLength(100),
                        TextInput::make('value')->maxLength(255),
                    ])
                    ->columns(2)
                    ->default(fn (string $operation): array => $operation === 'create'
                        ? array_map(
                            fn (array $attribute): array => ['key' => $attribute['key'], 'value' => null],
                            $defaultProductAttributes,
                        )
                        : [])
                    ->addActionLabel('Add attribute')
                    ->columnSpanFull(),
            ]);

        return $schema->components([
            Section::make('Details')
                ->description('The product\'s identity, category and how its stock is tracked. The tracking flags start from the base unit and are yours to change - what you save here is what stock, pricing and sales use.')
                ->columnSpanFull()
                ->schema([
                    TextInput::make('name')->required()->maxLength(200)->columnSpanFull(),
                    // Supplier, then department and categories, then unit and
                    // tracking - the Barcode box comes last, when all of those
                    // say which series its code belongs to.
                    //
                    // One supplier per product: the same goods from another supplier
                    // are another product. Hidden from whoever may not see suppliers,
                    // and then never sent, so their save keeps the supplier it had.
                    RelationSelect::make(
                        name: 'supplier_id',
                        relationship: 'supplier',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query, ?Product $record) => $query->where(fn ($q) => $q
                            ->whereNull('deleted_at')
                            ->when($record?->supplier_id, fn ($qq, $id) => $qq->orWhere('id', $id))),
                    )
                        ->label('Supplier')
                        ->helperText('Optional. The one supplier this product is bought from. If you buy the same goods from another supplier as well, add them as a separate product for that supplier.')
                        ->visible(fn (): bool => Perm::can('isms_suppliers', 'access'))
                        ->live(),
                    RelationSelect::make(
                        name: 'department_id',
                        relationship: 'department',
                        titleAttribute: 'name',
                        createForm: [
                            TextInput::make('name')
                                ->required()
                                ->maxLength(100)
                                ->unique(
                                    'departments',
                                    'name',
                                    modifyRuleUsing: fn (Unique $rule): Unique => $rule
                                        ->where('tenant_id', app(CurrentContext::class)->tenantId()),
                                ),
                            Textarea::make('description')->maxLength(500),
                        ],
                        createPermission: 'isms_departments.create',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )
                        ->createOptionUsing(fn (array $data): int => (int) Department::create([
                            ...$data,
                            'is_active' => true,
                        ])->getKey())
                        ->label('Department')
                        ->required()
                        ->helperText('The highest-level group this product belongs to. You can create one here; picking it filters the main categories shown below.')
                        ->live()
                        ->afterStateUpdated(fn (Get $get, $set) => $set('main_category_id', null)),
                    RelationSelect::make(
                        name: 'main_category_id',
                        relationship: 'mainCategory',
                        titleAttribute: 'name',
                        createForm: fn (Get $get): array => [
                            TextInput::make('name')->required()->maxLength(100)->unique(
                                'main_categories',
                                'name',
                                modifyRuleUsing: fn (Unique $rule): Unique => $rule
                                    ->where('tenant_id', app(CurrentContext::class)->tenantId())
                                    ->where('department_id', $get('department_id')),
                            ),
                            Textarea::make('description')->maxLength(500),
                        ],
                        createPermission: 'isms_main_categories.create',
                        // is_system: false — "Packaging & Add-ons" is managed on its
                        // own page (PackagingProductResource), never picked here.
                        modifyQueryUsing: fn ($query, $record, Get $get) => $query
                            ->where('is_active', true)
                            ->where('is_system', false)
                            ->when($get('department_id'), fn ($q, $id) => $q->where('department_id', $id))
                            ->when($record?->main_category_id, fn ($q, $id) => $q->orWhere('id', $id)),
                    )
                        ->createOptionUsing(fn (array $data, Get $get): int => (int) MainCategory::create([
                            ...$data,
                            'department_id' => $get('department_id'),
                            'sort_code' => MainCategoryResource::generateSortCode($data['name']),
                            'is_active' => true,
                        ])->getKey())
                        ->label('Main Category')
                        ->required()
                        ->helperText('The top-level group this product belongs to. Only active main categories are offered; you can create a new one right here.')
                        ->disabled(fn (Get $get): bool => blank($get('department_id')))
                        ->live()
                        ->afterStateUpdated(fn (Get $get, $set) => $set('sub_category_id', null)),
                    RelationSelect::make(
                        name: 'sub_category_id',
                        relationship: 'subCategory',
                        titleAttribute: 'name',
                        createForm: fn (Get $get): array => [
                            TextInput::make('name')->required()->maxLength(100)->unique(
                                'sub_categories',
                                'name',
                                modifyRuleUsing: fn (Unique $rule): Unique => $rule
                                    ->where('tenant_id', app(CurrentContext::class)->tenantId())
                                    ->where('main_category_id', $get('main_category_id'))
                                    ->whereNull('deleted_at'),
                            ),
                            Textarea::make('description')->maxLength(500),
                        ],
                        createPermission: 'isms_sub_categories.create',
                        modifyQueryUsing: fn ($query, $record, Get $get) => $query
                            ->where('main_category_id', $get('main_category_id'))
                            ->where(fn ($q) => $q->where('is_active', true)->when($record?->sub_category_id, fn ($qq, $id) => $qq->orWhere('id', $id))),
                    )
                        ->createOptionUsing(fn (array $data, Get $get): int => (int) SubCategory::create([
                            ...$data,
                            'main_category_id' => $get('main_category_id'),
                            'department_id' => $get('department_id'),
                            'sort_code' => SubCategoryResource::generateSortCode($data['name']),
                            'is_active' => true,
                        ])->getKey())
                        ->label('Sub Category')
                        ->helperText('The group within the main category, e.g. Beverages > Cold drinks. You can create one here. Picking it can pre-fill the base unit and tracking settings. Required when the main category has sub categories.')
                        ->required(fn (Get $get): bool => $get('main_category_id')
                            && MainCategory::whereKey($get('main_category_id'))->whereHas('subCategories')->exists())
                        ->disabled(fn (Get $get): bool => blank($get('main_category_id')))
                        ->live()
                        ->afterStateUpdated(function (Get $get, Set $set, $state) {
                            if ($state) {
                                $sub = SubCategory::find($state);
                                if ($sub && $sub->default_base_unit_id) {
                                    $set('base_unit_id', $sub->default_base_unit_id);
                                    static::applyUnitTrackingDefaults($sub->default_base_unit_id, $set);
                                }
                            }
                        })
                        ->rule(function (Get $get) {
                            return function (string $attribute, $value, Closure $fail) use ($get): void {
                                if (blank($value)) {
                                    return;
                                }
                                $sub = SubCategory::find($value);
                                if (! $sub || (int) $sub->main_category_id !== (int) $get('main_category_id')) {
                                    $fail('The selected subcategory does not belong to the chosen main category.');
                                }
                            };
                        }),
                    RelationSelect::make(
                        name: 'base_unit_id',
                        relationship: 'baseUnit',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )
                        ->label('Base Unit')
                        ->required()
                        ->helperText('How this product is counted, weighed or measured (e.g. PCS, KG, BOX). Choosing it pre-fills the tracking toggles below - a starting point you can change.')
                        ->live()
                        ->afterStateUpdated(fn ($state, Set $set) => static::applyUnitTrackingDefaults($state, $set)),
                    Toggle::make('is_active')
                        ->default(true)
                        ->helperText('On: the product can be sold and appears in sale lists. Off: it stays here with its stock, but cannot be sold or picked for new sales until switched back on.'),
                    Placeholder::make('tracking_mode_notice')
                        ->label('Tracking')
                        ->content(fn (): string => app(ProductTrackingSettings::class)->description())
                        ->visible(fn (): bool => ! app(ProductTrackingSettings::class)->isFlexible())
                        ->columnSpanFull(),
                    // "Custom" tracking with only some shapes ticked in Master
                    // Control: one choice listing exactly those, instead of three
                    // toggles that would offer combinations this business does not
                    // use. It writes the same three columns (applyTrackingProfile),
                    // and keeps the toggles' state in step so everything below that
                    // reads is_batch_tracked (the price box) reacts live.
                    Select::make('tracking_profile')
                        ->label('Tracking')
                        ->options(fn (?Product $record): array => app(ProductTrackingSettings::class)->choices(
                            $record ? ProductTrackingSettings::profileOf((bool) $record->is_batch_tracked, (bool) $record->is_serial_tracked, (bool) $record->is_expiry_tracked) : null,
                        ))
                        ->helperText('How this product\'s stock is tracked. Only the types this business uses are listed; the rest are switched off in Master Control.')
                        ->required()
                        ->live()
                        ->native(false)
                        ->afterStateHydrated(function (Select $component, ?Product $record, Set $set): void {
                            $tracking = app(ProductTrackingSettings::class);

                            if ($record) {
                                // An existing product keeps whatever shape it has, even
                                // one that is no longer offered - never re-shaped by a
                                // form that merely opened it.
                                $component->state(ProductTrackingSettings::profileOf((bool) $record->is_batch_tracked, (bool) $record->is_serial_tracked, (bool) $record->is_expiry_tracked));

                                return;
                            }

                            $profile = $tracking->defaultProfile();
                            $component->state($profile);

                            foreach (ProductTrackingSettings::FIXED_FLAGS[$profile] as $flag => $value) {
                                $set($flag, $value);
                            }
                        })
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            foreach (ProductTrackingSettings::FIXED_FLAGS[$state] ?? [] as $flag => $value) {
                                $set($flag, $value);
                            }
                        })
                        ->visible(fn (): bool => app(ProductTrackingSettings::class)->isFlexible() && ! app(ProductTrackingSettings::class)->isUnrestricted())
                        ->columnSpanFull(),
                    Toggle::make('is_batch_tracked')
                        ->label('Batch-tracked')
                        ->default(true)
                        ->helperText('Prefilled from the base unit, then yours to change - what you save here is what applies. On: stock is tracked per batch/lot with individual batch numbers, manufacture/expiry dates, and batch-specific pricing. Off: stock is a single unified pool with one editable selling price, overwritten on each GRN.')
                        ->live()
                        ->visible(fn (): bool => app(ProductTrackingSettings::class)->isUnrestricted())
                        ->afterStateUpdated(function ($state, Set $set): void {
                            if (! $state) {
                                $set('is_expiry_tracked', false);
                                $set('is_serial_tracked', false);
                            }
                        }),
                    Toggle::make('is_serial_tracked')
                        ->label('Serial-tracked')
                        ->default(false)
                        ->live()
                        ->helperText('Prefilled from the base unit, then yours to change. On: every unit received on a GRN must carry its own serial number before the receipt can be confirmed. Only available for batch-tracked products — a serial number is a fact about one item inside a lot, so it cannot exist without one.')
                        ->visible(fn (): bool => app(ProductTrackingSettings::class)->isUnrestricted())
                        ->disabled(fn (Get $get): bool => ! $get('is_batch_tracked'))
                        ->afterStateHydrated(function (Get $get, Set $set, $state): void {
                            if (! $get('is_batch_tracked') && $state) {
                                $set('is_serial_tracked', false);
                            }
                        })
                        ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                            if (! $get('is_batch_tracked') && $state) {
                                $set('is_serial_tracked', false);
                            }
                        }),
                    Toggle::make('is_expiry_tracked')
                        ->label('Expiry-tracked')
                        ->default(false)
                        ->live()
                        ->helperText('On: every GRN line must carry an expiry date, and barcode-driven sales take stock FEFO (soonest expiry first). Off: no expiry field on GRNs, stock sells FIFO (oldest receipt first).')
                        ->visible(fn (Get $get): bool => app(ProductTrackingSettings::class)->isUnrestricted() && (bool) $get('is_batch_tracked'))
                        ->afterStateHydrated(function (Get $get, Set $set, $state): void {
                            if (! $get('is_batch_tracked') && $state) {
                                $set('is_expiry_tracked', false);
                            }
                        })
                        ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                            if (! $get('is_batch_tracked') && $state) {
                                $set('is_expiry_tracked', false);
                            }
                        }),
                    TextInput::make('barcode')
                        ->maxLength(100)
                        // The code a blank barcode gets, shown as the suggestion:
                        // scanning or typing another (the maker's) is fine. Only
                        // on create - an edit never fills a blank barcode in.
                        ->placeholder(fn (Get $get, string $operation): ?string => $operation === 'create' ? static::suggestedBarcode($get) : null)
                        ->helperText(fn (string $operation): string => $operation === 'create'
                            ? 'The code scanned at the till: scan the one printed on the product, if it has one. Left blank, it gets the code shown - the next in the series this category (and supplier) already uses, or its SKU when there is none yet. Free codes shows each supplier\'s slot in a series and the codes still free in it. No two products share a barcode.'
                            : 'The code scanned at the till. Leave blank to auto-generate from the SKU. Free codes shows the codes still free in each series.')
                        ->suffixAction(static::freeCodesAction())
                        // Without this, the page-wide scan listener (see
                        // resources/views/filament/partials/scan-capture-script.blade.php)
                        // swallows the scan: nothing on this page registers with
                        // window.VellixScan, so a code scanned here has no handler
                        // to land in and just vanishes. data-scan-ignore tells that
                        // listener to step aside for this field so a scan types
                        // into it exactly like a human would.
                        ->extraInputAttributes(['data-scan-ignore' => true])
                        // A scanner types the code plus whitespace/Enter; store the
                        // trimmed code, and a blank as "none" (CreateProduct then
                        // issues the SKU) - never an empty string the unique index
                        // would treat as a real, second-use-forbidden value.
                        ->dehydrateStateUsing(fn (mixed $state): ?string => ProductBarcodes::normalize($state))
                        // The DB constraint is products_tenant_id_barcode_unique — without
                        // a form rule, scanning a barcode already on file reached MySQL raw
                        // as an unhandled UniqueConstraintViolationException (500). This
                        // rule only counts LIVE products: a deleted product is hidden from
                        // the list, so it used to "own" a code nobody could find, and
                        // Product's saving hook now lets a deleted product's barcode go
                        // when a live product takes it. A code that really is taken is
                        // refused naming its holder - see ProductBarcodes.
                        ->rule(fn (?Product $record): Closure => static::barcodeRule($record))
                        ->columnSpanFull(),
                    TextEntry::make('active_stock')
                        ->label('Active Stock')
                        ->state(function (?Product $record): string {
                            if (! $record) {
                                return '—';
                            }

                            $context = app(CurrentContext::class);
                            $branchId = $context->branchId();

                            $quantity = (float) BranchStock::query()
                                ->where('product_id', $record->id)
                                ->sum('quantity');

                            $where = $branchId
                                ? ($context->branches()->firstWhere('id', $branchId)?->name ?? "Branch #{$branchId}")
                                : 'All accessible branches';

                            return Quantity::format($quantity, $record->baseUnit).' — '.$where;
                        })
                        ->visible(fn (?Product $record): bool => $record !== null)
                        ->columnSpanFull(),
                ])->columns(2),

            ...($defaultProductAttributes !== [] ? [$attributesSection] : []),

            // Price is a property of the receipt lot, not the catalog entry:
            // it is set per consignment on the GRN (stock_batches.sale_price)
            // and never copied onto the product. The lot table below is
            // editable per lot; a product's price is the price of the lots that still
            // have sellable stock. Active AND parked lots both show (not just
            // active()) so a deactivated lot stays reachable to reactivate
            // from the same table — see
            // resources/views/filament/products/lots-table.blade.php, whose
            // buttons call EditProduct::toggleLotStatus().
            Section::make('Pricing & lots')
                ->description(fn (): string => static::costCalculated()
                    ? 'Edit Cost Price, Selling Price and Cashier Discount Limit for each lot in the table, or add a new lot with its stock, then save the product - everything here is saved with it. A new lot is recorded as a stock adjustment. Unified stock shares pricing within each branch. Existing sales keep their original costs.'
                    : 'Edit Cost Price and Selling Price for each lot in the table, or add a new lot with its stock, then save the product - everything here is saved with it. A new lot is recorded as a stock adjustment. Unified stock shares pricing within each branch. Existing sales keep their original costs.')
                ->schema([
                    TextInput::make('label_price')
                        ->label('Label price')
                        ->numeric()
                        ->minValue(0.01)
                        ->maxValue(9999999999.99)
                        ->step('0.01')
                        ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol())
                        ->helperText('Printed on this product’s barcode label when Show price on label is enabled. This does not change the selling price. Leave blank to use the current selling price.'),
                    // The price still is not a catalog column here — but a product
                    // whose stock is a single unified pool has exactly one lot per
                    // branch, so there IS a single "the price" to put in a box, and
                    // this writes straight through to that lot. Batch-tracked
                    // products have one price per consignment and get no such
                    // field — see unifiedLots() for why the two cases have to stay
                    // apart, and EditProduct::applyUnifiedPrice() for the write.
                    TextInput::make('unified_sale_price')
                        ->label('Selling price')
                        ->numeric()
                        ->minValue(0.01)
                        ->step('0.01')
                        ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol())
                        ->helperText('What this product sells at today. Every GRN overwrites it with the selling price on that receipt — edit here to correct it in between, and the next receipt takes over again. Leave blank to keep the current price.')
                        // Hidden the moment batch tracking is switched on, live,
                        // because the field would then be writing one price over
                        // prices that are meant to differ per consignment. The
                        // reverse (switching tracking OFF) deliberately does NOT
                        // reveal it until the save lands: until then the product's
                        // lots are still per-receipt lots, and there is no single
                        // pool for the value to belong to.
                        ->visible(fn (Get $get, ?Product $record): bool => ! $get('is_batch_tracked') && static::hasUnifiedLot($record))
                        ->columnSpanFull(),
                    // What the lot table's boxes hold while it is being edited, and the
                    // new lots added below it. Both travel with the product's own save
                    // (EditProduct::handleRecordUpdate()), so there is no separate
                    // Save button per lot.
                    Hidden::make('lot_rows')->dehydrated(),
                    Hidden::make('new_lots')->dehydrated(),
                    View::make('filament.products.lots-table')
                        ->viewData(function (?Product $record, string $operation): array {
                            if (! $record) {
                                return ['lots' => collect(), 'levels' => [], 'limits' => false, 'product' => null, 'canToggle' => false];
                            }

                            $lots = static::pricingLots($record);

                            return [
                                'lots' => $lots,
                                // Price levels come with calculated costs; with entered
                                // costs, a Last Price where the business uses approval
                                // passwords (PriceSettings::lastPrices()).
                                'limits' => static::costCalculated(),
                                'lastPrices' => app(PriceSettings::class)->lastPrices(),
                                'levels' => static::costCalculated() ? app(DiscountLimits::class)->forLots($lots) : [],
                                'product' => $record,
                                'canToggle' => Perm::can('inventory_batches', 'deactivate'),
                                'canPrice' => $operation === 'edit' && static::canEdit($record),
                                // A new lot is stock coming in: an adjustment, so it needs that permission too.
                                'canAddLot' => $operation === 'edit' && static::canEdit($record)
                                    && Perm::can('isms_stock_adjustment', 'create')
                                    && NewLotAdjustment::allowedFor($record),
                                'tracksExpiry' => (bool) (app(ProductTrackingSettings::class)->forcedFlags()['is_expiry_tracked'] ?? $record->is_expiry_tracked),
                                'costTracked' => app(CostTracking::class)->enabled(),
                                'branchOptions' => app(CurrentContext::class)->branches()->map(fn ($branch): array => ['id' => (int) $branch->id, 'name' => (string) $branch->name])->values()->all(),
                                'defaultBranchId' => app(CurrentContext::class)->soleBranchId() ?? app(CurrentContext::class)->branchId(),
                            ];
                        })
                        ->visible(fn (?Product $record): bool => $record !== null)
                        ->columnSpanFull(),
                    // Only meaningful — and only shown — once the landlord has
                    // switched VAT on for this tenant (Master Control → Invoice).
                    // Hidden entirely otherwise, and forced back to 0 on save even
                    // if a crafted request submits one (see CreateProduct/EditProduct).
                    TextInput::make('vat_rate')
                        ->label('VAT Rate')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100)
                        ->default(0)
                        ->suffix('%')
                        ->visible(fn (): bool => app(VatSettings::class)->enabled())
                        ->helperText('The tax rate charged on this product at checkout and on invoices, e.g. 18. Only shown when VAT is switched on for your shop.'),
                    TextInput::make('markup_percentage')
                        ->label('Markup Percentage')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100)
                        ->suffix('%')
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn (Get $get, Set $set, mixed $old) => static::recalculateSellingPrice($get, $set, oldMarkup: $old))
                        ->helperText(fn (): string => static::costCalculated()
                            ? 'Added to the Cost Price to give the Minimum Selling Price: the lowest this can be sold at the till, even with a discount authorization code. Left blank it counts as 0%: the Minimum Selling Price is then the Cost Price.'
                            : 'The default markup percentage applied to the cost price to calculate the selling price. Used as a reference when setting prices on GRNs.'),
                    View::make('filament.products.cost-breakdowns')
                        ->viewData(fn (?Product $record): array => [
                            'receipts' => $record ? app(CostBreakdown::class)->recentFor($record) : [],
                            'pools' => static::poolCosts($record),
                            'currency' => app(CurrentContext::class)->currencySymbol(),
                        ])
                        ->visible(fn (?Product $record): bool => $record !== null && app(CostTracking::class)->enabled() && static::costCalculated())
                        ->columnSpanFull(),
                ])
                // Full page width, not half: the lot table has eight columns
                // plus the deactivate/reactivate button, and squeezed into one
                // of the page's two default columns (see EditRecord::form())
                // those got crushed narrow enough that the status badge
                // ellipsised and the action button had no room to render.
                ->columns(2)
                ->columnSpanFull(),

            static::defaultPricesSection(),

            ProductOpeningStock::section(),

            Section::make('Replenishment & '.AiBrand::NAME)
                ->description(AiBrand::POWERED_BY.'. '.AiBrand::TAGLINE.' The reorder level also flags this product on the dashboard and Inventory report when branch stock falls to it.')
                ->schema([
                    TextInput::make('reorder_level')
                        ->label('Reorder level')
                        ->numeric()
                        ->minValue(0)
                        ->helperText('When stock at a branch falls to this level or below, the product is flagged as low stock and '.AiBrand::NAME.' always includes it in order recommendations — regardless of sales history.')
                        ->suffix(fn (Get $get): ?string => Quantity::unitLabel(UnitOfMeasure::find($get('base_unit_id')))),
                    TextInput::make('reorder_quantity')
                        ->label('Reorder quantity')
                        ->numeric()
                        ->minValue(0)
                        ->helperText('Optional — how much to order once it hits the reorder level. Leave blank and '.AiBrand::NAME.' calculates it from sales velocity and the supplier\'s lead time instead.')
                        ->suffix(fn (Get $get): ?string => Quantity::unitLabel(UnitOfMeasure::find($get('base_unit_id')))),
                ])
                ->columns(2),

            $imageDescriptionSection,
            ...($defaultProductAttributes === [] ? [$attributesSection] : []),
        ]);
    }

    /**
     * The lots the "Pricing & lots" table lists: active and parked ones (a parked
     * lot stays reachable to reactivate), earliest expiry first.
     *
     * @return EloquentCollection<int, StockBatch>
     */
    public static function pricingLots(Product $record): EloquentCollection
    {
        return $record->lots()
            ->whereHas('status', fn ($q) => $q->whereIn('code', [
                Status::BATCH_ACTIVE,
                Status::BATCH_INACTIVE,
            ]))
            ->with(['grn:id,grn_number', 'status'])
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expiry_date')
            ->orderBy('created_at')
            ->get();
    }

    /**
     * The lot table's boxes as form state, keyed l<lot id>. `off` is the Max.
     * Cashier Discount: the Selling Price less the Last Price (entered either way).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function lotRows(Product $record): array
    {
        $costs = app(CostTracking::class)->enabled();
        $rows = [];

        foreach (static::pricingLots($record) as $lot) {
            $rows['l'.$lot->id] = [
                'cost' => $costs ? $lot->batch_cost : null,
                'price' => $lot->sale_price,
                'limit' => $lot->discount_limit_price,
                'minimum' => $lot->min_sale_price,
                'off' => $lot->discount_limit_price !== null && $lot->sale_price !== null
                    ? round(max(0, (float) $lot->sale_price - (float) $lot->discount_limit_price), 2)
                    : '',
            ];
        }

        return $rows;
    }

    public static function canAddOpeningStock(): bool
    {
        return Perm::can('isms_grn', 'create') && Perm::can('isms_grn', 'confirm');
    }

    /**
     * Prefill the three tracking toggles from the chosen base unit's template
     * (see App\Models\Lookups\UnitOfMeasure::trackingDefaults()).
     *
     * PREFILL ONLY. This fires when the operator picks a base unit — or picks
     * a subcategory that carries one — and it fills the toggles in as a
     * starting point they are then free to change. It is deliberately hung off
     * afterStateUpdated rather than afterStateHydrated, so opening an existing
     * product never rewrites the tracking it was saved with; only actively
     * choosing a different unit re-prefills. Whatever is on the product when
     * it is saved is what stock, pricing, GRN and POS use — the unit's
     * template is never consulted again, so a product may freely contradict
     * it.
     *
     * A unit that cannot be resolved leaves the current values alone.
     */
    private static function applyUnitTrackingDefaults(int|string|null $unitId, Set $set): void
    {
        $defaults = UnitOfMeasure::trackingDefaultsFor($unitId);

        if ($defaults === null) {
            return;
        }

        // A workspace that offers only some tracking shapes starts the product
        // on the offered shape closest to what the unit suggests, and the
        // "Tracking" choice follows.
        $tracking = app(ProductTrackingSettings::class);

        if ($tracking->isFlexible() && ! $tracking->isUnrestricted()) {
            $profile = $tracking->nearestAllowed(
                (bool) ($defaults['is_batch_tracked'] ?? false),
                (bool) ($defaults['is_serial_tracked'] ?? false),
                (bool) ($defaults['is_expiry_tracked'] ?? false),
            );

            $set('tracking_profile', $profile);
            $defaults = ProductTrackingSettings::FIXED_FLAGS[$profile];
        }

        foreach ($defaults as $field => $value) {
            $set($field, $value);
        }
    }

    /**
     * Turns the form's "Tracking" choice (offered when the workspace allows
     * only some shapes) into the three tracking columns, and drops it from
     * the payload - it is not a column. Absent when the workspace shows the
     * toggles or no tracking control at all, in which case this changes nothing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyTrackingProfile(array $data): array
    {
        $profile = $data['tracking_profile'] ?? null;
        unset($data['tracking_profile']);

        if (is_string($profile) && isset(ProductTrackingSettings::FIXED_FLAGS[$profile])) {
            $data = array_merge($data, ProductTrackingSettings::FIXED_FLAGS[$profile]);
        }

        return $data;
    }

    /**
     * What the form saves for the three tracking columns while Master Control
     * locks every product to one shape. The form shows no control for them, so
     * nothing it submits is the operator's say: an edit leaves the product's own
     * values exactly as stored (the mode is an overlay, never written onto a
     * product — switch it back to Custom and each product is as it was set), and
     * a new product starts from the shape it will be tracked as now.
     *
     * Under Custom this changes nothing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyLockedTracking(array $data, bool $creating): array
    {
        $forced = app(ProductTrackingSettings::class)->forcedFlags();

        if ($forced === null) {
            return $data;
        }

        return $creating
            ? array_merge($data, $forced)
            : array_diff_key($data, $forced);
    }

    /**
     * The lots that carry a non-batch product's one price.
     *
     * Batch tracking is what decides whether "the product price" is even a
     * coherent idea. With it ON, every consignment keeps its own lot at its
     * own price, and asking for one price would mean silently repricing
     * consignments that were deliberately bought and priced apart — so this
     * returns nothing at all for such a product, and the form field never
     * appears. With it OFF, each branch holds a single unified pool
     * ({@see BatchService::upsertUnifiedFromGrn()}) whose lot
     * IS the price, and repricing it is exactly what an operator means by
     * "change the price of this product".
     *
     * Only ACTIVE lots: a parked or expired lot is already out of every
     * picker, price range and FEFO allocation, so repricing it would move a
     * number nothing reads.
     *
     * Deliberately left under the ambient BranchScope. Whatever set of lots
     * the operator can see in the "Pricing & lots" table on this same form is
     * the set the price edit writes to — one per accessible branch for a
     * unified-pool product, and every branch for a full admin, which is what
     * "the price of this product" means to someone who can see all of them.
     *
     * @return EloquentCollection<int, StockBatch>
     */
    public static function unifiedLots(?Product $record): EloquentCollection
    {
        if ($record === null || $record->is_batch_tracked) {
            return new EloquentCollection;
        }

        return $record->lots()->active()->orderByDesc('created_at')->get();
    }

    /**
     * Whether {@see unifiedLots()} would return anything — the existence check
     * on its own, so the form's ->visible() closure (re-evaluated on every
     * Livewire round trip) never hydrates a collection just to count it.
     *
     * A non-batch product with no lot yet has no price to edit: nothing has
     * ever been received, so the first GRN is what names the price. The
     * lots-table empty state below the field says exactly that.
     */
    public static function hasUnifiedLot(?Product $record): bool
    {
        return $record !== null
            && ! $record->is_batch_tracked
            && $record->lots()->active()->exists();
    }

    /** Whether this workspace calculates its costs (and so prices from them). */
    public static function costCalculated(): bool
    {
        return app(PriceSettings::class)->costCalculated();
    }

    /**
     * The prices a GRN line for this product starts from (calculated costs):
     * what the supplier charges, the Final Selling Price, and the most a cashier
     * may take off it. A confirmed GRN moves the first two on to what it was
     * received at; the Max. Discount is only ever changed here.
     */
    private static function defaultPricesSection(): Section
    {
        $money = fn (): string => app(CurrentContext::class)->currencySymbol();

        return Section::make('Default prices for GRN')
            ->description('What a new GRN line for this product starts from. A confirmed GRN replaces the Supplier Price and Final Selling Price with what it was received at; the Max. Discount stays as set here.')
            ->columnSpanFull()
            ->columns(2)
            ->visible(fn (): bool => static::costCalculated())
            ->schema([
                TextInput::make('default_supplier_price')
                    ->label('Default Supplier Price')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(9999999999.99)
                    ->prefix($money)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Get $get, Set $set, mixed $old) => static::recalculateSellingPrice($get, $set, oldSupplierPrice: $old))
                    ->visible(fn (): bool => app(CostTracking::class)->enabled())
                    ->helperText('What the supplier charges per unit, before any discount. With a Markup Percentage set, the Final Selling Price follows it.'),
                TextInput::make('default_selling_price')
                    ->label('Default Selling Price (Final Selling Price)')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(9999999999.99)
                    ->prefix($money)
                    ->live(onBlur: true)
                    ->helperText('What the customer is asked to pay. Filled in as Supplier Price + Markup Percentage while you have not typed over it.'),
                Select::make('max_discount_type')
                    ->label('Maximum Discount is')
                    ->options(['fixed' => 'A fixed amount', 'percentage' => 'A percentage'])
                    ->default('fixed')
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->live(),
                TextInput::make('max_discount')
                    ->label('Maximum Discount')
                    ->numeric()
                    ->minValue(0)
                    ->suffix(fn (Get $get): ?string => $get('max_discount_type') === 'percentage' ? '%' : null)
                    ->prefix(fn (Get $get): ?string => $get('max_discount_type') === 'percentage' ? null : $money())
                    ->live(onBlur: true)
                    // Blank is "none": a Final Selling Price always leaves the product with a discount (0 or more).
                    ->dehydrateStateUsing(fn (mixed $state, Get $get): mixed => filled($state) ? $state : (filled($get('default_selling_price')) ? 0 : null))
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        if (! is_numeric($value)) {
                            return;
                        }

                        if ($get('max_discount_type') === 'percentage' && (float) $value > 100) {
                            $fail('A percentage discount cannot be more than 100%.');
                        } elseif ($get('max_discount_type') !== 'percentage' && is_numeric($get('default_selling_price')) && (float) $value > (float) $get('default_selling_price') + 0.0001) {
                            $fail('A fixed discount cannot be more than the Final Selling Price.');
                        }
                    })
                    ->helperText('The most a cashier may take off the Final Selling Price on their own. Blank counts as 0 (no discount without approval).'),
                Placeholder::make('cashier_limit')
                    ->label('Cashier Discount Limit')
                    ->content(function (Get $get) use ($money): string {
                        $selling = $get('default_selling_price');
                        $limit = SupplierPricing::cashierLimit($selling, is_numeric($get('max_discount')) ? $get('max_discount') : 0, $get('max_discount_type'));

                        return $limit === null
                            ? 'Enter a Final Selling Price.'
                            : $money().' '.number_format($limit, 2).' - the lowest price a cashier may give without approval (Final Selling Price - Maximum Discount).';
                    })
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The same rule as a markup elsewhere: Supplier Price + Markup Percentage.
     * The Final Selling Price follows a change to either, unless it has been
     * typed over (it no longer equals what the previous values gave) - and
     * never without a markup, which would make the price up.
     */
    private static function recalculateSellingPrice(Get $get, Set $set, mixed $oldSupplierPrice = false, mixed $oldMarkup = false): void
    {
        $price = static fn (mixed $cost, mixed $markup): ?float => is_numeric($cost) && is_numeric($markup)
            ? round((float) $cost * (1 + (float) $markup / 100), 2) : null;

        $cost = $get('default_supplier_price');
        $markup = $get('markup_percentage');
        $selling = $get('default_selling_price');
        $next = $price($cost, $markup);

        $before = $price($oldSupplierPrice === false ? $cost : $oldSupplierPrice, $oldMarkup === false ? $markup : $oldMarkup);
        $untouched = ! is_numeric($selling) || ($before !== null && abs((float) $selling - $before) < 0.005);

        if ($next !== null && $untouched) {
            $set('default_selling_price', $next);
        }
    }

    /**
     * What a unified product's stock is worth per unit at each branch the
     * viewer can see. Empty for a batch-tracked product, whose lots each keep
     * their own cost.
     *
     * @return list<array{branch: string, cost: float|null}>
     */
    private static function poolCosts(?Product $record): array
    {
        if ($record === null || $record->is_batch_tracked) {
            return [];
        }

        $pools = [];

        foreach (app(CurrentContext::class)->branches() as $branch) {
            $costs = app(DiscountLimits::class)->poolCosts([(int) $record->id], (int) $branch->id);

            if ($costs !== []) {
                $pools[] = ['branch' => $branch->name, 'cost' => reset($costs)];
            }
        }

        return $pools;
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(null)
            ->emptyStateHeading('No products yet')
            ->emptyStateDescription('Products added at the till or in the catalog will appear here.')
            ->description(static::tableInfoBox('Every product in your catalog except Packaging & Add-ons, which has its own screen. Products added at the till or here appear in this list with their stock and latest price, numbered so you can see how many there are. The Filters panel above the table is open by default: type a Barcode (matching barcodes are suggested as you type, and the moment it is a product\'s exact barcode only that product is shown) or part of a Name, then narrow by department, category, supplier, unit, stock level, tracking, Active or deleted. Use Print filtered barcodes above the table to preview and print labels for every matching product. Use the Edit, Delete, Restore and tracking toggles on each card. Export the filtered list to Excel, CSV or PDF from the buttons above.'))

            ->columns([
                ViewColumn::make('product_card')
                    ->label('')
                    ->view('filament.tables.products.product-card')
                    ->extraAttributes([
                        'class' => 'p-0 align-top',
                    ]),
            ])

            ->filters(static::tableFilters())

            ->headerActions([])
            ->toolbarActions([])

            // Keep the existing branch-aware stock calculation.
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->withStockFor(null)
                ->with([
                    'baseUnit',
                    'mainCategory.department',
                    'subCategory',
                    // Sellable lots only, newest receipt first, so the card can
                    // show the latest lot's price — and, for batch-tracked
                    // products with more than one price on the shelf, the
                    // min–max range — without an N+1 query per row.
                    'lots' => static::sellableLots(),
                ])
            )

            ->headerActions([ListProducts::printFilteredBarcodesAction(), ...static::standardExportActions()])
            ->toolbarActions([])

            ->defaultSort('is_active', 'desc');
    }

    /**
     * The Products filters, in the order they read in the panel above the
     * table: the two search boxes first (barcode, then name), then what the
     * catalog is organised by, then stock, tracking and state.
     *
     * @return array<int, \Filament\Tables\Filters\BaseFilter>
     */
    public static function tableFilters(): array
    {
        return [
            // Suggests similar barcodes while typing, collapses to the one
            // product when the whole barcode is in the box.
            TableFilters::barcode(),
            TableFilters::text('name', 'Name', 'name', 'Part of the product name'),

            SelectFilter::make('department')
                ->label('Department')
                ->options(fn (): array => Department::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    filled($data['value'] ?? null),
                    fn (Builder $q) => $q->where(fn (Builder $any) => $any
                        ->where('products.department_id', $data['value'])
                        ->orWhereHas('mainCategory', fn (Builder $main) => $main->where('department_id', $data['value']))),
                )),

            SelectFilter::make('main_category_id')
                ->label('Main Category')
                ->relationship(
                    'mainCategory',
                    'name',
                    fn ($query) => $query->where('is_system', false)
                )
                ->searchable(),

            SelectFilter::make('sub_category_id')
                ->label('Subcategory')
                ->relationship(
                    'subCategory',
                    'name',
                    fn ($query) => $query->whereHas('mainCategory', fn ($mainCategory) => $mainCategory->where('is_system', false))
                )
                ->searchable(),

            SelectFilter::make('supplier_id')
                ->label('Supplier')
                ->relationship('supplier', 'name', fn ($query) => $query->whereNull('deleted_at'))
                ->searchable()
                ->preload()
                ->visible(fn (): bool => Perm::can('isms_suppliers', 'access')),

            SelectFilter::make('base_unit_id')
                ->label('Unit')
                ->relationship('baseUnit', 'name')
                ->searchable(),

            SelectFilter::make('stock_level')
                ->label('Stock')
                ->options([
                    'in_stock' => 'In stock',
                    'low' => 'Low - at or below the reorder level',
                    'out' => 'Out of stock',
                ])
                ->query(fn (Builder $query, array $data): Builder => static::applyStockLevel($query, $data['value'] ?? null)),

            // A workspace whose tracking is locked in Master Control has every
            // product on one shape, so there is nothing to tell apart.
            SelectFilter::make('tracking')
                ->label('Tracking')
                ->options([
                    'batch' => 'Batch tracked',
                    'serial' => 'Serial tracked',
                    'expiry' => 'Expiry tracked',
                    'none' => 'Not tracked',
                ])
                ->query(fn (Builder $query, array $data): Builder => static::applyTracking($query, $data['value'] ?? null))
                ->visible(fn (): bool => app(ProductTrackingSettings::class)->forcedFlags() === null),

            TernaryFilter::make('is_active')
                ->label('Active'),
            TrashedFilter::make(),
        ];
    }

    /**
     * Stock is what the branches the user can see hold in total, the same sum
     * the card shows - branch scoping included, because BranchStock carries it.
     */
    public static function applyStockLevel(Builder $query, mixed $level): Builder
    {
        if (blank($level)) {
            return $query;
        }

        $total = BranchStock::query()
            ->selectRaw('coalesce(sum(quantity), 0)')
            ->whereColumn('branch_stock.product_id', $query->qualifyColumn('id'));

        return match ($level) {
            'in_stock' => $query->where($total, '>', 0),
            'out' => $query->where($total, '<=', 0),
            'low' => $query
                ->where($query->qualifyColumn('reorder_level'), '>', 0)
                ->where($total, '<=', new \Illuminate\Database\Query\Expression($query->qualifyColumn('reorder_level'))),
            default => $query,
        };
    }

    /** Batch, serial and expiry as products are READ (a locked mode overlays the stored flags). */
    public static function applyTracking(Builder $query, mixed $kind): Builder
    {
        if (blank($kind)) {
            return $query;
        }

        $tracking = app(ProductTrackingSettings::class);
        $flag = fn (string $name): string => $tracking->sqlFlag($query->qualifyColumn($name), $name);

        return match ($kind) {
            'batch' => $query->whereRaw($flag('is_batch_tracked').' = 1'),
            'serial' => $query->whereRaw($flag('is_serial_tracked').' = 1'),
            'expiry' => $query->whereRaw($flag('is_expiry_tracked').' = 1'),
            'none' => $query->whereRaw($flag('is_batch_tracked').' = 0'),
            default => $query,
        };
    }
    /**
     * The lots a product's price is read from: sellable ones only (mirrors
     * BatchService::sellableFor's filters), newest receipt first, so the first
     * is the latest lot's price.
     *
     * One definition for two readers: the Products list eager-loads with it to
     * draw each card's price, and the label print reads a product's price
     * through it too - which is why the price on a printed label is always the
     * price on the card it was printed from.
     */
    public static function sellableLots(): Closure
    {
        return fn ($query) => $query
            ->active()
            ->where('available_quantity', '>', 0)
            ->whereNotNull('sale_price')
            ->orderByDesc('created_at');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }

    public static function getRelations(): array
    {
        return [
        ];
    }

    /**
     * Every page (list, create, edit, view) is built from this query, so
     * excluding packaging products here — not just from the table — also
     * 404s a direct link to a packaging product's edit page instead of
     * silently rendering it through the wrong (image/barcode-bearing) form.
     */
    public static function getEloquentQuery(): Builder
    {
        $packaging = MainCategory::packaging();

        return parent::getEloquentQuery()->when(
            $packaging,
            fn (Builder $query) => $query->where('main_category_id', '!=', $packaging->id),
        );
    }

    public static function generateSku(?SubCategory $sub, ?MainCategory $main): string
    {
        return app(CategorySkuService::class)->next($sub, $main);
    }

    /**
     * The barcode a new product with this category (and supplier) would get if
     * saved blank, as CreateProduct issues it: the next code in the category's
     * series, else its SKU. Null until a main category is picked. Only a
     * preview - another product may take it first, and the save issues afresh.
     */
    public static function suggestedBarcode(Get $get): ?string
    {
        $id = fn (string $field): ?int => filled($get($field)) ? (int) $get($field) : null;

        if (($mainId = $id('main_category_id')) === null) {
            return null;
        }

        $suggested = app(InHouseBarcodes::class)->suggest($mainId, $id('sub_category_id'), $id('supplier_id'));

        if ($suggested !== null) {
            return $suggested;
        }

        $sub = ($subId = $id('sub_category_id')) !== null ? SubCategory::with('mainCategory')->find($subId) : null;

        return app(ProductBarcodes::class)->autoFor(app(CategorySkuService::class)->preview($sub, MainCategory::find($mainId)));
    }

    /**
     * The Barcode box's "Free codes" button: a window listing a series' slots -
     * each one supplier's run of codes, like VGW920-923 for AL ARABIC - with
     * the codes still free in and after them, and where a new slot would start
     * (see BarcodeSlots). Clicking a code puts it in the box.
     */
    public static function freeCodesAction(): Action
    {
        return Action::make('freeCodes')
            ->label('Free codes')
            ->icon(Heroicon::OutlinedMagnifyingGlass)
            ->button()
            ->color('gray')
            ->modalHeading('Free codes')
            ->modalDescription('Each slot is one supplier\'s run of codes in a series. Its free codes are the unused ones inside it and after it, up to the next code in use. Click a code to put it in the Barcode box.')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->fillForm(fn (Get $get): array => static::freeCodesSearch($get))
            ->schema([
                TextInput::make('search')
                    ->label('Search')
                    ->placeholder(fn (): string => Perm::can('isms_suppliers', 'access')
                        ? 'A series (VGW), the start of a code (VGW93) or a supplier\'s name'
                        : 'A series (VGW) or the start of a code (VGW93)')
                    ->live(debounce: 500)
                    // Enter would submit the window before a code is picked.
                    ->extraInputAttributes(['x-on:keydown.enter.prevent' => '']),
                Hidden::make('product_supplier_id'),
                Toggle::make('mine')
                    ->label(fn (Get $get): string => 'Only '.(Supplier::withTrashed()->find($get('product_supplier_id'))->name ?? 'this product\'s supplier').'\'s slots')
                    ->live()
                    ->visible(fn (Get $get): bool => filled($get('product_supplier_id'))),
                Toggle::make('room')
                    ->label('Only slots with free codes')
                    ->live(),
                BarcodeSlotPicker::make('code')
                    ->required()
                    ->validationMessages(['required' => 'Click one of the free codes.'])
                    // Someone may have taken it since the window listed it.
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (! app(BarcodeSlots::class)->isFree((string) $value)) {
                            $fail("{$value} has just been taken - pick another.");
                        }
                    }),
            ])
            ->action(fn (array $data, Set $set): mixed => $set('barcode', $data['code']));
    }

    /**
     * Where the "Free codes" window opens: on the code typed so far when it is
     * one of the shop's own, else on the series this product would continue
     * (as its suggested barcode does) - narrowed to the product's supplier's
     * slots when that supplier has any there.
     *
     * @return array{search: string, product_supplier_id: ?int, mine: bool, room: bool}
     */
    private static function freeCodesSearch(Get $get): array
    {
        $id = fn (string $field): ?int => filled($get($field)) ? (int) $get($field) : null;
        $supplierId = Perm::can('isms_suppliers', 'access') ? $id('supplier_id') : null;
        $typed = ProductBarcodes::normalize($get('barcode'));
        $prefix = InHouseBarcodes::parse($typed)['prefix']
            ?? app(InHouseBarcodes::class)->prefixFor($id('main_category_id'), $id('sub_category_id'), $supplierId);
        $slots = $prefix === null ? [] : (app(BarcodeSlots::class)->slots($prefix)['slots'] ?? []);

        return [
            'search' => InHouseBarcodes::parse($typed) !== null ? (string) $typed : ($prefix ?? ''),
            'product_supplier_id' => $supplierId,
            'mine' => $supplierId !== null && in_array($supplierId, array_column($slots, 'supplier_id'), true),
            'room' => true,
        ];
    }

    /**
     * The barcode field's uniqueness rule: refuse a code a LIVE product
     * already carries, naming that product. Returned by a closure at the call
     * site because handing ->rule() a bare Closure makes Filament evaluate it
     * as one of its own injected closures instead of passing it to Laravel.
     */
    public static function barcodeRule(?Product $record): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            $code = ProductBarcodes::normalize($value);

            if ($code === null) {
                return;
            }

            $barcodes = app(ProductBarcodes::class);
            $holder = $barcodes->holder($code, $record?->getKey());

            if ($holder !== null) {
                $fail($barcodes->conflictMessage($holder, $code));
            }
        };
    }

    // ─────────────────────────────────────────────────────────────────────
    // Product image
    //
    // The form's two image controls (`image_upload`, `remove_image`) are not
    // the `image_url` column, so exactly one place turns them into it — shared
    // by create and edit so the two can never disagree about what "no upload"
    // means.
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Resolves the image controls into the `image_url` column.
     *
     * Absence is not emptiness: with nothing uploaded and nothing removed the
     * key is dropped from the payload entirely, so a save that never touched
     * the image cannot blank it. That failure — editing a product for an
     * unrelated reason and silently losing its photo — is the one this form has
     * hit before, and dropping the key makes it structurally impossible rather
     * than a behaviour some other setting has to keep switched on.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyImageInput(array $data, ?Product $record = null): array
    {
        $upload = $data['image_upload'] ?? null;
        $remove = (bool) ($data['remove_image'] ?? false);

        unset($data['image_upload'], $data['remove_image']);

        // An upload outranks the remove toggle: someone who picked a new file
        // after ticking "remove" plainly wants the new file, not a blank.
        $path = static::storeUploadedImage($upload);

        if ($path !== null) {
            $data['image_url'] = $path;

            return $data;
        }

        if ($remove) {
            $data['image_url'] = null;

            return $data;
        }

        unset($data['image_url']);

        return $data;
    }

    /**
     * Moves a just-uploaded image onto the platform bucket and returns the path
     * to persist, or null when nothing was uploaded.
     *
     * A failed write must never block the product itself from being saved — the
     * real reason (quota, credentials, misconfigured storage) is surfaced as a
     * notification and only the file is dropped.
     */
    public static function storeUploadedImage(mixed $upload): ?string
    {
        if (is_array($upload)) {
            $upload = reset($upload);
        }

        if (! $upload instanceof TemporaryUploadedFile) {
            return null;
        }

        try {
            $path = app(TenantStorage::class)->putFile('products', $upload);

            if (! is_string($path) || $path === '') {
                throw new RuntimeException('The storage layer did not return a file path.');
            }

            return $path;
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('Product image could not be saved')
                ->body('The product was still saved without the image. '.$e->getMessage())
                ->danger()
                ->send();

            return null;
        }
    }

    /**
     * Drops a file the product no longer references.
     *
     * Called only AFTER the row committing the new value has been written — an
     * image deleted before a save that then fails would be gone with the record
     * still pointing at it.
     */
    public static function deleteStoredImage(?string $path): void
    {
        if (blank($path)) {
            return;
        }

        try {
            app(TenantStorage::class)->delete($path);
        } catch (\Throwable $e) {
            // An orphaned file costs quota; a failed delete must not cost the
            // operator their save.
            report($e);
        }
    }
}
