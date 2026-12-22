<?php

use App\Filament\Pages\Pos;
use App\Filament\Pages\Reports\UnlistedItemSalesReport;
use App\Filament\Resources\UnlistedItemCodeResource\Pages\CreateUnlistedItemCode;
use App\Filament\Resources\UnlistedItemCodeResource\Pages\ListUnlistedItemCodes;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Catalog\UnlistedItemCode;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\HeldSale;
use App\Models\Sales\HeldSaleItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Sales\Till;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/**
 * Unlisted item codes ("*1", "*2", "2" …): a shortcut into the unlisted item
 * builder, set up in Master Data, and the Unlisted Item Sales report that
 * reads what they sold. The line a code makes is an ordinary unlisted line -
 * no product, no stock - that also remembers its code.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function codesUnlistedOn(bool $enabled = true): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['pos_unlisted_items_enabled' => $enabled]);
    $tenant->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));
}

function codesCashier(Branch $branch, string ...$extra): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout', 'pos.cart_discount', ...$extra);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function codesOpenTill(Branch $branch): void
{
    $till = Till::create(['identifier' => 'TILL-'.uniqid(), 'name' => 'Front Till', 'branch_id' => $branch->id, 'is_active' => true]);
    session(['pos_till_id' => $till->id]);
    app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 0);
}

function codesPos(string $method, mixed ...$args): mixed
{
    if ($method === 'completeCheckout' && isset($args[0]) && is_array($args[0])) {
        $args[0]['employee_ids'] ??= [testEmployeeId()];
    }

    return Livewire::test(Pos::class)->instance()->{$method}(...$args);
}

/** @return array{department: Department, main: MainCategory, sub: SubCategory} */
function codesStationery(): array
{
    $department = Department::create(['name' => 'General', 'is_active' => true]);
    $main = MainCategory::create(['name' => 'Stationers', 'sort_code' => 'ST', 'department_id' => $department->id, 'is_active' => true]);
    $sub = SubCategory::create(['name' => 'Pens', 'sort_code' => 'PN', 'main_category_id' => $main->id, 'is_active' => true]);

    return compact('department', 'main', 'sub');
}

function codesStar1(array $overrides = []): UnlistedItemCode
{
    $cat = codesStationery();

    return UnlistedItemCode::create(array_merge([
        'code' => '*1',
        'name' => 'Stationery',
        'department_id' => $cat['department']->id,
        'main_category_id' => $cat['main']->id,
        'sub_category_id' => $cat['sub']->id,
        'unit_id' => UnitOfMeasure::first()->id,
        'default_price' => 50,
        'is_active' => true,
    ], $overrides));
}

/** An unlisted cart line as cartPayload() sends one rung up from a code. */
function codesLine(UnlistedItemCode $code, array $overrides = []): array
{
    return array_merge([
        'product_id' => null,
        'bundle_id' => null,
        'is_unlisted' => true,
        'unlisted_item_code_id' => $code->id,
        'main_category_id' => $code->main_category_id,
        'sub_category_id' => $code->sub_category_id,
        'name' => $code->name,
        'unit_id' => $code->unit_id,
        'quantity' => 3,
        'price' => 50,
        'vat_rate' => 0,
        'batch_id' => null,
        'serial_ids' => [],
        'discount_type' => null,
        'discount_value' => 0,
    ], $overrides);
}

it('normalises codes and suggests the next free *N', function (): void {
    expect(UnlistedItemCode::nextSuggestedCode())->toBe('*1');

    $code = UnlistedItemCode::create(['code' => '  st ', 'name' => '']);

    expect($code->code)->toBe('ST')
        ->and($code->name)->toBe(UnlistedItemCode::DEFAULT_NAME);

    UnlistedItemCode::create(['code' => '*1', 'name' => 'A']);
    UnlistedItemCode::create(['code' => '*2', 'name' => 'B']);

    expect(UnlistedItemCode::nextSuggestedCode())->toBe('*3');
});

it('gives the till its active codes only while unlisted items are on', function (): void {
    $branch = testBranch();
    $this->actingAs(codesCashier($branch));
    codesOpenTill($branch);
    $code = codesStar1();
    UnlistedItemCode::create(['code' => '*9', 'name' => 'Retired', 'is_active' => false]);

    codesUnlistedOn(false);
    expect(Livewire::test(Pos::class)->viewData('unlistedCodes'))->toBe([]);

    codesUnlistedOn(true);
    $codes = Livewire::test(Pos::class)->viewData('unlistedCodes');

    expect($codes)->toHaveCount(1)
        ->and($codes[0])->toMatchArray([
            'id' => $code->id,
            'code' => '*1',
            'name' => 'Stationery',
            'main_category_id' => $code->main_category_id,
            'sub_category_id' => $code->sub_category_id,
            'default_price' => 50.0,
        ]);
});

