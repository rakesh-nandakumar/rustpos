<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GrnPrnCredit extends Model
{
    use BelongsToTenant;

    protected $fillable = ['grn_id', 'return_grn_id', 'amount', 'released_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'released_at' => 'datetime'];
    }

    public function returnGrn(): BelongsTo
    {
        return $this->belongsTo(ReturnGrn::class);
    }

    public function grn(): BelongsTo
    {
        return $this->belongsTo(Grn::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(GrnPrnCreditItem::class);
    }
}
