<?php

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DocumentSequence;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\DocumentNumberService;
use Database\Seeders\LookupSeeder;

/**
 * Regression coverage for the 'batch' kind's missing entry in
 * DocumentNumberService::SOURCES — see that file's docblock on the entry.
 *
 * The bug: SOURCES had no 'batch' => [...] mapping, so
 * highestIssued('batch') always returned 0 regardless of how many
 * stock_batches rows already existed. next('batch') trusts that number to
 * decide where to (re)seed the counter, so whenever the document_sequences
 * row for 'batch' was missing — most concretely,
 * a data purge with "restart numbering" (PurgeNumbering::apply()) deletes it,
 * on the explicit claim that next() "self-heals from the highest number
 * still on file" — numbering silently restarted at BATCH-000001 and
 * collided with the first surviving batch number still on file, failing the
 * (tenant_id, internal_batch_number) unique constraint on the very next GRN
 * confirmation.
 */
beforeEach(function (): void {
    (new LookupSeeder)->run();
});

function batchTestProduct(): Product
{
    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);

    return Product::create([
        'name' => 'Cola 1.5L',
        'sku' => 'BEV-'.uniqid(),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 100,
    ]);
}

it('highestIssued(batch) scans stock_batches.internal_batch_number instead of always returning 0', function (): void {
    $branch = testBranch();
    $product = batchTestProduct();

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-000042',
        'received_quantity' => 5,
        'available_quantity' => 5,
        'sale_price' => 100,
        'batch_cost' => 60,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    expect(app(DocumentNumberService::class)->highestIssued('batch'))->toBe(42);
});

it('does not collide with an existing batch number after its counter row is deleted', function (): void {
    $branch = testBranch();
    $product = batchTestProduct();
    $numbers = app(DocumentNumberService::class);

    // A batch already on file — e.g. survived a partial/branch-scoped data
    // purge that wiped the counter but not every row (PurgeNumbering's
    // documented, intentional behaviour).
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-000002',
        'received_quantity' => 5,
        'available_quantity' => 5,
        'sale_price' => 100,
        'batch_cost' => 60,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    // Simulates PurgeNumbering::apply() restarting numbering: delete the
    // counter row and trust next() to re-seed from what's still on file.
    DocumentSequence::where('sequence_key', 'batch')->delete();

    $next = $numbers->next('batch');

    expect($next)->not->toBe('BATCH-000002')
        ->and($next)->toBe('BATCH-000003');
});