it('sells a coded unlisted line with its code, and moves no stock', function (): void {
    $branch = testBranch();
    $this->actingAs(codesCashier($branch));
    codesOpenTill($branch);
    codesUnlistedOn();
    $code = codesStar1();

    $result = codesPos('completeCheckout', [
        'items' => [codesLine($code, ['name' => 'Blue pens'])],
        'payments' => [['method' => 'cash', 'amount' => 150]],
    ]);

    expect($result['ok'])->toBeTrue();

    $item = InvoiceItem::firstOrFail();
    expect($item->is_unlisted)->toBeTrue()
        ->and((int) $item->unlisted_item_code_id)->toBe($code->id)
        ->and($item->product_name)->toBe('Blue pens')
        ->and((int) $item->sub_category_id)->toBe($code->sub_category_id)
        ->and((float) $item->line_total)->toBe(150.0);
    expect(StockMovement::count())->toBe(0);
});

it('drops a code id that is not one of this business\'s codes, and keeps the sale', function (): void {
    $branch = testBranch();
    $this->actingAs(codesCashier($branch));
    codesOpenTill($branch);
    codesUnlistedOn();
    $code = codesStar1();

    $line = codesLine($code);
    $line['unlisted_item_code_id'] = $code->id + 999;

    $result = codesPos('completeCheckout', [
        'items' => [$line],
        'payments' => [['method' => 'cash', 'amount' => 150]],
    ]);

    expect($result['ok'])->toBeTrue()
        ->and(InvoiceItem::firstOrFail()->unlisted_item_code_id)->toBeNull();
});

it('lets a cashier without the line discount grant discount an unlisted line, but not a product', function (): void {
    $branch = testBranch();
    $this->actingAs(codesCashier($branch));
    codesOpenTill($branch);
    codesUnlistedOn();
    $code = codesStar1();

    // 3 × 50, less 10 a unit: 120.
    $result = codesPos('completeCheckout', [
        'items' => [codesLine($code, ['discount_type' => 'fixed', 'discount_value' => 10])],
        'payments' => [['method' => 'cash', 'amount' => 120]],
    ]);

    expect($result['ok'])->toBeTrue()
        ->and((float) InvoiceItem::firstOrFail()->line_total)->toBe(120.0);

    $product = Product::create(['name' => 'Catalogue pen', 'sku' => 'PEN-1', 'is_active' => true, 'is_batch_tracked' => false]);
    $errors = app(\App\Services\Pos\PosCheckoutService::class)->discountErrorsFor([
        'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 50, 'discount_type' => 'fixed', 'discount_value' => 10]],
    ], auth()->user());

    expect($errors)->toContain('You do not have permission to apply a line-item discount.');
});

it('keeps the code through hold and resume', function (): void {
    $branch = testBranch();
    $this->actingAs(codesCashier($branch));
    codesOpenTill($branch);
    codesUnlistedOn();
    $code = codesStar1();

    expect(codesPos('holdSale', ['items' => [codesLine($code)]])['ok'])->toBeTrue();
    expect((int) HeldSaleItem::firstOrFail()->unlisted_item_code_id)->toBe($code->id);

    $resumed = codesPos('resumeSale', HeldSale::firstOrFail()->id);

    expect($resumed['ok'])->toBeTrue()
        ->and($resumed['payload']['items'][0]['unlisted_item_code_id'])->toBe($code->id);
});

