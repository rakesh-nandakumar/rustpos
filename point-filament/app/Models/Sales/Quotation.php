<?php

namespace App\Models\Sales;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Customers\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Quotation extends Model
{
    use Auditable, BelongsToTenant, BranchScoped, SoftDeletes;

    /** Parked at its branch's till as a held sale (QuotationService::sendToPos()). */
    public const STATUS_SENT_TO_POS = 'sent_to_pos';

    /** @var array<string, string> */
    public const STATUSES = [
        'draft' => 'Draft',
        'confirmed' => 'Confirmed',
        self::STATUS_SENT_TO_POS => 'Sent to POS',
        'invoiced' => 'Invoiced',
    ];

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime', 'confirmed_at' => 'datetime', 'invoiced_at' => 'datetime', 'sent_to_pos_at' => 'datetime',
            'subtotal' => 'decimal:2', 'vat_total' => 'decimal:2', 'net_total' => 'decimal:2',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(now());
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuotationItem::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by')->withTrashed();
    }

    public function heldSale(): BelongsTo
    {
        return $this->belongsTo(HeldSale::class)->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'converted_invoice_id')->withTrashed();
    }
}
