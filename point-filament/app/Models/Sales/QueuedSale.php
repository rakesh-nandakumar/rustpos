<?php

namespace App\Models\Sales;

use App\Models\Branch;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The server's copy of a till sale the terminal rang up and sent later.
 *
 * Written and committed before any attempt to post it, so once the terminal
 * has been told "received" the sale cannot be lost — whatever then happens to
 * the attempt to turn it into an invoice. A sale the server cannot post waits
 * here as `needs_review` for a manager (QueuedSaleResolver); nothing is ever
 * dropped.
 *
 * received ──► processing ──► posted
 *                   └───────► needs_review ──► resolved
 *                                    └───────► voided
 */
class QueuedSale extends Model
{
    use BelongsToTenant, BranchScoped;

    public const RECEIVED = 'received';

    /** Transient: a worker holds it while it tries to post. Stale ones are re-queued. */
    public const PROCESSING = 'processing';

    public const POSTED = 'posted';

    public const NEEDS_REVIEW = 'needs_review';

    public const RESOLVED = 'resolved';

    public const VOIDED = 'voided';

    protected $fillable = [
        'uuid', 'reference', 'branch_id', 'till_id', 'pos_session_id', 'user_id',
        'sold_at', 'received_at', 'payload', 'snapshot', 'expected_total',
        'status', 'reason_code', 'error', 'attempts', 'invoice_id',
        'resolved_by', 'resolved_at', 'resolution', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'sold_at' => 'datetime',
            'received_at' => 'datetime',
            'resolved_at' => 'datetime',
            'payload' => 'array',
            'snapshot' => 'array',
            'resolution' => 'array',
            'expected_total' => 'decimal:2',
            'attempts' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id')->withTrashed();
    }

    public function till(): BelongsTo
    {
        return $this->belongsTo(Till::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    /** The cashier who rang it up. */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** Sales a manager still has to deal with. */
    public function scopeNeedingReview(Builder $query): Builder
    {
        return $query->where('status', self::NEEDS_REVIEW);
    }

    public function isPosted(): bool
    {
        return in_array($this->status, [self::POSTED, self::RESOLVED], true);
    }
}
