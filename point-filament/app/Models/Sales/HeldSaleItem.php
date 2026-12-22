<?php

namespace App\Models\Sales;

use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\UnitOfMeasure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HeldSaleItem extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'held_sale_id', 'product_id', 'product_bundle_id', 'is_unlisted', 'unlisted_item_code_id', 'main_category_id', 'sub_category_id', 'unit_id', 'product_name',
        'quantity', 'unit_price', 'price_override', 'vat_rate', 'discount_type', 'discount_value',
        'stock_batch_id', 'selected_serial_ids',
    ];

    protected function casts(): array
    {
        return [
            'is_unlisted' => 'boolean',
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'price_override' => 'boolean',
            'vat_rate' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'selected_serial_ids' => 'array',
        ];
    }

    public function heldSale(): BelongsTo
    {
        return $this->belongsTo(HeldSale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(ProductBundle::class, 'product_bundle_id');
    }

    public function stockBatch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id')->withTrashed();
    }
}
