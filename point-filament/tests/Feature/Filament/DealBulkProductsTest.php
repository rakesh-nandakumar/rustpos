<?php

use App\Filament\Resources\DealResource\Pages\CreateDeal;
use App\Filament\Resources\DealResource\Pages\EditDeal;
use App\Filament\Resources\DealResource\Pages\ListDeals;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Promotions\Deal;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use App\Services\DealPriceCheck;
use App\Services\DealService;
use App\Services\InvoiceService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/**
 * Deals on products in bulk: by supplier and category or everything, less the
 * products left out; the warning where one falls below cost; the dates; and
 * the tills being told when a deal changes.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->branch = testBranch();
    $this->actingAs(fullAdmin());
    app(CurrentContext::class)->setBranch($this->branch->id);
});

afterEach(fn () => Carbon::setTestNow());

function bulkProduct(string $name, array $attributes = []): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'BULK'], ['name' => 'Bulk', 'is_active' => true]);

    return Product::create($attributes + [
        'name' => $name,
        'sku' => 'BULK-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
        'is_batch_tracked' => true,
        'is_active' => true,
    ]);
}

function bulkStock(Product $product, Branch $branch, float $price, ?float $cost, float $quantity = 10): StockBatch
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id, movementTypeCode: MovementType::PURCHASE, quantityChange: $quantity, unitCost: $cost ?? 0,
    );

    return StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id, 'internal_batch_number' => 'BULK-'.uniqid(),
        'received_quantity' => $quantity, 'available_quantity' => $quantity, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
        'sale_price' => $price, 'batch_cost' => $cost,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function bulkSupplier(string $name): Supplier
{
    return Supplier::create(['name' => $name, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
}

function bulkDeal(array $attributes = [], string $type = DiscountType::PERCENTAGE): Deal
{
    return Deal::create($attributes + [
        'name' => 'Deal '.uniqid(), 'discount_type_id' => DiscountType::idOf($type), 'discount_value' => 10, 'is_active' => true,
    ]);
}

/** @return array<int, int> the products with a live deal */
function onDeal(Product ...$products): array
{
    return array_keys(app(DealService::class)->activeDealsForProducts(array_map(fn (Product $product): int => $product->id, $products)));
}

/** @return array<int, string> the products in the form's list, as it is filtered */
function listedOnForm($page): array
{
    return $page->instance()->dealProductList()['rows']->pluck('name')->all();
}

// ── Which products ───────────────────────────────────────────────────────

it('covers a supplier, a main category or a sub category, and only what matches a whole group', function (): void {
    $acme = bulkSupplier('Acme');
    $biscuits = MainCategory::create(['name' => 'Biscuits', 'sort_code' => 'BIS', 'is_active' => true]);
    $cream = SubCategory::create(['name' => 'Cream', 'sort_code' => 'CRM', 'main_category_id' => $biscuits->id, 'is_active' => true]);
    $supplied = bulkProduct('Acme soap', ['supplier_id' => $acme->id]);
    $plain = bulkProduct('Plain biscuit', ['main_category_id' => $biscuits->id]);
    $creamy = bulkProduct('Cream biscuit', ['main_category_id' => $biscuits->id, 'sub_category_id' => $cream->id]);
    $both = bulkProduct('Acme biscuit', ['main_category_id' => $biscuits->id, 'supplier_id' => $acme->id]);
    $all = [$supplied, $plain, $creamy, $both];

    $covers = function (array ...$groups) use ($all): array {
        $deal = bulkDeal();
        $deal->groups()->createMany($groups);
        $ids = onDeal(...$all);
        $deal->forceDelete();

        return $ids;
    };

    expect($covers(['supplier_id' => $acme->id]))->toEqualCanonicalizing([$supplied->id, $both->id])
        ->and($covers(['main_category_id' => $biscuits->id]))->toEqualCanonicalizing([$plain->id, $creamy->id, $both->id])
        ->and($covers(['sub_category_id' => $cream->id]))->toBe([$creamy->id])
        ->and($covers(['supplier_id' => $acme->id, 'main_category_id' => $biscuits->id]))->toBe([$both->id])
        ->and($covers(['supplier_id' => $acme->id], ['sub_category_id' => $cream->id]))->toEqualCanonicalizing([$supplied->id, $creamy->id, $both->id])
        // A group with nothing in it is not every product.
        ->and($covers([]))->toBe([]);
});

