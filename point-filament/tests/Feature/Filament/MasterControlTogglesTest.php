<?php

use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Central\Resources\TenantResource\Pages\ManageTenantEntitlements;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Lookups\VoucherType;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use App\Services\PosSessionService;
use App\Services\PosSettings;
use App\Services\StockMovementService;
use App\Services\VoucherService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/**
 * Master Control → POS (Decision Log: loyalty/voucher master switches) and the
 * tenant-branding work (business-name override, relocated logo upload, login
 * hero logo). Two layers are deliberately exercised for every feature:
 *
 *  - Rendering: a switched-off feature must never reach the DOM (the Alpine
 *    flags in pos.blade.php and the custom login view).
 *  - Enforcement: a crafted payload or a direct service call must be refused
 *    server-side even though the frontend hides the control.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/** Flip the tenant's master switches and bust every settings cache. */
function setMasterSwitches(bool $loyalty = true, bool $vouchers = true): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], [
        'pos_loyalty_enabled' => $loyalty,
        'pos_vouchers_enabled' => $vouchers,
    ]);
    $tenant->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));
}

/** Flip the tenant's VAT master switch and bust the settings cache. */
function setVatEnabled(bool $enabled = true): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['invoice_vat_enabled' => $enabled]);
    $tenant->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));
}

function setNegativeStockAllowed(bool $enabled): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['pos_allow_negative_stock' => $enabled]);
    $tenant->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));
}

/** A user with POS + checkout + discount rights on a branch, like PosPageTest. */
function masterPosUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        // pos.discount was split into cart_discount/line_discount, and vouchers
        // and loyalty redemption became grants of their own — these toggles are
        // tested against a cashier who is allowed all of them, so that what the
        // master switch refuses is never confused with a missing permission.
        'pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount',
        'pos.voucher', 'pos.loyalty_redeem', 'pos_cash_movements.create',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function masterPosTill(Branch $branch): Till
{
    return Till::create([
        'identifier' => 'TILL-'.uniqid(),
        'name' => 'Front Till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);
}

function masterPosSession(Branch $branch, Till $till): PosSession
{
    session(['pos_till_id' => $till->id]);

    return app(PosSessionService::class)->open(
        branchId: $branch->id,
        tillId: $till->id,
        openingBalance: 100,
    );
}

function masterPosProduct(float $salePrice = 100): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'POS'], ['name' => 'POS', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Item '.uniqid(),
        'sku' => 'POS-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so masterPosStock()'s lot prices itself from it.
    $product->setAttribute('sale_price', $salePrice);

    return $product;
}

function masterPosStock(Product $product, Branch $branch, float $qty): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $qty,
        unitCost: 40,
    );

    // Checkout prices from a sellable lot — the lot IS the price.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'MC-B-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function masterPosCall(string $method, mixed ...$args): mixed
{
    if ($method === 'completeCheckout' && isset($args[0]) && is_array($args[0])) {
        $args[0]['employee_ids'] ??= [testEmployeeId()];
    }

    return Livewire::test(Pos::class)->instance()->{$method}(...$args);
}

function masterPosCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'POS Customer '.uniqid(),
        'phone' => '0771234567',
        'is_active' => true,
    ]);
}

function masterActiveProgram(): LoyaltyProgram
{
    return LoyaltyProgram::create([
        'name' => 'Test Program',
        'base_earn_rate' => 1,
        'redemption_rate' => 10,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 100,
        'points_validity_days' => 365,
        'is_active' => true,
    ]);
}

// ── Landlord settings (defaults + EditTenant) ──────────────────────────────

it('defaults promotions on and employee commission off for a fresh tenant', function (): void {
    $row = currentTestTenant()->settingsRow;

    expect((bool) $row->pos_loyalty_enabled)->toBeTrue();
    expect((bool) $row->pos_vouchers_enabled)->toBeTrue();
    expect((bool) $row->pos_employee_commission_enabled)->toBeFalse();
    expect(app(PosSettings::class)->employeeCommissionEnabled())->toBeFalse();
    expect((bool) $row->posSection()['allow_negative_stock'])->toBeFalse();
    expect(app(PosSettings::class)->allowNegativeStock())->toBeFalse();
    expect((bool) $row->pos_line_amount_changes_quantity)->toBeTrue();
    expect(app(PosSettings::class)->lineAmountChangesQuantity())->toBeTrue();
});

