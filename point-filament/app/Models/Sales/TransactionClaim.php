<?php

namespace App\Models\Sales;

use App\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionClaim extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'claim_number', 'transaction_id', 'invoice_id',
        'amount', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function transaction(): BelongsTo
    {
        // Deleted payments stay visible as DELETED for audit — without
        // withTrashed() a soft-deleted transaction would read as null.
        return $this->belongsTo(Transaction::class)->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