it('covers everything, less what is left out, and a product added later', function (): void {
    $in = bulkProduct('In');
    $out = bulkProduct('Out');
    $deal = bulkDeal(['applies_to_all' => true]);
    $deal->exemptProducts()->attach($out->id);

    expect(onDeal($in, $out))->toBe([$in->id]);

    $later = bulkProduct('Later');

    expect(onDeal($in, $out, $later))->toEqualCanonicalizing([$in->id, $later->id])
        // Left out is not picked, and picked is not left out.
        ->and($deal->products()->count())->toBe(0)
        ->and($deal->exemptProducts()->count())->toBe(1);
});

it('discounts a product of a covered category on the invoice, and not one left out', function (): void {
    $category = MainCategory::create(['name' => 'Drinks', 'sort_code' => 'DRK', 'is_active' => true]);
    $cola = bulkProduct('Cola', ['main_category_id' => $category->id]);
    $water = bulkProduct('Water', ['main_category_id' => $category->id]);
    bulkStock($cola, $this->branch, 100, 40);
    bulkStock($water, $this->branch, 100, 40);
    $deal = bulkDeal();
    $deal->groups()->create(['main_category_id' => $category->id]);
    $deal->exemptProducts()->attach($water->id);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $this->branch->id],
        lines: array_map(fn (Product $product): array => [
            'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100,
        ], [$cola, $water]),
    );

    expect((float) $invoice->items()->firstWhere('product_id', $cola->id)->line_total)->toBe(90.0)
        ->and((float) $invoice->items()->firstWhere('product_id', $water->id)->line_total)->toBe(100.0);
});

// ── The form ─────────────────────────────────────────────────────────────

it('lists a chosen category ticked, and leaves out the unticked', function (): void {
    $category = MainCategory::create(['name' => 'Snacks', 'sort_code' => 'SNK', 'is_active' => true]);
    $chips = bulkProduct('Chips', ['main_category_id' => $category->id]);
    $nuts = bulkProduct('Nuts', ['main_category_id' => $category->id]);
    bulkProduct('Shampoo');

    $page = Livewire::test(CreateDeal::class)
        ->assertSee('Nothing chosen yet')
        ->fillForm([
            'name' => 'Snack week',
            'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE),
            'discount_value' => 10,
            'groups' => [['main_category_id' => $category->id]],
        ])
        ->assertSee('2 products get this deal');

    expect(listedOnForm($page))->toBe(['Chips', 'Nuts'])
        ->and(listedOnForm($page->set('dealSearch', 'nut')))->toBe(['Nuts']);

    $page->call('toggleDealProduct', $nuts->id)
        ->assertSee('1 product gets this deal')
        ->call('create')
        ->assertHasNoFormErrors();

    $deal = Deal::sole();

    expect(onDeal($chips, $nuts))->toBe([$chips->id])
        ->and($deal->groups()->count())->toBe(1)
        ->and($deal->groups()->value('tenant_id'))->toBe($deal->tenant_id);

    // Edited, it opens as it was saved; ticked again, the product is back.
    Livewire::test(EditDeal::class, ['record' => $deal->getRouteKey()])
        ->assertSet('exemptIds', [$nuts->id])
        ->call('toggleDealProduct', $nuts->id)
        ->call('save')
        ->assertHasNoFormErrors();

    expect(onDeal($chips, $nuts))->toEqualCanonicalizing([$chips->id, $nuts->id]);
});

