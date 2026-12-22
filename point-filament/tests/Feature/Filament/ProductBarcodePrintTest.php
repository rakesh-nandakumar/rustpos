<?php

use App\Filament\Resources\BarcodeLabelResource\Pages\ListBarcodeLabels;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Support\LabelPrintOptions;
use App\Http\Controllers\BarcodeLabelPrintController;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Support\ProductPrintLabel;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Js;
use Livewire\Livewire;

/**
 * Printing a product's barcode from the Products list.
 *
 * It is the Barcode Labels "Print" (Inventory), pointed at products: the same
 * dialog (label size, copies of each, show price), the same code assembling the
 * same sheet, the same layout. These tests do not only check that the product
 * print works - they put it next to a Barcode Labels print and check the two
 * are the same document, so the day one drifts from the other a test says so.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/** A signed-in user at a branch, able to open the Products list (and whatever else is named). */
function pbpSignIn(string ...$extraPermissions): array
{
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);

    $user = userWithPermissions('isms_products.access', ...$extraPermissions);
    $user->warehouses()->attach($branch->id);
    test()->actingAs($user);

    return [$user, $branch];
}

function pbpProduct(array $overrides = []): Product
{
    static $seq = 0;
    $seq++;

    $main = MainCategory::firstOrCreate(['sort_code' => 'PBP'], ['name' => 'Print Test', 'is_active' => true]);

    return Product::create(array_merge([
        'name' => "Print Product {$seq}",
        'sku' => sprintf('PBP-GEN-%03d', $seq),
        'barcode' => sprintf('479100000%04d', $seq),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::firstOrCreate(['code' => 'EACH'], ['name' => 'Each', 'is_active' => true, 'sort_order' => 1])->id,
        'is_active' => true,
    ], $overrides));
}

/** A sellable lot, optionally back-dated so "newest" is unambiguous. */
function pbpLot(Product $product, Branch $branch, float $price, ?DateTimeInterface $receivedAt = null): StockBatch
{
    static $seq = 0;
    $seq++;

    $lot = StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => "PBP-LOT-{$seq}",
        'received_quantity' => 5,
        'available_quantity' => 5,
        'sale_price' => $price,
        'batch_cost' => $price / 2,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    if ($receivedAt !== null) {
        $lot->forceFill(['created_at' => $receivedAt])->save();
    }

    return $lot;
}

/**
 * A field's helper text as plain words. Filament v5 keeps it as a small Text
 * component in the field's "below content", so it is read back from there.
 */
function pbpHelperText($field): string
{
    $html = $field->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)?->toHtmlString()?->toHtml() ?? '';

    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
}

/**
 * Assert that the currently mounted dialog asks the Barcode Labels print's three
 * questions, field for field: what each is, what it is called, whether it is
 * required, its choices and limits, its helper text. Run against both screens'
 * dialogs, so passing here means the same dialog on both.
 */
function pbpAssertPrintDialog($test): void
{
    $test
        ->assertSchemaComponentExists('size', null, fn ($field): bool => $field instanceof Select
            && $field->getLabel() === 'Label size'
            && $field->isRequired()
            && $field->getOptions() === BarcodeLabelPrintController::sizeOptions())
        ->assertSchemaComponentExists('copies', null, fn ($field): bool => $field instanceof TextInput
            && $field->getLabel() === 'Copies of each'
            && $field->isRequired()
            && $field->isNumeric()
            && $field->getMinValue() == 1
            && $field->getMaxValue() == BarcodeLabelPrintController::MAX_COPIES)
        ->assertSchemaComponentExists('show_price', null, fn ($field): bool => $field instanceof Toggle
            && $field->getLabel() === 'Show price on label'
            && pbpHelperText($field) === 'On: the price prints under the barcode. Off: the label carries no price — a scan is the only way to know it.')
        // Nothing else is asked.
        ->assertSchemaComponentDoesNotExist('manual_price')
        // ... and the answers start where the label print's do.
        ->assertSchemaStateSet(['size' => null, 'copies' => 1, 'show_price' => true]);
}

/** The print sheet's URL, as the dialog builds it. */
function pbpSheetUrl(array $ids, string $size = '50x25', int|string $copies = 1, int $showPrice = 1): string
{
    return tenantUrl('/products/barcodes/print?'.http_build_query([
        'ids' => implode(',', $ids),
        'size' => $size,
        'copies' => $copies,
        'show_price' => $showPrice,
    ]));
}

