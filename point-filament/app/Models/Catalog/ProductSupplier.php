<?php

namespace App\Models\Catalog;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Purchasing\Supplier;
use App\Services\CostTracking;
use App\Services\SupplierPricing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The prices of a product from its one supplier (products.supplier_id; one
 * row per product, and its supplier_id is always the product's): what the supplier charges before
 * discounts (supplier_price), what we sell it for when it comes from them
 * (sale_price), and the most a cashier may take off that price on their own
 * (max_discount) and whether that maximum is a fixed amount or a percentage
 * (max_discount_type). Pre-fills a GRN line from that supplier and nothing else.
 * See {@see SupplierPricing}.
 */
class ProductSupplier extends Model
{
    use Auditable, BelongsToTenant;

    protected $fillable = [
        'product_id', 'supplier_id', 'supplier_price', 'sale_price', 'max_discount',
        'max_discount_type',
        'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'supplier_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'max_discount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $row) => app(CostTracking::class)->guard($row, ['supplier_price']));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }
}
