<?php

use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\TenantSetting;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Services\PosSettings;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * POS customer-facing second display (Master Control → POS → Customer
 * display). Two layers, the same rule the loyalty and voucher switches follow:
 *
 *  - Rendering: while a switch is off, nothing about the feature reaches the
 *    screen — no launcher flag on the terminal, no keypad on the display.
 *  - Enforcement: the display ROUTE re-reads the switch itself, so a bookmark,
 *    or a display window left open from before the switch was flipped, cannot
 *    keep the screen alive; and the keypad flag is pushed to the display on
 *    every state frame rather than read once at load, so a stale window stops
 *    offering a keypad the moment the landlord turns it off.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/** Flip the customer-display switches (and the loyalty switch behind them). */
function cdSwitches(bool $display, bool $numpad = false, bool $loyalty = true, ?string $media = null): void
{
    setTenantSettings([
        'pos_customer_display_enabled' => $display,
        'pos_customer_display_numpad_enabled' => $numpad,
        'pos_customer_display_media_url' => $media,
        'pos_loyalty_enabled' => $loyalty,
    ]);
}

function cdUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: ['pos.access', 'pos.checkout']));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** A priced, in-stock product with one sellable lot — the lot IS the price. */
function cdProductWithStock(Branch $branch, float $price = 100, float $qty = 5): StockBatch
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'CD'], ['name' => 'CD', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Display item '.uniqid(),
        'sku' => 'CD-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
        'is_batch_tracked' => true,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $qty,
        unitCost: 40,
    );

    return StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'CD-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

/** Ring one line through the terminal and hand back the checkout result. */
function cdCheckout(StockBatch $lot, ?int $customerId = null): array
{
    return Livewire::test(Pos::class)->instance()->completeCheckout([
        'employee_ids' => [testEmployeeId()],
        'items' => [[
            'product_id' => $lot->product_id,
            'bundle_id' => null,
            'batch_id' => $lot->id,
            'name' => 'Display item',
            'quantity' => 1,
            'price' => (float) $lot->sale_price,
            'vat_rate' => 0,
            'discount_type' => null,
            'discount_value' => 0,
            'serial_ids' => [],
        ]],
        'payments' => [['method' => 'cash', 'amount' => (float) $lot->sale_price]],
        'customer_id' => $customerId,
    ]);
}

// ── Switches ─────────────────────────────────────────────────────────────

it('defaults both display switches off, so a single-screen till grows nothing', function (): void {
    expect(TenantSetting::POS_DEFAULTS['customer_display_enabled'])->toBeFalse()
        ->and(TenantSetting::POS_DEFAULTS['customer_display_numpad_enabled'])->toBeFalse();

    // A tenant with no settings row at all reads exactly the same way.
    expect(app(PosSettings::class)->customerDisplayEnabled())->toBeFalse()
        ->and(app(PosSettings::class)->customerDisplayNumpadEnabled())->toBeFalse();
});

it('keeps the keypad off while loyalty is off, however the numpad switch is set', function (): void {
    // A keypad that can look nobody up is worse than no keypad: the entire
    // point of the number is the loyalty account behind it.
    cdSwitches(display: true, numpad: true, loyalty: false);

    expect(app(PosSettings::class)->customerDisplayEnabled())->toBeTrue()
        ->and(app(PosSettings::class)->customerDisplayNumpadEnabled())->toBeFalse();
});

it('keeps the keypad off for a walk-in-only tenant', function (): void {
    cdSwitches(display: true, numpad: true);
    setTenantSettings(['pos_walkin_only' => true]);

    expect(app(PosSettings::class)->customerDisplayNumpadEnabled())->toBeFalse();
});

it('treats a blank welcome video URL as "use the built-in animation"', function (): void {
    cdSwitches(display: true, media: '   ');
    expect(app(PosSettings::class)->customerDisplayMediaUrl())->toBeNull();

    cdSwitches(display: true, media: 'https://cdn.example.test/welcome.mp4');
    expect(app(PosSettings::class)->customerDisplayMediaUrl())->toBe('https://cdn.example.test/welcome.mp4');
});

// ── The display screen itself ────────────────────────────────────────────

