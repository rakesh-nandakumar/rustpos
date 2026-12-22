<?php

namespace App\Models\Sales;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A batch settled (or money withdrawn) off a card machine: what the ledger
 * expected at that moment, what the bank actually settled, and what was done
 * with any difference. Written by CardMachineService::settle() only.
 */
class CardMachineSettlement extends Model
{
    use BelongsToTenant, BranchScoped;

    protected $fillable = [
        'settlement_number', 'card_machine_id', 'branch_id', 'batch_number',
        'expected_amount', 'settled_amount', 'variance', 'carried_forward',
        'fee_amount', 'net_amount', 'reason', 'note', 'bank_reference',
        'settled_at', 'settled_by',
    ];

    protected function casts(): array
    {
        return [
            'expected_amount' => 'decimal:2',
            'settled_amount' => 'decimal:2',
            'variance' => 'decimal:2',
            'carried_forward' => 'decimal:2',
            'fee_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'settled_at' => 'datetime',
        ];
    }

    public function cardMachine(): BelongsTo
    {
        return $this->belongsTo(CardMachine::class)->withTrashed();
    }

    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CardMachineMovement::class, 'settlement_id');
    }
}
