<?php

use App\Filament\Resources\BarcodeLabelResource\Pages\CreateBarcodeLabel;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\BarcodeLabelService;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Shop-printed barcode labels: a label stands for one exact thing to sell, so
 * these cover both what may be printed (a label that would still leave the till
 * asking a question must not exist) and what a scan of one resolves to.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function labelUser(Branch $branch, string ...$extra): User
{
    $user = userWithPermissions(
        'inventory_barcode_labels.access',
        'inventory_barcode_labels.create',
        ...$extra,
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function labelProduct(array $attributes = []): Product
{
    $main = MainCategory::create(['name' => 'Grocery', 'sort_code' => 'GRO', 'is_active' => true]);

    return Product::create(array_merge([
        'name' => 'Basmati Rice',
        'sku' => 'GRO-GEN-001',
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_active' => true,
        'is_batch_tracked' => true,
    ], $attributes));
}

function labelLot(Branch $branch, Product $product, float $available = 20, float $price = 250): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-LBL-'.uniqid(),
        'available_quantity' => $available,
        'received_quantity' => $available,
        'sale_price' => $price,
        'batch_cost' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('renders the barcode label list page for a permitted user', function (): void {
    $this->actingAs(labelUser(testBranch()));

    $this->get(tenantUrl('/app/barcode-labels'))->assertOk();
});

it('refuses the list page to a user without the module', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('dashboard.access');
    $user->warehouses()->attach($branch->id);

    $this->actingAs($user);

    $this->get(tenantUrl('/app/barcode-labels'))->assertForbidden();
});

it('searches the product field ranked: an exact barcode-field match is the single row', function (): void {
    // The relationship-bound product picker (ProductSelect::make) must give
    // the same answer as the stand-alone one: typing the short code "RR"
    // returns only the product whose existing barcode field is exactly "RR",
    // never the product whose name merely contains it.
    $branch = testBranch();
    $this->actingAs(labelUser($branch));

    $main = MainCategory::create(['name' => 'Grocery', 'sort_code' => 'GRO', 'is_active' => true]);
    $exact = Product::create([
        'name' => 'Red Rice', 'sku' => 'GRO-RICE-001', 'barcode' => 'RR',
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true,
    ]);
    Product::create([
        'name' => 'Strawberry Jam', 'sku' => 'GRO-JAM-001', 'barcode' => null,
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true,
    ]);

    $page = Livewire::test(CreateBarcodeLabel::class)->instance();
    $select = $page->getSchemaComponent('form.product_id');

    $results = $select->getSearchResults('RR');

    expect($results)->toHaveCount(1)
        ->and($results)->toHaveKey($exact->id)
        ->and(array_key_first($results))->toBe($exact->id);
});

it('mints a label carrying the lot and a custom quantity', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct();
    $lot = labelLot($branch, $product);
    // The form never asks for a unit — it's whatever the product is
    // configured with, applied by BarcodeLabelService.
    Livewire::test(CreateBarcodeLabel::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock_batch_id' => $lot->id,
            'quantity' => 0.25,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $label = BarcodeLabel::firstOrFail();
    expect($label->code)->toStartWith(BarcodeLabel::CODE_PREFIX);
    expect((int) $label->stock_batch_id)->toBe($lot->id);
    expect((float) $label->base_quantity)->toBe(0.25);
    expect((int) $label->unit_id)->toBe($product->base_unit_id);
});

it('has no unit field on the form to submit — the product decides it', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct();
    $lot = labelLot($branch, $product);

    Livewire::test(CreateBarcodeLabel::class)
        ->assertFormFieldDoesNotExist('unit_id')
        ->fillForm([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock_batch_id' => $lot->id,
            'quantity' => 1,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((int) BarcodeLabel::firstOrFail()->unit_id)->toBe($product->base_unit_id);
});

it('refuses a label on a batch-tracked product with no lot', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct();

    // A label without a lot would still open the lot picker on scan, which is
    // the whole thing this module removes — so it must never be printable.
    expect(fn () => app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => null,
        'product_serial_id' => null,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]))->toThrow(RuntimeException::class);

    expect(BarcodeLabel::count())->toBe(0);
});

it('takes the lot from the serial and pins the quantity to one', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_serial_tracked' => true]);
    $lot = labelLot($branch, $product);

    $serial = ProductSerial::create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-RICE-001',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => null,
        'product_serial_id' => $serial->id,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]);

    expect((int) $label->stock_batch_id)->toBe($lot->id);

    expect(fn () => app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => null,
        'product_serial_id' => $serial->id,
        'quantity' => 3,
        'unit_id' => $product->base_unit_id,
    ]))->toThrow(RuntimeException::class);
});

