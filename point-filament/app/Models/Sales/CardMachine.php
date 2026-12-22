<?php

namespace App\Models\Sales;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Scopes\BranchScope;
use App\Services\DocumentNumberService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A bank card terminal at the counter. Card payments taken on it build up an
 * expected balance (what the bank still owes the business) until a settlement
 * takes them off; see App\Services\CardMachineService and docs/card-machines.md.
 *
 * Unlike a till there is no shift to open or close: the ledger simply runs on.
 */
class CardMachine extends Model
{
    use Auditable, BelongsToTenant, BranchScoped, SoftDeletes;

    protected $fillable = [
        'identifier', 'name', 'branch_id', 'provider',
        'terminal_id', 'merchant_id', 'notes', 'is_active', 'is_ta_machine',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_ta_machine' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CardMachine $machine): void {
            $machine->identifier ??= app(DocumentNumberService::class)->next('card_machine');
        });
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CardMachineMovement::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(CardMachineSettlement::class);
    }

    /**
     * The machines a card can be paid on in a branch, by name.
     *
     * Deliberately unscoped by branch: the till's branch is the key, and the
     * request may not have pinned the branch context (the same reasoning as
     * PosSessionService::openSessionForTill()).
     *
     * @return Collection<int, CardMachine>
     */
    public static function activeForBranch(int $branchId): Collection
    {
        return static::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /** @param  Builder<CardMachine>  $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** "Front counter (Sampath)" — how a machine is named at the till and on receipts. */
    public function label(): string
    {
        return $this->provider ? "{$this->name} ({$this->provider})" : $this->name;
    }
}
