<?php

namespace App\Models\Catalog;

use App\Models\BranchStock;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasStoredImage;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\Scopes\BranchScope;
use App\Services\ProductBarcodes;
use App\Services\CostTracking;
use App\Services\ProductTrackingSettings;
use App\Services\SupplierPricing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use Auditable, BelongsToTenant, HasStoredImage, SoftDeletes;

    /** The product master's default prices; a GRN line starts from them. */
    public const DEFAULT_PRICE_FIELDS = ['default_supplier_price', 'default_selling_price', 'max_discount', 'max_discount_type'];

    /**
     * Whether saving default prices may start the supplier's price row. Off
     * for a GRN, which only keeps an existing row in step.
     */
    public bool $createsSupplierPrices = true;

    protected $fillable = [
        'uuid', 'name', 'description', 'sku', 'barcode', 'image_url',
        'vat_rate', 'markup_percentage',
        'default_supplier_price', 'default_selling_price', 'label_price', 'max_discount', 'max_discount_type',
        'department_id', 'main_category_id', 'sub_category_id', 'supplier_id', 'is_active', 'is_batch_tracked', 'is_serial_tracked',
        'is_expiry_tracked', 'base_unit_id', 'reorder_level', 'reorder_quantity',
    ];

    protected function casts(): array
    {
        return [
            'vat_rate' => 'decimal:2',
            'markup_percentage' => 'decimal:2',
            'default_supplier_price' => 'decimal:2',
            'default_selling_price' => 'decimal:2',
            'label_price' => 'decimal:2',
            'max_discount' => 'decimal:2',
            'is_active' => 'boolean',
            'is_batch_tracked' => 'boolean',
            'is_serial_tracked' => 'boolean',
            'is_expiry_tracked' => 'boolean',
            'reorder_level' => 'decimal:4',
            'reorder_quantity' => 'decimal:4',
        ];
    }

    /**
     * How the workspace tracks this product, as everything reads it: batch,
     * serial and expiry are Master Control's to decide. A locked mode (Master
     * Control → Inventory) is laid over whatever the product itself holds, so
     * every reader of `$product->is_batch_tracked` — the till, GRNs, stock
     * checks — sees one consistent shape. Under `Custom` the product's own
     * value stands.
     *
     * Only the reading is overlaid. The column keeps what was saved on the
     * product, so changing the mode back restores each product exactly as it was
     * set; {@see ownTracking()} reads it.
     */
    protected function isBatchTracked(): Attribute
    {
        return Attribute::get($this->trackingReader('is_batch_tracked'));
    }

    protected function isSerialTracked(): Attribute
    {
        return Attribute::get($this->trackingReader('is_serial_tracked'));
    }

    protected function isExpiryTracked(): Attribute
    {
        return Attribute::get($this->trackingReader('is_expiry_tracked'));
    }

    /**
     * Not typed as an Attribute on purpose: Eloquent treats every method that
     * returns one as an attribute of its own and calls it without arguments.
     *
     * @param  'is_batch_tracked'|'is_serial_tracked'|'is_expiry_tracked'  $flag
     * @return \Closure(mixed): ?bool
     */
    private function trackingReader(string $flag): \Closure
    {
        return function (mixed $stored) use ($flag): ?bool {
            $forced = app(ProductTrackingSettings::class)->forcedFlags();

            if ($forced !== null) {
                return $forced[$flag];
            }

            // A column that was not selected stays unknown (null), as the plain
            // boolean cast always left it.
            return $stored === null ? null : (bool) $stored;
        };
    }

    /**
     * What this product itself is set to, whatever Master Control's mode says —
     * the stored columns. The product form, the product list's own switches and
     * the save hook work from these; everything else reads the attributes.
     *
     * @param  'is_batch_tracked'|'is_serial_tracked'|'is_expiry_tracked'  $flag
     */
    public function ownTracking(string $flag): bool
    {
        return (bool) ($this->attributes[$flag] ?? false);
    }

    // image_url stays the raw storage path; $product->image_display_url is the
    // browser-loadable URL. See HasStoredImage — the previous accessor here
    // turned every path into an app-origin URL ("/tenants/2/products/x.png"),
    // which only ever resolved for local storage and 404s on S3/R2.

    /**
     * Add a `stock` aggregate from branch_stock. Pass a branch id to scope the
     * total to a single branch; pass null for the "All branches" total.
     *
     * A given $branchId is always an explicit, caller-validated business
     * parameter (e.g. a form's own branch picker) that may legitimately
     * differ from the acting user's ambient session branch, so it bypasses
     * BranchStock's own BranchScope rather than risk AND-ing two conflicting
     * branch filters together. A null $branchId (the "All branches" total)
     * does NOT bypass — it deliberately inherits BranchScope so a
     * branch-restricted user's aggregate total only reflects branches they
     * can access, not every branch in the tenant.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeWithStockFor(Builder $query, ?int $branchId): void
    {
        $query->withSum(
            ['branchStock as stock' => function ($q) use ($branchId) {
                if ($branchId !== null) {
                    $q->withoutGlobalScope(BranchScope::class)->where('branch_id', $branchId);
                }
            }],
            'quantity'
        );
    }

    protected static function booted(): void
    {
        static::creating(function (self $p): void {
            if (! $p->uuid) {
                $p->uuid = (string) Str::ulid();
            }
        });

        // A serial number is a fact about one item inside a lot, so it cannot
        // exist without batch tracking -- the product form disables the
        // toggle when batch is off, and BarcodeLabelService/GrnService only
        // ever ask for a serial when both are set. Kept true regardless of
        // write path, the same rule UnitOfMeasure::$default_is_serial_tracked
        // follows for the template this defaults from.
        static::saving(function (self $p): void {
            $p->normalizeDefaultPricing();

            // Whatever way a barcode arrives (the form, a scanner, an import),
            // it is stored trimmed - and a deleted product that still holds it
            // lets go, so the unique index never blocks a live product over a
            // product nobody can see. See ProductBarcodes.
            if (! $p->exists || $p->isDirty('barcode')) {
                $p->barcode = ProductBarcodes::normalize($p->barcode);

                if ($p->barcode !== null) {
                    // The product's own tenant (a new one gets the current tenant
                    // only later, on creating): a code is unique within a tenant,
                    // and nothing outside it may be touched.
                    app(ProductBarcodes::class)->releaseFromDeleted(
                        $p->barcode,
                        $p->exists ? $p->getKey() : null,
                        $p->tenant_id ? (int) $p->tenant_id : null,
                    );
                }
            }

            // The product's own values, not the attributes: under a locked mode
            // those read as Master Control's shape (see isBatchTracked()).
            if (! $p->ownTracking('is_batch_tracked')) {
                $p->is_serial_tracked = false;
            }

            // Master Control → Inventory may lock this tenant to one fixed
            // tracking shape (e.g. a pharmacy: always batch + expiry, never
            // serial). That is an overlay on reading, not something saved onto
            // the product: what the product holds is stored as it was set, so
            // moving the tenant back to Custom finds every product as it was.
            //
            // Under Custom, though, the landlord may have ticked only some
            // shapes. A write that names another one (an import, a seeder, a
            // crafted payload) lands on the closest shape that IS offered. Only
            // when the tracking is being set or changed: a product that already
            // has a no-longer-offered shape is not re-shaped by an edit of its
            // name.
            $tracking = app(ProductTrackingSettings::class);

            if ($tracking->forcedFlags() === null
                && (! $p->exists || $p->isDirty(['is_batch_tracked', 'is_serial_tracked', 'is_expiry_tracked']))) {
                $batch = $p->ownTracking('is_batch_tracked');
                $serial = $batch && $p->ownTracking('is_serial_tracked');
                $expiry = $batch && $p->ownTracking('is_expiry_tracked');

                if (! $tracking->allows($batch, $serial, $expiry)) {
                    $flags = ProductTrackingSettings::FIXED_FLAGS[$tracking->nearestAllowed($batch, $serial, $expiry)];
                    $p->is_batch_tracked = $flags['is_batch_tracked'];
                    $p->is_serial_tracked = $flags['is_serial_tracked'];
                    $p->is_expiry_tracked = $flags['is_expiry_tracked'];
                }
            }
        });

        // A product whose barcode was taken over while it was deleted comes
        // back with its SKU as its barcode - what a new product gets when its
        // category has no code series (InHouseBarcodes) - rather than with
        // none, or with a code a live product now owns.
        static::restoring(function (self $p): void {
            // The stored value, not this instance's: the barcode may have been
            // released since the model was loaded.
            $stored = static::onlyTrashed()->whereKey($p->getKey())->value('barcode');

            if (ProductBarcodes::normalize($stored) === null) {
                $p->barcode = app(ProductBarcodes::class)->autoFor($p->sku, $p->tenant_id ? (int) $p->tenant_id : null);
            }
        });

        // The supplier prices are the product's, from its one supplier: they go
        // with it to a new supplier, and with none they go.
        static::updated(function (self $p): void {
            if (! $p->wasChanged('supplier_id')) {
                return;
            }

            $prices = ProductSupplier::withoutGlobalScopes()->where('product_id', $p->id);
            $p->supplier_id ? $prices->update(['supplier_id' => $p->supplier_id]) : $prices->delete();
        });

        // The default prices on the product are the supplier's prices too (the
        // till takes the Max. Cashier Discount from them): saved with the product,
        // they are written to its supplier's row. Saving anything else leaves
        // that row alone.
        static::saved(function (self $p): void {
            if (! $p->supplier_id || (! $p->createsSupplierPrices && ! $p->supplierPrice()->exists())) {
                return;
            }

            $priced = $p->wasChanged(self::DEFAULT_PRICE_FIELDS);
            $moved = $p->wasChanged('supplier_id') && $p->hasDefaultPricing();

            if ($p->wasRecentlyCreated ? $p->hasDefaultPricing() : ($priced || $moved)) {
                app(SupplierPricing::class)->mirrorDefaults($p);
            }
        });
    }

    /**
     * Keeps the default prices coherent whatever the write path: the discount
     * has a known type, and a Supplier Price is never set while purchase costs
     * are hidden. A Max. Discount left blank means it was never configured
     * (a GRN set the prices); the product form saves 0 for "none".
     */
    public function normalizeDefaultPricing(): void
    {
        app(CostTracking::class)->guard($this, ['default_supplier_price']);

        if (! in_array($this->max_discount_type, ['fixed', 'percentage'], true)) {
            $this->max_discount_type = 'fixed';
        }
    }

    /** Whether any default price is set. */
    public function hasDefaultPricing(): bool
    {
        return $this->default_supplier_price !== null || $this->default_selling_price !== null || $this->max_discount !== null;
    }

    /**
     * The one supplier this product is bought from, if any. The same goods
     * from another supplier are another product.
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function mainCategory(): BelongsTo
    {
        return $this->belongsTo(MainCategory::class)->withTrashed();
    }

    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class)->withTrashed();
    }

    public function branchStock(): HasMany
    {
        return $this->hasMany(BranchStock::class);
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'base_unit_id')->withTrashed();
    }

    public function department()
    {
        return $this->belongsTo(\App\Models\Department::class)->withTrashed();
    }

    /**
     * Add an `available_serials_count` aggregate: how many serials are on
     * file, available for sale, at (optionally) one branch.
     *
     * Follows the same BranchScope convention as {@see scopeWithStockFor()}:
     * a caller-supplied $branchId is an explicit, validated business
     * parameter and bypasses BranchScope with an explicit filter; null
     * inherits BranchScope so a branch-restricted user sees only serials
     * they can access.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeWithAvailableSerialCount(Builder $query, ?int $branchId): void
    {
        $query->withCount(['serials as available_serials_count' => function ($q) use ($branchId) {
            $q->available();

            if ($branchId !== null) {
                $q->withoutGlobalScope(BranchScope::class)->where('branch_id', $branchId);
            }
        }]);
    }

    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }

    /**
     * What its supplier charges for it, its Selling Price and the max. cashier
     * discount: one row, for the product's supplier (App\Services\SupplierPricing).
     */
    public function supplierPrice(): HasOne
    {
        return $this->hasOne(ProductSupplier::class);
    }

    public function lots(): HasMany
    {
        return $this->hasMany(StockBatch::class, 'product_id');
    }

    public function serials(): HasMany
    {
        return $this->hasMany(ProductSerial::class);
    }

    public function grnItems(): HasMany
    {
        return $this->hasMany(\App\Models\Inventory\GrnItem::class);
    }

    /**
     * Whether this product currently has any available serials on file —
     * the data-driven replacement for "is this product serial-tracked".
     * Null branch inherits BranchScope; a given branch is explicit.
     */
    public function hasAvailableSerials(?int $branchId = null): bool
    {
        return ProductSerial::query()
            ->where('product_id', $this->id)
            ->available()
            ->when($branchId !== null, fn (Builder $q) => $q
                ->withoutGlobalScope(BranchScope::class)
                ->where('branch_id', $branchId))
            ->exists();
    }

    public function attributes(): HasMany
    {
        return $this->hasMany(ProductAttribute::class)->orderBy('sort_order');
    }
}
