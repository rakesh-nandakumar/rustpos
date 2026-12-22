<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\Status;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;

/**
 * Seed the `confirmed` purchase_order status for existing tenants — the new
 * step between Draft and Sent (PurchaseOrderService::confirm()): a draft PO
 * must be reviewed and confirmed by someone with isms_purchase_orders.confirm
 * before it can be sent to the supplier or received via GRN. Placed at
 * sort_order 15, between Draft (10) and Sent (20).
 *
 * Statuses are per-tenant rows (Status uses BelongsToTenant), so this runs
 * inside a per-tenant sweep rather than inserting once — same shape as
 * 2026_08_21_000002_add_inactive_stock_batch_status.php. LookupSeeder carries
 * the same row (firstOrCreate) for fresh installs and provisioning.
 */
return new class extends Migration
{
    public function up(): void
    {
        $context = app(CurrentContext::class);

        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function (): void {
                Status::query()->firstOrCreate(
                    ['context' => Status::CTX_PURCHASE_ORDER, 'code' => Status::PO_CONFIRMED],
                    ['name' => 'Confirmed', 'color' => 'indigo', 'sort_order' => 15, 'is_active' => true],
                );
            });
        }
    }

    public function down(): void
    {
        $context = app(CurrentContext::class);

        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function (): void {
                Status::query()
                    ->where('context', Status::CTX_PURCHASE_ORDER)
                    ->where('code', Status::PO_CONFIRMED)
                    ->delete();
            });
        }
    }
};
