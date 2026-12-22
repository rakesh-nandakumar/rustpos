<?php

namespace Database\Seeders;

use App\Models\Central\Tenant;
use App\Models\Lookups\InvoiceReversalReason;
use App\Services\CurrentContext;
use Illuminate\Database\Seeder;

class InvoiceReversalReasonSeeder extends Seeder
{
    public function run(): void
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

        $context = app(CurrentContext::class);
        $seed = function () use ($reasons): void {
            foreach ($reasons as $reason) {
                InvoiceReversalReason::firstOrCreate(
                    ['code' => $reason['code']],
                    $reason,
                );
            }
        };

        if ($context->hasTenant()) {
            $seed();

            return;
        }

        foreach (Tenant::all() as $tenant) {
            $context->runForTenant($tenant, $seed);
        }
    }
}
