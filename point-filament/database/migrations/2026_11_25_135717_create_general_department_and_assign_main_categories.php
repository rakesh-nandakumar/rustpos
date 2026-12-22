<?php

use App\Models\Department;
use App\Models\Catalog\MainCategory;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Create General department for each tenant (if not exists)
        $tenants = DB::table('tenants')->pluck('id');

        foreach ($tenants as $tenantId) {
            $generalDept = Department::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenantId)
                ->where('name', 'General')
                ->first();

            if (!$generalDept) {
                $generalDept = Department::withoutGlobalScope(TenantScope::class)->create([
                    'name' => 'General',
                    'sort_code' => 'GEN',
                    'description' => 'Default department for existing main categories',
                    'is_active' => true,
                    'tenant_id' => $tenantId,
                ]);
            }

            // Assign all existing main categories for this tenant to General department
            MainCategory::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenantId)
                ->whereNull('department_id')
                ->update(['department_id' => $generalDept->id]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Delete General departments
        Department::withoutGlobalScope(TenantScope::class)->where('name', 'General')->delete();

        // Nullify department_id for main categories
        MainCategory::withoutGlobalScope(TenantScope::class)->whereNotNull('department_id')->update(['department_id' => null]);
    }
};
