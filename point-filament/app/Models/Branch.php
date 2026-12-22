<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAccessibleBranchScope;
use App\Models\Sales\CardMachine;
use App\Models\Sales\Till;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A Branch (a.k.a. warehouse). The table is named `warehouses` for legacy
 * compatibility (decision D3); the domain term everywhere is "Branch".
 */
class Branch extends Model
{
    use Auditable, BelongsToTenant, HasAccessibleBranchScope, SoftDeletes;

    protected $table = 'warehouses';

    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'city',
        'country',
        'is_active',
        'manager_user_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * @param  Builder<Branch>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function branchStock(): HasMany
    {
        return $this->hasMany(BranchStock::class, 'branch_id');
    }

    public function tills(): HasMany
    {
        return $this->hasMany(Till::class, 'branch_id');
    }

    public function cardMachines(): HasMany
    {
        return $this->hasMany(CardMachine::class, 'branch_id');
    }
}
