<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockWithdrawal extends Model
{
    use BelongsToTenant, BranchScoped;

    protected $fillable = ['branch_id', 'recipient_user_id', 'recipient_name', 'reason', 'note', 'created_by', 'performed_by_name'];

    public function items(): HasMany
    {
        return $this->hasMany(StockWithdrawalItem::class);
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id')->withTrashed();
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
