<?php

namespace App\Models\Finance;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

abstract class ProfitCategory extends Model
{
    use BelongsToTenant;

    protected $fillable = ['name', 'code', 'classification', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function isInUse(): bool
    {
        // Categories are tenant-wide. Entries in other branches and deleted
        // entries still reference their category and must retain that history.
        return static::ENTRY::withoutGlobalScope(BranchScope::class)->withTrashed()
            ->where('category_id', $this->id)->exists();
    }

    protected static function booted(): void
    {
        static::saving(function (self $category): void {
            $category->name = trim((string) $category->name);
            $category->code = filled($category->code) ? trim($category->code) : null;
            $tenantId = app(CurrentContext::class)->tenantId();
            abort_if($category->exists && (int) $category->tenant_id !== $tenantId, 403);
            Validator::make($category->getAttributes(), [
                'name' => ['required', 'string', 'max:100', Rule::unique($category->getTable())->where('tenant_id', $tenantId)->ignore($category->id)],
                'code' => ['nullable', 'string', 'max:30', Rule::unique($category->getTable(), 'code')->where('tenant_id', $tenantId)->ignore($category->id)],
                'classification' => ['required', Rule::in(array_keys(static::CLASSIFICATIONS))],
                'is_active' => ['sometimes', 'boolean'],
            ])->validate();
        });
    }
}