it('says which label already has a serial, instead of failing on the database index', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_serial_tracked' => true]);
    $lot = labelLot($branch, $product);

    $serial = ProductSerial::create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-RICE-TWICE',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    $attributes = ['product_id' => $product->id, 'branch_id' => $branch->id, 'stock_batch_id' => null, 'product_serial_id' => $serial->id, 'quantity' => 1, 'unit_id' => $product->base_unit_id];

    $first = app(BarcodeLabelService::class)->create($attributes);

    expect(fn () => app(BarcodeLabelService::class)->create($attributes))
        ->toThrow(RuntimeException::class, $first->code);

    expect(BarcodeLabel::count())->toBe(1);
});

it('lets a serial be labelled again once its label has been deleted', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_serial_tracked' => true]);
    $lot = labelLot($branch, $product);

    $serial = ProductSerial::create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-RICE-AGAIN',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    $attributes = ['product_id' => $product->id, 'branch_id' => $branch->id, 'stock_batch_id' => null, 'product_serial_id' => $serial->id, 'quantity' => 1, 'unit_id' => $product->base_unit_id];

    // "Delete a label that was created by mistake" - and make the right one.
    $mistake = app(BarcodeLabelService::class)->create($attributes);
    $mistake->delete();

    $again = app(BarcodeLabelService::class)->create($attributes);

    expect((int) $again->product_serial_id)->toBe($serial->id)
        ->and($again->code)->not->toBe($mistake->code)
        ->and(BarcodeLabel::count())->toBe(1);

    // The deleted label is still on record, it just no longer owns the serial.
    expect(BarcodeLabel::onlyTrashed()->findOrFail($mistake->id)->product_serial_id)->toBeNull();
});

it('mints a serial label from the form, with quantity and unit locked out', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_serial_tracked' => true]);
    $lot = labelLot($branch, $product);

    $serial = ProductSerial::create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-RICE-FORM',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    // Quantity and unit are disabled on this path, so the form submits neither
    // — the label must still come out as exactly one of the serial's own unit.
    Livewire::test(CreateBarcodeLabel::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'product_serial_id' => $serial->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $label = BarcodeLabel::firstOrFail();
    expect((int) $label->product_serial_id)->toBe($serial->id);
    expect((int) $label->stock_batch_id)->toBe($lot->id);
    expect((float) $label->base_quantity)->toBe(1.0);
});

it('resolves a scan into a finished cart line', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct();
    $lot = labelLot($branch, $product, available: 20, price: 250);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'product_serial_id' => null,
        'quantity' => 0.25,
        'unit_id' => $product->base_unit_id,
    ]);

    $result = app(BarcodeLabelService::class)->resolve($label->code, $branch->id);

    expect($result['ok'])->toBeTrue();
    expect($result['product_id'])->toBe($product->id);
    expect($result['quantity'])->toBe(0.25);
    // The lot is the price owner, so the figure comes off the lot live rather
    // than off anything the label froze at print time.
    expect($result['lot']['id'])->toBe($lot->id);
    expect($result['lot']['sale_price'])->toBe(250.0);
});

/**
 * A non-batch label carries no lot of its own — it resolves against the
 * branch's unified pool live (BatchService::unifiedBatchFor()), which is not
 * filtered by price or stock the way a direct lot lookup is. sellableLotFor()
 * has to apply that same "still sellable" test itself, or a label for a pool
 * that ran out — or was never priced — would resolve as sellable anyway.
 */
it('resolves a non-batch label against the branch unified pool', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_batch_tracked' => false]);
    $lot = labelLot($branch, $product, available: 10, price: 250);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => null,
        'product_serial_id' => null,
        'quantity' => 2,
        'unit_id' => $product->base_unit_id,
    ]);

    $result = app(BarcodeLabelService::class)->resolve($label->code, $branch->id);

    expect($result['ok'])->toBeTrue();
    expect($result['lot']['id'])->toBe($lot->id);
    expect($result['lot']['sale_price'])->toBe(250.0);
});

it('refuses a non-batch label whose unified pool has run out', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_batch_tracked' => false]);
    $lot = labelLot($branch, $product, available: 10, price: 250);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => null,
        'product_serial_id' => null,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]);

    $lot->update(['available_quantity' => 0]);

    $result = app(BarcodeLabelService::class)->resolve($label->code, $branch->id);

    expect($result['ok'])->toBeFalse();
});

it('refuses a non-batch label whose unified pool has never been priced', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_batch_tracked' => false]);
    $lot = labelLot($branch, $product, available: 10, price: 250);
    $lot->update(['sale_price' => null]);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => null,
        'product_serial_id' => null,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]);

    $result = app(BarcodeLabelService::class)->resolve($label->code, $branch->id);

    expect($result['ok'])->toBeFalse();
});

it('refuses a scan whose lot has run out', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct();
    $lot = labelLot($branch, $product);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'product_serial_id' => null,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]);

    $lot->update(['available_quantity' => 0]);

    $result = app(BarcodeLabelService::class)->resolve($label->code, $branch->id);

    // Never silently re-pointed at another lot: that would sell a different
    // consignment, at a different price, than the label is stuck to.
    expect($result['ok'])->toBeFalse();
});

