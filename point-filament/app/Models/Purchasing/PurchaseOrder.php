<?php

namespace App\Models\Purchasing;

use App\Models\Branch;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Inventory\Grn;
use App\Models\Lookups\Status;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class PurchaseOrder extends Model
{
    use Auditable, BelongsToTenant, BranchScoped, SoftDeletes;

    protected $fillable = [
        'uuid', 'po_number', 'supplier_id', 'branch_id', 'status_id',
        'confirmed_by', 'confirmed_at', 'expected_date', 'notes',
        'ai_generated', 'ai_summary', 'created_by', 'updated_by', 'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'expected_date' => 'date',
            'confirmed_at' => 'datetime',
            'ai_generated' => 'boolean',
            'ai_summary' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $po): void {
            if (! $po->uuid) {
                $po->uuid = (string) Str::ulid();
            }
        });
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class, 'status_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function grns(): HasMany
    {
        return $this->hasMany(Grn::class);
    }

    public function isDraft(): bool
    {
        return $this->status?->code === Status::PO_DRAFT;
    }

    public function isConfirmed(): bool
    {
        return $this->status?->code === Status::PO_CONFIRMED;
    }

    /**
     * Whether goods can be received against this PO via GRN — confirmed and
     * everything downstream of it (sent, partially received), but never a
     * draft still awaiting review, and never a cancelled order.
     */
    public function isReceivable(): bool
    {
        return in_array($this->status?->code, [
            Status::PO_CONFIRMED, Status::PO_SENT, Status::PO_PARTIAL, Status::PO_RECEIVED,
        ], true);
    }

    public function isFullyReceived(): bool
    {
        return $this->items->every(fn (PurchaseOrderItem $item) => (float) $item->received_quantity >= (float) $item->ordered_quantity);
    }
}
