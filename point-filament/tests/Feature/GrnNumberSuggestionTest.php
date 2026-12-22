<?php

use App\Models\Lookups\GrnStatus;
use App\Services\DocumentNumberService;
use Database\Seeders\LookupSeeder;
use Illuminate\Support\Facades\DB;

/**
 * The GRN Number is optional: the form suggests the next free GRN-00001-style
 * number as its placeholder, and a GRN saved without one gets that number.
 * Suggesting never uses a number up.
 */
beforeEach(function (): void {
    (new LookupSeeder)->run();
});

it('suggests the number a blank GRN Number gets, without using it up', function (): void {
    $numbers = app(DocumentNumberService::class);

    expect($numbers->preview('grn_reference'))->toBe('GRN-00001')
        ->and($numbers->preview('grn_reference'))->toBe('GRN-00001')
        ->and($numbers->next('grn_reference'))->toBe('GRN-00001')
        ->and($numbers->preview('grn_reference'))->toBe('GRN-00002');
});

it('suggests past numbers already on file, and ignores typed numbers of another shape', function (): void {
    $grn = fn (string $reference) => DB::table('grns')->insert([
        'tenant_id' => currentTestTenant()->id, 'branch_id' => testBranch()->id, 'grn_number' => 'DOC-'.uniqid(), 'grn_status_id' => GrnStatus::DRAFT,
        'reference' => $reference, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $grn('GRN-00041');
    $grn('SUPPLIER-INV-900');

    expect(app(DocumentNumberService::class)->preview('grn_reference'))->toBe('GRN-00042');
});