it('saves the POS master switches from the Entitlements tab', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));

    $tenant = Tenant::create([
        'name' => 'Acme Corp',
        'slug' => 'acme-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->fillForm(['features' => [
            'loyalty' => false,
            'vouchers' => false,
            'employee_commission' => true,
            'negative_stock' => true,
        ]])
        ->call('saveFeatures')
        ->assertHasNoErrors();

    $settings = $tenant->refresh()->settingsRow;

    expect((bool) $settings->pos_loyalty_enabled)->toBeFalse();
    expect((bool) $settings->pos_vouchers_enabled)->toBeFalse();
    expect((bool) $settings->pos_employee_commission_enabled)->toBeTrue();
    expect((bool) $settings->pos_allow_negative_stock)->toBeTrue();
});

it('sends the line-amount quantity behavior to the POS terminal', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));

    $page = Livewire::test(Pos::class);
    expect($page->html())->toContain('lineAmountChangesQuantity: true');

    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['pos_line_amount_changes_quantity' => false]);
    $tenant->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));

    expect(Livewire::test(Pos::class)->html())->toContain('lineAmountChangesQuantity: false');
});

it('sends the negative-stock master switch to the POS terminal', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    $outOfStock = masterPosProduct();
    masterPosStock($outOfStock, $branch, 0);

    $page = Livewire::test(Pos::class);
    expect($page->html())->toContain('allowNegativeStock: false');
    expect(collect(posProducts($page))->firstWhere('id', $outOfStock->id)['front_lot'])->toBeNull();

    setNegativeStockAllowed(true);

    $page = Livewire::test(Pos::class);
    $zeroStockProduct = collect(posProducts($page))->firstWhere('id', $outOfStock->id);
    expect($page->html())->toContain('allowNegativeStock: true')
        ->and($zeroStockProduct['front_lot']['available_quantity'])->toBe(0.0);
});

it('books a POS sale below stock only when negative stock is enabled', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    $till = masterPosTill($branch);
    masterPosSession($branch, $till);
    $product = masterPosProduct();
    masterPosStock($product, $branch, 2);

    setNegativeStockAllowed(true);

    $result = masterPosCall('completeCheckout', [
        'items' => [[
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 5, 'price' => 100, 'vat_rate' => 0,
        ]],
        'payments' => [['method' => 'cash', 'amount' => 500]],
    ]);

    expect($result['ok'])->toBeTrue();
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(-3.0);
    expect((float) StockBatch::where('product_id', $product->id)->value('available_quantity'))->toBe(-3.0);
});

it('allows a POS sale from an empty priced lot when negative stock is enabled', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    $till = masterPosTill($branch);
    masterPosSession($branch, $till);
    $product = masterPosProduct();
    masterPosStock($product, $branch, 0);
    setNegativeStockAllowed(true);

    $result = masterPosCall('completeCheckout', [
        'items' => [[
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'vat_rate' => 0,
        ]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    expect($result['ok'])->toBeTrue();
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(-1.0);
    expect((float) StockBatch::where('product_id', $product->id)->value('available_quantity'))->toBe(-1.0);
});

it('shows the employee picker only when commission is enabled', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));

    $html = Livewire::test(Pos::class)->html();
    expect($html)->not->toContain('Employees who made this sale');

    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['pos_employee_commission_enabled' => true]);
    $tenant->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));

    $html = Livewire::test(Pos::class)->html();
    expect($html)->toContain('Employees who made this sale');
});

// ── POS terminal: rendering and payload ────────────────────────────────────

