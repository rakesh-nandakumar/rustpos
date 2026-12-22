<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\MainCategoryResource;
use App\Filament\Resources\MainCategoryResource\Pages\EditMainCategory;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Database\Seeders\SystemCategorySeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * "Packaging & Add-ons" is one protected system category holding ordinary
 * products. These cover the two halves of that claim: the category itself is
 * undeletable/unrenameable, and its products behave like any other product
 * everywhere except the POS strip they are presented in.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    (new SystemCategorySeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function pkgCategory(): MainCategory
{
    return MainCategory::packaging() ?? throw new RuntimeException('System packaging category missing.');
}

function pkgSubCategory(string $sortCode = 'BAGS'): SubCategory
{
    return SubCategory::where('main_category_id', pkgCategory()->id)
        ->where('sort_code', $sortCode)
        ->firstOrFail();
}

/** A packaging product, created exactly like any other product. */
function pkgProduct(string $name, float $price, string $subSortCode = 'BAGS', bool $isActive = true): Product
{
    $product = Product::create([
        'name' => $name,
        'sku' => 'PKG-'.strtoupper(uniqid()),
        'main_category_id' => pkgCategory()->id,
        'sub_category_id' => pkgSubCategory($subSortCode)->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
        'is_active' => $isActive,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so pkgStock()'s lot prices itself from it (the lot IS the price).
    $product->setAttribute('sale_price', $price);

    return $product;
}

function pkgOrdinaryProduct(float $price = 500): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'BEV'], ['name' => 'Beverages', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Cola 1.5L '.uniqid(),
        'sku' => 'BEV-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so pkgStock()'s lot prices itself from it (the lot IS the price).
    $product->setAttribute('sale_price', $price);

    return $product;
}

function pkgPosUser(Branch $branch): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function pkgStock(Product $product, Branch $branch, float $qty): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $qty,
        unitCost: 1,
    );

    // Checkout and the terminal strip price from a sellable lot — the lot IS the price.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'PKG-B-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 1,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

/**
 * The payload a real page load hands the Blade/Alpine terminal.
 *
 * @return array<string, mixed>
 */
function pkgViewData(): array
{
    ['products' => $products, 'packaging' => $packaging] = posCatalog();

    return ['products' => $products, 'packagingProducts' => $packaging];
}

// ── The system category itself ──────────────────────────────────────────────

it('seeds the packaging category as a protected system category with its subcategories', function (): void {
    $category = pkgCategory();

    expect($category->name)->toBe(MainCategory::SYSTEM_PACKAGING_NAME)
        ->and($category->sort_code)->toBe(MainCategory::SYSTEM_PACKAGING)
        ->and($category->is_system)->toBeTrue();

    expect(SubCategory::where('main_category_id', $category->id)->pluck('name')->all())
        ->toContain('Shopping Bags', 'Gift Boxes', 'Gift Packing', 'Other Add-ons');
});

it('seeds idempotently, leaving exactly one packaging category behind', function (): void {
    (new SystemCategorySeeder)->run();
    (new SystemCategorySeeder)->run();

    expect(MainCategory::where('sort_code', MainCategory::SYSTEM_PACKAGING)->count())->toBe(1)
        ->and(SubCategory::where('main_category_id', pkgCategory()->id)->count())->toBe(4);
});

it('refuses to delete the system category at the model, whoever asks', function (): void {
    $category = pkgCategory();

    expect(fn () => $category->delete())->toThrow(RuntimeException::class, 'cannot be deleted');
    expect(MainCategory::packaging())->not->toBeNull();
});

it('refuses to rename the system category', function (): void {
    $category = pkgCategory();

    expect(fn () => $category->update(['name' => 'Bags & Boxes']))
        ->toThrow(RuntimeException::class, 'cannot be renamed');
    expect(pkgCategory()->name)->toBe(MainCategory::SYSTEM_PACKAGING_NAME);
});

it('still lets an administrator edit the harmless fields of the system category', function (): void {
    $category = pkgCategory();

    $category->update(['description' => 'Counter bags and wrapping.']);

    expect(pkgCategory()->description)->toBe('Counter bags and wrapping.');
});

it('denies the delete action on the system category even to a user holding the delete permission', function (): void {
    $this->actingAs(userWithPermissions('isms_main_categories.access', 'isms_main_categories.delete'));

    expect(MainCategoryResource::canDelete(pkgCategory()))->toBeFalse();
    expect(MainCategoryResource::canDelete(pkgOrdinaryProduct()->mainCategory))->toBeTrue();
});

it('locks the name field on the system category edit form but leaves an ordinary category editable', function (): void {
    $this->actingAs(userWithPermissions('isms_main_categories.access', 'isms_main_categories.edit'));

    $system = Livewire::test(EditMainCategory::class, ['record' => pkgCategory()->getRouteKey()]);
    expect($system->instance()->form->getComponent('name')->isDisabled())->toBeTrue();

    $ordinary = Livewire::test(EditMainCategory::class, ['record' => pkgOrdinaryProduct()->mainCategory->getRouteKey()]);
    expect($ordinary->instance()->form->getComponent('name')->isDisabled())->toBeFalse();
});

it('deletes an ordinary empty category as before, unaffected by the system guard', function (): void {
    $ordinary = MainCategory::create(['name' => 'Seasonal', 'sort_code' => 'SEAS', 'is_active' => true]);

    $ordinary->delete();

    expect(MainCategory::where('sort_code', 'SEAS')->exists())->toBeFalse();
});

// ── POS presentation ────────────────────────────────────────────────────────

it('sends no packaging strip when the category has no products', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));

    expect(pkgViewData()['packagingProducts'])->toBe([]);
});

