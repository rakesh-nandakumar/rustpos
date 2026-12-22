<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\InvoiceReversalReason;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $reasons = [
            [
                'code' => 'customer_request',
                'name' => 'Customer Request',
                'requires_note' => true,
                'sort_order' => 1,
            ],
            [
                'code' => 'incorrect_item',
                'name' => 'Incorrect Item',
                'requires_note' => false,
                'sort_order' => 2,
            ],
            [
                'code' => 'pricing_error',
                'name' => 'Pricing Error',
                'requires_note' => false,
                'sort_order' => 3,
            ],
            [
                'code' => 'duplicate_invoice',
                'name' => 'Duplicate Invoice',
                'requires_note' => false,
                'sort_order' => 4,
            ],
            [
                'code' => 'return_exchange',
                'name' => 'Return / Exchange',
                'requires_note' => true,
                'sort_order' => 5,
            ],
            [
                'code' => 'system_error',
                'name' => 'System Error',
                'requires_note' => true,
                'sort_order' => 6,
            ],
            [
                'code' => 'other',
                'name' => 'Other',
                'requires_note' => true,
                'sort_order' => 99,
            ],
        ];

        // Seed for each tenant
        $tenants = Tenant::all();
        foreach ($tenants as $tenant) {
            app(CurrentContext::class)->runForTenant($tenant, function () use ($reasons) {
                foreach ($reasons as $reason) {
                    InvoiceReversalReason::updateOrCreate(
                        ['code' => $reason['code']],
                        $reason
                    );
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        InvoiceReversalReason::whereIn('code', [
            'customer_request',
            'incorrect_item',
            'pricing_error',
            'duplicate_invoice',
            'return_exchange',
            'system_error',
            'other',
        ])->delete();
    }
};
