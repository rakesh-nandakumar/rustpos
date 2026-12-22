<?php

namespace App\Models\Settings;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\ApprovalPasswords;
use App\Services\CurrentContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One user's approval password in one category. Only a keyed hash of the
 * password is kept. Created, checked, changed and removed only through
 * {@see ApprovalPasswords}.
 */
class ApprovalPassword extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'user_id', 'category', 'password_hash', 'last_used_at', 'set_by'];

    /** Never in an array, a JSON payload or a Livewire snapshot. */
    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'set_by' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    /** Whose password it is. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function setter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by')->withTrashed();
    }

    public function tills(): BelongsToMany
    {
        return $this->belongsToMany(Till::class, 'approval_password_tills')
            ->withPivot('tenant_id')
            ->withTimestamps()
            ->wherePivot('tenant_id', app(CurrentContext::class)->tenantId());
    }

    public function categoryLabel(): string
    {
        return ApprovalPasswords::categoryLabel($this->category);
    }
}