it('creates a code from the master screen, upper-cased and unique per business', function (): void {
    $this->actingAs(userWithPermissions('isms_unlisted_codes.access', 'isms_unlisted_codes.create'));
    $cat = codesStationery();

    Livewire::test(CreateUnlistedItemCode::class)
        ->fillForm([
            'code' => '*s1',
            'name' => 'Stationery',
            'department_id' => $cat['department']->id,
            'main_category_id' => $cat['main']->id,
            'sub_category_id' => $cat['sub']->id,
            'default_price' => 25,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(UnlistedItemCode::firstOrFail())
        ->code->toBe('*S1')
        ->main_category_id->toBe($cat['main']->id);

    Livewire::test(CreateUnlistedItemCode::class)
        ->fillForm(['code' => '*S1', 'name' => 'Again'])
        ->call('create')
        ->assertHasFormErrors(['code' => 'unique']);

    Livewire::test(CreateUnlistedItemCode::class)
        ->fillForm(['code' => '* 2', 'name' => 'Spaced'])
        ->call('create')
        ->assertHasFormErrors(['code' => 'regex']);
});

it('sets a default discount on a code: a percentage or an amount off each unit, within bounds', function (): void {
    $this->actingAs(userWithPermissions('isms_unlisted_codes.access', 'isms_unlisted_codes.create'));

    Livewire::test(CreateUnlistedItemCode::class)
        ->fillForm(['code' => '*1', 'name' => 'Stationery', 'default_discount_type' => 'percentage', 'default_discount_value' => 10])
        ->call('create')
        ->assertHasNoFormErrors();

    $code = UnlistedItemCode::where('code', '*1')->firstOrFail();
    expect($code->default_discount_type)->toBe('percentage')
        ->and((float) $code->default_discount_value)->toBe(10.0)
        ->and($code->discountLabel())->toBe('10%');

    // Over 100%, or off each unit more than the default price: refused.
    Livewire::test(CreateUnlistedItemCode::class)
        ->fillForm(['code' => '*2', 'name' => 'A', 'default_discount_type' => 'percentage', 'default_discount_value' => 150])
        ->call('create')
        ->assertHasFormErrors(['default_discount_value' => 'max']);
    Livewire::test(CreateUnlistedItemCode::class)
        ->fillForm(['code' => '*2', 'name' => 'A', 'default_price' => 40, 'default_discount_type' => 'fixed', 'default_discount_value' => 50])
        ->call('create')
        ->assertHasFormErrors(['default_discount_value' => 'max']);
    Livewire::test(CreateUnlistedItemCode::class)
        ->fillForm(['code' => '*2', 'name' => 'A', 'default_discount_type' => 'fixed'])
        ->call('create')
        ->assertHasFormErrors(['default_discount_value' => 'required_with']);

    // A kind without a value, or a value without a kind, is no discount.
    $loose = UnlistedItemCode::create(['code' => '*3', 'name' => 'B', 'default_discount_type' => null, 'default_discount_value' => 5]);
    expect($loose->default_discount_value)->toBeNull()->and($loose->discountLabel())->toBe('');
    $fixed = UnlistedItemCode::create(['code' => '*4', 'name' => 'C', 'default_discount_type' => 'fixed', 'default_discount_value' => 2.5]);
    expect($fixed->discountLabel())->toBe('2.50 / unit');
});

it('gives the till a code\'s default discount, and sells a percentage off an unlisted line without the discount grant', function (): void {
    $branch = testBranch();
    $this->actingAs(codesCashier($branch));
    codesOpenTill($branch);
    codesUnlistedOn();
    $code = codesStar1(['default_price' => null, 'default_discount_type' => 'percentage', 'default_discount_value' => 10]);

    expect(Livewire::test(Pos::class)->viewData('unlistedCodes')[0])->toMatchArray([
        'default_price' => null,
        'default_discount_type' => 'percentage',
        'default_discount_value' => 10.0,
    ]);

    // 3 × 33.33 = 99.99, less 10%: 89.99 — the till's own figure.
    $result = codesPos('completeCheckout', [
        'items' => [codesLine($code, ['price' => 33.33, 'discount_type' => 'percentage', 'discount_value' => 10])],
        'payments' => [['method' => 'cash', 'amount' => 89.99]],
    ]);

    expect($result['ok'])->toBeTrue();
    $item = InvoiceItem::firstOrFail();
    expect((float) $item->discount_amount)->toBe(10.0)
        ->and((float) $item->line_total)->toBe(89.99)
        ->and((int) $item->unlisted_item_code_id)->toBe($code->id);
});

it('blocks the master screen without its permission', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(ListUnlistedItemCodes::class)->assertForbidden();
});

it('turns short-code stand-in products into linked codes', function (): void {
    $this->actingAs(userWithPermissions('isms_unlisted_codes.access', 'isms_unlisted_codes.create'));
    $cat = codesStationery();
    $unit = UnitOfMeasure::first();

    // The Visvam shape: "3 STATIONARY ITEM" at Rs 1 - a price typed at the till.
    $stationery = Product::create([
        'name' => 'STATIONARY ITEM', 'sku' => '3', 'barcode' => '3', 'default_selling_price' => 1,
        'department_id' => $cat['department']->id, 'main_category_id' => $cat['main']->id,
        'sub_category_id' => $cat['sub']->id, 'base_unit_id' => $unit->id, 'is_active' => true,
    ]);
    $sale = Product::create(['name' => 'SALE ITEM', 'sku' => '*1', 'default_selling_price' => 1, 'is_active' => true]);
    $ordinary = Product::create(['name' => 'Blue pen', 'sku' => '4796000000001', 'default_selling_price' => 40, 'is_active' => true]);

    expect(UnlistedItemCode::candidateProducts()->pluck('id')->all())
        ->toContain($stationery->id, $sale->id)
        ->not->toContain($ordinary->id);

    Livewire::test(ListUnlistedItemCodes::class)
        ->callAction('fromProducts', data: ['product_ids' => [$stationery->id, $sale->id]])
        ->assertHasNoActionErrors();

    $code = UnlistedItemCode::where('code', '3')->firstOrFail();
    expect($code->name)->toBe('Stationary Item')
        ->and((int) $code->product_id)->toBe($stationery->id)
        ->and((int) $code->sub_category_id)->toBe($cat['sub']->id)
        ->and((int) $code->unit_id)->toBe($unit->id)
        ->and($code->default_price)->toBeNull();
    expect(UnlistedItemCode::where('code', '*1')->exists())->toBeTrue();

    // Already codes: no longer offered.
    expect(UnlistedItemCode::candidateProducts()->count())->toBe(0);
});

it('reports unlisted sales by code, counting linked product sales and leaving voided invoices out', function (): void {
    $branch = testBranch();
    $this->actingAs(codesCashier($branch, 'reports_unlisted_sales.access', 'reports_unlisted_sales.export'));
    codesOpenTill($branch);
    codesUnlistedOn();
    $code = codesStar1();

    $sell = fn (array $line, float $paid) => expect(codesPos('completeCheckout', [
        'items' => [$line],
        'payments' => [['method' => 'cash', 'amount' => $paid]],
    ])['ok'])->toBeTrue();

    $sell(codesLine($code), 150);                                     // *1: 3 × 50
    $sell(codesLine($code, ['quantity' => 2, 'price' => 40]), 80);    // *1: 2 × 40
    $sell(codesLine($code, ['unlisted_item_code_id' => null, 'name' => 'Other 1', 'quantity' => 1, 'price' => 99]), 99);
    $sell(codesLine($code, ['quantity' => 10, 'price' => 10]), 100);  // voided below

    // A product the code stands for, sold the old way, before the code.
    $legacy = Product::create(['name' => 'STATIONARY ITEM', 'sku' => '3', 'is_active' => true, 'is_batch_tracked' => false]);
    $code->update(['product_id' => $legacy->id]);
    $invoice = Invoice::query()->latest('id')->firstOrFail();
    InvoiceItem::create([
        'invoice_id' => $invoice->id, 'product_id' => $legacy->id, 'is_unlisted' => false,
        'product_name' => 'STATIONARY ITEM', 'quantity' => 5, 'unit_price' => 20,
        'gross_total' => 100, 'discount_amount' => 0, 'line_total' => 100,
    ]);
    $invoice->delete();
    $kept = Invoice::query()->orderBy('id')->firstOrFail();
    InvoiceItem::create([
        'invoice_id' => $kept->id, 'product_id' => $legacy->id, 'is_unlisted' => false,
        'product_name' => 'STATIONARY ITEM', 'quantity' => 4, 'unit_price' => 20,
        'gross_total' => 80, 'discount_amount' => 0, 'line_total' => 80,
    ]);

    $page = Livewire::test(UnlistedItemSalesReport::class)->filterTable('date', ['range' => 'all']);
    $rows = collect($page->instance()->rows())->keyBy('code');

    expect($rows->keys()->sort()->values()->all())->toBe(['*1', 'No code'])
        ->and($rows['*1']['quantity'])->toBe(9.0)          // 3 + 2 + 4 of the linked product
        ->and($rows['*1']['net'])->toBe(310.0)             // 150 + 80 + 80
        ->and($rows['*1']['bills'])->toBe(2)
        ->and($rows['*1']['category'])->toBe('Stationers › Pens')
        ->and($rows['No code']['net'])->toBe(99.0);

    $byDay = Livewire::test(UnlistedItemSalesReport::class)
        ->filterTable('date', ['range' => 'all'])
        ->filterTable('view', 'day')
        ->filterTable('code', (string) $code->id);
    $dayRows = $byDay->instance()->rows();

    expect($dayRows)->toHaveCount(1)
        ->and($dayRows[0]['sold_on'])->toBe(today()->toDateString())
        ->and($dayRows[0]['net'])->toBe(310.0);

    $lines = Livewire::test(UnlistedItemSalesReport::class)
        ->filterTable('date', ['range' => 'all'])
        ->filterTable('view', 'lines')
        // Filters persist in the session: the code picked above still applies.
        ->filterTable('code', null);

    expect($lines->instance()->rows())->toHaveCount(4)
        ->and($lines->instance()->summary()['Net Amount'])->toContain('409.00');
});

it('blocks the report without its permission', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    expect(UnlistedItemSalesReport::canAccess())->toBeFalse();
});