/** How many physical labels a sheet carries. */
function pbpLabelCount(string $html): int
{
    return substr_count($html, '<div class="label">');
}

/** The sheet's <style> block: every layout rule for the chosen stock. */
function pbpCss(string $html): string
{
    preg_match('/<style>.*?<\/style>/s', $html, $m);

    return $m[0] ?? '';
}

/**
 * The class attributes, in order, of the first label: its structure with the
 * words taken out. The first label runs from its opening tag to the next one's,
 * so a sheet needs at least two labels (copies >= 2) to be measured this way.
 */
function pbpLabelStructure(string $html): array
{
    $labels = explode('<div class="label">', $html);

    preg_match_all('/class="([^"]+)"/', $labels[1] ?? '', $classes);

    return $classes[1];
}

/** What the sheet's toolbar says, as plain text: "1 label × 3 copies — 100 × 50 mm roll ...". */
function pbpToolbarText(string $html): string
{
    preg_match('/<div class="toolbar">(.*?)<div class="sheet">/s', $html, $m);

    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1] ?? ''))));
}

// ── The dialog ────────────────────────────────────────────────────────────

describe('the Print dialog', function (): void {
    beforeEach(function (): void {
        [$this->user, $this->branch] = pbpSignIn();
        $this->product = pbpProduct();
    });

    it('is a Print button on the card, in place of Download', function (): void {
        Livewire::test(ListProducts::class)
            ->assertActionExists('printBarcode')
            ->assertActionHasLabel('printBarcode', 'Print')
            ->assertActionHasIcon('printBarcode', Heroicon::OutlinedPrinter)
            ->assertSee('Print')
            ->assertSeeHtml('printBarcode')
            // The old download flow and its two dialogs are gone.
            ->assertDontSee('Download Barcode Options')
            ->assertDontSee('Number of copies')
            ->assertDontSee('Select Price Source')
            ->assertDontSeeHtml('openDownloadModal');
    });

    it('is on the View barcode dialog too, so there is one way to print', function (): void {
        $html = Livewire::test(ListProducts::class)->html();

        // Once on the card, once in that card's View dialog.
        expect(substr_count($html, 'printBarcode'))->toBe(2);
        expect($html)->not->toContain('Download PNG');
    });

    it('asks the three questions the Barcode Labels print asks, with the same defaults', function (): void {
        $dialog = Livewire::test(ListProducts::class)
            ->mountAction('printBarcode', ['product' => $this->product->id])
            ->assertActionMounted('printBarcode');

        pbpAssertPrintDialog($dialog);
    });

    it('is the same dialog as Barcode Labels\' Print, not a lookalike', function (): void {
        // The two screens must define the dialog in one place. Open both and
        // compare what an operator sees: label, icon, fields, helper text,
        // defaults.
        $label = BarcodeLabel::create([
            'code' => 'LBL-PBP-1',
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'quantity' => 1,
            'base_quantity' => 1,
            'unit_id' => $this->product->base_unit_id,
        ]);

        $labeller = userWithPermissions('inventory_barcode_labels.access', 'inventory_barcode_labels.print');
        $labeller->warehouses()->attach($this->branch->id);
        $this->actingAs($labeller);

        $print = TestAction::make('print')->table($label);

        $labelsDialog = Livewire::test(ListBarcodeLabels::class)
            ->assertActionHasLabel($print, 'Print')
            ->assertActionHasIcon($print, Heroicon::OutlinedPrinter)
            ->mountAction($print);

        // The very same checks that pass for the product dialog above.
        pbpAssertPrintDialog($labelsDialog);

        // ... and both build theirs from the one definition.
        expect(collect(LabelPrintOptions::schema())->map(fn ($field) => $field->getName())->all())
            ->toBe(['size', 'copies', 'show_price']);
    });

    it('lists the same label stock', function (): void {
        $options = BarcodeLabelPrintController::sizeOptions();

        expect($options)->toHaveKeys(['38x25', '50x25', '60x40', '100x50', 'a4']);

        // Whatever the Barcode Labels print offers, this offers: the Select is built from it.
        $size = collect(LabelPrintOptions::schema())->first(fn ($field) => $field->getName() === 'size');

        expect($size->getOptions())->toBe($options);
    });

    it('requires a label size and a number of copies, like the label print', function (): void {
        Livewire::test(ListProducts::class)
            ->callAction('printBarcode', data: ['size' => null, 'copies' => null], arguments: ['product' => $this->product->id])
            ->assertHasActionErrors(['size' => ['required'], 'copies' => ['required']])
            ->assertNoJs();
    });

    it('holds copies to the label print\'s limits', function (int|string $copies, string $rule): void {
        Livewire::test(ListProducts::class)
            ->callAction('printBarcode', data: ['size' => '50x25', 'copies' => $copies], arguments: ['product' => $this->product->id])
            ->assertHasActionErrors(['copies' => [$rule]])
            ->assertNoJs();
    })->with([
        'zero' => [0, 'min'],
        'negative' => [-3, 'min'],
        'over the ceiling' => [BarcodeLabelPrintController::MAX_COPIES + 1, 'max'],
    ]);

    it('opens the label sheet in a new tab with the answers given', function (): void {
        $url = route('products.barcodes.print', [
            'ids' => (string) $this->product->id,
            'size' => '50x25',
            'copies' => 3,
            'show_price' => 0,
        ]);

        Livewire::test(ListProducts::class)
            ->callAction('printBarcode', data: ['size' => '50x25', 'copies' => 3, 'show_price' => false], arguments: ['product' => $this->product->id])
            ->assertHasNoActionErrors()
            ->assertJs('window.open('.Js::from($url).", '_blank')");
    });

    it('turns the price on by default, as the label print does', function (): void {
        $url = route('products.barcodes.print', [
            'ids' => (string) $this->product->id,
            'size' => '38x25',
            'copies' => 1,
            'show_price' => 1,
        ]);

        Livewire::test(ListProducts::class)
            ->callAction('printBarcode', data: ['size' => '38x25', 'copies' => 1, 'show_price' => true], arguments: ['product' => $this->product->id])
            ->assertJs('window.open('.Js::from($url).", '_blank')");
    });

    it('says so, and opens nothing, when the product cannot be found', function (): void {
        Livewire::test(ListProducts::class)
            ->callAction('printBarcode', data: ['size' => '50x25', 'copies' => 1], arguments: ['product' => 987654])
            ->assertNotified('Nothing to print')
            ->assertNoJs();
    });

    it('says so, and opens nothing, for a product with neither a barcode nor a SKU', function (): void {
        $this->product->forceFill(['barcode' => null, 'sku' => ''])->saveQuietly();

        Livewire::test(ListProducts::class)
            ->callAction('printBarcode', data: ['size' => '50x25', 'copies' => 1], arguments: ['product' => $this->product->id])
            ->assertNotified('Nothing to print')
            ->assertNoJs();
    });

    it('will not print a Packaging & Add-ons item, which the Products list never shows', function (): void {
        $packaging = MainCategory::create(['name' => 'Packaging & Add-ons', 'sort_code' => MainCategory::SYSTEM_PACKAGING, 'is_active' => true, 'is_system' => true]);
        $bag = pbpProduct(['main_category_id' => $packaging->id]);

        Livewire::test(ListProducts::class)
            ->callAction('printBarcode', data: ['size' => '50x25', 'copies' => 1], arguments: ['product' => $bag->id])
            ->assertNotified('Nothing to print')
            ->assertNoJs();
    });
});

