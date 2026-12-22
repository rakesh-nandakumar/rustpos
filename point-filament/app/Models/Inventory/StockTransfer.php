<?php

namespace App\Models\Inventory;

use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\DualBranchScoped;
use App\Models\Concerns\HasDefaultUnitFromProduct;
use App\Models\Lookups\StockTransferReason;
use App\Models\Lookups\UnitOfMeasure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockTransfer extends Model
{
    use Auditable, BelongsToTenant, DualBranchScoped, HasDefaultUnitFromProduct, SoftDeletes;

    protected $fillable = [
        'transfer_type', 'direction', 'from_branch_id', 'to_branch_id', 'to_external_name', 'from_external_name',
        'product_id', 'unit_id', 'stock_batch_id', 'destination_stock_batch_id', 'serial_ids',
        'reason_id', 'quantity', 'note',
        'received_at', 'received_by',
    ];

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id')->withTrashed();
    }

    public function getSourceNameAttribute(): string
    {
        if ($this->isInternal() || $this->isOutward()) {
            return $this->fromBranch?->name ?? '-';
        }

        return $this->from_external_name ?? '-';
    }

    protected static function booted(): void
    {
        static::saving(function (self $transfer) {
            if ($transfer->isExternal() && $transfer->isInward()) {
                $transfer->from_branch_id = null;
            }
        });
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id')->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id')->withTrashed();
    }

    public function reason(): BelongsTo
    {
        return $this->belongsTo(StockTransferReason::class, 'reason_id');
    }

    public function stockBatch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }

    public function isInternal(): bool
    {
        return $this->transfer_type === 'internal';
    }

    public function isExternal(): bool
    {
        return $this->transfer_type === 'external';
    }

    public function isOutward(): bool
    {
        return $this->direction === 'outward';
    }

    public function isInward(): bool
    {
        return $this->direction === 'inward';
    }

    public function isReceived(): bool
    {
        return $this->received_at !== null;
    }

    public function getDestinationNameAttribute(): string
    {
        if ($this->isInternal() || $this->isInward()) {
            return $this->toBranch?->name ?? '-';
        }

        return $this->to_external_name ?? '-';
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'serial_ids' => 'array',
        ];
    }
}
