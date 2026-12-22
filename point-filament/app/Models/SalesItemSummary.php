<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesItemSummary extends Model
{
    protected $table = 'sales_item_summary_view';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'id',
        'product_name',
        'product_sku',
        'product_barcode',
        'total_quantity',
        'total_sales',
        'total_discount',
        'total_vat',
        'net_total',
    ];

    protected $casts = [
        'total_quantity' => 'float',
        'total_sales' => 'float',
        'total_discount' => 'float',
        'total_vat' => 'float',
        'net_total' => 'float',
    ];

    public function categoryAttribute()
    {
        // For now, return placeholder since we can't easily join without tenant context
        return '—';
    }
}
