<?php

namespace App\Models\Promotions;

use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\NullableBranchScoped;
use App\Models\User;
use App\Services\DiscountAuthorizationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A generated code that lets a till sell below the Cashier Discount Limit, down
 * to the Minimum Selling Price - never below it.
 *
 * The code itself is stored encrypted (so it can be shown again to whoever may
 * see it) beside a keyed hash of it (so it can be looked up), never in the
 * clear. Codes are issued, checked and spent only through
 * {@see DiscountAuthorizationService}.
 */
class DiscountAuthorization extends Model
{
    use Auditable, BelongsToTenant, NullableBranchScoped;

    public const MODULE = 'pos_discount_codes';

    public const ACTIVE = 'active';

    public const USED = 'used';

    public const EXPIRED = 'expired';

    public const REVOKED = 'revoked';

    protected $fillable = [
        'uuid', 'code_hash', 'code', 'code_hint', 'branch_id', 'user_id', 'product_id',
        'max_uses', 'used_count', 'expires_at', 'reason', 'last_used_at',
        'revoked_at', 'revoked_by', 'created_by', 'updated_by',
    ];

    /** Never in an array, a JSON payload or a Livewire snapshot. */
    protected $hidden = ['code', 'code_hash'];

    protected function casts(): array
    {
        return [
            'max_uses' => 'integer',
            'used_count' => 'integer',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $authorization): void {
            if (! $authorization->uuid) {
                $authorization->uuid = (string) Str::ulid();
            }
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    /** The one cashier the code is for; null when any cashier may use it. */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /** The one product the code covers; null when it covers the whole sale. */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by')->withTrashed();
    }

    public function uses(): HasMany
    {
        return $this->hasMany(DiscountAuthorizationUse::class)->latest('used_at');
    }

    public function status(): string
    {
        return match (true) {
            $this->revoked_at !== null => self::REVOKED,
            $this->used_count >= $this->max_uses => self::USED,
            $this->expires_at !== null && $this->expires_at->isPast() => self::EXPIRED,
            default => self::ACTIVE,
        };
    }

    public function isUsable(): bool
    {
        return $this->status() === self::ACTIVE;
    }

    /** @param  Builder<self>  $query */
    public function scopeWithStatus(Builder $query, string $status): void
    {
        $now = now();

        match ($status) {
            self::REVOKED => $query->whereNotNull('revoked_at'),
            self::USED => $query->whereNull('revoked_at')->whereColumn('used_count', '>=', 'max_uses'),
            self::EXPIRED => $query->whereNull('revoked_at')->whereColumn('used_count', '<', 'max_uses')
                ->whereNotNull('expires_at')->where('expires_at', '<', $now),
            default => $query->whereNull('revoked_at')->whereColumn('used_count', '<', 'max_uses')
                ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $now)),
        };
    }
}
