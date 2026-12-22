<?php

namespace App\Models\Sales;

use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Promotions\Deal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'invoice_id', 'product_id', 'unit_id', 'is_unlisted', 'unlisted_item_code_id', 'main_category_id', 'sub_category_id',
        'stock_batch_id', 'product_serial_id', 'product_bundle_id', 'bundle_group_key',
        'deal_id', 'deal_name', 'deal_discount_amount', 'loyalty_points',
        'product_name', 'product_sku', 'product_barcode',
        'quantity', 'unit_price', 'vat_rate', 'vat_amount', 'line_total',
        'gross_total', 'discount_type', 'discount_value', 'discount_amount',
        'cogs_total', 'original_net_sales',
        // The gift voucher this line sold (VoucherService::issueGift()).
        'voucher_id',
    ];

    protected function casts(): array
    {
        return [
            'cogs_total' => 'decimal:6',
            'original_net_sales' => 'decimal:6',
            'is_unlisted' => 'boolean',
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'gross_total' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'deal_discount_amount' => 'decimal:2',
            'loyalty_points' => 'decimal:4',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id')->withTrashed();
    }

    public function stockBatch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductSerial::class, 'product_serial_id');
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(ProductBundle::class, 'product_bundle_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class, 'deal_id');
    }
}