// ── The sheet ─────────────────────────────────────────────────────────────

describe('bulk printing from the filtered Products table', function (): void {
    beforeEach(function (): void {
        [$this->user, $this->branch] = pbpSignIn();
        $this->gold = pbpProduct(['name' => 'Gold Ring']);
        $this->silver = pbpProduct(['name' => 'Silver Ring']);
        $this->chain = pbpProduct(['name' => 'Gold Chain']);
    });

    it('prints all matching pages and excludes products outside the name filter', function (): void {
        $url = route('products.barcodes.print', [
            'ids' => $this->chain->id.','.$this->gold->id,
            'size' => '50x25', 'copies' => 1, 'show_price' => 0, 'counts' => '3,3',
        ]);

        Livewire::test(ListProducts::class)
            ->filterTable('name', ['value' => 'Gold'])
            ->callAction(TestAction::make('printFilteredBarcodes')->table(), data: [
                'quantity_mode' => 'fixed', 'fixed_copies' => 3,
                'size' => '50x25', 'show_price' => false,
            ])
            ->assertHasNoActionErrors()
            ->assertJs('window.open('.Js::from($url).", '_blank')");

        $html = $this->get(tenantUrl('/products/barcodes/print?'.http_build_query([
            'ids' => $this->chain->id.','.$this->gold->id,
            'size' => '50x25', 'counts' => '3,3',
        ])))->assertOk()->getContent();

        expect(pbpLabelCount($html))->toBe(6);
    });

    it('uses whole active stock and skips zero-stock products', function (): void {
        BranchStock::create(['branch_id' => $this->branch->id, 'product_id' => $this->gold->id, 'quantity' => 2.9]);
        BranchStock::create(['branch_id' => $this->branch->id, 'product_id' => $this->silver->id, 'quantity' => 1]);

        $url = route('products.barcodes.print', [
            'ids' => $this->gold->id.','.$this->silver->id,
            'size' => '38x25', 'copies' => 1, 'show_price' => 1, 'counts' => '2,1',
        ]);

        Livewire::test(ListProducts::class)
            ->callAction(TestAction::make('printFilteredBarcodes')->table(), data: [
                'quantity_mode' => 'stock', 'size' => '38x25', 'show_price' => true,
            ])
            ->assertHasNoActionErrors()
            ->assertJs('window.open('.Js::from($url).", '_blank')");

        $html = $this->get(tenantUrl('/products/barcodes/print?'.http_build_query([
            'ids' => $this->gold->id.','.$this->silver->id,
            'size' => '38x25', 'counts' => '2,1',
        ])))->assertOk()->getContent();

        expect(pbpLabelCount($html))->toBe(3);
    });

    it('honors the barcode filter', function (): void {
        $url = route('products.barcodes.print', [
            'ids' => (string) $this->silver->id,
            'size' => '38x25', 'copies' => 1, 'show_price' => 1, 'counts' => '1',
        ]);

        Livewire::test(ListProducts::class)
            ->filterTable('barcode', ['value' => $this->silver->barcode])
            ->callAction(TestAction::make('printFilteredBarcodes')->table(), data: [
                'quantity_mode' => 'one', 'size' => '38x25', 'show_price' => true,
            ])
            ->assertHasNoActionErrors()
            ->assertJs('window.open('.Js::from($url).", '_blank')");
    });

    it('rejects malformed or oversized bulk copy counts', function (): void {
        $base = ['ids' => $this->gold->id.','.$this->silver->id, 'size' => '50x25'];

        $this->get(tenantUrl('/products/barcodes/print?'.http_build_query([...$base, 'counts' => '2'])))->assertNotFound();
        $this->get(tenantUrl('/products/barcodes/print?'.http_build_query([...$base, 'counts' => '2,201'])))->assertNotFound();

        for ($i = 0; $i < 9; $i++) {
            pbpProduct(['name' => "Extra {$i}"]);
        }

        $ids = Product::query()->pluck('id')->all();
        $this->get(pbpSheetUrl($ids, '50x25', 200))->assertNotFound();
    });

    it('warns explicitly when no filter is applied', function (): void {
        $page = Livewire::test(ListProducts::class)->instance();
        $action = collect($page->getTable()->getHeaderActions())
            ->first(fn ($action): bool => $action->getName() === 'printFilteredBarcodes');

        expect($page->hasBarcodePrintFilter())->toBeFalse()
            ->and($action->getModalDescription())->toContain('No filter is applied');
    });

    it('blocks a run above the total label limit', function (): void {
        for ($i = 0; $i < 8; $i++) {
            pbpProduct(['name' => "Extra {$i}"]);
        }

        Livewire::test(ListProducts::class)
            ->callAction(TestAction::make('printFilteredBarcodes')->table(), data: [
                'quantity_mode' => 'fixed', 'fixed_copies' => 200,
                'size' => '50x25', 'show_price' => true,
            ])
            ->assertNotified('Cannot print this run')
            ->assertNoJs();
    });
});

