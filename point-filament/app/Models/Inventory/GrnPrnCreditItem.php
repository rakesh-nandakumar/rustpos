<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GrnPrnCreditItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['grn_prn_credit_id', 'return_grn_item_id', 'quantity', 'amount'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'amount' => 'decimal:2'];
    }

    public function credit(): BelongsTo
    {
        return $this->belongsTo(GrnPrnCredit::class, 'grn_prn_credit_id');
    }

    public function returnGrnItem(): BelongsTo
    {
        return $this->belongsTo(ReturnGrnItem::class);
    }
}
