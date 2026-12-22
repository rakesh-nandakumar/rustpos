<?php

use App\Support\Visvams\CatalogueSource;
use Illuminate\Support\Facades\File;

/** Loaded once: the product file is 30 MB. */
function visvamsSource(): CatalogueSource
{
    static $source = null;

    return $source ??= CatalogueSource::load();
}

/** @return array<string, mixed> */
function visvamsRow(string $sku): array
{
    foreach (visvamsSource()->products as $product) {
        if ($product['sku'] === $sku) {
            return $product;
        }
    }

    throw new RuntimeException("No VISVAM row with SKU {$sku}.");
}

it('reads every supplier and product, one product per source row, each with its one supplier', function (): void {
    $source = visvamsSource();

    expect($source->suppliers)->toHaveCount(547)
        ->and($source->products)->toHaveCount(43917)
        ->and($source->departments())->toBe(['General', 'Default Department'])
        ->and(array_unique(array_column($source->products, 'sku')))->toHaveCount(43917)
        ->and(array_diff(array_unique(array_column($source->products, 'supplier_code')), array_keys($source->suppliers)))->toBe([])
        ->and(count(array_unique(array_column($source->products, 'supplier_code'))))->toBe(528)
        ->and(array_column($source->products, 'row'))->toBe(range(1, 43917));

    // The same goods from two suppliers stay two products with their own codes.
    $sameName = array_filter($source->products, fn (array $p): bool => $p['name'] === 'ODIRIS SPARE BLADE B5');
    expect(count($sameName))->toBeGreaterThan(1)
        ->and(count(array_unique(array_column($sameName, 'sku'))))->toBe(count($sameName));
});

it('keeps supplier master fields as printed, without the legacy placeholders', function (): void {
    $suppliers = visvamsSource()->suppliers;

    expect($suppliers['SUP0007'])->toMatchArray([
        'name' => 'WIJETHUNGA ENTERPRISES', 'category' => 'ASSORTED', 'city' => 'KULIYAPITIYA',
        'contact_person' => 'MR.NADUN SHANAKA', 'phone' => '0767512557 /5656411', 'fax' => null, 'credit_days' => 50,
    ])->and($suppliers['SUP0001'])->toMatchArray([
        'name' => 'SOMA TRADING', 'category' => 'AQURIUM ITEMS', 'city' => 'COL-13', 'contact_person' => null,
    ])->and($suppliers['SUP0004']['city'])->toBeNull()
        ->and($suppliers['SUP0002']['contact_person'])->toBeNull()
        ->and($suppliers['SUP0004']['original']['city'])->toBe('DEF');
});

it('completes supplier names the product report cut off from the supplier master', function (): void {
    $row = visvamsRow('4796015880039');

    expect($row['supplier_code'])->toBe('SUP0259')
        ->and(visvamsSource()->suppliers['SUP0259']['name'])->toBe('THAI ROSE MARKETING (PVT) LTD')
        ->and($row['flags'])->toContain('supplier_name_completed')
        ->and($row['original']['supplier_name'])->toBe('THAI ROSE MARKETING (PVT) L');
});

it('maps prices and stock exactly, holding back what cannot be real stock', function (): void {
    $priced = visvamsRow('4791111155159');
    expect($priced)->toMatchArray([
        'name' => 'GOYA SECRET CRUSH BODY MIST 100ML', 'selling_price' => 790.0, 'cost' => 671.74,
        'department' => 'Default Department', 'main_category' => 'Default Main Category', 'sub_category' => 'After Shave',
    ]);

    // Leading zeros and odd legacy codes are kept as the code itself.
    expect(collect(visvamsSource()->products)->filter(fn (array $p): bool => (bool) preg_match('/^0\d+$/', $p['sku']))->count())->toBe(214);

    $outlier = visvamsRow('4792037313258');
    expect($outlier['quantity'])->toBe(4172037313214.0)
        ->and($outlier['opening_quantity'])->toBe(0.0)
        ->and($outlier['flags'])->toContain('quantity_outlier_held');

    $negative = collect(visvamsSource()->products)->firstWhere('quantity', '<', 0);
    expect($negative['opening_quantity'])->toBe(0.0)->and($negative['flags'])->toContain('negative_quantity_not_posted');

    $discount = visvamsRow('ST359');
    expect($discount['selling_price'])->toBe(0.5)
        ->and($discount['original']['fixed_discount'])->toEqual(5)
        ->and($discount['max_discount'])->toBe(0.0)
        ->and($discount['flags'])->toContain('discount_above_selling_price');

    $opening = collect(visvamsSource()->products)->where('opening_quantity', '>', 0);
    expect($opening)->toHaveCount(11992)
        ->and(round($opening->sum('opening_quantity'), 2))->toBe(140694.75);
});

it('gives a duplicate or missing item code a SKU of its own and no barcode', function (): void {
    $first = visvamsRow('CT 324');
    $second = visvamsRow('CT 324-2');

    expect($first)->toMatchArray(['barcode' => 'CT 324', 'name' => 'COTTON TREADS 324', 'flags' => ['no_selling_price', 'no_cost']])
        ->and($second['barcode'])->toBeNull()
        ->and($second['name'])->toBe('COTTON TREADS 040')
        ->and($second['flags'])->toContain('item_code_duplicate');

    $missing = collect(visvamsSource()->products)->first(fn (array $p): bool => in_array('item_code_missing', $p['flags'], true));
    expect($missing['sku'])->toBe("VISVAM-NOCODE-{$missing['row']}")
        ->and($missing['barcode'])->toBeNull()
        ->and($missing['name'])->toBe('GOREE WHITENING LOTION');
});

it('refuses files that differ from the reviewed data set', function (): void {
    $dir = storage_path('framework/testing/visvams-'.uniqid());
    File::ensureDirectoryExists($dir);

    try {
        foreach (array_keys(CatalogueSource::FILES) as $file) {
            File::copy(database_path("data/visvam-traders/{$file}"), "{$dir}/{$file}");
        }
        file_put_contents("{$dir}/".CatalogueSource::SUPPLIERS, str_replace('SOMA TRADING', 'SOMA TRADERS', file_get_contents("{$dir}/".CatalogueSource::SUPPLIERS)));

        expect(fn () => CatalogueSource::load($dir))->toThrow(RuntimeException::class, 'differs from the reviewed file');

        unlink("{$dir}/".CatalogueSource::PRODUCTS);
        expect(fn () => CatalogueSource::load($dir))->toThrow(RuntimeException::class);
    } finally {
        File::deleteDirectory($dir);
    }
});
