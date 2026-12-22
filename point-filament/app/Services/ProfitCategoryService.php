<?php

namespace App\Services;

use App\Models\Finance\ProfitCategory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProfitCategoryService
{
    public function save(ProfitCategory $category, array $data): ProfitCategory
    {
        $this->authorize($category, $category->exists ? 'edit' : 'create');

        return DB::transaction(function () use ($category, $data): ProfitCategory {
            if ($category->exists) {
                $category = $category::lockForUpdate()->findOrFail($category->id);
                $this->authorize($category, 'edit');
            }
            $category->fill($data)->save();
            AuditLog::record($category->getTable().'.saved', $category, $category->only('name', 'code', 'classification', 'is_active'));

            return $category->refresh();
        });
    }

    public function delete(ProfitCategory $category): void
    {
        $this->authorize($category, 'delete');
        DB::transaction(function () use ($category): void {
            $category = $category::lockForUpdate()->findOrFail($category->id);
            $this->authorize($category, 'delete');
            if ($category->isInUse()) {
                throw ValidationException::withMessages(['category' => 'This category is used by saved entries. Deactivate it instead.']);
            }
            AuditLog::record($category->getTable().'.deleted', $category, $category->only('name', 'code', 'classification'));
            $category->delete();
        });
    }

    private function authorize(ProfitCategory $category, string $action): void
    {
        abort_unless(Auth::user()?->hasPermissionTo($category::MODULE.'.access') && Auth::user()?->hasPermissionTo($category::MODULE.'.'.$action), 403);
        abort_if(filled($category->tenant_id) && (int) $category->tenant_id !== app(CurrentContext::class)->tenantId(), 403);
    }
}
