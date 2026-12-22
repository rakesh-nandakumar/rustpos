<?php

namespace App\Models\Sales;

use App\Models\Branch;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Lookups\Status;
use App\Models\User;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PosSession extends Model
{
    // Deliberately not Auditable: the table has no created_by/updated_by
    // columns — the actor is tracked through opened_by/closed_by instead.
    use BelongsToTenant, BranchScoped, SoftDeletes;

    protected $fillable = [
        'branch_id', 'till_id', 'status_id',
        'opening_balance', 'opening_note', 'closing_balance', 'normal_cash_carry_forward',
        'expected_balance', 'variance', 'close_note',
        'opened_at', 'closed_at',
        'opened_by', 'closed_by',
        'cashier_closed_at', 'cashier_closed_by', 'cashier_counted_balance', 'cashier_expected_balance', 'cashier_close_note',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'normal_cash_carry_forward' => 'boolean',
            'cashier_closed_at' => 'datetime',
            'cashier_counted_balance' => 'decimal:2',
            'cashier_expected_balance' => 'decimal:2',
            'closing_balance' => 'decimal:2',
            'expected_balance' => 'decimal:2',
            'variance' => 'decimal:2',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'pos_session_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id')->withTrashed();
    }

    public function till(): BelongsTo
    {
        // A till can be soft-deleted while old sessions still refer to it.
        // Keep its name available for Till Details and historical reports.
        return $this->belongsTo(Till::class)
            ->withoutGlobalScope(BranchScope::class)
            ->withTrashed();
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function cashierClosedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_closed_by');
    }

    public function cashMovements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function isOpen(): bool
    {
        return $this->status?->code === Status::SESSION_OPEN;
    }

    public function isCashierOpen(): bool
    {
        return $this->isOpen() && $this->cashier_closed_at === null;
    }

    /**
     * Sessions in one state (Status::SESSION_OPEN / SESSION_CLOSED), matched on
     * status_id. It is one plain subquery the database runs once, so a lookup by
     * till uses the (till_id, status_id) index directly. A whereHas('status')
     * instead checks the status of every session the till has ever had.
     *
     * Pass $anyTenant to drop the statuses table's tenant scope too, for
     * callers that already query sessions without their global scopes.
     *
     * @param  Builder<PosSession>  $query
     * @return Builder<PosSession>
     */
    public function scopeInStatus(Builder $query, string $code, bool $anyTenant = false): Builder
    {
        $statuses = $anyTenant ? Status::withoutGlobalScopes() : Status::query();

        return $query->whereIn(
            'status_id',
            $statuses->select('id')->where('context', Status::CTX_POS_SESSION)->where('code', $code)
        );
    }
}
