<?php

use App\Filament\Central\Resources\TenantResource\Pages\ManageTenantEntitlements;
use App\Filament\Pages\Pos;
use App\Filament\Resources\SalesOrderResource\Pages\EditSalesOrder;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Customers\Customer;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\HeldSale;
use App\Models\Sales\HeldSaleItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Sales\PosSession;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\Till;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\PosSessionService;
use App\Services\PosSettings;
use App\Services\SalesOrderService;
use App\Support\LineCategory;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * The "unlisted item" — the rush-hour buffer for stock that is on the counter
 * but not yet in the system (received, with no product record and no GRN
 * behind it). These tests pin the three promises the feature makes:
 *
 *  1. It sells and prints like any other line, but moves NO stock (no
 *     product_id, so nothing reaches BranchStock, StockMovement, a lot or a
 *     bin card).
 *  2. On the POS terminal it can be created, held/resumed, edited and
 *     converted intact. The Sales Order desk no longer adds new unlisted
 *     lines (use a made-to-order custom item instead), but orders created
 *     while the feature was on keep theirs editable through the edit form.
 *  3. It is off until the landlord turns it on per tenant (Master Control →
 *     POS → Unlisted items), and a crafted payload is refused server-side
 *     while it is off, on every write path.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/** Flip the tenant's unlisted-items master switch and bust the cache. */
function setUnlistedEnabled(bool $enabled = true): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['pos_unlisted_items_enabled' => $enabled]);
    $tenant->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));
}

