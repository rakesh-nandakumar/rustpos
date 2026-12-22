<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\InvoiceReversalReason;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $reasons = [
            ['code' => 'customer_request', 'name' => 'Customer Request', 'requires_note' => true, 'sort_order' => 1],
            ['code' => 'incorrect_item', 'name' => 'Incorrect Item', 'requires_note' => false, 'sort_order' => 2],
            ['code' => 'pricing_error', 'name' => 'Pricing Error', 'requires_note' => false, 'sort_order' => 3],
            ['code' => 'duplicate_invoice', 'name' => 'Duplicate Invoice', 'requires_note' => false, 'sort_order' => 4],
            ['code' => 'return_exchange', 'name' => 'Return / Exchange', 'requires_note' => true, 'sort_order' => 5],
            ['code' => 'system_error', 'name' => 'System Error', 'requires_note' => true, 'sort_order' => 6],
            ['code' => 'other', 'name' => 'Other', 'requires_note' => true, 'sort_order' => 99],
        ];

        $context = app(CurrentContext::class);
        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function () use ($reasons): void {
                foreach ($reasons as $reason) {
                    InvoiceReversalReason::firstOrCreate(['code' => $reason['code']], $reason);
                }
            });
        }
    }

    public function down(): void
    {
        // Existing and newly used reasons must remain available for audit history.
    }
};