it('refuses to render the display screen while the switch is off', function (): void {
    cdSwitches(display: false);

    $this->actingAs(cdUser(testBranch()))
        ->get(tenantUrl('pos/customer-display'))
        ->assertNotFound();
});

it('refuses the display screen to a user without pos.access', function (): void {
    cdSwitches(display: true);

    $this->actingAs(userWithPermissions('isms_products.view'))
        ->get(tenantUrl('pos/customer-display'))
        ->assertForbidden();
});

it('renders the display screen, branded and un-cacheable, when the switch is on', function (): void {
    setTenantSettings(['invoice_business_name' => 'Ribundu Super']);
    cdSwitches(display: true);

    $response = $this->actingAs(cdUser(testBranch()))
        ->get(tenantUrl('pos/customer-display'))
        ->assertOk()
        ->assertSee('Ribundu Super', escape: false);

    // A public-facing lane screen must never be served out of a shared cache:
    // the next shop on the same proxy must not get this one's basket.
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('renders the display with no keypad while the number pad switch is off', function (): void {
    cdSwitches(display: true, numpad: false);

    $body = $this->actingAs(cdUser(testBranch()))
        ->get(tenantUrl('pos/customer-display'))
        ->assertOk()
        ->getContent();

    expect($body)->toMatch('/numpad:\s+false/');
});

it('renders the display with the keypad once the number pad switch is on', function (): void {
    cdSwitches(display: true, numpad: true);

    $body = $this->actingAs(cdUser(testBranch()))
        ->get(tenantUrl('pos/customer-display'))
        ->assertOk()
        ->getContent();

    expect($body)->toMatch('/numpad:\s+true/');
});

// ── The terminal side ────────────────────────────────────────────────────

it('hands the terminal both switches off while the display is off', function (): void {
    cdSwitches(display: false);
    $this->actingAs(cdUser(testBranch()));

    $body = Livewire::test(Pos::class)->html();

    expect($body)->toContain('customerDisplayEnabled: false')
        ->and($body)->toContain('customerDisplayNumpad: false');
});

it('hands the terminal the switches and the display URL once it is on', function (): void {
    cdSwitches(display: true, numpad: true);
    $this->actingAs(cdUser(testBranch()));

    $body = Livewire::test(Pos::class)->html();

    expect($body)->toContain('customerDisplayEnabled: true')
        ->and($body)->toContain('customerDisplayNumpad: true')
        // JSON-encoded into the Alpine config, so the slashes are escaped.
        ->and($body)->toContain('pos\/customer-display');
});

// ── The closing screen's figures ─────────────────────────────────────────

it('answers a completed sale with the points it actually moved', function (): void {
    cdSwitches(display: true, numpad: true);

    LoyaltyProgram::create([
        'name' => 'Points',
        'base_earn_rate' => 1,
        'redemption_rate' => 1,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
    ]);

    $branch = testBranch();
    $user = cdUser($branch);
    $this->actingAs($user);

    $till = Till::create([
        'identifier' => 'CD-'.uniqid(),
        'name' => 'Front Till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);
    session(['pos_till_id' => $till->id]);
    app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 0);

    $customer = Customer::create([
        'business_name' => 'Nimal Perera',
        'phone' => '0771234567',
        'is_active' => true,
    ]);

    $result = cdCheckout(cdProductWithStock($branch, price: 100), $customer->id);

    expect($result['ok'])->toBeTrue()
        // Read off the ledger the sale just wrote, never recomputed on the
        // client — a tier multiplier or an earn threshold can therefore never
        // make the shopper's screen disagree with their own account.
        ->and($result['loyalty']['earned'])->toEqual(100.0)
        ->and($result['loyalty']['balance'])->toEqual(100.0);
});

it('reports no loyalty summary for a walk-in sale', function (): void {
    cdSwitches(display: true);

    $branch = testBranch();
    $this->actingAs(cdUser($branch));

    $till = Till::create([
        'identifier' => 'CD-'.uniqid(),
        'name' => 'Front Till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);
    session(['pos_till_id' => $till->id]);
    app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 0);

    $result = cdCheckout(cdProductWithStock($branch, price: 100));

    expect($result['ok'])->toBeTrue()
        ->and($result['loyalty'])->toBeNull();
});