it('refuses a scan at a branch the label was not printed for', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $other = testBranch(['name' => 'Other Branch']);
    $product = labelProduct();
    $lot = labelLot($branch, $product);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'product_serial_id' => null,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]);

    expect(app(BarcodeLabelService::class)->resolve($label->code, $other->id)['ok'])->toBeFalse();
});

it('refuses the print sheet to a user who may only read labels', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct();
    $lot = labelLot($branch, $product);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'product_serial_id' => null,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]);

    // Creating and printing are separate grants; this user holds only create.
    $this->get(tenantUrl('/barcode-labels/print?ids='.$label->id.'&size=50x25&copies=1'))
        ->assertForbidden();
});

it('prints a sheet and counts the run', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch, 'inventory_barcode_labels.print'));
    $product = labelProduct();
    $lot = labelLot($branch, $product);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'product_serial_id' => null,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]);

    $this->get(tenantUrl('/barcode-labels/print?ids='.$label->id.'&size=50x25&copies=3'))
        ->assertOk()
        ->assertSee($label->code);

    expect($label->refresh()->printed_count)->toBe(1);
    expect($label->last_printed_at)->not->toBeNull();
});

/**
 * The "Selling price" shortcut on a non-batch product: a field that only
 * exists so the operator does not have to leave the barcode-printing screen
 * to correct the shelf price, writing to the exact same unified lot
 * ProductResource's own "Selling price" field writes to (BatchService).
 */
it('offers a selling price shortcut for a non-batch product with existing stock, and updates it on save', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_batch_tracked' => false]);
    $lot = labelLot($branch, $product, available: 10, price: 100);

    Livewire::test(CreateBarcodeLabel::class)
        ->fillForm(['branch_id' => $branch->id, 'product_id' => $product->id])
        ->assertFormFieldExists('unified_sale_price')
        ->assertFormSet(['unified_sale_price' => 100])
        ->fillForm(['unified_sale_price' => 150, 'quantity' => 1])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((float) $lot->refresh()->sale_price)->toBe(150.0);

    $audit = AuditLogModel::where('action', 'product.price_updated')->where('subject_id', $product->id)->first();
    expect($audit)->not->toBeNull();
    expect($audit->context['via'])->toBe('barcode_label');
});

it('never offers the selling price shortcut for a batch-tracked product', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct();
    $lot = labelLot($branch, $product);

    Livewire::test(CreateBarcodeLabel::class)
        ->fillForm(['branch_id' => $branch->id, 'product_id' => $product->id, 'stock_batch_id' => $lot->id])
        ->assertFormFieldHidden('unified_sale_price');
});

it('hides the selling price shortcut for a non-batch product that has never been received at the branch', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_batch_tracked' => false]);

    Livewire::test(CreateBarcodeLabel::class)
        ->fillForm(['branch_id' => $branch->id, 'product_id' => $product->id])
        ->assertFormFieldHidden('unified_sale_price');
});

it('leaves the unified lot price alone when the selling price shortcut is left blank', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch));
    $product = labelProduct(['is_batch_tracked' => false]);
    $lot = labelLot($branch, $product, available: 10, price: 100);

    Livewire::test(CreateBarcodeLabel::class)
        ->fillForm(['branch_id' => $branch->id, 'product_id' => $product->id, 'unified_sale_price' => null])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((float) $lot->refresh()->sale_price)->toBe(100.0);
    expect(AuditLogModel::where('action', 'product.price_updated')->exists())->toBeFalse();
});

/**
 * The "Show price on label" toggle asked once per print run, and the price
 * itself for a non-batch product, which carries no lot of its own on the
 * label and so is read live off the branch's unified pool at print time.
 */
it('shows the price on a printed label by default, reading it live off the unified lot for a non-batch product', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch, 'inventory_barcode_labels.print'));
    $product = labelProduct(['is_batch_tracked' => false]);
    $lot = labelLot($branch, $product, available: 10, price: 250);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => null,
        'product_serial_id' => null,
        'quantity' => 2,
        'unit_id' => $product->base_unit_id,
    ]);

    $this->get(tenantUrl('/barcode-labels/print?ids='.$label->id.'&size=50x25&copies=1'))
        ->assertOk()
        ->assertSee('500.00');
});

it('omits the price from the printed sheet when "Show price on label" is off', function (): void {
    $branch = testBranch();
    $this->actingAs(labelUser($branch, 'inventory_barcode_labels.print'));
    $product = labelProduct();
    $lot = labelLot($branch, $product, available: 10, price: 250);

    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_batch_id' => $lot->id,
        'product_serial_id' => null,
        'quantity' => 1,
        'unit_id' => $product->base_unit_id,
    ]);

    $this->get(tenantUrl('/barcode-labels/print?ids='.$label->id.'&size=50x25&copies=1&show_price=0'))
        ->assertOk()
        ->assertDontSee('250.00');
});
