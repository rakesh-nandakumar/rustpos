<?php

namespace App\Models\Sales;

use App\Models\Catalog\Product;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Lookups\UnitOfMeasure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuotationItem extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'is_unlisted' => 'boolean',
            'quantity' => 'decimal:4', 'reference_price' => 'decimal:2', 'unit_price' => 'decimal:2',
            'vat_rate' => 'decimal:2', 'vat_amount' => 'decimal:2', 'line_total' => 'decimal:2',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** An unlisted line's own unit (a catalogue line uses its product's base unit). */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function discountPercentage(): float
    {
        return (float) $this->reference_price > 0
            ? round(max(0, (float) $this->reference_price - (float) $this->unit_price) / (float) $this->reference_price * 100, 14)
            : 0;
    }
}
