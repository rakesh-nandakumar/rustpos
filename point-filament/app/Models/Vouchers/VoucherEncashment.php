<?php

namespace App\Models\Vouchers;

use App\Models\Branch;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Sales\CashMovement;
use App\Models\Sales\PosSession;
use App\Models\Scopes\NullableBranchScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A voucher bought back for cash at a till (VoucherService::encash()): the
 * holder got the face value less the business's commission, out of the
 * drawer of the till session it happened on. The business then claims the
 * full face value from whoever issued the voucher (the government, for a
 * school voucher).
 */
class VoucherEncashment extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'uuid', 'voucher_id', 'pos_session_id', 'cash_movement_id', 'branch_id',
        'face_value', 'commission_type', 'commission_rate', 'commission_amount', 'payout_amount',
        'holder_name', 'note', 'encashed_by', 'approved_by', 'encashed_at',
    ];

    protected function casts(): array
    {
        return [
            'face_value' => 'decimal:2',
            'commission_rate' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'payout_amount' => 'decimal:2',
            'encashed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $encashment): void {
            if (! $encashment->uuid) {
                $encashment->uuid = (string) Str::ulid();
            }
        });
    }

    /** The voucher, whichever branch it is restricted to and even once deleted. */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class)->withoutGlobalScope(NullableBranchScope::class)->withTrashed();
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    public function cashMovement(): BelongsTo
    {
        return $this->belongsTo(CashMovement::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function encashedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'encashed_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
