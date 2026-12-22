<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\DocumentSequence;
use App\Models\Lookups\Status;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Verifies the Decisions Log #4 fix (docs/migration-plan.md): resyncing must
 * never blend two tenants' document counters, since document_sequences.sequence_key
 * is only unique per-tenant (composite key), not globally. Inserts raw rows
 * into `invoices` (rather than going through the domain model, which is
 * Phase 5 scope, not yet built) — the resync command only reads
 * invoice_number + tenant_id via a raw query, so this is a faithful,
 * minimal fixture for exactly what's under test here.
 */
function insertRawInvoice(int $tenantId, string $number): void
{
    $statusId = Status::query()->where('context', Status::CTX_INVOICE_ORDER)->value('id');

    DB::table('invoices')->insert([
        'tenant_id' => $tenantId,
        'uuid' => (string) Str::ulid(),
        'invoice_number' => $number,
        'channel' => 'till',
        'order_status_id' => $statusId,
        'payment_status_id' => $statusId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('resyncs each tenant independently without blending sequence counters', function (): void {
    $tenantA = currentTestTenant();
    $tenantB = Tenant::create(['name' => 'Other Co', 'slug' => 'other-co-resync', 'status' => Tenant::STATUS_ACTIVE]);

    (new LookupSeeder)->run();

    $context = app(CurrentContext::class);
    $context->runForTenant($tenantB, function (): void {
        (new LookupSeeder)->run();
    });

    // Tenant A has issued invoices up to 002; Tenant B up to 010 — if resync
    // ever blends them, Tenant A's counter would incorrectly jump to 011.
    $ym = substr((string) now()->year, -2).str_pad(now()->month, 2, '0', STR_PAD_LEFT);
    insertRawInvoice($tenantA->id, 'I'.$ym.'000001');
    insertRawInvoice($tenantA->id, 'I'.$ym.'000002');
    insertRawInvoice($tenantB->id, 'I'.$ym.'000010');

    $this->artisan('documents:resync-sequences')->assertSuccessful();

    $seqA = $context->runForTenant($tenantA, fn () => DocumentSequence::where('sequence_key', 'invoice:'.$ym)->value('next_value'));
    $seqB = $context->runForTenant($tenantB, fn () => DocumentSequence::where('sequence_key', 'invoice:'.$ym)->value('next_value'));

    expect($seqA)->toBe(3);
    expect($seqB)->toBe(11);
});