it('sends the master switches and business name to the POS terminal', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    setMasterSwitches(loyalty: true, vouchers: false);

    $html = Livewire::test(Pos::class)->html();

    expect($html)->toContain('loyaltyEnabled: true')
        ->and($html)->toContain('vouchersEnabled: false')
        ->and($html)->toContain('businessName: ')
        // The tenant title bar and the Alpine-unmount guards are present in
        // the DOM regardless of state — the flag values above decide whether
        // the sections survive Alpine's runtime. Each guard now also carries
        // the cashier's own grant (pos.voucher / pos.loyalty_redeem), so the
        // master switch and the permission both have to hold.
        ->and($html)->toContain('businessName || \'POS\'')
        ->and($html)->toContain('x-if="vouchersEnabled && canVoucher"')
        ->and($html)->toContain('loyaltyEnabled && canRedeemLoyalty && loyaltyProgram');
});

it('refuses voucher codes at checkout when vouchers are disabled', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    $till = masterPosTill($branch);
    masterPosSession($branch, $till);
    $product = masterPosProduct();
    masterPosStock($product, $branch, 10);
    setMasterSwitches(vouchers: false);

    $result = masterPosCall('completeCheckout', [
        'items' => [[
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'vat_rate' => 0,
        ]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'voucher_codes' => ['SAVE10'],
    ]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('disabled');
    expect(Invoice::count())->toBe(0);
});

it('refuses loyalty redemption at checkout when loyalty is disabled', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    $till = masterPosTill($branch);
    masterPosSession($branch, $till);
    $product = masterPosProduct();
    masterPosStock($product, $branch, 10);
    setMasterSwitches(loyalty: false);

    $result = masterPosCall('completeCheckout', [
        'items' => [[
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'vat_rate' => 0,
        ]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'redeem_points' => 100,
    ]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('disabled');
    expect(Invoice::count())->toBe(0);
});

it('refuses voucher preview when vouchers are disabled', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    setMasterSwitches(vouchers: false);

    $result = masterPosCall('previewVoucher', 'SAVE10');

    expect($result['ok'])->toBeFalse();
    expect($result['message'])->toContain('disabled');
});

it('serves no loyalty context when loyalty is disabled, even with an active program', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    setMasterSwitches(loyalty: false);
    masterActiveProgram();
    $customer = masterPosCustomer();

    $context = masterPosCall('customerContext', $customer->id);

    expect($context['loyalty_program'])->toBeNull();
    expect($context['loyalty_balance'])->toBe(0.0);
});

// ── Service layer enforcement ──────────────────────────────────────────────

it('rejects voucher validation through the service layer when disabled', function (): void {
    setMasterSwitches(vouchers: false);
    $type = VoucherType::where('is_balance_based', false)->first() ?? VoucherType::first();
    $discountType = DiscountType::where('code', DiscountType::PERCENTAGE)->first() ?? DiscountType::first();
    $voucher = Voucher::create([
        'code' => 'SAVE10', 'name' => 'Save 10%', 'voucher_type_id' => $type->id,
        'discount_type_id' => $discountType->id, 'discount_value' => 10, 'minimum_purchase' => 0,
        'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);

    expect(fn () => app(VoucherService::class)->validate($voucher->code, null, null, 1000))
        ->toThrow(RuntimeException::class, 'disabled');
});

it('silently skips earning points when loyalty is disabled', function (): void {
    setMasterSwitches(loyalty: false);
    $customer = masterPosCustomer();
    $invoice = Mockery::mock(Invoice::class);

    expect(app(LoyaltyService::class)->earn($customer, $invoice))->toBeNull();
    expect(CustomerLoyaltyBalance::count())->toBe(0);
});

it('refuses redemption and adjustments when loyalty is disabled', function (): void {
    setMasterSwitches(loyalty: false);
    $customer = masterPosCustomer();

    expect(fn () => app(LoyaltyService::class)->redeem($customer, 100))
        ->toThrow(RuntimeException::class, 'disabled');
    expect(fn () => app(LoyaltyService::class)->adjust($customer, 10, 'opening'))
        ->toThrow(RuntimeException::class, 'disabled');
});

// ── Business-name precedence ───────────────────────────────────────────────

it('prefers the invoice business name over the branding app name', function (): void {
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], TenantSetting::flatten([
        'branding' => ['app_name' => 'Branding App Name'],
        'invoice' => ['business_name' => 'Invoice Business Name'],
    ]));
    $tenant->unsetRelation('settingsRow');

    expect(app(PosSettings::class)->businessName())->toBe('Invoice Business Name');
});

