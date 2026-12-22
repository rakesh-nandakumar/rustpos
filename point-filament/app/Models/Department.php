<?php

namespace App\Models;

use App\Models\Catalog\MainCategory;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    protected $fillable = ['name', 'sort_code', 'description', 'is_active', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function mainCategories(): HasMany
    {
        return $this->hasMany(MainCategory::class);
    }
}
