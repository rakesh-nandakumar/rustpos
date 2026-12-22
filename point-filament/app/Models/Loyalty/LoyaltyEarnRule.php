<?php

namespace App\Models\Loyalty;

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class LoyaltyEarnRule extends Model
{
    use HasFactory, BelongsToTenant, Auditable;

    public const SCOPE_PRODUCT = 'product';
    public const SCOPE_SUB_CATEGORY = 'sub_category';
    public const SCOPE_MAIN_CATEGORY = 'main_category';

    public const MODE_MULTIPLIER = 'multiplier';
    public const MODE_EXCLUDE = 'exclude';

    protected $fillable = [
        'tenant_id',
        'uuid',
        'program_id',
        'name',
        'scope_type',
        'scope_id',
        'mode',
        'multiplier',
        'starts_at',
        'ends_at',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'multiplier' => 'decimal:4',
        'starts_at' => 'date',
        'ends_at' => 'date',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function program(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgram::class);
    }

    public function scope(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeProduct()
    {
        return $this->belongsTo(Product::class, 'scope_id');
    }

    public function scopeSubCategory()
    {
        return $this->belongsTo(SubCategory::class, 'scope_id');
    }

    public function scopeMainCategory()
    {
        return $this->belongsTo(MainCategory::class, 'scope_id');
    }

    public function isCurrentlyActive(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->starts_at && now()->lt($this->starts_at)) {
            return false;
        }

        if ($this->ends_at && now()->gt($this->ends_at)) {
            return false;
        }

        return true;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            });
    }
}