it('sends no packaging strip when every packaging product is inactive', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));
    pkgProduct('Small Shopping Bag', 2.00, isActive: false);

    expect(pkgViewData()['packagingProducts'])->toBe([]);
});

it('sends the strip as soon as one active packaging product exists', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));
    $bag = pkgProduct('Small Shopping Bag', 2.00);
    pkgStock($bag, $branch, 100);

    $packaging = pkgViewData()['packagingProducts'];

    expect($packaging)->toHaveCount(1)
        ->and($packaging[0]['name'])->toBe('Small Shopping Bag')
        // The lot is the price owner now: the strip carries the sellable-lot
        // range, and price_min === price_max reads as a single price.
        ->and($packaging[0]['price_min'])->toBe(2.00)
        ->and($packaging[0]['price_max'])->toBe(2.00)
        ->and($packaging[0]['lot_count'])->toBe(1)
        ->and($packaging[0]['sub_category'])->toBe('Shopping Bags')
        ->and($packaging[0]['quantity'])->toBe(100.0);
});

it('keeps packaging products out of the ordinary product grid and its category filter', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));
    $bag = pkgProduct('Large Shopping Bag', 10.00);
    $cola = pkgOrdinaryProduct();
    pkgStock($bag, $branch, 50);
    pkgStock($cola, $branch, 50);

    $data = pkgViewData();

    expect(collect($data['products'])->pluck('id')->all())->toBe([$cola->id])
        ->and(collect($data['products'])->pluck('main_category')->unique()->all())->not->toContain(MainCategory::SYSTEM_PACKAGING_NAME)
        ->and(collect($data['packagingProducts'])->pluck('id')->all())->toBe([$bag->id]);
});

/**
 * The strip's own markup is an Alpine `x-if` template, so it is in the HTML
 * either way — what actually decides whether it draws is the array the open
 * terminal is sent, which is what this asserts end to end through real requests.
 */