function unlistedPosUser(Branch $branch): User
{
    $user = userWithPermissions(
        'pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount',
        'pos.voucher', 'pos.loyalty_redeem', 'pos_cash_movements.create',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function unlistedPosTill(Branch $branch): Till
{
    return Till::create([
        'identifier' => 'TILL-'.uniqid(),
        'name' => 'Front Till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);
}

function unlistedPosSession(Branch $branch, Till $till, float $opening = 100): PosSession
{
    session(['pos_till_id' => $till->id]);

    return app(PosSessionService::class)->open(
        branchId: $branch->id,
        tillId: $till->id,
        openingBalance: $opening,
    );
}

/**
 * One unlisted cart line in the exact shape `cartPayload()` builds in
 * pos.blade.php: no product, no bundle, its own name, unit and discount.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function unlistedCartLine(array $overrides = []): array
{
    return array_merge([
        'product_id' => null,
        'bundle_id' => null,
        'is_unlisted' => true,
        'name' => 'Other 1',
        'unit_id' => UnitOfMeasure::first()->id,
        'quantity' => 2,
        'price' => 500,
        'vat_rate' => 0,
        'batch_id' => null,
        'serial_ids' => [],
        'discount_type' => null,
        'discount_value' => 0,
    ], $overrides);
}

function unlistedPosCall(string $method, mixed ...$args): mixed
{
    if ($method === 'completeCheckout' && isset($args[0]) && is_array($args[0])) {
        $args[0]['employee_ids'] ??= [testEmployeeId()];
    }

    return Livewire::test(Pos::class)->instance()->{$method}(...$args);
}

function unlistedSoUser(Branch $branch, string ...$extra): User
{
    $user = userWithPermissions(
        'isms_sales_orders.access', 'isms_sales_orders.view', 'isms_sales_orders.view_all',
        'isms_sales_orders.create', 'isms_sales_orders.edit', 'isms_sales_orders.update_status',
        'isms_sales_orders.invoice', 'isms_sales_orders.cancel',
        ...$extra,
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function unlistedSoCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'Unlisted Customer '.uniqid(),
        'phone' => '0778888888',
        'is_active' => true,
    ]);
}

/**
 * The unlisted line shape the order terminals post to createOrder() / the
 * service — mirroring create-sales-order.blade.php's cartPayload().
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function unlistedSoLine(array $overrides = []): array
{
    return array_merge([
        'is_unlisted' => true,
        'is_custom' => false,
        'product_id' => null,
        'product_name' => 'Other 1',
        'unit_id' => UnitOfMeasure::first()->id,
        'quantity' => 2,
        'unit_price' => 500,
        'vat_rate' => 0,
        'discount_type' => null,
        'discount_value' => 0,
    ], $overrides);
}

// ── Master switch ─────────────────────────────────────────────────────────
it('is off by default, and the master control toggle turns it on', function (): void {
    // No settings row yet — the safe reading applies.
    expect(app(PosSettings::class)->unlistedItemsEnabled())->toBeFalse();
    expect(TenantSetting::POS_DEFAULTS['unlisted_items_enabled'])->toBeFalse();

    // The terminal payloads agree: nothing renders while off.
    $branch = testBranch();
    $this->actingAs(unlistedPosUser($branch));
    expect(Livewire::test(Pos::class)->viewData('unlistedEnabled'))->toBeFalse();

    // The landlord toggle writes the column the settings reader reads.
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $tenant = Tenant::create([
        'name' => 'Acme Unlisted',
        'slug' => 'acme-unlisted-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->fillForm(['features' => ['unlisted_items' => true]])
        ->call('saveFeatures')
        ->assertHasNoErrors();

    expect((bool) $tenant->refresh()->settingsRow->pos_unlisted_items_enabled)->toBeTrue();
    expect($tenant->settingsRow->posSection()['unlisted_items_enabled'])->toBeTrue();
});

// ── POS: checkout ─────────────────────────────────────────────────────────

it('sells an unlisted item at the POS and moves no stock', function (): void {
    $branch = testBranch();
    $this->actingAs(unlistedPosUser($branch));
    $till = unlistedPosTill($branch);
    unlistedPosSession($branch, $till, 100);
    setUnlistedEnabled(true);
    $unit = UnitOfMeasure::first();

    // 2 × 500, less a per-unit fixed 100 → 2 × 100 = 200 off, 800 net.
    $result = unlistedPosCall('completeCheckout', [
        'items' => [unlistedCartLine([
            'name' => 'Other 1',
            'unit_id' => $unit->id,
            'quantity' => 2,
            'price' => 500,
            'discount_type' => 'fixed',
            'discount_value' => 100,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 800]],
        'discount' => 0,
    ]);

    expect($result['ok'])->toBeTrue();

    $invoice = Invoice::firstOrFail();
    $item = $invoice->items()->firstOrFail();

    expect((int) $item->product_id)->toBe(0)
        ->and($item->is_unlisted)->toBeTrue()
        ->and($item->product_name)->toBe('Other 1')
        ->and((int) $item->unit_id)->toBe($unit->id)
        ->and((float) $item->quantity)->toBe(2.0)
        ->and((float) $item->unit_price)->toBe(500.0)
        ->and($item->discount_type)->toBe('fixed')
        ->and((float) $item->discount_value)->toBe(100.0)
        ->and((float) $item->discount_amount)->toBe(200.0)
        ->and((float) $item->line_total)->toBe(800.0)
        ->and((float) $invoice->net_total)->toBe(800.0);

    // No stock was touched: no product_id on the line means no movement, no
    // branch stock row, no lot.
    expect(StockMovement::count())->toBe(0);
    expect(BranchStock::count())->toBe(0);
});

it('computes the unlisted line from any three of the four numbers', function (): void {
    // This is the client-side arithmetic's server counterpart — the discount
    // is stored per unit, so the net the invoice shows is the authoritative
    // one. "Two of these for 900 all in" (net typed, unit price solved) must
    // land on the invoice as the operator approved it.
    $solved = window_vellix_unlisted_solve([
        'quantity' => 2,
        'unit_price' => 0,
        'discount' => 0,
        'net' => 900,
    ], ['net']);

    expect($solved['unit_price'])->toBe(450.0)
        ->and($solved['solved'])->toBe('unit_price');

    // And the reverse: 2 at 450 less 50 each → net 800.
    $solved = window_vellix_unlisted_solve([
        'quantity' => 2,
        'unit_price' => 450,
        'discount' => 100,
        'net' => 0,
    ], ['quantity', 'unit_price', 'discount']);

    expect($solved['net'])->toBe(800.0)
        ->and($solved['solved'])->toBe('net');
});

it('refuses an unlisted checkout while the master switch is off', function (): void {
    $branch = testBranch();
    $this->actingAs(unlistedPosUser($branch));
    $till = unlistedPosTill($branch);
    unlistedPosSession($branch, $till, 100);

    $result = unlistedPosCall('completeCheckout', [
        'items' => [unlistedCartLine()],
        'payments' => [['method' => 'cash', 'amount' => 1000]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toBe('Unlisted items are disabled for this workspace.');
    expect(Invoice::count())->toBe(0);
    expect(StockMovement::count())->toBe(0);
});

// ── POS: hold / resume ────────────────────────────────────────────────────

it('keeps an unlisted line through hold and resume', function (): void {
    $branch = testBranch();
    $this->actingAs(unlistedPosUser($branch));
    $till = unlistedPosTill($branch);
    unlistedPosSession($branch, $till, 100);
    setUnlistedEnabled(true);
    $unit = UnitOfMeasure::first();

    $held = unlistedPosCall('holdSale', [
        'items' => [unlistedCartLine(['unit_id' => $unit->id, 'quantity' => 3, 'price' => 250])],
    ]);

    expect($held['ok'])->toBeTrue();

    $heldItem = HeldSaleItem::firstOrFail();
    expect($heldItem->is_unlisted)->toBeTrue()
        ->and((int) $heldItem->unit_id)->toBe($unit->id)
        ->and($heldItem->product_name)->toBe('Other 1')
        ->and((float) $heldItem->quantity)->toBe(3.0);

    $resumed = unlistedPosCall('resumeSale', HeldSale::firstOrFail()->id);

    expect($resumed['ok'])->toBeTrue();
    expect($resumed['payload']['items'][0]['is_unlisted'])->toBeTrue();
    expect($resumed['payload']['items'][0]['unit_id'])->toBe($unit->id);
    expect($resumed['payload']['items'][0]['product_name'])->toBe('Other 1');

    // The resumed sale checks out exactly like a freshly typed one.
    $checkout = unlistedPosCall('completeCheckout', [
        'items' => [unlistedCartLine(['unit_id' => $unit->id, 'quantity' => 3, 'price' => 250])],
        'payments' => [['method' => 'cash', 'amount' => 750]],
    ]);

    expect($checkout['ok'])->toBeTrue();
    expect(Invoice::firstOrFail()->items()->first()->is_unlisted)->toBeTrue();
    expect(StockMovement::count())->toBe(0);
});

it('refuses to hold an unlisted cart while the master switch is off', function (): void {
    $branch = testBranch();
    $this->actingAs(unlistedPosUser($branch));
    $till = unlistedPosTill($branch);
    unlistedPosSession($branch, $till, 100);

    $result = unlistedPosCall('holdSale', ['items' => [unlistedCartLine()]]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toBe('Unlisted items are disabled for this workspace.');
    expect(HeldSale::count())->toBe(0);
});

// ── Sales Order: edit ─────────────────────────────────────────────────────

it('round-trips an unlisted line through the edit form, discount intact', function (): void {
    $branch = testBranch();
    $this->actingAs(unlistedSoUser($branch, 'isms_sales_orders.discount'));
    setUnlistedEnabled(true);
    $customer = unlistedSoCustomer();
    $unit = UnitOfMeasure::first();

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [unlistedSoLine([
            'product_name' => 'Other 1',
            'unit_id' => $unit->id,
            'quantity' => 2,
            'unit_price' => 500,
            'discount_type' => 'fixed',
            'discount_value' => 100,
        ])],
    );

    // The edit is made by a rep WITHOUT the discount permission — the gate
    // compares the submitted discount against the record's on the same line
    // identity, and an unlisted line is keyed by its NAME (unlike catalog
    // lines, which key on product id) precisely so an ordinary
    // two-unlisted-line order stays editable.
    $this->actingAs(unlistedSoUser($branch));

    // The edit form rehydrates the line as an unlisted line, not a catalog one.
    Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->assertFormSet(fn (array $state): bool => $state['items'][0]['is_unlisted'] === true
            && $state['items'][0]['product_name'] === 'Other 1'
            && (int) $state['items'][0]['unit_id'] === $unit->id
            && (float) $state['items'][0]['discount_value'] === 100.0);

    // Saving without touching the discount keeps it — the rep cannot change
    // it, but the form sending it back unchanged must not strip it either.
    Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    $order->refresh();
    $item = $order->items()->firstOrFail();
    expect($item->is_unlisted)->toBeTrue()
        ->and((float) $item->discount_amount)->toBe(200.0)
        ->and((float) $item->line_total)->toBe(800.0);

    // Renaming the placeholder to the real product name is the whole point of
    // the feature — the operator who can grant a discount (the desk that
    // typed one) fixes the name later. The line must stay unlisted, keep its
    // unit and keep its discount.
    $this->actingAs(unlistedSoUser($branch, 'isms_sales_orders.discount'));

    Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->set('data.items.0.product_name', 'Roasted beans 1kg')
        ->call('save')
        ->assertHasNoFormErrors();

    $order->refresh();
    $item = $order->items()->firstOrFail();

    expect($item->is_unlisted)->toBeTrue()
        ->and($item->product_name)->toBe('Roasted beans 1kg')
        ->and((int) $item->unit_id)->toBe($unit->id)
        ->and((float) $item->discount_amount)->toBe(200.0)
        ->and((float) $item->line_total)->toBe(800.0);
});

it('allows keeping existing unlisted lines but blocks adding new ones while off', function (): void {
    $branch = testBranch();
    $this->actingAs(unlistedSoUser($branch));
    setUnlistedEnabled(true);
    $customer = unlistedSoCustomer();

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [unlistedSoLine(['product_name' => 'Other 1'])],
    );

    // Switch goes off AFTER the order exists.
    setUnlistedEnabled(false);

    // Keeping the existing line (and renaming it) is still allowed — the desk
    // must be able to fix or remove a line that predates the switch.
    Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->set('data.items.0.product_name', 'Other 1 (renamed)')
        ->call('save')
        ->assertHasNoFormErrors();

    // Adding a second unlisted line is refused — the feature is off.
    $component = Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()]);
    $items = $component->get('data.items');
    $items[] = unlistedSoLine(['product_name' => 'Other 2']);

    $component
        ->set('data.items', $items)
        ->call('save')
        ->assertHasFormErrors(['items']);

    expect($order->refresh()->items()->count())->toBe(1);
    expect($order->items()->first()->product_name)->toBe('Other 1 (renamed)');
});

// ── Invoice print ─────────────────────────────────────────────────────────

it('prints the unlisted name and unit on the receipt', function (): void {
    $branch = testBranch();
    $this->actingAs(unlistedPosUser($branch));
    $till = unlistedPosTill($branch);
    unlistedPosSession($branch, $till, 100);
    setUnlistedEnabled(true);
    $unit = UnitOfMeasure::first();

    $result = unlistedPosCall('completeCheckout', [
        'items' => [unlistedCartLine(['name' => 'Other 1', 'unit_id' => $unit->id, 'quantity' => 2, 'price' => 500])],
        'payments' => [['method' => 'cash', 'amount' => 1000]],
    ]);

    $invoice = Invoice::firstOrFail();
    $receipt = unlistedPosCall('receiptDocument', (int) $invoice->id, 'thermal80');

    expect($receipt['ok'])->toBeTrue();
    expect($receipt['html'])
        ->toContain('Other 1')
        ->toContain($unit->code);
});

// ── Categories ────────────────────────────────────────────────────────────
//
// An unlisted line may be filed under a main category and a sub category. BOTH
// ARE OPTIONAL, independently: a line may name neither, a main category alone
// (a sub category is never required, even when the main one has some), or
// both. Nothing about filing the line may stand between the operator and the
// sale, so an id that does not resolve degrades to "no category" rather than
// refusing the checkout.

/**
 * A small category tree, keyed so a test can say what it means:
 *
 *   beverages ─ juice, soda, (retired: inactive sub)
 *   hardware  ─ tools
 *   stationery            (a main category with no sub categories at all)
 *   retired               (inactive main category)
 *   packaging             (the system "Packaging & Add-ons" category)
 *
 * @return array<string, MainCategory|SubCategory>
 */
function unlistedCategoryTree(): array
{
    // array_merge, not `+`: the overrides must win over the defaults.
    $main = fn (string $name, string $code, array $extra = []) => MainCategory::create(
        array_merge(['name' => $name, 'sort_code' => $code, 'is_active' => true], $extra),
    );
    $sub = fn ($parent, string $name, string $code, bool $active = true) => SubCategory::create(
        ['main_category_id' => $parent->id, 'name' => $name, 'sort_code' => $code, 'is_active' => $active],
    );

    $beverages = $main('Beverages', 'BEV');
    $hardware = $main('Hardware', 'HDW');

    return [
        'beverages' => $beverages,
        'juice' => $sub($beverages, 'Juice', 'JUC'),
        'soda' => $sub($beverages, 'Soda', 'SOD'),
        'old_squash' => $sub($beverages, 'Old squash', 'OLD', active: false),
        'hardware' => $hardware,
        'tools' => $sub($hardware, 'Tools', 'TLS'),
        'stationery' => $main('Stationery', 'STN'),
        'retired' => $main('Retired', 'RET', ['is_active' => false]),
        'packaging' => $main('Packaging & Add-ons', 'PKG', ['is_system' => true]),
    ];
}

/** A tenant, a branch, a user, a till and an open shift, with unlisted items switched on. */
function unlistedPosReady(): void
{
    $branch = testBranch();
    test()->actingAs(unlistedPosUser($branch));
    unlistedPosSession($branch, unlistedPosTill($branch), 100);
    setUnlistedEnabled(true);
}

/** Check out one unlisted line and return the invoice line it became. */
function unlistedCheckoutLine(array $lineOverrides): InvoiceItem
{
    $result = unlistedPosCall('completeCheckout', [
        'items' => [unlistedCartLine($lineOverrides)],
        'payments' => [['method' => 'cash', 'amount' => 1000]],
    ]);

    expect($result['ok'])->toBeTrue(json_encode($result));

    return InvoiceItem::query()->latest('id')->firstOrFail();
}

describe('the category tree on offer', function (): void {
    it('lists active main categories with their active sub categories, never the system one', function (): void {
        unlistedCategoryTree();

        $options = MainCategory::terminalOptions();

        // Alphabetical; the inactive and the system category are not offered.
        expect(array_column($options, 'name'))->toBe(['Beverages', 'Hardware', 'Stationery']);

        // Sub categories nest under their own main category, active only.
        $byName = collect($options)->keyBy('name');
        expect(array_column($byName['Beverages']['sub_categories'], 'name'))->toBe(['Juice', 'Soda'])
            ->and(array_column($byName['Hardware']['sub_categories'], 'name'))->toBe(['Tools']);

        // A main category with no sub categories is still offered: picking it
        // alone is a complete answer.
        expect($byName['Stationery']['sub_categories'])->toBe([]);
    });

    it('offers nothing to another workspace', function (): void {
        unlistedCategoryTree();

        $other = Tenant::create(['name' => 'Other Shop', 'slug' => 'other-shop-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);

        expect(app(CurrentContext::class)->runForTenant($other, fn () => MainCategory::terminalOptions()))
            ->toBe([]);
    });

    it('is handed to the POS terminal and to the sales order grid while unlisted items are on', function (): void {
        $branch = testBranch();
        $this->actingAs(unlistedPosUser($branch));
        setUnlistedEnabled(true);
        unlistedCategoryTree();

        $expected = MainCategory::terminalOptions();

        expect($expected)->not->toBe([])
            ->and(Livewire::test(Pos::class)->viewData('categoryOptions'))->toBe($expected);

        $this->actingAs(unlistedSoUser($branch));
        $order = app(SalesOrderService::class)->create(
            header: ['branch_id' => $branch->id, 'customer_id' => unlistedSoCustomer()->id],
            lines: [unlistedSoLine()],
        );

        // The grid prints the tree into its x-data, so a category's name is on the page.
        Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
            ->assertSee('Beverages')
            ->assertSee('Stationery');
    });

    it('is not even loaded while unlisted items are off, since nothing could open the builder', function (): void {
        $branch = testBranch();
        $this->actingAs(unlistedPosUser($branch));
        unlistedCategoryTree();

        // The switch is off by default. The terminal gets an empty tree ...
        expect(Livewire::test(Pos::class)->viewData('categoryOptions'))->toBe([]);

        // ... and so does the order grid, whose form re-renders on every
        // keystroke and is held to a query budget (SalesOrderFormPerfTest).
        $this->actingAs(unlistedSoUser($branch));
        $order = app(SalesOrderService::class)->create(
            header: ['branch_id' => $branch->id, 'customer_id' => unlistedSoCustomer()->id],
            lines: [unlistedSoLine()],
        );

        Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
            ->assertDontSee('Stationery');
    });

    it('draws both optional dropdowns in the unlisted-item builder', function (): void {
        $branch = testBranch();
        $this->actingAs(unlistedPosUser($branch));

        Livewire::test(Pos::class)
            ->assertSee('Main category')
            ->assertSee('Sub category')
            ->assertSee('(optional)');
    });
});

describe('at the POS', function (): void {
    beforeEach(function (): void {
        unlistedPosReady();
        $this->tree = unlistedCategoryTree();
    });

    it('files the line under the main and sub category picked', function (): void {
        $item = unlistedCheckoutLine([
            'main_category_id' => $this->tree['beverages']->id,
            'sub_category_id' => $this->tree['juice']->id,
        ]);

        expect($item->is_unlisted)->toBeTrue()
            ->and((int) $item->main_category_id)->toBe($this->tree['beverages']->id)
            ->and((int) $item->sub_category_id)->toBe($this->tree['juice']->id);

        // Still no stock: filing a line under a category is only a label.
        expect(StockMovement::count())->toBe(0);
    });

    it('does not need a sub category once a main category is picked', function (): void {
        // Beverages HAS sub categories, and none is required.
        $item = unlistedCheckoutLine(['main_category_id' => $this->tree['beverages']->id]);

        expect((int) $item->main_category_id)->toBe($this->tree['beverages']->id)
            ->and($item->sub_category_id)->toBeNull();
    });

    it('does not need either: both are optional', function (): void {
        // The cart line as the terminal builds it when nothing was picked.
        $item = unlistedCheckoutLine(['main_category_id' => null, 'sub_category_id' => null]);

        expect($item->main_category_id)->toBeNull()
            ->and($item->sub_category_id)->toBeNull();

        // And a payload from before the feature existed, with no keys at all.
        $legacy = unlistedCartLine();
        unset($legacy['main_category_id'], $legacy['sub_category_id']);

        $result = unlistedPosCall('completeCheckout', [
            'items' => [$legacy],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        expect($result['ok'])->toBeTrue();
    });

    it('settles which pair is stored', function (?string $main, ?string $sub, ?string $storedMain, ?string $storedSub): void {
        $id = fn (?string $key) => match (true) {
            $key === null => null,
            $key === 'missing' => 987654,
            default => $this->tree[$key]->id,
        };

        $item = unlistedCheckoutLine(['main_category_id' => $id($main), 'sub_category_id' => $id($sub)]);

        expect($item->main_category_id === null ? null : (int) $item->main_category_id)->toBe($id($storedMain))
            ->and($item->sub_category_id === null ? null : (int) $item->sub_category_id)->toBe($id($storedSub));
    })->with([
        'a sub category on its own gets its main category filled in' => [null, 'juice', 'beverages', 'juice'],
        'a sub category beats a main category it is not under' => ['hardware', 'juice', 'beverages', 'juice'],
        'an inactive sub category already on the line is kept' => ['beverages', 'old_squash', 'beverages', 'old_squash'],
        'a main category with no sub categories' => ['stationery', null, 'stationery', null],
        'an id that does not exist is no category, not an error' => ['missing', 'missing', null, null],
        'a real main category survives an unknown sub category' => ['beverages', 'missing', 'beverages', null],
    ]);

    it('drops a category deleted since the cart was built, and never errors on it', function (): void {
        $this->tree['hardware']->delete();

        $item = unlistedCheckoutLine(['main_category_id' => $this->tree['hardware']->id, 'sub_category_id' => $this->tree['tools']->id]);

        // Tools is still a live row, but it is the sub of a deleted main: the
        // sub resolves on its own and brings its parent along.
        expect((int) $item->sub_category_id)->toBe($this->tree['tools']->id);

        $this->tree['tools']->delete();
        $item = unlistedCheckoutLine(['main_category_id' => $this->tree['hardware']->id, 'sub_category_id' => $this->tree['tools']->id]);

        expect($item->main_category_id)->toBeNull()
            ->and($item->sub_category_id)->toBeNull();
    });

    it('ignores a category id that belongs to another workspace', function (): void {
        $other = Tenant::create(['name' => 'Other Shop', 'slug' => 'other-shop-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);

        [$theirMain, $theirSub] = app(CurrentContext::class)->runForTenant($other, function (): array {
            $main = MainCategory::create(['name' => 'Their Goods', 'sort_code' => 'THR', 'is_active' => true]);
            $sub = SubCategory::create(['main_category_id' => $main->id, 'name' => 'Their Sub', 'sort_code' => 'THS', 'is_active' => true]);

            return [$main, $sub];
        });

        // A crafted payload naming another business's ids stores nothing.
        $item = unlistedCheckoutLine(['main_category_id' => $theirMain->id, 'sub_category_id' => $theirSub->id]);

        expect($item->main_category_id)->toBeNull()
            ->and($item->sub_category_id)->toBeNull();
    });

    it('still refuses a category that is not even an id', function (): void {
        $result = unlistedPosCall('completeCheckout', [
            'items' => [unlistedCartLine(['main_category_id' => 'beverages'])],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        expect($result['ok'])->toBeFalse();
        expect(Invoice::count())->toBe(0);
    });

    it('keeps the categories through hold and resume', function (): void {
        $held = unlistedPosCall('holdSale', ['items' => [unlistedCartLine([
            'main_category_id' => $this->tree['beverages']->id,
            'sub_category_id' => $this->tree['soda']->id,
        ])]]);

        expect($held['ok'])->toBeTrue();

        $heldItem = HeldSaleItem::firstOrFail();
        expect((int) $heldItem->main_category_id)->toBe($this->tree['beverages']->id)
            ->and((int) $heldItem->sub_category_id)->toBe($this->tree['soda']->id);

        // Resumed, the cart gets them back to put in the builder and the payload.
        $resumed = unlistedPosCall('resumeSale', HeldSale::firstOrFail()->id);

        expect($resumed['payload']['items'][0]['main_category_id'])->toBe($this->tree['beverages']->id)
            ->and($resumed['payload']['items'][0]['sub_category_id'])->toBe($this->tree['soda']->id);

        // ... and the resumed line checks out under them.
        $item = unlistedCheckoutLine($resumed['payload']['items'][0] + unlistedCartLine());

        expect((int) $item->main_category_id)->toBe($this->tree['beverages']->id)
            ->and((int) $item->sub_category_id)->toBe($this->tree['soda']->id);
    });

    it('holds a main-only or uncategorised line just as well', function (): void {
        $held = unlistedPosCall('holdSale', ['items' => [
            unlistedCartLine(['name' => 'Main only', 'main_category_id' => $this->tree['stationery']->id]),
            unlistedCartLine(['name' => 'Neither']),
        ]]);

        expect($held['ok'])->toBeTrue();

        $items = HeldSaleItem::orderBy('id')->get();
        expect((int) $items[0]->main_category_id)->toBe($this->tree['stationery']->id)
            ->and($items[0]->sub_category_id)->toBeNull()
            ->and($items[1]->main_category_id)->toBeNull()
            ->and($items[1]->sub_category_id)->toBeNull();
    });

    it('gives the categories back when the last sale is amended', function (): void {
        $item = unlistedCheckoutLine([
            'main_category_id' => $this->tree['hardware']->id,
            'sub_category_id' => $this->tree['tools']->id,
        ]);

        $amend = unlistedPosCall('amendSale', (int) $item->invoice_id);

        expect($amend['ok'])->toBeTrue(json_encode($amend));
        expect($amend['payload']['items'][0]['main_category_id'])->toBe($this->tree['hardware']->id)
            ->and($amend['payload']['items'][0]['sub_category_id'])->toBe($this->tree['tools']->id);
    });

    it('files only an unlisted line: a catalog line takes its product\'s categories, whatever is claimed', function (): void {
        $product = Product::create([
            'name' => 'Real Product',
            'sku' => 'REAL-1',
            'main_category_id' => $this->tree['hardware']->id,
            'base_unit_id' => UnitOfMeasure::first()->id,
        ]);

        $held = unlistedPosCall('holdSale', ['items' => [[
            'product_id' => $product->id,
            'bundle_id' => null,
            'is_unlisted' => false,
            'name' => 'Real Product',
            'quantity' => 1,
            'price' => 100,
            'main_category_id' => $this->tree['beverages']->id,
            'sub_category_id' => $this->tree['juice']->id,
        ]]]);

        expect($held['ok'])->toBeTrue(json_encode($held));
        expect(HeldSaleItem::firstOrFail()->main_category_id)->toBeNull()
            ->and(HeldSaleItem::firstOrFail()->sub_category_id)->toBeNull();
    });
});

describe('on a sales order', function (): void {
    beforeEach(function (): void {
        $this->branch = testBranch();
        $this->actingAs(unlistedSoUser($this->branch));
        setUnlistedEnabled(true);
        $this->customer = unlistedSoCustomer();
        $this->tree = unlistedCategoryTree();
    });

    it('files the line under the categories picked, with either or both left out', function (): void {
        $order = app(SalesOrderService::class)->create(
            header: ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id],
            lines: [
                unlistedSoLine(['product_name' => 'Both', 'main_category_id' => $this->tree['beverages']->id, 'sub_category_id' => $this->tree['juice']->id]),
                unlistedSoLine(['product_name' => 'Main only', 'main_category_id' => $this->tree['hardware']->id]),
                unlistedSoLine(['product_name' => 'Sub only', 'sub_category_id' => $this->tree['tools']->id]),
                unlistedSoLine(['product_name' => 'Neither']),
            ],
        );

        $stored = $order->items()->orderBy('id')->get()
            ->map(fn (SalesOrderItem $i): array => [
                $i->product_name,
                $i->main_category_id === null ? null : (int) $i->main_category_id,
                $i->sub_category_id === null ? null : (int) $i->sub_category_id,
            ])->all();

        expect($stored)->toBe([
            ['Both', $this->tree['beverages']->id, $this->tree['juice']->id],
            ['Main only', $this->tree['hardware']->id, null],
            // The sub category's main category is filled in.
            ['Sub only', $this->tree['hardware']->id, $this->tree['tools']->id],
            ['Neither', null, null],
        ]);
    });

    it('keeps the categories through the edit form, and lets the desk change or clear them', function (): void {
        $order = app(SalesOrderService::class)->create(
            header: ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id],
            lines: [unlistedSoLine(['main_category_id' => $this->tree['beverages']->id, 'sub_category_id' => $this->tree['juice']->id])],
        );

        // The form hands the line to the grid with its categories ...
        Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
            ->assertFormSet(fn (array $state): bool => (int) $state['items'][0]['main_category_id'] === $this->tree['beverages']->id
                && (int) $state['items'][0]['sub_category_id'] === $this->tree['juice']->id);

        // ... so a plain save, which rewrites every line, does not lose them.
        Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        $item = $order->refresh()->items()->firstOrFail();
        expect((int) $item->main_category_id)->toBe($this->tree['beverages']->id)
            ->and((int) $item->sub_category_id)->toBe($this->tree['juice']->id);

        // Re-filing it under another pair ...
        Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
            ->set('data.items.0.main_category_id', $this->tree['hardware']->id)
            ->set('data.items.0.sub_category_id', $this->tree['tools']->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $item = $order->refresh()->items()->firstOrFail();
        expect((int) $item->main_category_id)->toBe($this->tree['hardware']->id)
            ->and((int) $item->sub_category_id)->toBe($this->tree['tools']->id);

        // ... and clearing both is allowed: they are optional.
        Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
            ->set('data.items.0.main_category_id', null)
            ->set('data.items.0.sub_category_id', null)
            ->call('save')
            ->assertHasNoFormErrors();

        $item = $order->refresh()->items()->firstOrFail();
        expect($item->main_category_id)->toBeNull()
            ->and($item->sub_category_id)->toBeNull();
    });

    it('carries the categories onto the invoice when the order is invoiced', function (): void {
        $order = app(SalesOrderService::class)->create(
            header: ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id],
            lines: [
                unlistedSoLine(['product_name' => 'Filed', 'main_category_id' => $this->tree['beverages']->id, 'sub_category_id' => $this->tree['soda']->id]),
                unlistedSoLine(['product_name' => 'Not filed']),
            ],
        );

        $invoice = app(SalesOrderService::class)->convertToInvoice($order);

        $items = $invoice->items()->orderBy('id')->get()->keyBy('product_name');

        expect($items['Filed']->is_unlisted)->toBeTrue()
            ->and((int) $items['Filed']->main_category_id)->toBe($this->tree['beverages']->id)
            ->and((int) $items['Filed']->sub_category_id)->toBe($this->tree['soda']->id)
            ->and($items['Not filed']->main_category_id)->toBeNull()
            ->and($items['Not filed']->sub_category_id)->toBeNull();
    });

    it('keeps the categories when an invoiced order is edited and its invoice re-snapshotted', function (): void {
        $order = app(SalesOrderService::class)->create(
            header: ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id],
            lines: [unlistedSoLine(['main_category_id' => $this->tree['beverages']->id, 'sub_category_id' => $this->tree['juice']->id])],
        );
        $invoice = app(SalesOrderService::class)->convertToInvoice($order);

        // The order line is re-filed after invoicing; the re-snapshot follows it.
        $order->items()->firstOrFail()->update([
            'main_category_id' => $this->tree['hardware']->id,
            'sub_category_id' => $this->tree['tools']->id,
        ]);

        app(InvoiceService::class)->resyncFromSalesOrder($invoice->refresh(), $order->refresh());

        $item = $invoice->items()->firstOrFail();
        expect((int) $item->main_category_id)->toBe($this->tree['hardware']->id)
            ->and((int) $item->sub_category_id)->toBe($this->tree['tools']->id);
    });
});

/**
 * The INSERT statements run against `$table` while `$callback` runs.
 *
 * @return array<int, string>
 */
function unlistedInsertsInto(string $table, Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    return collect($log)
        ->pluck('query')
        ->filter(fn (string $sql): bool => str_starts_with(strtolower($sql), 'insert into "'.$table.'"'))
        ->values()
        ->all();
}

describe('a line filed under no category', function (): void {
    // The live deploy does not run migrations, so code can reach a server before
    // its schema does. A line with nothing to file must therefore write the row
    // it always did, never naming a category column - holding, selling and
    // invoicing ordinary lines cannot be made to depend on the migration. Only
    // choosing a category needs it.

    beforeEach(function (): void {
        $this->branch = testBranch();
        $this->actingAs(unlistedPosUser($this->branch));
        unlistedPosSession($this->branch, unlistedPosTill($this->branch), 100);
        setUnlistedEnabled(true);
        $this->tree = unlistedCategoryTree();
    });

    $names = fn (array $inserts, string $column): bool => collect($inserts)->contains(fn (string $sql): bool => str_contains($sql, $column));

    it('holds without naming a category column, whether or not the payload claims one', function () use ($names): void {
        $product = Product::create([
            'name' => 'Real Product', 'sku' => 'REAL-2', 'main_category_id' => $this->tree['hardware']->id,
            'base_unit_id' => UnitOfMeasure::first()->id,
        ]);

        $inserts = unlistedInsertsInto('held_sale_items', fn () => unlistedPosCall('holdSale', ['items' => [
            unlistedCartLine(['name' => 'Unfiled']),
            // A catalog line is never filed under categories of its own.
            ['product_id' => $product->id, 'bundle_id' => null, 'is_unlisted' => false, 'name' => 'Real Product', 'quantity' => 1, 'price' => 100,
                'main_category_id' => $this->tree['beverages']->id, 'sub_category_id' => $this->tree['juice']->id],
        ]]));

        expect($inserts)->toHaveCount(2)
            ->and($names($inserts, 'main_category_id'))->toBeFalse()
            ->and($names($inserts, 'sub_category_id'))->toBeFalse();
    });

    it('names only the category columns that have a value', function () use ($names): void {
        $inserts = unlistedInsertsInto('held_sale_items', fn () => unlistedPosCall('holdSale', ['items' => [
            unlistedCartLine(['main_category_id' => $this->tree['beverages']->id]),
        ]]));

        expect($names($inserts, 'main_category_id'))->toBeTrue()
            ->and($names($inserts, 'sub_category_id'))->toBeFalse();

        $inserts = unlistedInsertsInto('held_sale_items', fn () => unlistedPosCall('holdSale', ['items' => [
            unlistedCartLine(['main_category_id' => $this->tree['beverages']->id, 'sub_category_id' => $this->tree['juice']->id]),
        ]]));

        expect($names($inserts, 'main_category_id'))->toBeTrue()
            ->and($names($inserts, 'sub_category_id'))->toBeTrue();
    });

    it('invoices without naming a category column, and names them once one is picked', function () use ($names): void {
        $plain = unlistedInsertsInto('invoice_items', fn () => unlistedCheckoutLine(['name' => 'Unfiled']));

        expect($plain)->toHaveCount(1)
            ->and($names($plain, 'main_category_id'))->toBeFalse()
            ->and($names($plain, 'sub_category_id'))->toBeFalse();

        $filed = unlistedInsertsInto('invoice_items', fn () => unlistedCheckoutLine(['main_category_id' => $this->tree['hardware']->id]));

        expect($names($filed, 'main_category_id'))->toBeTrue();
    });

    it('writes order lines, and re-snapshots their invoice, without naming a category column', function () use ($names): void {
        $this->actingAs(unlistedSoUser($this->branch));
        $customer = unlistedSoCustomer();

        $orderInserts = unlistedInsertsInto('sales_order_items', function () use ($customer, &$order): void {
            $order = app(SalesOrderService::class)->create(
                header: ['branch_id' => $this->branch->id, 'customer_id' => $customer->id],
                lines: [unlistedSoLine(['product_name' => 'Unfiled'])],
            );
        });

        expect($orderInserts)->toHaveCount(1)
            ->and($names($orderInserts, 'main_category_id'))->toBeFalse();

        $invoice = app(SalesOrderService::class)->convertToInvoice($order);

        $resync = unlistedInsertsInto('invoice_items', fn () => app(InvoiceService::class)->resyncFromSalesOrder($invoice->refresh(), $order->refresh()));

        expect($resync)->toHaveCount(1)
            ->and($names($resync, 'main_category_id'))->toBeFalse()
            ->and($names($resync, 'sub_category_id'))->toBeFalse();
    });
});

describe('the line category rule', function (): void {
    it('stores nothing for a line that is not an unlisted one', function (): void {
        $tree = unlistedCategoryTree();

        expect(LineCategory::forLine(false, $tree['beverages']->id, $tree['juice']->id))
            ->toBe(['main_category_id' => null, 'sub_category_id' => null]);

        expect(LineCategory::forLine(true, $tree['beverages']->id, $tree['juice']->id))
            ->toBe(['main_category_id' => $tree['beverages']->id, 'sub_category_id' => $tree['juice']->id]);
    });

    it('reads blank, zero and non-numeric ids as no category', function (mixed $main, mixed $sub): void {
        unlistedCategoryTree();

        expect(LineCategory::resolve($main, $sub))
            ->toBe(['main_category_id' => null, 'sub_category_id' => null]);
    })->with([
        'nulls' => [null, null],
        'blank strings' => ['', ''],
        'zeros' => [0, '0'],
        'negative' => [-1, -1],
        'words' => ['beverages', 'juice'],
        'arrays' => [[1], [2]],
    ]);

    it('lists only the columns that have a value', function (): void {
        $tree = unlistedCategoryTree();

        expect(LineCategory::columns(true, $tree['beverages']->id, $tree['juice']->id))
            ->toBe(['main_category_id' => $tree['beverages']->id, 'sub_category_id' => $tree['juice']->id])
            ->and(LineCategory::columns(true, $tree['beverages']->id, null))
            ->toBe(['main_category_id' => $tree['beverages']->id])
            ->and(LineCategory::columns(true, null, null))->toBe([])
            ->and(LineCategory::columns(false, $tree['beverages']->id, $tree['juice']->id))->toBe([]);
    });

    it('accepts ids as the strings a form sends', function (): void {
        $tree = unlistedCategoryTree();

        expect(LineCategory::resolve((string) $tree['beverages']->id, (string) $tree['juice']->id))
            ->toBe(['main_category_id' => $tree['beverages']->id, 'sub_category_id' => $tree['juice']->id]);
    });
});

// ── Server arithmetic (the shared VellixUnlisted contract) ────────────────

/**
 * The solve() contract, evaluated the same way the browser evaluates it —
 * copied from the script so the test does not depend on a JS runtime. This is
 * the regression net for the "fill any three" promise: net = qty × price −
 * discount, with the untouch-touched priority and the nonsense guards.
 *
 * @param  array{quantity:float,unit_price:float,discount:float,net:float}  $values
 * @param  array<int,string>  $touched
 * @return array{quantity:float,unit_price:float,discount:float,net:float,solved:?string}
 */
function window_vellix_unlisted_solve(array $values, array $touched): array
{
    $v = [
        'quantity' => (float) $values['quantity'],
        'unit_price' => (float) $values['unit_price'],
        'discount' => (float) $values['discount'],
        'net' => (float) $values['net'],
    ];

    $order = ['net', 'unit_price', 'discount', 'quantity'];
    $untouched = array_values(array_filter($order, fn (string $f): bool => ! in_array($f, $touched, true)));
    $stale = array_reverse($touched);

    foreach ([...$untouched, ...$stale] as $field) {
        $solved = null;

        if ($field === 'net') {
            $solved = round($v['quantity'] * $v['unit_price'] - $v['discount'], 2);
            $solved = $solved < 0 ? null : $solved;
        } elseif ($field === 'discount') {
            $solved = round($v['quantity'] * $v['unit_price'] - $v['net'], 2);
            $solved = $solved < 0 ? null : $solved;
        } elseif ($field === 'unit_price') {
            if ($v['quantity'] <= 0) {
                continue;
            }
            $solved = round(($v['net'] + $v['discount']) / $v['quantity'], 2);
            $solved = $solved < 0 ? null : $solved;
        } elseif ($field === 'quantity') {
            if ($v['unit_price'] <= 0) {
                continue;
            }
            $solved = round((($v['net'] + $v['discount']) / $v['unit_price']) * 10000) / 10000;
            $solved = $solved <= 0 ? null : $solved;
        }

        if ($solved !== null) {
            $v[$field] = $solved;

            return [...$v, 'solved' => $field];
        }
    }

    return [...$v, 'solved' => null];
}
