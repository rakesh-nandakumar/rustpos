<?php

use App\Models\Central\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const VISVAM_BATCH_MIGRATION = 'migrations/tenant_data/visvam-traders/2026_12_15_130000_track_visvams_products_by_batch.php';

/** A VISVAM workspace whose Master Control tracking is set as given. */
function batchTenant(int $id, string $mode = 'flexible', array $allowed = []): Tenant
{
    $tenant = Tenant::forceCreate(['id' => $id, 'name' => $id === 13 ? 'VISVAM TRADERS' : 'VISVAM Test',
        'slug' => 'visvams-'.$id, 'status' => Tenant::STATUS_ACTIVE]);

    $tenant->settingsRow()->updateOrCreate([], ['inventory_tracking_mode' => $mode]
        + ($allowed !== [] ? ['inventory_allowed_modes' => $allowed] : []));

    return $tenant;
}

/**
 * A product row as it is stored, bypassing the model so that the tracking it
 * is given is exactly what the migration finds.
 *
 * @param  array{0: bool, 1: bool, 2: bool}  $tracking  batch, serial, expiry
 */
function batchProduct(int $tenantId, string $sku, array $tracking = [false, false, false]): int
{
    return DB::table('products')->insertGetId([
        'tenant_id' => $tenantId, 'uuid' => (string) Str::ulid(), 'sku' => $sku, 'name' => "Product {$sku}",
        'is_active' => true, 'is_batch_tracked' => $tracking[0], 'is_serial_tracked' => $tracking[1],
        'is_expiry_tracked' => $tracking[2], 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @return array{0: bool, 1: bool, 2: bool} batch, serial, expiry */
function batchFlags(int $productId): array
{
    $row = DB::table('products')->where('id', $productId)->first();

    return [(bool) $row->is_batch_tracked, (bool) $row->is_serial_tracked, (bool) $row->is_expiry_tracked];
}

function runBatchMigration(): void
{
    (require database_path(VISVAM_BATCH_MIGRATION))->up();
}

it('batch-tracks the sheet products where tracking is custom, leaving what the product already has', function (): void {
    $tenant = batchTenant(13);

    $untracked = batchProduct(13, 'CT 023');
    $second = batchProduct(13, 'CT 051');
    $already = batchProduct(13, 'CT 115', [true, false, true]);   // batch + expiry, its own choice
    $notOnSheet = batchProduct(13, 'NOT-ON-THE-SHEET');

    runBatchMigration();

    expect(batchFlags($untracked))->toBe([true, false, false])
        ->and(batchFlags($second))->toBe([true, false, false])
        ->and(batchFlags($already))->toBe([true, false, true])
        ->and(batchFlags($notOnSheet))->toBe([false, false, false]);

    // Run again: nothing left to change.
    $stamp = DB::table('products')->where('id', $untracked)->value('updated_at');
    $this->travel(1)->hour();
    runBatchMigration();

    expect(DB::table('products')->where('id', $untracked)->value('updated_at'))->toBe($stamp);
});

it('lets Master Control override the product when tracking is locked to none', function (): void {
    batchTenant(13, 'none');

    $batch = batchProduct(13, 'CT 023', [true, false, false]);
    $full = batchProduct(13, 'CT 051', [true, true, true]);

    runBatchMigration();

    expect(batchFlags($batch))->toBe([false, false, false])
        ->and(batchFlags($full))->toBe([false, false, false]);
});

it('lets Master Control override the product when tracking is locked to another shape', function (): void {
    batchTenant(13, 'batch_expiry');

    $untracked = batchProduct(13, 'CT 023');
    $plain = batchProduct(13, 'CT 051', [true, false, false]);
    $serial = batchProduct(13, 'CT 115', [true, true, false]);

    runBatchMigration();

    expect(batchFlags($untracked))->toBe([true, false, true])
        ->and(batchFlags($plain))->toBe([true, false, true])
        ->and(batchFlags($serial))->toBe([true, false, true]);
});

it('treats custom with one shape ticked as locked', function (): void {
    batchTenant(13, 'flexible', ['batch']);

    $expiry = batchProduct(13, 'CT 023', [true, false, true]);
    $untracked = batchProduct(13, 'CT 051');

    runBatchMigration();

    expect(batchFlags($expiry))->toBe([true, false, false])
        ->and(batchFlags($untracked))->toBe([true, false, false]);
});

it('uses the closest shape custom tracking offers when plain batch is not on offer', function (): void {
    batchTenant(13, 'flexible', ['none', 'batch_expiry', 'batch_expiry_serial']);

    // Plain batch is one switch from "none" and one from "batch + expiry": a
    // tie goes to the earlier shape, as for any other write that skips the form.
    $untracked = batchProduct(13, 'CT 023');
    $expiry = batchProduct(13, 'CT 051', [true, false, true]);

    runBatchMigration();

    expect(batchFlags($untracked))->toBe([false, false, false])
        ->and(batchFlags($expiry))->toBe([true, false, true]);
});

it('does only the VISVAM workspaces, in their own products', function (): void {
    batchTenant(14);
    Tenant::forceCreate(['id' => 13, 'name' => 'Someone else', 'slug' => 'someone-13', 'status' => Tenant::STATUS_ACTIVE]);

    $test = batchProduct(14, 'CT 023');
    $foreign = batchProduct(13, 'CT 023');

    runBatchMigration();

    expect(batchFlags($test))->toBe([true, false, false])
        ->and(batchFlags($foreign))->toBe([false, false, false]);
});

it('cannot be rolled back', function (): void {
    expect(fn () => (require database_path(VISVAM_BATCH_MIGRATION))->down())->toThrow(RuntimeException::class);
});