it('gives an open terminal its strip as soon as a packaging product exists', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));

    $this->get(tenantUrl('/app/pos'))->assertOk();
    $first = $this->postJson(tenantUrl('/pos/updates'), ['branch_id' => $branch->id])->assertOk()->assertJsonPath('packaging', [])->json();

    pkgStock(pkgProduct('Small Shopping Bag', 2.00), $branch, 100);

    $this->postJson(tenantUrl('/pos/updates'), $first + ['branch_id' => $branch->id])
        ->assertOk()
        ->assertJsonMissingPath('full')
        ->assertJsonPath('packaging.0.name', 'Small Shopping Bag');
});

it('orders the strip by subcategory then name so the client can group it', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));
    pkgProduct('Small Gift Box', 50.00, 'GIFTBOX');
    pkgProduct('Hard Gift Box', 250.00, 'GIFTBOX');
    pkgProduct('Small Shopping Bag', 2.00, 'BAGS');

    $rows = collect(pkgViewData()['packagingProducts'])
        ->map(fn (array $p): string => $p['sub_category'].' / '.$p['name'])
        ->all();

    expect($rows)->toBe([
        'Gift Boxes / Hard Gift Box',
        'Gift Boxes / Small Gift Box',
        'Shopping Bags / Small Shopping Bag',
    ]);
});

// ── Packaging is just a product ─────────────────────────────────────────────

it('checks out a packaging product through the ordinary cart path, deducting its stock', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));
    $bag = pkgProduct('Medium Shopping Bag', 5.00);
    $cola = pkgOrdinaryProduct(250);
    pkgStock($bag, $branch, 20);
    pkgStock($cola, $branch, 20);

    $result = Livewire::test(Pos::class)->instance()->completeCheckout([
        'employee_ids' => [testEmployeeId()],
        'items' => [
            ['product_id' => $cola->id, 'name' => $cola->name, 'quantity' => 1, 'price' => 250, 'vat_rate' => 0],
            ['product_id' => $bag->id, 'name' => $bag->name, 'quantity' => 2, 'price' => 5, 'vat_rate' => 0],
        ],
        'payments' => [['method' => 'cash', 'amount' => 260]],
    ]);

    expect($result['ok'])->toBeTrue();

    $invoice = Invoice::firstOrFail();
    expect((float) $invoice->net_total)->toBe(260.0);

    // An ordinary invoice line, not a header-level add-on.
    $line = InvoiceItem::where('invoice_id', $invoice->id)->where('product_id', $bag->id)->firstOrFail();
    expect((float) $line->quantity)->toBe(2.0)
        ->and((float) $line->line_total)->toBe(10.0);

    expect((float) BranchStock::where('product_id', $bag->id)->value('quantity'))->toBe(18.0);
});

it('reprices a packaging line from the catalog like any other product line', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));
    $bag = pkgProduct('Premium Shopping Bag', 20.00);
    pkgStock($bag, $branch, 10);

    // A tampered client price must not stand.
    Livewire::test(Pos::class)->instance()->completeCheckout([
        'employee_ids' => [testEmployeeId()],
        'items' => [['product_id' => $bag->id, 'name' => $bag->name, 'quantity' => 1, 'price' => 0.01, 'vat_rate' => 0]],
        // A walk-in pays in full at the till.
        'payments' => [['method' => 'cash', 'amount' => 20]],
    ]);

    expect((float) InvoiceItem::firstOrFail()->unit_price)->toBe(20.0);
});

it('refuses to sell more packaging than there is stock for', function (): void {
    $branch = testBranch();
    $this->actingAs(pkgPosUser($branch));
    $bag = pkgProduct('Large Shopping Bag', 10.00);
    pkgStock($bag, $branch, 1);

    $result = Livewire::test(Pos::class)->instance()->completeCheckout([
        'employee_ids' => [testEmployeeId()],
        'items' => [['product_id' => $bag->id, 'name' => $bag->name, 'quantity' => 5, 'price' => 10, 'vat_rate' => 0]],
    ]);

    expect($result['ok'])->toBeFalse()
        ->and(Invoice::count())->toBe(0);
});