describe('the label sheet', function (): void {
    beforeEach(function (): void {
        [$this->user, $this->branch] = pbpSignIn();
        $this->product = pbpProduct(['name' => 'Gold Ring']);
    });

    it('is the Barcode Labels print sheet, drawing the product\'s barcode', function (): void {
        $html = $this->get(pbpSheetUrl([$this->product->id]))
            ->assertOk()
            ->assertViewIs('barcode-labels.print')
            ->assertSee('Gold Ring')
            ->assertSee($this->product->barcode)
            ->getContent();

        // The barcode itself: an inline SVG, inlined as the label print does.
        expect($html)->toContain('<svg');
        expect(pbpLabelCount($html))->toBe(1);
    });

    it('prints the Zebra label in pure black, with bars in whole printer dots', function (): void {
        $this->product->forceFill(['barcode' => 'STA250'])->saveQuietly();

        $zebra = $this->get(pbpSheetUrl([$this->product->id], 'zebra_gt800_3up'))->assertOk()->getContent();
        $roll = $this->get(pbpSheetUrl([$this->product->id], '50x25'))->assertOk()->getContent();

        // Anything but #000 is dithered into dots by a thermal printhead.
        expect(pbpCss($zebra))->toMatch('/\.label-inner \*\s*\{\s*color: #000 !important;/')
            ->and($zebra)->toContain('viewBox="0 0 224.')
            ->and(pbpCss($roll))->not->toContain('#000 !important')
            ->and($roll)->toContain('<desc>STA250</desc>');
    });

    it('falls back to the SKU when the product has no barcode of its own', function (): void {
        $this->product->forceFill(['barcode' => null])->saveQuietly();

        $this->get(pbpSheetUrl([$this->product->id]))
            ->assertOk()
            ->assertSee($this->product->sku);
    });

    it('prints one label for every copy, of every product', function (): void {
        $second = pbpProduct(['name' => 'Silver Chain']);

        $html = $this->get(pbpSheetUrl([$this->product->id, $second->id], '38x25', 3))->assertOk()->getContent();

        expect(pbpLabelCount($html))->toBe(6)
            ->and(substr_count($html, 'Gold Ring'))->toBeGreaterThanOrEqual(3)
            ->and(substr_count($html, 'Silver Chain'))->toBeGreaterThanOrEqual(3);
    });

    it('numbers each copy in print order on the preview only', function (): void {
        $second = pbpProduct(['name' => 'Silver Chain']);
        $url = tenantUrl('/products/barcodes/print?'.http_build_query([
            'ids' => $this->product->id.','.$second->id,
            'counts' => '2,1', 'size' => '50x25',
        ]));

        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('/<span class="print-order" aria-label="Print order (\d+)">(\d+)<\/span>\s*.*?<div class="name">\s*([^<]+)\s*<\/div>/s', $html, $matches, PREG_SET_ORDER);

        expect(array_map(fn (array $match): array => [(int) $match[1], (int) $match[2], trim($match[3])], $matches))
            ->toBe([[1, 1, 'Gold Ring'], [2, 2, 'Gold Ring'], [3, 3, 'Silver Chain']]);
        expect($html)->toMatch('/@media print\s*\{.*?\.print-order\s*\{\s*display:\s*none;/s');
    });

    it('says how many labels and copies on the toolbar, like the label print', function (): void {
        $html = $this->get(pbpSheetUrl([$this->product->id], '100x50', 3))->assertOk()->getContent();

        expect(pbpToolbarText($html))->toContain('1 label × 3 copies — 100 × 50 mm roll');
    });

    it('lays out on the stock that was picked', function (): void {
        $roll = $this->get(pbpSheetUrl([$this->product->id], '100x50'))->assertOk()->getContent();
        $a4 = $this->get(pbpSheetUrl([$this->product->id], 'a4'))->assertOk()->getContent();

        // A roll label is a page of its own; A4 is a three-across sheet.
        expect($roll)->toContain('size: 100mm 50mm')
            ->and($roll)->toContain('page-break-after: always')
            ->and($a4)->toContain('size: A4')
            ->and($a4)->toContain('grid-template-columns: repeat(3, 70mm)');
    });

    it('holds copies to the same limits as the label print', function (): void {
        // Blank, zero, negative and junk are one label; the ceiling is the ceiling.
        foreach (['', '0', '-4', 'lots'] as $junk) {
            expect(pbpLabelCount($this->get(pbpSheetUrl([$this->product->id], '38x25', $junk))->assertOk()->getContent()))->toBe(1, "copies={$junk}");
        }

        expect(pbpLabelCount($this->get(pbpSheetUrl([$this->product->id], '38x25', 99999))->assertOk()->getContent()))
            ->toBe(BarcodeLabelPrintController::MAX_COPIES);
    });

    describe('the price', function (): void {
        it('is the price on the card, when the price is asked for', function (): void {
            pbpLot($this->product, $this->branch, 425);

            $sheet = $this->get(pbpSheetUrl([$this->product->id], '50x25', 1, 1))->assertOk()->getContent();

            expect($sheet)->toContain('class="price"')->and($sheet)->toContain('425.00');

            // ... which is exactly what the card shows.
            $this->get(tenantUrl('/app/products'))->assertOk()->assertSee('425.00');
        });

        it('is left off when "Show price on label" is off', function (): void {
            pbpLot($this->product, $this->branch, 425);

            $sheet = $this->get(pbpSheetUrl([$this->product->id], '50x25', 1, 0))->assertOk()->getContent();

            expect($sheet)->not->toContain('class="price"')->and($sheet)->not->toContain('425.00');
        });

        it('is the latest lot\'s price when a batch-tracked product has several, as on the card', function (): void {
            $batched = pbpProduct(['name' => 'Batched Item', 'is_batch_tracked' => true]);
            pbpLot($batched, $this->branch, 100, now()->subDay());
            pbpLot($batched, $this->branch, 150);

            $sheet = $this->get(pbpSheetUrl([$batched->id]))->assertOk()->getContent();

            expect($sheet)->toContain('150.00')->and($sheet)->not->toContain('100.00');

            // The card: the latest price big, the range small.
            $this->get(tenantUrl('/app/products'))->assertOk()->assertSee('150.00')->assertSee('100.00 – 150.00');
        });

        it('is left out, rather than invented, for a product with nothing on the shelf', function (): void {
            $sheet = $this->get(pbpSheetUrl([$this->product->id], '50x25', 1, 1))->assertOk()->getContent();

            expect($sheet)->not->toContain('class="price"');
        });
    });

    describe('is exactly the sheet a Barcode Labels print produces', function (): void {
        beforeEach(function (): void {
            // A Barcode Labels print needs its own grant and a label to print.
            $this->actingAs($printer = userWithPermissions('isms_products.access', 'inventory_barcode_labels.print'));
            $printer->warehouses()->attach($this->branch->id);

            $this->label = BarcodeLabel::create([
                'code' => 'LBL-PBP-2',
                'label_name' => 'Gold Ring',
                'product_id' => $this->product->id,
                'branch_id' => $this->branch->id,
                'quantity' => 1,
                'base_quantity' => 1,
                'unit_id' => $this->product->base_unit_id,
            ]);
        });

        it('with the same layout rules for every label stock', function (string $size): void {
            $product = $this->get(pbpSheetUrl([$this->product->id], $size, 2, 0))->assertOk()->getContent();
            $label = $this->get(tenantUrl('/barcode-labels/print?'.http_build_query([
                'ids' => $this->label->id, 'size' => $size, 'copies' => 2, 'show_price' => 0,
            ])))->assertOk()->getContent();

            // The whole stylesheet - @page, grid, rotation, fonts, barcode size.
            expect(pbpCss($product))->not->toBe('')->and(pbpCss($product))->toBe(pbpCss($label));
        })->with(['38x25', '50x25', '60x40', '100x50', 'a4']);

        it('with the same label, piece for piece', function (): void {
            $product = $this->get(pbpSheetUrl([$this->product->id], '50x25', 2, 0))->assertOk()->getContent();
            $label = $this->get(tenantUrl('/barcode-labels/print?'.http_build_query([
                'ids' => $this->label->id, 'size' => '50x25', 'copies' => 2, 'show_price' => 0,
            ])))->assertOk()->getContent();

            // Same count of labels, and inside each the same pieces in the same order.
            expect(pbpLabelCount($product))->toBe(pbpLabelCount($label))->toBe(2);
            expect(pbpLabelStructure($product))->not->toBe([])->toBe(pbpLabelStructure($label));
        });

        it('numbers barcode label copies in the same preview order', function (): void {
            $html = $this->get(tenantUrl('/barcode-labels/print?'.http_build_query([
                'ids' => $this->label->id, 'size' => 'a4', 'copies' => 2,
            ])))->assertOk()->getContent();

            preg_match_all('/<span class="print-order" aria-label="Print order (\d+)">(\d+)<\/span>/', $html, $matches, PREG_SET_ORDER);
            expect(array_map(fn (array $match): array => [(int) $match[1], (int) $match[2]], $matches))
                ->toBe([[1, 1], [2, 2]]);
            expect($html)->toMatch('/@media print\s*\{.*?\.print-order\s*\{\s*display:\s*none;/s');
        });

        it('with the same toolbar and the same auto-print', function (): void {
            $product = $this->get(pbpSheetUrl([$this->product->id], '60x40', 4, 0))->assertOk()->getContent();
            $label = $this->get(tenantUrl('/barcode-labels/print?'.http_build_query([
                'ids' => $this->label->id, 'size' => '60x40', 'copies' => 4, 'show_price' => 0,
            ])))->assertOk()->getContent();

            expect(pbpToolbarText($product))->toContain('1 label × 4 copies — 60 × 40 mm roll')
                ->and(pbpToolbarText($product))->toBe(pbpToolbarText($label));
            expect($product)->toContain('window.print()')->and($label)->toContain('window.print()');
        });

        it('because both are made by the same view', function (): void {
            $this->get(pbpSheetUrl([$this->product->id]))->assertViewIs('barcode-labels.print');
            $this->get(tenantUrl('/barcode-labels/print?ids='.$this->label->id.'&size=50x25&copies=1'))->assertViewIs('barcode-labels.print');
        });
    });

    describe('access', function (): void {
        it('is closed to a guest', function (): void {
            auth()->logout();

            $this->get(pbpSheetUrl([$this->product->id]))->assertRedirect();
        });

        it('is closed to a user who cannot open the Products list', function (): void {
            $this->actingAs(userWithPermissions('pos.access'));

            $this->get(pbpSheetUrl([$this->product->id]))->assertForbidden();
        });

        it('finds nothing for a size that does not exist, or no products', function (): void {
            $this->get(pbpSheetUrl([$this->product->id], 'huge'))->assertNotFound();
            $this->get(tenantUrl('/products/barcodes/print?ids='.$this->product->id))->assertNotFound();
            $this->get(tenantUrl('/products/barcodes/print?size=50x25'))->assertNotFound();
            $this->get(pbpSheetUrl([987654]))->assertNotFound();
        });

        it('finds nothing for a product the list would not show', function (): void {
            $deleted = pbpProduct();
            $deleted->delete();

            $packaging = MainCategory::create(['name' => 'Packaging & Add-ons', 'sort_code' => MainCategory::SYSTEM_PACKAGING, 'is_active' => true, 'is_system' => true]);
            $bag = pbpProduct(['main_category_id' => $packaging->id]);

            $this->get(pbpSheetUrl([$deleted->id]))->assertNotFound();
            $this->get(pbpSheetUrl([$bag->id]))->assertNotFound();
        });

        it('cannot be used to print another workspace\'s products', function (): void {
            $other = Tenant::create(['name' => 'Other Shop', 'slug' => 'other-shop-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);

            $theirs = app(CurrentContext::class)->runForTenant($other, fn () => pbpProduct(['name' => 'Their Secret']));

            $this->get(pbpSheetUrl([$theirs->id]))->assertNotFound();
        });
    });
});

// ── The pieces ────────────────────────────────────────────────────────────

describe('the shared pieces', function (): void {
    it('treats a product as the label the sheet expects', function (): void {
        pbpSignIn();
        $product = pbpProduct(['name' => 'Gold Ring', 'barcode' => '4791000000099']);

        $label = new ProductPrintLabel($product);

        expect($label->id)->toBe($product->id)
            ->and($label->code)->toBe('4791000000099')
            ->and($label->displayName())->toBe('Gold Ring')
            ->and($label->serial)->toBeNull()
            ->and($label->batch)->toBeNull();

        // With no barcode of its own it is labelled by its SKU.
        $product->forceFill(['barcode' => null])->saveQuietly();
        expect((new ProductPrintLabel($product->refresh()))->code)->toBe($product->sku);

        // With neither, there is nothing to draw.
        $product->forceFill(['sku' => ''])->saveQuietly();
        expect(ProductPrintLabel::isPrintable($product->refresh()))->toBeFalse();
    });

    it('shares one copy limit between the label print and the product print', function (): void {
        expect(BarcodeLabelPrintController::clampCopies(1))->toBe(1)
            ->and(BarcodeLabelPrintController::clampCopies('25'))->toBe(25)
            ->and(BarcodeLabelPrintController::clampCopies(0))->toBe(1)
            ->and(BarcodeLabelPrintController::clampCopies(-3))->toBe(1)
            ->and(BarcodeLabelPrintController::clampCopies(null))->toBe(1)
            ->and(BarcodeLabelPrintController::clampCopies('abc'))->toBe(1)
            ->and(BarcodeLabelPrintController::clampCopies(BarcodeLabelPrintController::MAX_COPIES + 1))
            ->toBe(BarcodeLabelPrintController::MAX_COPIES);
    });

    it('leaves the barcode images in the Products list working', function (): void {
        [$user] = pbpSignIn();
        $product = pbpProduct();

        // The thumbnails and the View dialog still hot-link these.
        $this->get(tenantUrl("/products/{$product->id}/barcode.svg"))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml');
    });
});

describe('product barcode printing from Barcode Labels', function (): void {
    beforeEach(function (): void {
        [$this->user, $this->branch] = pbpSignIn('inventory_barcode_labels.access', 'inventory_barcode_labels.print');
        $this->main = MainCategory::create(['name' => 'Other Category', 'sort_code' => 'PBO', 'is_active' => true]);
        $this->sub = SubCategory::create(['name' => 'Other Subcategory', 'sort_code' => 'PBOS', 'main_category_id' => $this->main->id, 'is_active' => true]);
        $this->apple = pbpProduct(['name' => 'Apple']);
        $this->bread = pbpProduct(['name' => 'Bread', 'main_category_id' => $this->main->id, 'sub_category_id' => $this->sub->id]);
        $this->cake = pbpProduct(['name' => 'Cake', 'main_category_id' => $this->main->id]);
    });

    it('prints every product matching categories when no individual products are selected', function (): void {
        $url = route('products.barcodes.print', [
            'ids' => (string) $this->bread->id, 'size' => '50x25', 'copies' => 1, 'show_price' => 0, 'counts' => '3',
        ]);

        Livewire::test(ListBarcodeLabels::class)
            ->callAction('printProductBarcodes', data: [
                'main_categories' => [$this->main->id], 'sub_categories' => [$this->sub->id], 'products' => [],
                'quantity_mode' => 'fixed', 'fixed_copies' => 3, 'size' => '50x25', 'show_price' => false,
            ])
            ->assertHasNoActionErrors()
            ->assertJs('window.open('.Js::from($url).", '_blank')");
    });

    it('preserves selected products from different categories when filters change', function (): void {
        $url = route('products.barcodes.print', [
            'ids' => $this->apple->id.','.$this->bread->id, 'size' => '38x25', 'copies' => 1, 'show_price' => 1, 'counts' => '1,1',
        ]);

        Livewire::test(ListBarcodeLabels::class)
            ->callAction('printProductBarcodes', data: [
                'main_categories' => [$this->main->id], 'sub_categories' => [$this->sub->id],
                'products' => [$this->apple->id, $this->bread->id], 'quantity_mode' => 'one', 'size' => '38x25', 'show_price' => true,
            ])
            ->assertHasNoActionErrors()
            ->assertJs('window.open('.Js::from($url).", '_blank')");
    });

    it('supports all products from multiple main categories without choosing products', function (): void {
        $plan = ListBarcodeLabels::productPlan([
            'main_categories' => [$this->apple->main_category_id, $this->main->id],
            'quantity_mode' => 'fixed', 'fixed_copies' => 2,
        ]);

        expect($plan['error'])->toBeNull()
            ->and($plan['ids'])->toBe([$this->apple->id, $this->bread->id, $this->cake->id])
            ->and($plan['counts'])->toBe([2, 2, 2]);
    });

    it('searches the picker by barcode and product name within the category', function (): void {
        Livewire::test(ListBarcodeLabels::class)->mountAction('printProductBarcodes')
            ->assertSchemaComponentExists('products', null, function ($select): bool {
                return array_key_exists($this->bread->id, $select->getSearchResults($this->bread->barcode))
                    && array_key_exists($this->apple->id, $select->getSearchResults('Apple'));
            });
    });

    it('rejects unavailable selections and inconsistent categories', function (): void {
        $this->bread->forceFill(['barcode' => null, 'sku' => ''])->saveQuietly();
        $plan = ListBarcodeLabels::productPlan(['products' => [$this->apple->id, $this->bread->id]]);
        expect($plan['error'])->not->toBeNull()->and($plan['ids'])->toBeEmpty();

        $plan = ListBarcodeLabels::productPlan([
            'main_categories' => [$this->apple->main_category_id], 'sub_categories' => [$this->sub->id],
        ]);
        expect($plan['error'])->not->toBeNull()->and($plan['ids'])->toBeEmpty();
    });

    it('requires both label printing and product access', function (): void {
        $user = userWithPermissions('inventory_barcode_labels.access', 'inventory_barcode_labels.print');
        $user->warehouses()->attach($this->branch->id);
        $this->actingAs($user);
        Livewire::test(ListBarcodeLabels::class)->assertActionHidden('printProductBarcodes');

        $user = userWithPermissions('inventory_barcode_labels.access', 'isms_products.access');
        $user->warehouses()->attach($this->branch->id);
        $this->actingAs($user);
        Livewire::test(ListBarcodeLabels::class)->assertActionHidden('printProductBarcodes');
    });
});
