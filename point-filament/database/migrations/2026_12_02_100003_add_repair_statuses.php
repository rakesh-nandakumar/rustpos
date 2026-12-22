<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\Status;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $context = app(CurrentContext::class);

        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function (): void {
                Status::query()->firstOrCreate(
                    ['context' => Status::CTX_REPAIR, 'code' => Status::REPAIR_PENDING],
                    ['name' => 'Pending', 'color' => 'amber', 'sort_order' => 10, 'is_active' => true],
                );
                Status::query()->firstOrCreate(
                    ['context' => Status::CTX_REPAIR, 'code' => Status::REPAIR_COMPLETED],
                    ['name' => 'Completed', 'color' => 'green', 'sort_order' => 20, 'is_active' => true],
                );
            });
        }
    }

    public function down(): void
    {
        $context = app(CurrentContext::class);

        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function () use ($tenant): void {
                $usedStatusIds = DB::table('repairs')
                    ->where('tenant_id', $tenant->id)
                    ->pluck('status_id')
                    ->all();

                Status::query()
                    ->where('context', Status::CTX_REPAIR)
                    ->whereIn('code', [Status::REPAIR_PENDING, Status::REPAIR_COMPLETED])
                    ->whereNotIn('id', $usedStatusIds)
                    ->delete();
            });
        }
    }
};