it('saves a deal for all products', function (): void {
    $product = bulkProduct('Anything');

    Livewire::test(CreateDeal::class)
        ->fillForm(['name' => 'Everything', 'discount_type_id' => DiscountType::idOf(DiscountType::FIXED), 'discount_value' => 5, 'applies_to_all' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(onDeal($product))->toBe([$product->id])
        ->and(Deal::sole()->groups()->count())->toBe(0);

    Livewire::test(ListDeals::class)->assertSee('All products')->assertSee('Running');
});

it('refuses a percentage over 100', function (): void {
    Livewire::test(CreateDeal::class)
        ->fillForm(['name' => 'Too much', 'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE), 'discount_value' => 120, 'applies_to_all' => true])
        ->call('create')
        ->assertHasFormErrors(['discount_value']);
});

// ── Below cost ───────────────────────────────────────────────────────────

it('warns of the products that fall below cost, and leaves them all out when asked', function (): void {
    $thin = bulkProduct('Thin margin');
    $fat = bulkProduct('Fat margin');
    bulkStock($thin, $this->branch, 100, 95);
    bulkStock($fat, $this->branch, 100, 40);

    $page = Livewire::test(CreateDeal::class)
        ->fillForm(['name' => 'Ten off', 'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE), 'discount_value' => 10, 'applies_to_all' => true])
        ->assertSee('1 product sells below cost with this discount')
        ->set('dealList', DealPriceCheck::BELOW_COST);

    expect(listedOnForm($page))->toBe(['Thin margin']);

    $page->call('exemptDealList')
        ->assertDontSee('1 product sells below cost')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(onDeal($thin, $fat))->toBe([$fat->id]);
});

it('saves a deal below cost, and says so', function (): void {
    bulkStock(bulkProduct('Thin margin'), $this->branch, 100, 95);

    Livewire::test(CreateDeal::class)
        ->fillForm(['name' => 'At a loss', 'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE), 'discount_value' => 10, 'applies_to_all' => true])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('1 product sells below cost in this deal');
});

it('judges a product by the worst of its lots, and by its own prices when none is in stock', function (): void {
    $lots = bulkProduct('Two lots');
    bulkStock($lots, $this->branch, 100, 40);
    bulkStock($lots, $this->branch, 100, 85);
    $pool = bulkProduct('One pool', ['is_batch_tracked' => false]);
    bulkStock($pool, $this->branch, 100, 60);
    bulkStock($pool, $this->branch, 100, 90);
    $empty = bulkProduct('Out of stock', ['default_selling_price' => 100, 'default_supplier_price' => 90]);
    $unknown = bulkProduct('No cost');
    bulkStock($unknown, $this->branch, 100, null);

    $deal = bulkDeal(['applies_to_all' => true]);
    $check = fn (string $type, float $value) => new DealPriceCheck($deal->coverage(), [], $type, $value, true);
    $below = fn (string $type, float $value): array => $check($type, $value)->rows(DealPriceCheck::BELOW_COST, '', 1, 50)->pluck('id')->all();

    // 80: the second lot costs 85; the pool's average is 75; the list says 90.
    expect($below(DiscountType::PERCENTAGE, 20))->toEqualCanonicalizing([$lots->id, $empty->id])
        ->and($below(DiscountType::FIXED, 20))->toEqualCanonicalizing([$lots->id, $empty->id])
        // Exactly at cost is not below it.
        ->and($below(DiscountType::FIXED, 10))->toBe([])
        ->and($below(DiscountType::FIXED, 26))->toEqualCanonicalizing([$lots->id, $empty->id, $pool->id])
        // For nothing, whatever it cost.
        ->and($below(DiscountType::FIXED, 100))->toContain($unknown->id)
        ->and($check(DiscountType::PERCENTAGE, 20)->counts())->toMatchArray(['matched' => 4, 'covered' => 4, 'below' => 2, 'unknown' => 1]);
});

// ── Dates ────────────────────────────────────────────────────────────────

it('runs to the end of its last day', function (): void {
    Carbon::setTestNow('2026-12-18 09:00:00');
    $product = bulkProduct('Dated');
    $deal = bulkDeal(['applies_to_all' => true, 'ends_at' => '2026-12-20']);

    $live = function (string $at) use ($product, $deal): array {
        Carbon::setTestNow($at);

        return [onDeal($product) !== [], $deal->refresh()->isCurrentlyActive()];
    };

    expect($live('2026-12-18 09:00:00'))->toBe([true, true])
        ->and($live('2026-12-20 00:00:01'))->toBe([true, true])
        ->and($live('2026-12-20 21:30:00'))->toBe([true, true])
        ->and($live('2026-12-21 00:00:00'))->toBe([false, false]);
});

it('says in words when a deal runs, whichever dates are given', function (): void {
    Carbon::setTestNow('2026-12-18 09:00:00');
    $text = fn (?string $start, ?string $end): string => Deal::describeSchedule($start ? Carbon::parse($start) : null, $end ? Carbon::parse($end) : null);

    expect($text(null, null))->toBe('Starts today and has no end date: it runs until it is turned off.')
        ->and($text('2026-12-25', null))->toBe('Starts on 25 Dec 2026 and has no end date: it runs until it is turned off.')
        ->and($text(null, '2026-12-31'))->toBe('Starts today and runs until the end of 31 Dec 2026.')
        ->and($text('2026-12-01', '2026-12-18'))->toBe('Started on 1 Dec 2026 and runs until the end of today.')
        ->and($text('2026-12-01', '2026-12-10'))->toBe('Started on 1 Dec 2026 and ended after 10 Dec 2026.');
});

it('lets a deal be for one day, and refuses an end before today when it starts today', function (): void {
    Carbon::setTestNow('2026-12-18 09:00:00');
    $form = fn (?string $start, string $end) => Livewire::test(CreateDeal::class)
        ->fillForm(['name' => 'Dated', 'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE), 'discount_value' => 5, 'starts_at' => $start, 'ends_at' => $end])
        ->call('create');

    $form(null, '2026-12-17')->assertHasFormErrors(['ends_at']);
    $form('2026-12-20', '2026-12-20')->assertHasNoFormErrors();

    // Opened and saved again as it is.
    Livewire::test(EditDeal::class, ['record' => Deal::sole()->getRouteKey()])->call('save')->assertHasNoFormErrors();
    expect(Deal::sole()->ends_at->toDateTimeString())->toBe('2026-12-20 23:59:59');
});

// ── Two deals ────────────────────────────────────────────────────────────

it('says when a product is already in another deal', function (): void {
    bulkProduct('Shared');
    bulkDeal(['name' => 'Older deal', 'applies_to_all' => true]);
    bulkDeal(['name' => 'Switched off', 'applies_to_all' => true, 'is_active' => false]);

    Livewire::test(CreateDeal::class)
        ->fillForm(['applies_to_all' => true])
        ->assertSee('also in the deal “Older deal”')
        ->assertSee('Gets “Older deal” instead')
        ->assertDontSee('Switched off');
});

// ── The tills ────────────────────────────────────────────────────────────

it('tells an open till which deals run, and nothing when they are the ones it has', function (): void {
    $branch = testBranch();
    $in = bulkProduct('In');
    $out = bulkProduct('Out');
    $deal = bulkDeal(['applies_to_all' => true]);
    $deal->exemptProducts()->attach($out->id);

    $ask = fn (array $known = []) => $this->postJson(tenantUrl('/pos/updates'), $known + ['branch_id' => $branch->id])->assertOk();
    $first = $ask()->json();

    expect($first['deals'])->toHaveCount(1)
        ->and($first['deals'][0])->toMatchArray(['id' => $deal->id, 'discount_type' => 'percentage', 'discount_value' => 10, 'products' => [$in->id]]);

    $ask($first)->assertJsonMissingPath('deals')->assertJsonPath('deals_version', $first['deals_version']);

    $deal->update(['is_active' => false]);
    $ask($first)->assertJsonPath('deals', []);
});

it('charges the deal of the moment a sale was made, when it is posted later', function (): void {
    $product = bulkProduct('Dated');
    bulkDeal(['applies_to_all' => true, 'ends_at' => '2026-12-20']);
    Carbon::setTestNow('2026-12-21 00:10:00');
    $service = app(DealService::class);

    expect($service->activeDealsForProducts([$product->id]))->toBe([])
        ->and($service->activeDealsForProducts([$product->id], Carbon::parse('2026-12-20 23:55:00')))->toHaveKey($product->id);
});
