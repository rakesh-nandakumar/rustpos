<?php

use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\Grn;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use App\Services\GrnService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * The GRN Number (grns.reference: typed, or the next GRN-00001 when left
 * blank, unique in a workspace) and the GRN Date (today or earlier).
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    $category = MainCategory::create(['name' => 'Numbering', 'sort_code' => 'NUM']);
    $this->product = Product::create(['name' => 'Numbered goods', 'sku' => 'NUM-1', 'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true]);
});

/** A draft GRN of one line, with the header given. */
function numberedGrn($test, array $header = []): Grn
{
    return app(GrnService::class)->create(array_merge(['branch_id' => $test->branch->id], $header), [[
        'product_id' => $test->product->id, 'unit_id' => $test->product->base_unit_id, 'quantity' => 2, 'unit_cost' => 10,
        'sale_price' => null, 'min_sale_price' => null, 'discount_limit_price' => null,
    ]]);
}

it('gives a GRN the next GRN number unless one is typed, and never the same one twice', function (): void {
    expect(numberedGrn($this)->reference)->toBe('GRN-00001')
        ->and(numberedGrn($this, ['reference' => '  BOOK-77 '])->reference)->toBe('BOOK-77')
        ->and(numberedGrn($this, ['reference' => 'GRN-00050'])->reference)->toBe('GRN-00050')
        // Issued numbers carry on past a typed one.
        ->and(numberedGrn($this, ['reference' => ''])->reference)->toBe('GRN-00051');

    expect(fn () => numberedGrn($this, ['reference' => 'BOOK-77']))
        ->toThrow(ValidationException::class, 'GRN number BOOK-77 is already used by another GRN');

    // A deleted GRN keeps its number: stock and ledger lines still cite it.
    app(GrnService::class)->delete(Grn::where('reference', 'BOOK-77')->sole(), auth()->id());
    expect(fn () => numberedGrn($this, ['reference' => 'BOOK-77']))->toThrow(ValidationException::class);

    // Another workspace numbers its GRNs on its own.
    $home = currentTestTenant();
    testTenant();
    (new LookupSeeder)->run();
    $otherBranch = testBranch();
    app(CurrentContext::class)->setBranch($otherBranch->id);
    $category = MainCategory::create(['name' => 'Elsewhere', 'sort_code' => 'ELS']);
    $product = Product::create(['name' => 'Other goods', 'sku' => 'OTH-1', 'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id]);
    $grn = app(GrnService::class)->create(['branch_id' => $otherBranch->id, 'reference' => 'GRN-00001'], [[
        'product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'quantity' => 1, 'unit_cost' => 5,
        'sale_price' => null, 'min_sale_price' => null, 'discount_limit_price' => null,
    ]]);
    expect($grn->reference)->toBe('GRN-00001');
    app(CurrentContext::class)->setTenant($home);
});

it('dates a GRN today unless an earlier day is given, and never a later one', function (): void {
    expect(numberedGrn($this)->grn_date->toDateString())->toBe(now()->toDateString())
        ->and(numberedGrn($this, ['grn_date' => now()->subDays(3)->toDateString()])->grn_date->toDateString())->toBe(now()->subDays(3)->toDateString());

    expect(fn () => numberedGrn($this, ['grn_date' => now()->addDay()->toDateString()]))
        ->toThrow(ValidationException::class, 'The GRN date cannot be in the future');
    expect(fn () => numberedGrn($this, ['grn_date' => 'not a day']))->toThrow(ValidationException::class, 'not a valid date');

    // A draft can be re-dated and renumbered; cleared, its number stays.
    $grn = numberedGrn($this, ['reference' => 'BOOK-1']);
    $line = $grn->items->map(fn ($item) => ['product_id' => $item->product_id, 'unit_id' => $item->unit_id, 'quantity' => 3, 'unit_cost' => 10,
        'sale_price' => null, 'min_sale_price' => null, 'discount_limit_price' => null, 'source_item_id' => $item->id])->all();
    $grn = app(GrnService::class)->updateDraft($grn, ['branch_id' => $this->branch->id, 'reference' => '', 'grn_date' => now()->subDay()->toDateString()], $line);
    expect($grn->reference)->toBe('BOOK-1')->and($grn->grn_date->toDateString())->toBe(now()->subDay()->toDateString());
    $grn = app(GrnService::class)->updateDraft($grn, ['branch_id' => $this->branch->id, 'reference' => 'BOOK-2'], $line);
    expect($grn->fresh()->reference)->toBe('BOOK-2');
    expect(fn () => app(GrnService::class)->updateDraft($grn, ['branch_id' => $this->branch->id, 'grn_date' => now()->addWeek()->toDateString()], $line))
        ->toThrow(ValidationException::class);
});

it('asks for the GRN date and checks the GRN number on the form', function (): void {
    numberedGrn($this, ['reference' => 'BOOK-9']);
    $line = ['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 10];

    Livewire::test(CreateGrn::class)
        ->assertFormSet(['grn_date' => now()->toDateString()])
        ->assertSee('GRN Number')
        ->fillForm(['branch_id' => $this->branch->id, 'reference' => 'BOOK-9', 'grn_date' => now()->addDay()->toDateString(), 'items' => [$line]])
        ->call('create')
        ->assertHasFormErrors(['reference' => 'unique', 'grn_date']);
    expect(Grn::count())->toBe(1);
});

it('dates the GRNs already on file by the day they were made, and parts numbers used twice', function (): void {
    $migration = require database_path('migrations/2026_11_28_120000_add_grn_date_and_unique_grn_number_to_grns.php');
    $migration->down();

    $tenant = currentTestTenant()->id;
    $row = fn (string $reference, string $at): int => DB::table('grns')->insertGetId([
        'tenant_id' => $tenant, 'grn_number' => 'DOC-'.uniqid(), 'branch_id' => $this->branch->id, 'reference' => $reference,
        'grn_status_id' => 1, 'created_at' => $at, 'updated_at' => $at,
    ]);
    $first = $row('PAPER-5', '2026-10-01 09:30:00');
    $second = $row('PAPER-5', '2026-10-02 10:00:00');
    $third = $row('PAPER-5', '2026-10-03 11:00:00');
    $blank = $row('', '2026-10-04 12:00:00');

    $migration->up();

    expect(DB::table('grns')->whereIn('id', [$first, $second, $third, $blank])->orderBy('id')->pluck('reference')->all())
        ->toBe(['PAPER-5', 'PAPER-5-2', 'PAPER-5-3', null])
        ->and((string) DB::table('grns')->where('id', $second)->value('grn_date'))->toStartWith('2026-10-02');
    expect(fn () => DB::table('grns')->where('id', $third)->update(['reference' => 'PAPER-5']))->toThrow(Illuminate\Database\QueryException::class);
});
