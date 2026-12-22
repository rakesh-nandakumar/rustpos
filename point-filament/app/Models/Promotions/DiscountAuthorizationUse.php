<?php

namespace App\Models\Promotions;

use App\Models\Branch;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Sales\Invoice;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One sale a discount authorization code was spent on, and what it allowed. */
class DiscountAuthorizationUse extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'discount_authorization_id', 'invoice_id', 'branch_id', 'used_by', 'used_at',
        'below_limit_total', 'details',
    ];

    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
            'below_limit_total' => 'decimal:2',
            'details' => 'array',
        ];
    }

    public function authorization(): BelongsTo
    {
        return $this->belongsTo(DiscountAuthorization::class, 'discount_authorization_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScope(BranchScope::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by')->withTrashed();
    }
}
