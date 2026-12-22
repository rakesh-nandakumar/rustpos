<?php

namespace App\Models\Inventory;

use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventorySnapshot extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'snapshot_date',
        'product_id',
        'branch_id',
        'stock_quantity',
        'stock_value',
        'stock_cost_value',
        'reorder_level',
        'sale_price_min',
        'sale_price_max',
    ];

    protected $casts = [
        'snapshot_date' => 'date',
        // Stock can be fractional (kg, litres), so don't cast to integer.
        'stock_quantity' => 'decimal:4',
        'stock_value' => 'decimal:2',
        'stock_cost_value' => 'decimal:2',
        'reorder_level' => 'decimal:4',
        'sale_price_min' => 'decimal:2',
        'sale_price_max' => 'decimal:2',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