it('falls back to the branding app name when no business name is set', function (): void {
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], TenantSetting::flatten([
        'branding' => ['app_name' => 'Branding App Name'],
        'invoice' => ['business_name' => null],
    ]));
    $tenant->unsetRelation('settingsRow');

    expect(app(PosSettings::class)->businessName())->toBe('Branding App Name');
});

it('falls back to the platform name when neither is set', function (): void {
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], TenantSetting::flatten([
        'branding' => ['app_name' => null],
        'invoice' => ['business_name' => null],
    ]));
    $tenant->unsetRelation('settingsRow');

    expect(app(PosSettings::class)->businessName())->toBe((string) config('app.name'));
});

// ── VAT master switch ───────────────────────────────────────────────────────

it('defaults VAT to disabled for a fresh tenant', function (): void {
    $row = currentTestTenant()->settingsRow;

    expect((bool) $row->invoice_vat_enabled)->toBeFalse();
});

it('saves the VAT master switch from the Invoice tab', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));

    $tenant = Tenant::create([
        'name' => 'Acme Corp',
        'slug' => 'acme-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->fillForm([
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'settings' => [
                'invoice' => ['vat_enabled' => true],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect((bool) $tenant->refresh()->settingsRow->invoice_vat_enabled)->toBeTrue();
});

it('sends the VAT master switch to the POS terminal', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));

    expect(Livewire::test(Pos::class)->html())->toContain('vatEnabled: false');

    setVatEnabled(true);

    expect(Livewire::test(Pos::class)->html())->toContain('vatEnabled: true');
});

it('ignores a VAT rate submitted at checkout while VAT is disabled for the tenant', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    $till = masterPosTill($branch);
    masterPosSession($branch, $till);
    $product = masterPosProduct();
    masterPosStock($product, $branch, 10);

    // A crafted payload claiming 15% VAT — the frontend never renders a rate
    // control while the master switch is off, so this exercises the same
    // "hidden control, enforced server-side" rule as the voucher/loyalty
    // checks above, at the point money actually changes hands.
    $result = masterPosCall('completeCheckout', [
        'items' => [[
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'vat_rate' => 15,
        ]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    expect($result['ok'])->toBeTrue();

    $invoice = Invoice::firstOrFail();
    expect((float) $invoice->vat_total)->toBe(0.0);
    expect((float) $invoice->items->first()->vat_rate)->toBe(0.0);
});

it('applies the submitted VAT rate at checkout once the tenant has VAT switched on', function (): void {
    $branch = testBranch();
    $this->actingAs(masterPosUser($branch));
    $till = masterPosTill($branch);
    masterPosSession($branch, $till);
    $product = masterPosProduct();
    masterPosStock($product, $branch, 10);
    setVatEnabled(true);

    $result = masterPosCall('completeCheckout', [
        'items' => [[
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'vat_rate' => 15,
        ]],
        'payments' => [['method' => 'cash', 'amount' => 115]],
    ]);

    expect($result['ok'])->toBeTrue();

    $invoice = Invoice::firstOrFail();
    expect((float) $invoice->vat_total)->toBe(15.0);
});

// ── Login page branding ────────────────────────────────────────────────────

it('renders the login page with the hero-sized tenant logo wrapper', function (): void {
    $html = Livewire::test(Login::class)->html();

    expect($html)->toContain('fi-simple-page .fi-simple-header .fi-logo')
        ->and($html)->toContain('4.5rem');
});

it('brands the login page with the tenant business name', function (): void {
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], TenantSetting::flatten([
        'branding' => ['app_name' => null],
        'invoice' => ['business_name' => 'Acme Impex'],
    ]));
    $tenant->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));

    $this->get(tenantUrl('/app/login'))->assertOk()->assertSee('Acme Impex');
});

it('resolves the branding tenant from the slug query parameter on a universal host', function (): void {
    $tenant = currentTestTenant();
    $context = app(CurrentContext::class);
    $context->forgetTenant();
    request()->query->set('slug', $tenant->slug);

    try {
        expect($context->brandingTenant()?->id)->toBe($tenant->id);
    } finally {
        request()->query->remove('slug');
    }
});
