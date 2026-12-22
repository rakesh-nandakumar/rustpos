<?php

use App\Filament\Support\ProductSelect;
use App\Filament\Support\RelationSelect;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Lookups\UnitOfMeasure;
use Database\Seeders\LookupSeeder;

/**
 * A scanned SKU or barcode must find its product wherever a product field is
 * searched — the ~12 repeater/standalone product pickers across Invoice, GRN,
 * Returns, Stock Adjustment/Transfer, Damage, Barcode Labels and Bundles all
 * route through {@see ProductSelect}, which is a thin wrapper over
 * {@see RelationSelect} adding sku/barcode to the search. These tests exercise
 * the query {@see Select::getSearchResults()} actually runs, not a mocked
 * closure — the same code path a real form field's search box calls.
 */
beforeEach(function (): void {
    (new LookupSeeder)->run();
});

function selectProduct(string $sku, ?string $barcode = null, bool $active = true): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'PSEL'], ['name' => 'PSEL', 'is_active' => true]);

    return Product::create([
        'name' => 'Widget '.uniqid(),
        'sku' => $sku,
        'barcode' => $barcode,
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_active' => $active,
    ]);
}

it('finds a product by an exact barcode match', function (): void {
    $product = selectProduct('SKU-BC-1', '9781234567897');
    selectProduct('SKU-BC-2', '5000000000000');

    $results = ProductSelect::standalone()->getSearchResults('9781234567897');

    expect($results)->toHaveKey($product->id)
        ->and($results)->toHaveCount(1);
});

it('finds a product by an exact sku match', function (): void {
    $product = selectProduct('SKU-UNIQUE-1');

    $results = ProductSelect::standalone()->getSearchResults('SKU-UNIQUE-1');

    expect($results)->toHaveKey($product->id);
});

it('still finds a product by a name fragment', function (): void {
    $main = MainCategory::firstOrCreate(['sort_code' => 'PSEL'], ['name' => 'PSEL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Cordless Drill 18V', 'sku' => 'SKU-NAME-1',
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true,
    ]);

    $results = ProductSelect::standalone()->getSearchResults('cordless');

    expect($results)->toHaveKey($product->id);
});

it('respects a callers own query scoping alongside the extra search columns', function (): void {
    // Mirrors InvoiceResource/GrnResource: modifyQueryUsing restricts to
    // active products. The OR-grouped sku/barcode search must not escape
    // that scope — a barcode match on an inactive product must still be
    // excluded, exactly as a name match already is.
    $inactive = selectProduct('SKU-INACTIVE', '1112223334445', active: false);

    $select = ProductSelect::standalone(
        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
    );

    expect($select->getSearchResults('1112223334445'))->not->toHaveKey($inactive->id);
});

it('returns only the product whose barcode field exactly matches a typed short code', function (): void {
    // The short-code rule: `barcode` holds physical barcodes AND the short
    // codes operators type by hand. Typing "RR" must land on the product
    // whose existing barcode field is exactly "RR" — a product whose NAME
    // merely contains "rr" (Strawberry) must not share the result, let
    // alone outrank it.
    $main = MainCategory::firstOrCreate(['sort_code' => 'PSEL'], ['name' => 'PSEL', 'is_active' => true]);
    $exact = selectProduct('SKU-RR-1', 'RR');
    Product::create([
        'name' => 'Strawberry Jam', 'sku' => 'SKU-STRAW-1', 'barcode' => null,
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true,
    ]);

    $results = ProductSelect::standalone()->getSearchResults('RR');

    expect($results)->toHaveCount(1)
        ->and($results)->toHaveKey($exact->id)
        ->and(array_key_first($results))->toBe($exact->id);
});

it('ranks an identifier prefix match above a product-name substring match', function (): void {
    // No exact identifier here, so the full ranked list is returned: the
    // product whose SKU starts with "rice" must come first, the product
    // whose name merely contains it (Golden Rice) below.
    $main = MainCategory::firstOrCreate(['sort_code' => 'PSEL'], ['name' => 'PSEL', 'is_active' => true]);
    $bySku = selectProduct('RICE01');
    $byName = Product::create([
        'name' => 'Golden Rice', 'sku' => 'SKU-RICE-2', 'barcode' => null,
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true,
    ]);

    $results = ProductSelect::standalone()->getSearchResults('rice');

    expect(array_key_first($results))->toBe($bySku->id)
        ->and($results)->toHaveKey($byName->id);
});

it('leaves every other RelationSelect::standalone caller searching its title attribute only', function (): void {
    // The no-regression guard: RelationSelect's new searchColumns parameter
    // is opt-in. Every existing caller (categories, branches, units, lots,
    // …) that never passed it must keep matching on name alone — the whole
    // point of a thin wrapper for products, rather than changing the shared
    // default.
    $category = MainCategory::create(['name' => 'Hardware', 'sort_code' => 'HW', 'is_active' => true]);

    $select = RelationSelect::standalone(name: 'main_category_id', modelClass: MainCategory::class, titleAttribute: 'name');

    expect($select->getSearchResults('Hardware'))->toHaveKey($category->id);
    // A main category has no sku/barcode column at all — searching one
    // would be a SQL error if the OR-group ever leaked into a caller that
    // did not ask for it, which is exactly what this asserts against by not
    // throwing.
});
