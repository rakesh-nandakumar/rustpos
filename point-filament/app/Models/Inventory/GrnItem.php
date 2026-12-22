<?php

namespace App\Models\Inventory;

use App\Models\Catalog\Product;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasDefaultUnitFromProduct;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CostTracking;
use App\Support\SerialInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GrnItem extends Model
{
    use BelongsToTenant, HasDefaultUnitFromProduct;

    protected $fillable = [
        'grn_id', 'product_id', 'unit_id',
        'expiry_date', 'manufacture_date', 'batch_cost', 'stock_batch_id',
        'serial_numbers',
        'quantity', 'unit_cost', 'sale_price',
        'free_quantity', 'discounts', 'gross_total', 'free_discount_total',
        'line_discount_total', 'bill_discount_total', 'expense_total', 'net_total', 'effective_unit_cost',
        'cost_override', 'calculated_unit_cost', 'cost_total',
        'markup_percentage', 'min_sale_price', 'min_sale_price_entered', 'discount_limit_price',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_cost' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'batch_cost' => 'decimal:2',
            'expiry_date' => 'date',
            'manufacture_date' => 'date',
            'serial_numbers' => 'array',
            'free_quantity' => 'decimal:4',
            'discounts' => 'array',
            'gross_total' => 'decimal:2',
            'free_discount_total' => 'decimal:2',
            'line_discount_total' => 'decimal:2',
            'bill_discount_total' => 'decimal:2',
            'expense_total' => 'decimal:2',
            'net_total' => 'decimal:2',
            'effective_unit_cost' => 'decimal:6',
            'cost_override' => 'decimal:6',
            'calculated_unit_cost' => 'decimal:6',
            'cost_total' => 'decimal:6',
            'markup_percentage' => 'decimal:2',
            'min_sale_price' => 'decimal:2',
            'min_sale_price_entered' => 'boolean',
            'discount_limit_price' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $item) => app(CostTracking::class)->guard($item, ['unit_cost', 'batch_cost', 'cost_override']));
    }

    public function grn(): BelongsTo
    {
        return $this->belongsTo(Grn::class);
    }

    /**
     * The GRN form submits serials as comma-separated text; the 'array' cast
     * would otherwise json_encode that as a single string and every
     * array-shaped read (count/foreach/implode) would break. Normalize to a
     * real array before the value reaches the column.
     */
    public function setSerialNumbersAttribute(mixed $value): void
    {
        $numbers = SerialInput::numbers($value);

        $this->attributes['serial_numbers'] = $numbers === [] ? null : json_encode($numbers);
    }

    /** What is paid for: everything received less the free units in it. */
    public function paidQuantity(): float
    {
        return round((float) $this->quantity - (float) $this->free_quantity, 4);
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

    public function serials(): HasMany
    {
        return $this->hasMany(ProductSerial::class, 'stock_batch_id', 'stock_batch_id');
    }
}
