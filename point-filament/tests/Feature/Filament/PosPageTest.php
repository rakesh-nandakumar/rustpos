<?php

use App\Exceptions\InsufficientStockException;
use App\Filament\Pages\Pos;
use App\Filament\Pages\Reports\CashMovementsReport;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Central\StorageSetting;
use App\Models\Customers\Customer;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\CashMovementReason;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\ReturnReason;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Lookups\VoucherType;
use App\Models\Permission;
use App\Models\Returns\CreditNote;
use App\Models\Returns\RefundMethod;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CashMovement;
use App\Models\Sales\HeldSale;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\Scopes\BranchScope;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Services\BatchService;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\CustomerCreditService;
use App\Services\GrnService;
use App\Services\InvoiceService;
use App\Services\PosSessionService;
use App\Services\StockMovementService;
use App\Services\Storage\TenantStorage;
use App\Services\VoucherService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Renderless;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 5 (docs/migration-plan.md) — ported from PosController. Covers the
 * parity pass the plan names explicitly: checkout with mixed payment methods,
 * overpayment→credit-note issuance, insufficient-stock rejection including the
 * concurrent-checkout race case, held-sale hold/resume/discard, till session
 * lifecycle, cash movements, and sale amendment.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function posUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        // pos.discount was split into cart_discount/line_discount, and vouchers
        // and loyalty redemption became grants of their own — a "fully able
        // cashier" now means all five.
        'pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount',
        'pos.voucher', 'pos.loyalty_redeem', 'pos_cash_movements.create',
        // Sees the drawer's cash at the till (opt-in: App\Support\TillCash).
        'pos.view_till_cash',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function posTill(Branch $branch): Till
{
    return Till::create([
        'identifier' => 'TILL-'.uniqid(),
        'name' => 'Front Till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);
}

function posProduct(float $salePrice = 100, float $vatRate = 0, bool $batchTracked = true): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'POS'], ['name' => 'POS', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Item '.uniqid(),
        'sku' => 'POS-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => $vatRate,
        // Batch-tracked by default: the lot picker, FEFO/FIFO ordering and
        // the override-permission gate this suite exercises only apply to a
        // batch-tracked product (see is_batch_tracked on Product) — most of
        // this file's fixtures predate that switch and assume it is on.
        // Batch-tracking-OFF tests opt out explicitly via $batchTracked.
        'is_batch_tracked' => $batchTracked,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so posStock()'s lot prices itself from it (the lot IS the price).
    $product->setAttribute('sale_price', $salePrice);

    return $product;
}

function posStock(Product $product, Branch $branch, float $qty): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $qty,
        unitCost: 40,
    );

    // Stock also needs a sellable lot — the lot IS the price now, so every
    // unit sold must sit in one (BatchService::sellableFor() drives the POS).
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'B-TEST-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function posCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'POS Customer '.uniqid(),
        'phone' => '0771234567',
        'is_active' => true,
    ]);
}

it('shows the selected lot cost or the unified pool average in the POS catalog', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));

    $batchTracked = posProduct();
    posStock($batchTracked, $branch, 2);

    $unified = posProduct(batchTracked: false);
    posStock($unified, $branch, 2);
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $unified->id,
        'internal_batch_number' => 'B-POOL-'.uniqid(),
        'received_quantity' => 1,
        'available_quantity' => 1,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $unified->sale_price,
        'batch_cost' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $costs = fn (): array => collect(posProducts())->mapWithKeys(fn (array $p): array => [$p['id'] => $p['front_lot']['cost_price']])->all();

    expect($costs())->toEqual([$batchTracked->id => 40, $unified->id => 60]);

    $lots = Livewire::test(Pos::class)->instance()->productLots($batchTracked->id, $branch->id);
    expect((float) $lots[0]['lots'][0]['cost_price'])->toBe(40.0);

    setTenantSettings(['cost_tracking_mode' => 'disabled']);

    expect($costs())->toBe([$batchTracked->id => null, $unified->id => null]);
});

/**
 * One cart line in the exact shape `cartPayload()` builds in pos.blade.php:
 * every key is always present, and `product_id`/`bundle_id` are mutually
 * exclusive with the unused one sent as an explicit null.
 *
 * @param  array<string,mixed>  $overrides
 * @return array<string,mixed>
 */
function posCartLine(array $overrides = []): array
{
    return array_merge([
        'product_id' => null,
        'bundle_id' => null,
        'name' => 'Cart line',
        'quantity' => 1,
        'price' => 100,
        'vat_rate' => 0,
        'batch_id' => null,
        'serial_ids' => [],
        'discount_type' => null,
        'discount_value' => 0,
    ], $overrides);
}

/**
 * A two-component bundle priced below the sum of its parts, so the
 * proportional split in InvoiceService::sellBundleLine() is exercised.
 *
 * @param  array<int,array{product:Product,quantity:float}>  $components
 */
function posBundle(array $components, float $salePrice): ProductBundle
{
    $bundle = ProductBundle::create([
        'name' => 'Bundle '.uniqid(),
        'sku' => 'BDL-'.strtoupper(uniqid()),
        'sale_price' => $salePrice,
        'is_active' => true,
    ]);

    foreach ($components as $component) {
        $bundle->items()->create([
            'product_id' => $component['product']->id,
            'quantity' => $component['quantity'],
        ]);
    }

    return $bundle->load('items.product');
}

/** Opens a till session and binds it to the POS device session var. */
function posOpenSession(Branch $branch, Till $till, float $opening = 0): PosSession
{
    session(['pos_till_id' => $till->id]);

    return app(PosSessionService::class)->open(
        branchId: $branch->id,
        tillId: $till->id,
        openingBalance: $opening,
    );
}

/**
 * Mount the POS page through Livewire — which exercises its full getViewData()
 * payload build, the same work a real page load does — then invoke one of its
 * action methods and return that method's result.
 *
 * Livewire's Testable::call() has no return-value accessor in the installed
 * version (unknown methods are forwarded to the response), and these actions
 * report success/failure by return value, exactly as the source controller
 * reported it by redirect-with-errors.
 */
function posCall(string $method, mixed ...$args): mixed
{
    $instance = Livewire::test(Pos::class)->instance();

    if ($method === 'completeCheckout' && isset($args[0]) && is_array($args[0])) {
        $args[0]['employee_ids'] ??= [testEmployeeId()];
    }

    // Every product line now prices from a lot — the browser gets the lot
    // from the picker, but tests build cart lines by hand. Mirror the picker:
    // inject the FEFO-front sellable lot of each product line that doesn't
    // already carry one (bundle lines never do). When no branch is resolvable
    // the payload is left untouched so the no-branch error still surfaces.
    if (($method === 'completeCheckout' || $method === 'holdSale')
        && isset($args[0]['items']) && is_array($args[0]['items'])) {
        $branchId = $instance->resolveBranchId($instance->resolveActiveSession());
        if ($branchId) {
            $args[0]['items'] = array_map(function (array $item) use ($branchId): array {
                if (empty($item['product_id']) || ! empty($item['batch_id'])) {
                    return $item;
                }
                $lot = app(BatchService::class)->sellableFor((int) $item['product_id'], $branchId)->first();
                if ($lot) {
                    $item['batch_id'] = $lot->id;
                }

                return $item;
            }, $args[0]['items']);
        }
    }

    return $instance->{$method}(...$args);
}

it('renders the POS page for a user with pos.access', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));

    $this->get(tenantUrl('/app/pos'))->assertOk();

    Livewire::test(Pos::class)
        ->assertViewHas('cashMovementsUrl', CashMovementsReport::getUrl());
});

it('disables browser autocomplete on the touch POS product search', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));

    $html = $this->get(tenantUrl('/app/pos'))->assertOk()->getContent();

    expect($html)->toMatch('/<input\b[^>]*x-ref="searchInput"[^>]*autocomplete="off"[^>]*>/s');
});

it('keeps approval password inputs out of the POS until their dialogs open', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $html = $this->get(tenantUrl('/app/pos'))->assertOk()->getContent();

    foreach (['approvalOpen', 'cashOutApprovalOpen', 'stockWithdrawalApprovalOpen', 'returnApprovalOpen', 'quickProductApprovalOpen'] as $state) {
        expect($html)->toMatch('/<template x-if="'.$state.'">\s*<input[^>]*type="password"[^>]*autocomplete="new-password"/s');
    }
});

it('makes POS price editing available to existing POS tenants without granting it to every cashier', function (): void {
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::where('name', 'pos.access')->pluck('id'));
    $tenant->flushEntitlementCache();

    $admin = fullAdmin();
    $cashier = userWithPermissions('pos.access');
    $manager = userWithPermissions('pos.access', 'pos.edit_price');
    expect($admin->hasPermissionTo('pos.edit_price'))->toBeFalse();

    $migration = require database_path('migrations/2026_10_11_000005_grant_pos_price_edit_entitlement.php');
    $migration->up();

    expect($admin->hasPermissionTo('pos.edit_price'))->toBeTrue()
        ->and($manager->hasPermissionTo('pos.edit_price'))->toBeTrue()
        ->and($cashier->hasPermissionTo('pos.edit_price'))->toBeFalse();
});

it('saves an authorized POS unit price to the selected batch at checkout', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'pos.edit_price'));
    posOpenSession($branch, posTill($branch));
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 5);
    $lot = StockBatch::where('product_id', $product->id)->firstOrFail();

    $result = posCall('completeCheckout', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name,
            'batch_id' => $lot->id, 'price' => 125, 'price_override' => true])],
        'payments' => [['method' => 'cash', 'amount' => 125]],
    ]);

    expect($result['ok'])->toBeTrue();
    expect((float) $lot->refresh()->sale_price)->toBe(125.0);
    expect((float) Invoice::firstOrFail()->items()->firstOrFail()->unit_price)->toBe(125.0);
    expect(AuditLog::where('action', 'product.price_updated')->count())->toBe(1);
});

it('saves a non-batch POS unit price for future sales at that branch', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'pos.edit_price'));
    posOpenSession($branch, posTill($branch));
    $product = posProduct(salePrice: 100, batchTracked: false);
    posStock($product, $branch, 5);

    $result = posCall('completeCheckout', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name,
            'price' => 140, 'price_override' => true])],
        'payments' => [['method' => 'cash', 'amount' => 140]],
    ]);

    expect($result['ok'])->toBeTrue();
    expect((float) StockBatch::where('product_id', $product->id)->firstOrFail()->sale_price)->toBe(140.0);
    expect((float) Invoice::firstOrFail()->items()->firstOrFail()->unit_price)->toBe(140.0);
});

it('rejects an unauthorized POS price edit without changing the stock price', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout'));
    posOpenSession($branch, posTill($branch));
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 5);
    $lot = StockBatch::where('product_id', $product->id)->firstOrFail();

    $result = posCall('completeCheckout', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name,
            'batch_id' => $lot->id, 'price' => 125, 'price_override' => true])],
        'payments' => [['method' => 'cash', 'amount' => 125]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect((float) $lot->refresh()->sale_price)->toBe(100.0);
    expect(Invoice::count())->toBe(0);
});

it('rolls back a POS price edit when checkout fails', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'pos.edit_price'));
    posOpenSession($branch, posTill($branch));
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 1);
    $lot = StockBatch::where('product_id', $product->id)->firstOrFail();

    $result = posCall('completeCheckout', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name,
            'batch_id' => $lot->id, 'quantity' => 2, 'price' => 125, 'price_override' => true])],
        'payments' => [['method' => 'cash', 'amount' => 250]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect((float) $lot->refresh()->sale_price)->toBe(100.0);
    expect(Invoice::count())->toBe(0);
});

it('keeps a POS price edit when a cart is held and resumed', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'pos.edit_price'));
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 5);

    $held = posCall('holdSale', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name,
            'price' => 135, 'price_override' => true])],
    ]);

    expect($held['ok'])->toBeTrue();
    $resumed = posCall('resumeSale', $held['held_sale']['id']);
    expect($resumed['payload']['items'][0]['price_override'])->toBeTrue();
    expect($resumed['payload']['items'][0]['unit_price'])->toBe(135.0);
    expect((float) StockBatch::where('product_id', $product->id)->firstOrFail()->sale_price)->toBe(100.0);
});

it('rejects a POS price edit targeting another product batch', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'pos.edit_price'));
    posOpenSession($branch, posTill($branch));
    $product = posProduct(salePrice: 100);
    $other = posProduct(salePrice: 200);
    posStock($product, $branch, 5);
    posStock($other, $branch, 5);
    $otherLot = StockBatch::where('product_id', $other->id)->firstOrFail();

    $result = posCall('completeCheckout', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name,
            'batch_id' => $otherLot->id, 'price' => 125, 'price_override' => true])],
        'payments' => [['method' => 'cash', 'amount' => 125]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect((float) $otherLot->refresh()->sale_price)->toBe(200.0);
    expect(Invoice::count())->toBe(0);
});

// ── Branch gate ──────────────────────────────────────────────────────────
//
// A sale, its stock movements and its held sales belong to exactly one branch,
// so the terminal refuses to operate until one is chosen. The only implicit
// selection allowed is the single-branch case.

/**
 * A user with access to two branches and no branch chosen yet — the state the
 * blocking branch picker exists for.
 */
function posMultiBranchUser(Branch $a, Branch $b): User
{
    $user = userWithPermissions(
        'pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount',
        'pos.voucher', 'pos.loyalty_redeem', 'pos_cash_movements.create',
    );
    $user->warehouses()->attach([$a->id, $b->id]);

    return $user;
}

it('auto-selects the only branch a user can access, with no prompt', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));

    $data = Livewire::test(Pos::class)->viewData('selectedBranchId');

    expect($data)->toBe($branch->id);
    expect(Livewire::test(Pos::class)->viewData('branchRequired'))->toBeFalse();
});

it('requires an explicit branch when the user can access more than one', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $this->actingAs(posMultiBranchUser($first, $second));

    $page = Livewire::test(Pos::class);

    expect($page->viewData('branchRequired'))->toBeTrue();
    expect($page->viewData('selectedBranchId'))->toBeNull();
    // Nothing branch-scoped is served while the terminal is blocked.
    expect($page->viewData('catalogKey'))->toBeNull();
    expect($page->viewData('bundles'))->toBe([]);
    expect($page->viewData('tills'))->toBe([]);
    expect($page->viewData('heldSales'))->toBe([]);
});

it('unblocks the terminal once a branch is selected, and remembers it', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $this->actingAs(posMultiBranchUser($first, $second));
    $product = posProduct();
    posStock($product, $second, 4);

    expect(posCall('selectBranch', $second->id))->toBe(['ok' => true]);

    $page = Livewire::test(Pos::class);
    expect($page->viewData('branchRequired'))->toBeFalse();
    expect($page->viewData('selectedBranchId'))->toBe($second->id);
    expect(session(Pos::BRANCH_SESSION_KEY))->toBe($second->id);
    // The catalog is now scoped to the chosen branch's stock.
    expect(collect(posProducts($page))->firstWhere('id', $product->id)['quantity'])->toBe(4.0);
});

it('refuses to select a branch the user has no access to', function (): void {
    $mine = testBranch();
    $foreign = testBranch(['name' => 'Foreign Branch']);
    $this->actingAs(posUser($mine));

    $result = posCall('selectBranch', $foreign->id);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toBe('You do not have access to that branch.');
    expect(session(Pos::BRANCH_SESSION_KEY))->not->toBe($foreign->id);
});

it('refuses to checkout or hold a sale while no branch is selected', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $this->actingAs(posMultiBranchUser($first, $second));
    $product = posProduct(salePrice: 100);
    posStock($product, $first, 10);

    $cart = ['items' => [posCartLine(['product_id' => $product->id, 'quantity' => 1, 'price' => 100])]];

    $checkout = posCall('completeCheckout', $cart + ['payments' => [['method' => 'cash', 'amount' => 100]]]);
    expect($checkout['ok'])->toBeFalse();
    expect($checkout['errors'][0])->toBe('Select a branch to sell from first.');

    $hold = posCall('holdSale', $cart);
    expect($hold['ok'])->toBeFalse();
    expect($hold['errors'][0])->toBe('Select a branch to sell from first.');

    // Nothing was written against a guessed branch.
    expect(Invoice::count())->toBe(0);
    expect(HeldSale::count())->toBe(0);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0);
});

it('refuses stock lookups while no branch is selected', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $this->actingAs(posMultiBranchUser($first, $second));
    $product = posProduct();

    expect(fn () => posCall('productLots', $product->id))
        ->toThrow(HttpException::class, 'Select a branch to sell from first.');
    expect(fn () => posCall('availableSerials', $product->id))
        ->toThrow(HttpException::class, 'Select a branch to sell from first.');

    $voucher = posCall('previewVoucher', 'ANY-CODE');
    expect($voucher['ok'])->toBeFalse();
    expect($voucher['message'])->toBe('Select a branch to sell from first.');
});

it('refuses a sale with nothing paid while credit sales are off, and completes it as a credit sale once on', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    posOpenSession($branch, posTill($branch));
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 5);
    $customer = posCustomer();
    $payload = [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name])],
        'payments' => [],
        'customer_id' => $customer->id,
    ];

    $result = posCall('completeCheckout', $payload);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('Credit sales are not allowed')
        ->and(Invoice::count())->toBe(0);

    Livewire::test(Pos::class)
        ->assertSee(':disabled="! canComplete || !! creditBlocker"', false);

    setTenantSettings(['pos_credit_sales_enabled' => true]);

    posCall('completeCheckout', $payload);

    expect((float) Invoice::sole()->balance)->toBe(100.0);
});

it('locks the branch to the till session once a shift is open', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $this->actingAs(posMultiBranchUser($first, $second));
    $till = posTill($first);
    posOpenSession($first, $till);

    // Even with the other branch remembered on this device, the open session
    // wins — a shift cannot be moved to another branch mid-sale.
    session([Pos::BRANCH_SESSION_KEY => $second->id]);

    $page = Livewire::test(Pos::class);
    expect($page->viewData('branchRequired'))->toBeFalse();
    expect($page->viewData('selectedBranchId'))->toBe($first->id);
});

it('pins the branch to the till branch when a till is assigned', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $user = posMultiBranchUser($first, $second);
    $this->actingAs($user);
    $till = posTill($second);
    $user->tills()->attach($till->id);

    posCall('assignTill', $till->id);

    expect(session(Pos::BRANCH_SESSION_KEY))->toBe($second->id);
});

// The selected branch must also win over CurrentContext's own fallback, which
// resolves an unset branch to the *first* branch a user can access. BranchScope
// reads that fallback, so a branch-scoped model (stock batches, held sales, POS
// sessions) would otherwise answer for a branch the cashier never chose — the
// stock the terminal shows would not be the stock it sells. Each test below
// picks the *second* accessible branch precisely so the two disagree.

it('serves stock lookups from the selected branch, not the first accessible one', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $this->actingAs(posMultiBranchUser($first, $second));
    $product = posProduct();

    StockBatch::create([
        'branch_id' => $second->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-SECOND', 'available_quantity' => 6, 'received_quantity' => 6,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $second->id, 'serial_number' => 'SN-SECOND',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    posCall('selectBranch', $second->id);

    $groups = posCall('productLots', $product->id);
    $lots = collect($groups)->flatMap(fn ($group) => $group['lots'] ?? []);
    expect($lots)->toHaveCount(1);
    expect($lots[0]['internal_batch_number'])->toBe('B-SECOND');

    $serials = posCall('availableSerials', $product->id);
    expect($serials)->toHaveCount(1);
    expect($serials[0]['serial_number'])->toBe('SN-SECOND');
});

it('holds a sale against the selected branch and still lists it', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $this->actingAs(posMultiBranchUser($first, $second));
    $product = posProduct(salePrice: 100);
    posStock($product, $second, 5);

    posCall('selectBranch', $second->id);

    $held = posCall('holdSale', [
        'items' => [posCartLine(['product_id' => $product->id, 'quantity' => 2, 'price' => 100])],
    ]);
    expect($held['ok'])->toBeTrue();

    // Written against the branch being sold from, not the first accessible one.
    $heldSale = HeldSale::withoutGlobalScope(BranchScope::class)->firstOrFail();
    expect((int) $heldSale->branch_id)->toBe($second->id);

    // And it comes back out again: a held sale the cashier cannot see is
    // indistinguishable from one that was never held.
    $heldSales = Livewire::test(Pos::class)->viewData('heldSales');
    expect(collect($heldSales)->pluck('reference'))->toContain($heldSale->reference);
});

it('finds an open session on a branch other than the first accessible one', function (): void {
    $first = testBranch();
    $second = testBranch(['name' => 'Second Branch']);
    $this->actingAs(posMultiBranchUser($first, $second));
    $till = posTill($second);
    $session = posOpenSession($second, $till);

    // The session lookup establishes the branch, so it cannot itself be
    // branch-scoped — otherwise this open shift would be invisible.
    $page = Livewire::test(Pos::class);
    expect($page->viewData('branchRequired'))->toBeFalse();
    expect($page->viewData('selectedBranchId'))->toBe($second->id);
    expect($page->viewData('activeSession')['id'] ?? null)->toBe($session->id);
});

it('blocks the POS page for a user without pos.access', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/pos'))->assertForbidden();
});

it('completes a till sale, deducting stock and recording the cash into the drawer', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);
    $product = posProduct(salePrice: 250);
    posStock($product, $branch, 10);

    $result = posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 2, 'price' => 250, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 500]],
    ]);

    expect($result['ok'])->toBeTrue();

    $invoice = Invoice::firstOrFail();
    expect($invoice->channel)->toBe('till');
    expect($invoice->pos_session_id)->toBe($session->id);
    expect($invoice->till_id)->toBe($till->id);
    expect((float) $invoice->net_total)->toBe(500.0);
    expect((float) $invoice->paid_amount)->toBe(500.0);
    expect($invoice->paymentStatus->code)->toBe(Status::PAID);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(8.0);

    // Only the cash portion enters the till ledger.
    $movement = CashMovement::where('pos_session_id', $session->id)
        ->where('source', CashMovement::SOURCE_SALE)
        ->firstOrFail();
    expect((float) $movement->amount)->toBe(500.0);
});

it('keeps interleaved sales from two tills on one branch in their own shifts', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));

    $tillA = posTill($branch);
    $sessionA = posOpenSession($branch, $tillA, 100);
    $tillB = posTill($branch);
    $sessionB = posOpenSession($branch, $tillB, 200);

    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    // Alternate the device-till session key as two separate browser sessions
    // would, while both tills draw from the same branch stock.
    session(['pos_till_id' => $tillA->id]);
    $saleA = posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    session(['pos_till_id' => $tillB->id]);
    $saleB = posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 2, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 200]],
    ]);

    expect($saleA['ok'])->toBeTrue()
        ->and($saleB['ok'])->toBeTrue()
        ->and(Invoice::count())->toBe(2);

    $invoicesBySession = Invoice::query()->get()->keyBy('pos_session_id');
    expect($invoicesBySession->get($sessionA->id)?->till_id)->toBe($tillA->id)
        ->and($invoicesBySession->get($sessionB->id)?->till_id)->toBe($tillB->id);

    expect((float) CashMovement::where('pos_session_id', $sessionA->id)->where('source', CashMovement::SOURCE_SALE)->sum('amount'))->toBe(100.0)
        ->and((float) CashMovement::where('pos_session_id', $sessionB->id)->where('source', CashMovement::SOURCE_SALE)->sum('amount'))->toBe(200.0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(7.0);
});

it('puts only the cash portion of a mixed-method payment into the drawer', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 5, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [
            ['method' => 'cash', 'amount' => 200],
            ['method' => 'card', 'amount' => 300],
        ],
    ]);

    $invoice = Invoice::firstOrFail();
    expect((float) $invoice->paid_amount)->toBe(500.0);
    expect($invoice->paymentStatus->code)->toBe(Status::PAID);

    $cash = (float) CashMovement::where('pos_session_id', $session->id)
        ->where('source', CashMovement::SOURCE_SALE)
        ->sum('amount');
    // 200 cash only — the 300 card split never touches the drawer.
    expect($cash)->toBe(200.0);
});

it('issues a credit note for an overpayment when the cashier chooses that option', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);
    $customer = posCustomer();

    // The client caps the split at what is payable (buildSplits()) and reports
    // the tendered excess separately — PaymentService rejects a split larger
    // than the balance, so 150 tendered on a 100 sale posts as 100 + 50 over.
    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'customer_id' => $customer->id,
        'overpay_action' => 'credit_note',
        'overpay_amount' => 50,
    ]);

    $invoice = Invoice::firstOrFail();
    $note = CreditNote::where('customer_id', $customer->id)->firstOrFail();

    expect((float) $note->amount)->toBe(50.0);
    expect($note->status->code)->toBe(Status::ISSUED);
    expect($note->note)->toContain($invoice->invoice_number);
    // Nothing was returned as cash, so no tendered/change snapshots exist.
    expect($invoice->tendered_amount)->toBeNull();
    expect($invoice->change_amount)->toBeNull();
});

it('snapshots the tendered amount and change returned for a cash overpayment', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    // buildSplits() caps the cash split at the payable (100) and reports the
    // excess (50) as the overpay — the receipt must still be able to state what
    // the customer actually handed over and the change given back.
    $result = posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'overpay_action' => 'cash',
        'overpay_amount' => 50,
    ]);

    expect($result['ok'])->toBeTrue();

    $invoice = Invoice::firstOrFail();
    expect((float) $invoice->tendered_amount)->toBe(150.0);
    expect((float) $invoice->change_amount)->toBe(50.0);
    expect((float) $invoice->paid_amount)->toBe(100.0);
    expect((float) $invoice->balance)->toBe(0.0);
});

it('refuses an overpayment credit note when the sale itself is not fully paid', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);
    $customer = posCustomer();

    // A crafted payload paying Rs. 100 on a Rs. 500 sale while claiming a
    // Rs. 400 "overpayment" must not mint store credit out of thin air.
    $result = posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 5, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'customer_id' => $customer->id,
        'overpay_action' => 'credit_note',
        'overpay_amount' => 400,
    ]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'])->toContain('The sale is not fully paid, so an overpayment credit note cannot be issued.');
    expect(Invoice::count())->toBe(0);
    expect(CreditNote::where('customer_id', $customer->id)->exists())->toBeFalse();
});

it('rejects a checkout that exceeds available stock without creating anything', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct();
    posStock($product, $branch, 3);

    $result = posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 4, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 400]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect(Invoice::count())->toBe(0);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(3.0);
});

/**
 * Concurrent-checkout race (docs/migration-plan.md §7 hardening + Phase 5
 * done-criteria). True OS-level parallelism is not available against the
 * in-memory SQLite test connection, so this asserts the property that makes
 * the race safe rather than the scheduling: StockMovementService::record()
 * takes the branch_stock row with lockForUpdate() inside its transaction and
 * re-reads the quantity there, so the loser of any interleaving sees the
 * winner's decrement and is rejected with InsufficientStockException, leaving
 * no partial write. The two terminals here contend for the same last unit.
 */
it('lets only one of two terminals sell the last unit, rejecting the loser cleanly', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 1);

    $line = ['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0];

    // Terminal A commits the last unit.
    $first = posCall('completeCheckout', ['items' => [$line], 'payments' => [['method' => 'cash', 'amount' => 100]]]);

    // Terminal B, which had also "seen" that unit, now submits.
    $second = posCall('completeCheckout', ['items' => [$line], 'payments' => [['method' => 'cash', 'amount' => 100]]]);

    expect($first['ok'])->toBeTrue();
    expect($second['ok'])->toBeFalse();
    expect(Invoice::count())->toBe(1);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(0.0);
});

it('proves the stock guard throws rather than overselling when quantity is exhausted', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $product = posProduct();
    posStock($product, $branch, 1);

    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::SALE, quantityChange: -1,
    );

    expect(fn () => app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::SALE, quantityChange: -1,
    ))->toThrow(InsufficientStockException::class);
});

it('refuses a cart discount submitted by a cashier without pos.cart_discount', function (): void {
    $branch = testBranch();
    // Deliberately omits pos.cart_discount.
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout'));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct();
    posStock($product, $branch, 10);

    $result = posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
        'discount' => 25,
    ]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toBe('You do not have permission to apply a cart (invoice) discount.');
    expect(Invoice::count())->toBe(0);
});

it('also refuses a smuggled line-level discount without pos.line_discount', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout'));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct();
    posStock($product, $branch, 10);

    $result = posCall('completeCheckout', [
        'items' => [[
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'vat_rate' => 0,
            'discount_type' => 'fixed', 'discount_value' => 30,
        ]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect(Invoice::count())->toBe(0);
});

it('checks out a bundle line, which the client sends with a null product_id', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);

    $a = posProduct(salePrice: 100);
    $b = posProduct(salePrice: 300);
    posStock($a, $branch, 10);
    posStock($b, $branch, 10);
    $bundle = posBundle([
        ['product' => $a, 'quantity' => 1],
        ['product' => $b, 'quantity' => 1],
    ], salePrice: 320);

    $result = posCall('completeCheckout', [
        'items' => [posCartLine([
            'bundle_id' => $bundle->id, 'name' => $bundle->name, 'quantity' => 1, 'price' => 320,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 320]],
    ]);

    expect($result['ok'])->toBeTrue();

    // The bundle explodes into one item per component, all tagged with the
    // bundle and sharing a group key, and summing exactly to the deal price.
    $invoice = Invoice::firstOrFail();
    $items = InvoiceItem::where('invoice_id', $invoice->id)->get();
    expect($items)->toHaveCount(2);
    expect($items->pluck('product_bundle_id')->unique()->values()->all())->toBe([$bundle->id]);
    expect($items->pluck('bundle_group_key')->unique())->toHaveCount(1);
    expect(round((float) $items->sum('line_total'), 2))->toBe(320.0);
    expect((float) $invoice->net_total)->toBe(320.0);

    // Component stock is deducted; the bundle itself holds no stock.
    expect((float) BranchStock::where('product_id', $a->id)->value('quantity'))->toBe(9.0);
    expect((float) BranchStock::where('product_id', $b->id)->value('quantity'))->toBe(9.0);
});

it('checks out a mixed cart of a product line and a bundle line', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);

    $loose = posProduct(salePrice: 250);
    $component = posProduct(salePrice: 100);
    posStock($loose, $branch, 10);
    posStock($component, $branch, 10);
    $bundle = posBundle([['product' => $component, 'quantity' => 2]], salePrice: 150);

    $result = posCall('completeCheckout', [
        'items' => [
            posCartLine(['product_id' => $loose->id, 'name' => $loose->name, 'quantity' => 1, 'price' => 250]),
            posCartLine(['bundle_id' => $bundle->id, 'name' => $bundle->name, 'quantity' => 1, 'price' => 150]),
        ],
        'payments' => [['method' => 'cash', 'amount' => 400]],
    ]);

    expect($result['ok'])->toBeTrue();
    $invoice = Invoice::firstOrFail();
    expect((float) $invoice->net_total)->toBe(400.0);
    expect((float) BranchStock::where('product_id', $loose->id)->value('quantity'))->toBe(9.0);
    expect((float) BranchStock::where('product_id', $component->id)->value('quantity'))->toBe(8.0);
});

it('rejects a cart line carrying neither a product nor a bundle', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);

    $result = posCall('completeCheckout', [
        'items' => [posCartLine()],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect(Invoice::count())->toBe(0);
});

it('holds and resumes a bundle line sent with a null product_id', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);

    $component = posProduct(salePrice: 100);
    posStock($component, $branch, 10);
    $bundle = posBundle([['product' => $component, 'quantity' => 2]], salePrice: 150);

    $held = posCall('holdSale', [
        'items' => [posCartLine([
            'bundle_id' => $bundle->id, 'name' => $bundle->name, 'quantity' => 1, 'price' => 150,
        ])],
    ]);

    expect($held['ok'])->toBeTrue();

    $resumed = posCall('resumeSale', HeldSale::firstOrFail()->id);

    expect($resumed['ok'])->toBeTrue();
    expect($resumed['payload']['items'][0]['product_bundle_id'])->toBe($bundle->id);
    expect($resumed['payload']['items'][0]['product_id'])->toBeNull();
});

// ── Bundle date-window validity ─────────────────────────────────────────
//
// A bundle is sellable only inside its [starts_at, ends_at] window (both
// inclusive, either side optional). Outside the window — switched off,
// expired, or not yet started — it must be invisible in the terminal AND
// un-purchasable at checkout.

/**
 * A bundle with its items, optionally date-bounded and/or inactive.
 *
 * @param  array<int,array{product:Product,quantity:float}>  $components
 */
function posDatedBundle(array $components, float $salePrice, ?string $startsAt = null, ?string $endsAt = null, bool $isActive = true): ProductBundle
{
    $bundle = posBundle($components, $salePrice);
    $bundle->update([
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
        'is_active' => $isActive,
    ]);

    return $bundle->refresh()->load('items.product');
}

it('only exposes bundles inside their active date window in the terminal catalog', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $component = posProduct(salePrice: 100);
    posStock($component, $branch, 10);

    $live = posDatedBundle([['product' => $component, 'quantity' => 1]], 80,
        now()->subDay()->toDateString(), now()->addDay()->toDateString());
    $expired = posDatedBundle([['product' => $component, 'quantity' => 1]], 80,
        now()->subDays(10)->toDateString(), now()->subDay()->toDateString());
    $future = posDatedBundle([['product' => $component, 'quantity' => 1]], 80,
        now()->addDay()->toDateString(), null);
    $inactive = posDatedBundle([['product' => $component, 'quantity' => 1]], 80,
        null, null, isActive: false);
    // Open-ended windows on either side stay sellable.
    $openStart = posDatedBundle([['product' => $component, 'quantity' => 1]], 80,
        null, now()->addDay()->toDateString());
    $openEnd = posDatedBundle([['product' => $component, 'quantity' => 1]], 80,
        now()->subDay()->toDateString(), null);

    $bundles = collect(Livewire::test(Pos::class)->viewData('bundles'));

    expect($bundles->pluck('id'))->toContain($live->id);
    expect($bundles->pluck('id'))->not->toContain($expired->id);
    expect($bundles->pluck('id'))->not->toContain($future->id);
    expect($bundles->pluck('id'))->not->toContain($inactive->id);
    expect($bundles->pluck('id'))->toContain($openStart->id);
    expect($bundles->pluck('id'))->toContain($openEnd->id);
});

it('rejects checkout of a bundle outside its active date window', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);

    $component = posProduct(salePrice: 100);
    posStock($component, $branch, 10);
    $expired = posDatedBundle([['product' => $component, 'quantity' => 1]], 80,
        now()->subDays(10)->toDateString(), now()->subDay()->toDateString());
    $future = posDatedBundle([['product' => $component, 'quantity' => 1]], 80,
        now()->addDay()->toDateString(), null);

    $result = posCall('completeCheckout', [
        'items' => [posCartLine([
            'bundle_id' => $expired->id, 'name' => $expired->name, 'quantity' => 1, 'price' => 80,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 80]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('not currently available');
    expect(Invoice::count())->toBe(0);
    // Nothing was deducted from the component's stock.
    expect((float) BranchStock::where('product_id', $component->id)->value('quantity'))->toBe(10.0);

    $result = posCall('completeCheckout', [
        'items' => [posCartLine([
            'bundle_id' => $future->id, 'name' => $future->name, 'quantity' => 1, 'price' => 80,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 80]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect(Invoice::count())->toBe(0);
});

it('audits the full stock flow: GRN in, bundle sale out, single-item sale out, zero drift', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);

    $component = posProduct(salePrice: 100);
    $loose = posProduct(salePrice: 250);

    // GRN in: 20 of the bundle component, 10 of the loose item.
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [
            ['product_id' => $component->id, 'quantity' => 20, 'unit_cost' => 40, 'sale_price' => 100],
            ['product_id' => $loose->id, 'quantity' => 10, 'unit_cost' => 100, 'sale_price' => 250],
        ],
    );
    app(GrnService::class)->confirm($grn, auth()->id());

    expect((float) BranchStock::where('product_id', $component->id)->value('quantity'))->toBe(20.0);
    expect((float) BranchStock::where('product_id', $loose->id)->value('quantity'))->toBe(10.0);

    // Bundle sale out: 2 bundles of 2 components each → 4 components gone.
    $bundle = posBundle([['product' => $component, 'quantity' => 2]], salePrice: 150);
    $result = posCall('completeCheckout', [
        'items' => [posCartLine([
            'bundle_id' => $bundle->id, 'name' => $bundle->name, 'quantity' => 2, 'price' => 150,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 300]],
    ]);
    expect($result['ok'])->toBeTrue();

    // Single-item sale out: 3 loose items gone.
    $result = posCall('completeCheckout', [
        'items' => [posCartLine([
            'product_id' => $loose->id, 'name' => $loose->name, 'quantity' => 3, 'price' => 250,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 750]],
    ]);
    expect($result['ok'])->toBeTrue();

    // The ledger view: current branch_stock equals the sum of every movement.
    foreach ([$component, $loose] as $product) {
        $expected = (float) BranchStock::where('product_id', $product->id)->value('quantity');
        $movementSum = (float) StockMovement::where('product_id', $product->id)
            ->where('branch_id', $branch->id)
            ->sum('quantity_change');

        expect($expected)->toBe($movementSum);
    }

    expect((float) BranchStock::where('product_id', $component->id)->value('quantity'))->toBe(16.0);
    expect((float) BranchStock::where('product_id', $loose->id)->value('quantity'))->toBe(7.0);
});

it('holds a sale without touching stock, then resumes and removes it', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    $held = posCall('holdSale', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 2, 'price' => 100, 'vat_rate' => 0]],
    ]);

    expect($held['ok'])->toBeTrue();
    $heldSale = HeldSale::firstOrFail();
    // Holding is a snapshot — no invoice, no stock effect.
    expect(Invoice::count())->toBe(0);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0);

    $resumed = posCall('resumeSale', $heldSale->id);

    expect($resumed['ok'])->toBeTrue();
    expect($resumed['payload']['items'][0]['product_id'])->toBe($product->id);
    expect((float) $resumed['payload']['items'][0]['quantity'])->toBe(2.0);
    // Resuming removes it from the held list and preserves its history.
    expect(HeldSale::where('status', 'held')->count())->toBe(0);
    expect($heldSale->fresh()->status)->toBe('resumed');
});

it('discards a held sale', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct();
    posStock($product, $branch, 5);

    posCall('holdSale', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
    ]);

    $heldSale = HeldSale::firstOrFail();

    posCall('discardHeldSale', $heldSale->id);

    expect(HeldSale::where('status', 'held')->count())->toBe(0);
    expect($heldSale->fresh()->status)->toBe('discarded');
});

it('refuses to open a second session on a till that already has one', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 50);

    $result = posCall('startSession', 100.0);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toBe('This till already has an open session.');
    expect(PosSession::count())->toBe(1);
});

it('requires the opening balance to match the previous closing balance', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 100);
    posCall('closeSession', 150.0, 'test setup — carrying forward for the next case');

    session(['pos_till_id' => $till->id]);
    $result = posCall('startSession', 200.0);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('must match the previous closing balance');
    expect(PosSession::where('till_id', $till->id)->count())->toBe(1);
});

it('opens a session carrying the previous closing balance forward, with no reason needed', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 100);
    posCall('closeSession', 150.0, 'test setup — carrying forward for the next case');

    session(['pos_till_id' => $till->id]);
    $result = posCall('startSession', 150.0);

    expect($result['ok'])->toBeTrue();
    $session = PosSession::where('till_id', $till->id)->latest('id')->first();
    expect((float) $session->opening_balance)->toBe(150.0);
    expect($session->opening_note)->toBeNull();
});

it('allows a different opening balance once a reason is given, recording it on the session', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 100);
    posCall('closeSession', 150.0, 'test setup — carrying forward for the next case');

    session(['pos_till_id' => $till->id]);
    $result = posCall('startSession', 200.0, 'Manager topped up the drawer for a busy shift.');

    expect($result['ok'])->toBeTrue();
    $session = PosSession::where('till_id', $till->id)->latest('id')->first();
    expect((float) $session->opening_balance)->toBe(200.0);
    expect($session->opening_note)->toBe('Manager topped up the drawer for a busy shift.');
});

it('closes a session recording the counted balance, expected cash and variance', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    // Opening 100 + 100 cash sale = 200 expected; cashier counts 190.
    posCall('closeSession', 190.0, 'short by 10');

    $session->refresh();
    expect($session->status->code)->toBe(Status::SESSION_CLOSED);
    expect((float) $session->expected_balance)->toBe(200.0);
    expect((float) $session->closing_balance)->toBe(190.0);
    expect((float) $session->variance)->toBe(-10.0);
});

it('refuses to close a session with a cash variance and no reason', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);

    // Opening 100, no sales — 100 expected; cashier counts 90, no reason given.
    $result = posCall('closeSession', 90.0);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('reason');

    $session->refresh();
    expect($session->status->code)->toBe(Status::SESSION_OPEN);
    expect($session->closing_balance)->toBeNull();
});

it('closes a balanced session with no reason required', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);

    $result = posCall('closeSession', 100.0);

    expect($result['ok'])->toBeTrue();
    $session->refresh();
    expect($session->status->code)->toBe(Status::SESSION_CLOSED);
    expect((float) $session->variance)->toBe(0.0);
    expect($session->close_note)->toBeNull();
});

it('hands back the closing balance and a printable Z-report when a session closes', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 100);

    $result = posCall('closeSession', 85.0, 'drawer was short at count');

    expect($result['ok'])->toBeTrue();
    // Answered from the request that just wrote it, sparing the client a
    // second round-trip to latestPreviousClosingBalance() for the same figure.
    expect($result['previous_closing_balance'])->toBe(85.0);
    expect($result['receipt']['html'])->toContain('TILL CLOSING REPORT');
    expect($result['receipt']['html'])->toContain('drawer was short at count');
});

it('hands back the opened session so the terminal can update without reloading', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);

    session(['pos_till_id' => $till->id]);
    $result = posCall('startSession', 250.0);

    expect($result['ok'])->toBeTrue();
    expect($result['session']['till_name'])->toBe($till->name);
    expect($result['session']['branch_id'])->toBe($branch->id);
    expect($result['session']['opening_balance'])->toBe(250.0);
    expect($result['session']['expected_cash'])->toBe(250.0);
});

it('opens the till straight after closing it, from the till the dialog shows', function (): void {
    // Regression: closing forgets the device's till, so the first Open after a
    // close was refused with "Select a till first". Two tills, so nothing
    // auto-selects one behind the test's back.
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posTill($branch);
    posOpenSession($branch, $till, 100);
    posCall('closeSession', 100.0);

    expect(session('pos_till_id'))->toBeNull();
    expect(posCall('startSession', 100.0)['errors'][0])->toBe('Select a till first.');

    $result = posCall('startSession', 100.0, null, null, $till->id);

    expect($result['ok'])->toBeTrue();
    expect($result['session']['till_id'])->toBe($till->id);
    expect($result['receipt_numbers'])->toBe([]);
    expect(session('pos_till_id'))->toBe($till->id);
});

it('refuses to open a till the cashier may not use, even when the terminal names it', function (): void {
    $branch = testBranch();
    $other = testBranch(['name' => 'Other Branch']);
    $this->actingAs(posUser($branch));
    $foreign = posTill($other);

    $result = posCall('startSession', 50.0, null, null, $foreign->id);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('do not have access');
    expect(PosSession::withoutGlobalScopes()->count())->toBe(0);
    expect(session('pos_till_id'))->not->toBe($foreign->id);
});

it('connects a till without a reload, answering with its balance and any shift already open on it', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $closed = posTill($branch);
    $busy = posTill($branch);
    posOpenSession($branch, $closed, 100);
    posCall('closeSession', 120.0, 'counted twice');
    $open = posOpenSession($branch, $busy, 40);
    session()->forget('pos_till_id');

    $first = posCall('assignTill', $closed->id);

    expect($first)->toMatchArray([
        'ok' => true,
        'till_id' => $closed->id,
        'branch_id' => $branch->id,
        'previous_closing_balance' => 120.0,
        'session' => null,
        'receipt_numbers' => [],
    ]);

    $second = posCall('assignTill', $busy->id);

    expect($second['session']['id'])->toBe($open->id);
    expect($second['session']['opening_balance'])->toBe(40.0);
    expect($second['previous_closing_balance'])->toBeNull();
    expect(session('pos_till_id'))->toBe($busy->id);
});

it('opens, closes and connects a till without re-rendering the terminal', function (string $method): void {
    // Each of these used to rebuild the whole terminal payload (catalogue,
    // stock, lots, customers, held bills) for HTML the page never reads.
    $renderless = (new ReflectionMethod(Pos::class, $method))->getAttributes(Renderless::class);

    expect($renderless)->not->toBeEmpty();
})->with(['assignTill', 'startSession', 'closeSession', 'sessionReconciliation', 'latestPreviousClosingBalance']);

it('records a cash withdrawal against the open session', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 500);
    $reason = CashMovementReason::where('is_active', true)->firstOrFail();

    $result = posCall('createCashMovement', [
        'type' => 'out',
        'amount' => 120,
        'reason_id' => $reason->id,
        'note' => 'petty cash',
    ]);

    expect($result['ok'])->toBeTrue();

    $movement = CashMovement::where('pos_session_id', $session->id)
        ->where('source', CashMovement::SOURCE_MANUAL)
        ->firstOrFail();
    expect($movement->type)->toBe(CashMovement::OUT);
    expect((float) $movement->amount)->toBe(120.0);
    expect((float) app(CashMovementService::class)->expectedBalance($session))->toBe(380.0);
});

it('refuses to withdraw more than the available till balance', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 500);
    $reason = CashMovementReason::where('is_active', true)->firstOrFail();

    $result = posCall('createCashMovement', [
        'type' => 'out',
        'amount' => 600,
        'reason_id' => $reason->id,
        'note' => 'overdraft attempt',
    ]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('Cannot withdraw more than the available till balance');
    expect(CashMovement::where('pos_session_id', $session->id)
        ->where('source', CashMovement::SOURCE_MANUAL)->count())->toBe(0);
    expect((float) app(CashMovementService::class)->expectedBalance($session))->toBe(500.0);
});

it('allows a withdrawal that exactly matches the available balance', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 200);
    $reason = CashMovementReason::where('is_active', true)->firstOrFail();

    $result = posCall('createCashMovement', [
        'type' => 'out',
        'amount' => 200,
        'reason_id' => $reason->id,
        'note' => 'empty the drawer',
    ]);

    expect($result['ok'])->toBeTrue();
    expect((float) app(CashMovementService::class)->expectedBalance($session))->toBe(0.0);
});

it('requires a note for a withdrawal reason that demands one', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 500);

    // cash_movement_reasons.code is NOT NULL in the schema.
    $reason = CashMovementReason::create([
        'code' => 'other_'.uniqid(), 'name' => 'Other',
        'requires_note' => true, 'is_active' => true, 'sort_order' => 99,
    ]);

    $result = posCall('createCashMovement', ['type' => 'out', 'amount' => 50, 'reason_id' => $reason->id, 'note' => '']);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toBe('A note is required for this reason.');
    expect(CashMovement::where('source', CashMovement::SOURCE_MANUAL)->count())->toBe(0);
});

it('refuses a cash movement with no open till session', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $reason = CashMovementReason::where('is_active', true)->firstOrFail();

    $result = posCall('createCashMovement', ['type' => 'out', 'amount' => 50, 'reason_id' => $reason->id]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toBe('No active till session.');
});

it('amends the last sale: voids it, restores stock, and returns its lines to the cart', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 3, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 300]],
    ]);

    $invoice = Invoice::firstOrFail();
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(7.0);

    $result = posCall('amendSale', $invoice->id);
    $retry = posCall('amendSale', $invoice->id);

    expect($result['ok'])->toBeTrue();
    expect($retry['ok'])->toBeTrue();
    expect($result['payload']['items'][0]['product_id'])->toBe($product->id);
    expect((float) $result['payload']['items'][0]['quantity'])->toBe(3.0);
    expect(Livewire::test(Pos::class)->viewData('amending'))->toBeTrue();

    // The sale is voided, stock is back, and its drawer take is removed.
    expect($invoice->refresh()->trashed())->toBeTrue();
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0);
    expect(CashMovement::where('pos_session_id', $session->id)
        ->where('source', CashMovement::SOURCE_SALE)->count())->toBe(0);
});

// Only the sale still on the screen can be taken back. An earlier one is
// history: the till has rung up another since, and its stock and takings have
// moved on with it. (The money alone is a different, lesser correction —
// updateSalePayment(), further down.)
it('takes back the sale just completed, and refuses an earlier one the till has moved past', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    posOpenSession($branch, posTill($branch));
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    for ($sale = 0; $sale < 2; $sale++) {
        posCall('completeCheckout', [
            'items' => [['product_id' => $product->id, 'name' => $product->name,
                'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
            'payments' => [['method' => 'cash', 'amount' => 100]],
        ]);
    }

    $first = Invoice::oldest('id')->firstOrFail();
    $latest = Invoice::latest('id')->firstOrFail();

    $earlier = posCall('amendSale', $first->id);

    expect($earlier['ok'])->toBeFalse()
        ->and($earlier['errors'][0])->toContain('just completed')
        ->and($first->refresh()->trashed())->toBeFalse();

    $result = posCall('amendSale', $latest->id);

    expect($result['ok'])->toBeTrue()
        ->and($latest->refresh()->trashed())->toBeTrue()
        ->and($first->refresh()->trashed())->toBeFalse();
});

it('refuses to correct a till invoice once its correction window has passed', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    posOpenSession($branch, posTill($branch));
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 5);

    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    $invoice = Invoice::firstOrFail();
    $invoice->forceFill(['created_at' => now()->subMinutes(31)])->save();

    $result = posCall('amendSale', $invoice->id);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('no longer be amended')
        ->and($invoice->refresh()->trashed())->toBeFalse();
});

it('links the replacement sale back to the invoice it amended', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    $original = Invoice::firstOrFail();

    posCall('amendSale', $original->id);

    // Re-ring the corrected sale — the session var set by amendSale() must
    // carry into the replacement invoice.
    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 2, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 200]],
    ]);

    $replacement = Invoice::where('id', '!=', $original->id)->firstOrFail();
    expect($replacement->amended_from_invoice_id)->toBe($original->id);
});

it('refuses to amend an invoice from a different till session', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    // An invoice with no pos_session_id at all.
    $lot = app(BatchService::class)->sellableFor($product->id, $branch->id)->first();
    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'batch_id' => $lot->id]],
    );

    $till = posTill($branch);
    posOpenSession($branch, $till);

    $result = posCall('amendSale', $invoice->id);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toBe('Invoice does not belong to the active till session.');
    expect($invoice->refresh()->trashed())->toBeFalse();
});

it('finds and amends the last sale even when the app-wide branch context points elsewhere', function (): void {
    // In production, lastSale()/amendSale() run as their own Livewire
    // request: CurrentContext is whatever ResolveBranchContext middleware
    // derived from the unrelated app-wide branch selector (see
    // Pos::BRANCH_SESSION_KEY's docblock), not necessarily the till's
    // branch. posCall() masks this because Livewire::test() always mounts
    // (and re-runs getViewData()'s binding) right before the call, so this
    // test drives the same already-mounted instance twice to reproduce it.
    $branch = testBranch();
    $other = testBranch(['name' => 'Other Branch']);
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);

    $component = Livewire::test(Pos::class)->instance();
    $lot = app(BatchService::class)->sellableFor($product->id, $branch->id)->first();
    $component->completeCheckout([
        'employee_ids' => [testEmployeeId()],
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0, 'batch_id' => $lot->id]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    $invoice = Invoice::firstOrFail();

    // Simulate a separate request elsewhere (report page, top-bar branch
    // switcher) leaving the app-wide context pinned to a different branch.
    app(CurrentContext::class)->setBranch($other->id);

    $found = $component->lastSale();
    expect($found)->not->toBeNull();
    expect($found['invoice']['id'])->toBe($invoice->id);

    app(CurrentContext::class)->setBranch($other->id);
    $result = $component->amendSale($invoice->id);

    expect($result['ok'])->toBeTrue();
    expect($invoice->refresh()->trashed())->toBeTrue();
});

it('reports session reconciliation totals broken down by movement source', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 200);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);
    $reason = CashMovementReason::where('is_active', true)->firstOrFail();

    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    posCall('createCashMovement', [
        'type' => 'out', 'amount' => 30, 'reason_id' => $reason->id, 'note' => 'float',
    ]);

    $result = posCall('sessionReconciliation');

    expect($result['ok'])->toBeTrue();
    expect($result['reconciliation']['opening_balance'])->toBe(200.0);
    expect($result['reconciliation']['sales_cash'])->toBe(100.0);
    expect($result['reconciliation']['cash_out'])->toBe(30.0);
    expect($result['reconciliation']['expected_balance'])->toBe(270.0);
});

it('lists active, sellable batches FEFO-first for an expiry-tracked product, skipping empty, inactive, or foreign-branch batches', function (): void {
    $branch = testBranch();
    $other = testBranch(['name' => 'Other Branch']);
    $this->actingAs(posUser($branch));
    $product = posProduct();
    // Expiry-tracked: its lots sell FEFO (soonest expiry first).
    Product::where('id', $product->id)->update(['is_expiry_tracked' => true]);

    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-LATE', 'available_quantity' => 3, 'received_quantity' => 3,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    $soonest = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-SOON', 'expiry_date' => now()->addMonth()->toDateString(),
        'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    // Zero available — excluded.
    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-EMPTY', 'available_quantity' => 0, 'received_quantity' => 0,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    // Expired status — excluded.
    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-DEAD', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_EXPIRED),
    ]);
    // Another branch — excluded.
    StockBatch::create([
        'branch_id' => $other->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-FOREIGN', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $groups = posCall('productLots', $product->id, $branch->id);

    // Both sellable lots land in the "opening balance" group (no receipt),
    // FEFO-first: the one with the earlier expiry leads, marked as the
    // default "next to sell".
    expect($groups)->toHaveCount(1);
    expect($groups[0]['grn_number'])->toBeNull();
    $lots = collect($groups[0]['lots']);
    expect($lots)->toHaveCount(2);
    expect($lots[0]['internal_batch_number'])->toBe('B-SOON');
    expect($lots[0]['id'])->toBe($soonest->id);
    expect($lots[0]['expiry_date'])->toBe(now()->addMonth()->toDateString());
    expect($lots[0]['available_quantity'])->toBe(5.0);
    expect($lots[0]['is_fefo_front'])->toBeTrue();
    expect($lots[1]['internal_batch_number'])->toBe('B-LATE');
    expect($lots[1]['expiry_date'])->toBeNull();
    expect($lots[1]['is_fefo_front'])->toBeFalse();
});

it('lists active, sellable batches FIFO-first for a product without the expiry flag', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $product = posProduct();

    // An older lot with no expiry date at all, then a newer legacy lot that
    // happens to carry one. The product is NOT expiry-tracked, so the expiry
    // date must not reorder anything: oldest receipt first wins.
    $oldest = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-OLD', 'available_quantity' => 3, 'received_quantity' => 3,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $oldest->id)->update(['created_at' => now()->subDays(10)]);
    $newerWithExpiry = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-NEW', 'expiry_date' => now()->addMonth()->toDateString(),
        'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $newerWithExpiry->id)->update(['created_at' => now()->subDay()]);

    $groups = posCall('productLots', $product->id, $branch->id);

    $lots = collect($groups[0]['lots']);
    expect($lots)->toHaveCount(2);
    expect($lots[0]['internal_batch_number'])->toBe('B-OLD');
    expect($lots[0]['id'])->toBe($oldest->id);
    expect($lots[0]['is_fefo_front'])->toBeTrue();
    expect($lots[1]['internal_batch_number'])->toBe('B-NEW');
    expect($lots[1]['is_fefo_front'])->toBeFalse();
});

it('exposes each product sku and barcode in the catalog payload', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $product = posProduct();
    Product::where('id', $product->id)->update(['barcode' => '9781234567897']);
    $noBarcode = posProduct();

    $products = collect(posProducts());

    expect($products->firstWhere('id', $product->id)['sku'])->toBe($product->sku)
        ->and($products->firstWhere('id', $product->id)['barcode'])->toBe('9781234567897')
        ->and($products->firstWhere('id', $noBarcode->id)['sku'])->toBe($noBarcode->sku)
        ->and($products->firstWhere('id', $noBarcode->id)['barcode'])->toBeNull();
});

it('resolves the barcode front lot FEFO for an expiry-tracked product and FIFO otherwise', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $fefo = posProduct();
    Product::where('id', $fefo->id)->update(['is_expiry_tracked' => true]);
    $fifo = posProduct();

    // FEFO product: two lots, the sooner-expiring one must be the front lot.
    $later = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $fefo->id,
        'internal_batch_number' => 'FEFO-LATE', 'expiry_date' => now()->addMonths(6)->toDateString(),
        'available_quantity' => 5, 'received_quantity' => 5, 'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $later->id)->update(['created_at' => now()->subDays(5)]);
    $sooner = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $fefo->id,
        'internal_batch_number' => 'FEFO-SOON', 'expiry_date' => now()->addMonth()->toDateString(),
        'available_quantity' => 5, 'received_quantity' => 5, 'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $sooner->id)->update(['created_at' => now()->subDay()]);

    // FIFO product: the older lot must be the front lot even though a newer
    // lot carries an (irrelevant) expiry date.
    $older = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $fifo->id,
        'internal_batch_number' => 'FIFO-OLD', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $older->id)->update(['created_at' => now()->subDays(9)]);
    $newer = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $fifo->id,
        'internal_batch_number' => 'FIFO-NEW', 'expiry_date' => now()->addMonth()->toDateString(),
        'available_quantity' => 5, 'received_quantity' => 5, 'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $newer->id)->update(['created_at' => now()->subDay()]);

    $products = collect(posProducts());

    expect($products->firstWhere('id', $fefo->id)['front_lot']['id'])->toBe($sooner->id);
    expect($products->firstWhere('id', $fefo->id)['front_lot']['internal_batch_number'])->toBe('FEFO-SOON');
    expect($products->firstWhere('id', $fifo->id)['front_lot']['id'])->toBe($older->id);
    expect($products->firstWhere('id', $fifo->id)['front_lot']['internal_batch_number'])->toBe('FIFO-OLD');
});

it('refuses checkout from a non-front lot of an expiry-tracked product without the override permission, when the tenant insists on the next lot to sell', function (): void {
    // "Cashiers may pick any lot" is on by default (see FreeLotSelectionTest);
    // the old rule only stands for a tenant that switches it off.
    setTenantSettings(['pos_free_lot_selection' => false]);

    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    Product::where('id', $product->id)->update(['is_expiry_tracked' => true]);

    $sooner = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'FRONT-SOON', 'expiry_date' => now()->addMonth()->toDateString(),
        'available_quantity' => 5, 'received_quantity' => 5, 'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $sooner->id)->update(['created_at' => now()->subDay()]);
    $backLot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BACK-LATER', 'expiry_date' => now()->addMonths(6)->toDateString(),
        'available_quantity' => 5, 'received_quantity' => 5, 'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $backLot->id)->update(['created_at' => now()->subDays(5)]);

    // The cashier has no override grant — a crafted payload naming the later
    // lot must be refused, exactly as a manual click beyond FEFO would be.
    $result = posCall('completeCheckout', [
        'items' => [posCartLine([
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'price' => 100, 'batch_id' => $backLot->id,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('is not the next lot to sell from');
    expect(Invoice::count())->toBe(0);
});

// ── Batch tracking OFF: sell from the combined branch pool ─────────────────
//
// CRITICAL 1: with batch tracking off, a product's lots are an internal
// receiving detail — no lot picker, no front-lot/override gate, price from
// the latest GRN, stock drawn from the branch's combined balance.

it('checks out a non-tracked product from the latest receipt, ignoring FEFO/front-lot order entirely', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100, batchTracked: false);

    // Two receipts, each moving branch_stock the way a real GRN would
    // (StockMovementService::record) — posStock() bundles this with a single
    // lot/price, but this test needs two distinct lots.
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 5, unitCost: 40,
    );
    $older = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'POOL-OLD', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 80,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $older->id)->update(['created_at' => now()->subDays(3)]);

    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 5, unitCost: 60,
    );
    $latest = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'POOL-NEW', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 120,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    // A crafted/stale payload naming the OLDER lot (and its stale 80 price) —
    // withAuthoritativePrices() must not trust either for a non-tracked
    // product: no override permission is held, yet nothing here should be
    // refused the way the FEFO test above refuses a non-front lot.
    $result = posCall('completeCheckout', [
        'items' => [posCartLine([
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 2, 'price' => 80, 'batch_id' => $older->id,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 240]],
    ]);

    expect($result['ok'])->toBeTrue();

    $item = InvoiceItem::where('product_id', $product->id)->sole();
    // Price comes from the latest receipt, while the invoice snapshot keeps
    // the lot actually consumed from the unified pool for accurate returns.
    expect((float) $item->unit_price)->toBe(120.0)
        ->and($item->stock_batch_id)->toBe($older->id)
        ->and((float) $older->fresh()->available_quantity)->toBe(3.0)
        ->and((float) $latest->fresh()->available_quantity)->toBe(5.0);

    // Combined branch balance drops by exactly the quantity sold — 10 - 2 = 8
    // — regardless of which of the two lots it came off internally.
    expect(BranchStock::withoutGlobalScope(BranchScope::class)
        ->where('branch_id', $branch->id)->where('product_id', $product->id)
        ->value('quantity'))->toEqual(8.0);
});

it('uses the full non-tracked pool when stock spans transferred or legacy lots', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100, batchTracked: false);

    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 10, unitCost: 40,
    );
    $older = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'POOL-TRANSFER-OLD', 'available_quantity' => 6, 'received_quantity' => 6,
        'sale_price' => 80,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::whereKey($older->id)->update(['created_at' => now()->subDay()]);
    $newer = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'POOL-TRANSFER-IN', 'available_quantity' => 4, 'received_quantity' => 4,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $catalogProduct = collect(posProducts())->firstWhere('id', $product->id);
    expect($catalogProduct['front_lot']['id'])->toBe($newer->id)
        ->and((float) $catalogProduct['front_lot']['available_quantity'])->toBe(10.0)
        ->and((float) $catalogProduct['price_min'])->toBe(100.0);

    $result = posCall('completeCheckout', [
        'items' => [posCartLine([
            'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 10, 'price' => 100, 'batch_id' => $newer->id,
        ])],
        'payments' => [['method' => 'cash', 'amount' => 1000]],
    ]);

    expect($result['ok'])->toBeTrue()
        ->and(InvoiceItem::where('product_id', $product->id)->sum('quantity'))->toEqual(10.0)
        ->and((float) $older->refresh()->available_quantity)->toBe(0.0)
        ->and((float) $newer->refresh()->available_quantity)->toBe(0.0);
});

it('resolves the batch lookup branch from the active till session when none is given', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct();

    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-SESSION', 'available_quantity' => 7, 'received_quantity' => 7,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $groups = posCall('productLots', $product->id);

    expect($groups)->toHaveCount(1);
    expect($groups[0]['lots'][0]['internal_batch_number'])->toBe('B-SESSION');
});

it('flags products with serials on file in the products payload, and leaves plain products unflagged', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $plain = posProduct();
    posStock($plain, $branch, 5);
    $serialized = posProduct();
    posStock($serialized, $branch, 5);
    $lot = StockBatch::where('product_id', $serialized->id)->where('branch_id', $branch->id)->firstOrFail();
    ProductSerial::create([
        'product_id' => $serialized->id, 'branch_id' => $branch->id, 'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-PAYLOAD-1',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    // Data-driven: the payload flag follows the serials actually on file, not
    // any product flag (the tracking_mode column is gone entirely).
    $products = collect(posProducts());

    expect($products->firstWhere('id', $serialized->id)['has_serials'])->toBeTrue();
    expect($products->firstWhere('id', $plain->id)['has_serials'])->toBeFalse();
});

it('lists only available serials in the branch, ordered by serial number', function (): void {
    $branch = testBranch();
    $other = testBranch(['name' => 'Other Branch']);
    $this->actingAs(posUser($branch));
    $product = posProduct();

    ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'serial_number' => 'SN-002',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);
    ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'serial_number' => 'SN-001',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);
    // Sold — excluded.
    ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'serial_number' => 'SN-000',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_SOLD),
    ]);
    // Another branch — excluded.
    ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $other->id, 'serial_number' => 'SN-003',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    $serials = posCall('availableSerials', $product->id, $branch->id);

    expect($serials)->toHaveCount(2);
    expect($serials[0]['serial_number'])->toBe('SN-001');
    expect($serials[1]['serial_number'])->toBe('SN-002');
});

it('previews the discount a valid voucher would apply', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $type = VoucherType::where('is_balance_based', false)->first() ?? VoucherType::first();
    $discountType = DiscountType::where('code', DiscountType::PERCENTAGE)->first() ?? DiscountType::first();

    $voucher = Voucher::create([
        'code' => 'SAVE10', 'name' => 'Save 10%', 'voucher_type_id' => $type->id,
        'discount_type_id' => $discountType->id, 'discount_value' => 10, 'minimum_purchase' => 0,
        'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);

    $result = posCall('previewVoucher', 'SAVE10', null, $branch->id, 1000);

    expect($result['ok'])->toBeTrue();
    expect($result['name'])->toBe('Save 10%');
    expect($result['discount'])->toBe(app(VoucherService::class)->computeDiscount($voucher, 1000.0));
});

it('reports a voucher rejection message without throwing', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));

    $result = posCall('previewVoucher', 'DOES-NOT-EXIST');

    expect($result['ok'])->toBeFalse();
    expect($result['message'])->toContain('not found');
});

it('refuses voucher preview and attachment upload without pos.checkout', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access'));
    $component = Livewire::test(Pos::class)->instance();
    $component->paymentAttachment = UploadedFile::fake()->create('receipt.pdf', 50, 'application/pdf');

    expect(fn () => posCall('previewVoucher', 'SAVE10'))
        ->toThrow(fn (HttpException $e) => $e->getStatusCode() === 403);
    expect(fn () => $component->uploadPaymentAttachment())
        ->toThrow(fn (HttpException $e) => $e->getStatusCode() === 403);
});

it('stores a payment attachment and returns its path and url', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));

    // Every tenant shares one platform R2 bucket now, so the real adapter
    // would make a genuine network call — that round trip belongs to
    // `storage:check`, not a per-request component test. Mock the boundary
    // instead and assert on what Pos does with what storage hands back.
    $this->mock(TenantStorage::class, function ($mock): void {
        $mock->shouldReceive('putFile')
            ->once()
            ->andReturn('tenants/1/payment-attachments/receipt.pdf');
        $mock->shouldReceive('displayUrl')
            ->once()
            ->andReturn('https://pub-test.r2.dev/tenants/1/payment-attachments/receipt.pdf');
    });

    $component = Livewire::test(Pos::class)->instance();
    $component->paymentAttachment = UploadedFile::fake()->create('receipt.pdf', 50, 'application/pdf');

    $result = $component->uploadPaymentAttachment();

    expect($result['ok'])->toBeTrue();
    expect($result['path'])->toContain('payment-attachments');
    expect($result['url'])->not->toBeEmpty();
});

it('rejects a payment attachment of an unsupported type', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    // Validation fails before storage is ever touched, so no bucket setup or
    // mocking is needed here.
    $component = Livewire::test(Pos::class)->instance();
    $component->paymentAttachment = UploadedFile::fake()->create('script.exe', 10);

    $result = $component->uploadPaymentAttachment();

    expect($result['ok'])->toBeFalse();
    expect($result['errors'])->not->toBeEmpty();
});

it('returns the quota message when the platform storage is at capacity', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    // The quota check runs — and fails — before any write is attempted, so
    // this needs no bucket setup either.
    StorageSetting::writeConfig(null, 10);
    $component = Livewire::test(Pos::class)->instance();
    $component->paymentAttachment = UploadedFile::fake()->create('receipt.pdf', 50, 'application/pdf');

    $result = $component->uploadPaymentAttachment();

    expect($result['ok'])->toBeFalse();
    expect($result['errors'][0])->toContain('capacity');
});

it('settles part of a till sale from a credit note without discounting the sale', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);
    $customer = posCustomer();

    // Fund the pool, then issue a note drawn against it.
    app(CustomerCreditService::class)->credit(
        customer: $customer, amount: 300, reference: $customer, note: 'test float',
    );
    $note = CreditNote::create([
        'cn_number' => 'CN-POS-PARTIAL',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 300,
        'issued_at' => now(),
    ]);

    // A Rs. 500 sale: Rs. 300 from the note, Rs. 200 in cash. The client caps
    // its cash split at what is payable after credit, exactly as the terminal
    // does (see buildSplits/amountPayable in pos.blade.php).
    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 5, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [['method' => 'cash', 'amount' => 200]],
        'customer_id' => $customer->id,
        'credit_note_ids' => [$note->id],
    ]);

    $invoice = Invoice::firstOrFail();

    // The sale was worth Rs. 500 and still is — credit is a tender, not a
    // discount, so nothing here may shrink the invoice.
    expect((float) $invoice->discount)->toBe(0.0)
        ->and((float) $invoice->net_total)->toBe(500.0)
        ->and((float) $invoice->paid_amount)->toBe(500.0)
        ->and((float) $invoice->balance)->toBe(0.0);

    expect((float) $note->refresh()->applied_amount)->toBe(300.0)
        ->and($note->remainingAmount())->toBe(0.0);
});

it('spends only what a till sale needs and leaves the rest on the note', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 10);
    $customer = posCustomer();

    app(CustomerCreditService::class)->credit(
        customer: $customer, amount: 500, reference: $customer, note: 'test float',
    );
    $note = CreditNote::create([
        'cn_number' => 'CN-POS-LEFTOVER',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 500,
        'issued_at' => now(),
    ]);

    // A Rs. 200 sale against a Rs. 500 note: only Rs. 200 is drawn, and the
    // note keeps Rs. 300 rather than being retired and reissued.
    posCall('completeCheckout', [
        'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => 2, 'price' => 100, 'vat_rate' => 0]],
        'payments' => [],
        'customer_id' => $customer->id,
        'credit_note_ids' => [$note->id],
    ]);

    $invoice = Invoice::firstOrFail();

    expect((float) $invoice->net_total)->toBe(200.0)
        ->and((float) $invoice->paid_amount)->toBe(200.0);

    $note->refresh();

    expect((float) $note->applied_amount)->toBe(200.0)
        ->and($note->remainingAmount())->toBe(300.0)
        ->and($note->status->code)->toBe(Status::ISSUED);

    // Still offered to the terminal, at what is left on it.
    $context = posCall('customerContext', $customer->id);
    $offered = collect($context['credit_notes'])->firstWhere('id', $note->id);

    expect($offered['amount'])->toBe(300.0)
        ->and($offered['face_amount'])->toBe(500.0)
        ->and($offered['applied_amount'])->toBe(200.0);
});

it('closes a session with a preset variance reason, storing its label', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);

    $result = posCall('closeSession', 90.0, null, 'cash_shortage');

    expect($result['ok'])->toBeTrue();
    $session->refresh();
    expect($session->close_note)->toBe('Cash Missing / Shortage');
    expect($result['receipt']['html'])->toContain('Cash Missing / Shortage');
});

it('refuses to close with the Other variance reason and no detail', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);

    $result = posCall('closeSession', 90.0, null, 'other');

    expect($result['ok'])->toBeFalse();
    expect($session->refresh()->status->code)->toBe(Status::SESSION_OPEN);
});

it('closes a session with the Other variance reason and a typed detail', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);

    $result = posCall('closeSession', 90.0, 'found counterfeit note in drawer', 'other');

    expect($result['ok'])->toBeTrue();
    $session->refresh();
    expect($session->close_note)->toBe('Other: found counterfeit note in drawer');
});

it('opens a session with a preset variance reason when the float differs', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 100);
    posCall('closeSession', 100.0);

    session(['pos_till_id' => $till->id]);
    $result = posCall('startSession', 120.0, null, 'owner_deposit');

    expect($result['ok'])->toBeTrue();
    expect(PosSession::latest('id')->first()->opening_note)->toBe('Owner Deposit / Float Top-Up');
});

it('prints the manual cash-in and cash-out breakdown on the Z-report', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 200);
    $inReason = CashMovementReason::where('code', CashMovementReason::FLOAT_TOP_UP)->firstOrFail();
    $outReason = CashMovementReason::where('code', CashMovementReason::PETTY_CASH)->firstOrFail();

    posCall('createCashMovement', ['type' => 'in', 'amount' => 50, 'reason_id' => $inReason->id, 'note' => 'extra float']);
    posCall('createCashMovement', ['type' => 'out', 'amount' => 20, 'reason_id' => $outReason->id, 'note' => 'bought tape']);

    $result = posCall('closeSession', 230.0);

    expect($result['ok'])->toBeTrue();
    expect($result['receipt']['html'])->toContain('Float Top-Up')
        ->and($result['receipt']['html'])->toContain('extra float')
        ->and($result['receipt']['html'])->toContain('Petty Cash')
        ->and($result['receipt']['html'])->toContain('bought tape');
});

it('records a cash-in with a reason against the open session', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);
    $reason = CashMovementReason::where('code', CashMovementReason::FLOAT_TOP_UP)->firstOrFail();

    $result = posCall('createCashMovement', ['type' => 'in', 'amount' => 40, 'reason_id' => $reason->id, 'note' => 'top up']);

    expect($result['ok'])->toBeTrue();
    $movement = CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_MANUAL)->firstOrFail();
    expect((int) $movement->reason_id)->toBe((int) $reason->id);
    expect((float) app(CashMovementService::class)->expectedBalance($session))->toBe(140.0);
});

// ── Correcting what a finished sale was paid with ─────────────────────────
// Rewriting the money is not an exchange: the goods, the prices and the
// discounts stand, so updateSalePayment() replaces the tenders in place
// instead of voiding the sale and re-ringing it the way amendSale() does.

/**
 * One cash sale of one 100.00 item on an open shift, and its invoice.
 *
 * @return array{0: Invoice, 1: PosSession}
 */
function posCashSale(Branch $branch, float $paid = 100): array
{
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 5);

    $result = posCall('completeCheckout', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name])],
        'payments' => [['method' => 'cash', 'amount' => $paid]],
    ]);

    expect($result['ok'])->toBeTrue();

    return [Invoice::latest('id')->firstOrFail(), $session];
}

it('marks the latest completed till invoice as a TA invoice', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_ta.mark_as_ta'));
    [$invoice] = posCashSale($branch);

    Livewire::test(Pos::class)
        ->assertSee('Mark as TA Invoice');

    $result = posCall('setSaleTaStatus', $invoice->id, true);

    expect($result['ok'])->toBeTrue()
        ->and($result['is_ta_invoice'])->toBeTrue()
        ->and((bool) $invoice->fresh()->is_ta_invoice)->toBeTrue();

    $result = posCall('setSaleTaStatus', $invoice->id, false);

    expect($result['ok'])->toBeTrue()
        ->and($result['is_ta_invoice'])->toBeFalse()
        ->and((bool) $invoice->fresh()->is_ta_invoice)->toBeFalse();
});

it('requires TA invoice permission to change the completed bill status', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout'));
    [$invoice] = posCashSale($branch);

    expect(fn () => posCall('setSaleTaStatus', $invoice->id, true))
        ->toThrow(HttpException::class);

    expect((bool) $invoice->fresh()->is_ta_invoice)->toBeFalse();
});

it('reads back what a sale was paid with, ready to be corrected', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice] = posCashSale($branch);

    $result = posCall('salePayment', $invoice->id);

    expect($result['ok'])->toBeTrue()
        ->and($result['can_edit'])->toBeTrue()
        ->and($result['net_total'])->toBe(100.0)
        ->and($result['payments'])->toHaveCount(1)
        ->and($result['payments'][0]['method'])->toBe('cash')
        ->and($result['payments'][0]['amount'])->toBe(100.0)
        ->and($result['has_customer'])->toBeFalse()
        // Credit is a system tender and a cheque cannot be rebuilt here, so
        // neither is offered as something to pay with.
        ->and(collect($result['methods'])->pluck('code'))->not->toContain('credit')
        ->and(collect($result['methods'])->pluck('code'))->not->toContain('cheque');
});

it('restates the cash a sale was paid with, its change and the drawer', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice, $session] = posCashSale($branch);

    expect((float) app(CashMovementService::class)->expectedBalance($session))->toBe(200.0);

    // The customer finds a 500 note after the sale was rung up as exact cash.
    $result = posCall('updateSalePayment', $invoice->id, [
        'payments' => [['method' => 'cash', 'amount' => 500]],
    ]);

    expect($result['ok'])->toBeTrue()
        ->and($result['tendered'])->toBe(500.0)
        ->and($result['change'])->toBe(400.0);

    $invoice->refresh();

    // The sale is still worth 100 and still settled: only the note it was
    // paid with, and the change, have changed.
    expect((float) $invoice->paid_amount)->toBe(100.0)
        ->and((float) $invoice->balance)->toBe(0.0)
        ->and((float) $invoice->tendered_amount)->toBe(500.0)
        ->and((float) $invoice->change_amount)->toBe(400.0);

    // The drawer keeps what the sale settled with, once — 400 of that 500
    // went straight back across the counter.
    $saleCash = CashMovement::where('pos_session_id', $session->id)
        ->where('source', CashMovement::SOURCE_SALE)->get();

    expect($saleCash)->toHaveCount(1)
        ->and((float) $saleCash->first()->amount)->toBe(100.0)
        ->and((float) app(CashMovementService::class)->expectedBalance($session))->toBe(200.0);

    expect(AuditLog::where('action', 'invoice.payment_corrected')->count())->toBe(1);
});

it('takes the cash back out of the drawer when the sale turns out to be paid by card', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice, $session] = posCashSale($branch);

    $result = posCall('updateSalePayment', $invoice->id, [
        'payments' => [['method' => 'card', 'amount' => 100]],
    ]);

    expect($result['ok'])->toBeTrue();

    $invoice->refresh();
    expect((float) $invoice->paid_amount)->toBe(100.0)
        ->and((float) $invoice->balance)->toBe(0.0)
        // Nothing was handed over, so there is no change story to print.
        ->and($invoice->tendered_amount)->toBeNull()
        ->and((float) $invoice->change_amount)->toBe(0.0);

    // No cash came in on this sale at all: the drawer is back to its float.
    expect(CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_SALE)->count())->toBe(0)
        ->and((float) app(CashMovementService::class)->expectedBalance($session))->toBe(100.0);
});

it('settles a card tender in full and lets only the cash carry the change', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice, $session] = posCashSale($branch);

    // 60 on the card, a 100 note for the rest: the card is booked at 60, the
    // cash settles 40 and 60 goes back as change — whatever order they were
    // entered in.
    $result = posCall('updateSalePayment', $invoice->id, [
        'payments' => [
            ['method' => 'cash', 'amount' => 100],
            ['method' => 'card', 'amount' => 60],
        ],
    ]);

    expect($result['ok'])->toBeTrue()
        ->and($result['change'])->toBe(60.0);

    $invoice->refresh();
    expect((float) $invoice->paid_amount)->toBe(100.0)
        ->and((float) $invoice->balance)->toBe(0.0);

    $saleCash = CashMovement::where('pos_session_id', $session->id)
        ->where('source', CashMovement::SOURCE_SALE)->firstOrFail();

    expect((float) $saleCash->amount)->toBe(40.0);
});

it('refuses a card taken for more than the sale, which cannot be given back in notes', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice] = posCashSale($branch);

    $result = posCall('updateSalePayment', $invoice->id, [
        'payments' => [['method' => 'card', 'amount' => 150]],
    ]);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('Only cash can be handed over above the sale total');

    // Refused means untouched: the original cash payment still stands.
    $invoice->refresh();
    expect((float) $invoice->paid_amount)->toBe(100.0)
        ->and($invoice->claims()->count())->toBe(1);
});

it('refuses to leave a walk-in sale part paid, with no account to carry the rest', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice] = posCashSale($branch);

    $result = posCall('updateSalePayment', $invoice->id, [
        'payments' => [['method' => 'cash', 'amount' => 60]],
    ]);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('paid in full');

    expect((float) $invoice->refresh()->paid_amount)->toBe(100.0);
});

it('leaves the rest on a named customer\'s account when the money is short', function (): void {
    setTenantSettings(['pos_credit_sales_enabled' => true]);
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    $session = posOpenSession($branch, $till, 100);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 5);
    $customer = posCustomer();

    expect(posCall('completeCheckout', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name])],
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'customer_id' => $customer->id,
    ])['ok'])->toBeTrue();

    $invoice = Invoice::latest('id')->firstOrFail();

    $result = posCall('updateSalePayment', $invoice->id, [
        'payments' => [['method' => 'cash', 'amount' => 60]],
    ]);

    expect($result['ok'])->toBeTrue()
        ->and($result['balance'])->toBe(40.0);

    $invoice->refresh();
    expect((float) $invoice->paid_amount)->toBe(60.0)
        ->and((float) $invoice->balance)->toBe(40.0)
        ->and($invoice->payment_status_id)->toBe(Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::PARTIAL));

    expect((float) CashMovement::where('pos_session_id', $session->id)
        ->where('source', CashMovement::SOURCE_SALE)->firstOrFail()->amount)->toBe(60.0);
});

it('refuses to correct a sale that is not of the open shift', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice] = posCashSale($branch);

    posCall('closeSession', 200.0, 'counted at the end of the shift');

    $result = posCall('updateSalePayment', $invoice->id, [
        'payments' => [['method' => 'cash', 'amount' => 500]],
    ]);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('till shift');
    expect((float) $invoice->refresh()->paid_amount)->toBe(100.0);
});

it('refuses to correct a sale once its correction window has passed', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice] = posCashSale($branch);

    $this->travel(31)->minutes();

    $result = posCall('salePayment', $invoice->id);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('no longer be corrected');
});

it('leaves a sale paid with credit alone, saying where it has to be unwound', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    $till = posTill($branch);
    posOpenSession($branch, $till, 100);
    $product = posProduct(salePrice: 100);
    posStock($product, $branch, 5);
    $customer = posCustomer();

    // Fund the pool, then a note drawn against it — the only way credit
    // reaches a till sale (see resolveCheckoutCredit()).
    app(CustomerCreditService::class)->credit(
        customer: $customer, amount: 100, reference: $customer, note: 'test float',
    );
    $note = CreditNote::create([
        'cn_number' => 'CN-POS-PAYEDIT',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 100,
        'issued_at' => now(),
    ]);

    expect(posCall('completeCheckout', [
        'items' => [posCartLine(['product_id' => $product->id, 'name' => $product->name])],
        'payments' => [],
        'customer_id' => $customer->id,
        'credit_note_ids' => [$note->id],
    ])['ok'])->toBeTrue();

    $invoice = Invoice::latest('id')->firstOrFail();

    // Only meaningful if the sale really was settled with the credit note.
    expect((float) $invoice->paid_amount)->toBe(100.0)
        ->and($invoice->claims()->count())->toBe(1);

    $read = posCall('salePayment', $invoice->id);
    expect($read['can_edit'])->toBeFalse()
        ->and($read['reason'])->toContain('credit');

    $result = posCall('updateSalePayment', $invoice->id, [
        'payments' => [['method' => 'cash', 'amount' => 100]],
    ]);

    expect($result['ok'])->toBeFalse();
    expect((float) $invoice->refresh()->paid_amount)->toBe(100.0);
});

it('needs the checkout permission to correct a payment', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch));
    [$invoice] = posCashSale($branch);

    $this->actingAs(posUser($branch, 'pos.access'));

    expect(fn () => posCall('updateSalePayment', $invoice->id, [
        'payments' => [['method' => 'cash', 'amount' => 500]],
    ]))->toThrow(HttpException::class);
});

// ── Returns at the till ──────────────────────────────────────────────────
// The terminal takes the return itself, through the same ReturnService the
// Returns screen uses: the customer is at the counter, not at a desk.

it('finds a till sale to return against by the number printed on its receipt', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);

    $result = posCall('returnLookup', $invoice->invoice_number);

    expect($result['ok'])->toBeTrue()
        ->and($result['sale']['invoice_id'])->toBe($invoice->id)
        ->and($result['sale']['refundable'])->toBe(100.0)
        ->and($result['sale']['lines'])->toHaveCount(1)
        ->and($result['sale']['lines'][0]['returnable'])->toBe(1.0)
        ->and($result['sale']['previous_returns'])->toBeEmpty()
        ->and($result['sale']['has_customer'])->toBeFalse()
        // A walk-in sale has nobody to credit, so the till is not offered it.
        ->and($result['sale']['credit_note_allowed'])->toBeFalse()
        ->and(collect($result['sale']['refunds'])->pluck('code'))->toContain('cash')
        ->and(collect($result['sale']['refunds'])->pluck('code'))->not->toContain('credit_note')
        ->and($result['reasons'])->not->toBeEmpty();
});

it('finds the same sale by the reference its till receipt was printed with', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);
    $invoice->forceFill(['offline_reference' => 'T1261100007'])->save();

    expect(posCall('returnLookup', 'T1261100007')['sale']['invoice_id'])->toBe($invoice->id);
    expect(posCall('returnLookup', 'nothing-like-it')['ok'])->toBeFalse();
});

it('loads active return history through items for the scanned invoice in date order', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);
    $item = $invoice->items()->firstOrFail();

    // A return can contain several lines for an invoice. It should still
    // appear only once in the history, with deleted returns excluded.
    foreach ([
        ['number' => 'RTN-RECENT', 'quantities' => [0.1], 'days' => 1, 'linked' => true, 'deleted' => false],
        ['number' => 'RTN-EARLIER', 'quantities' => [0.1, 0.1], 'days' => 2, 'linked' => true, 'deleted' => false],
        ['number' => 'RTN-DELETED', 'quantities' => [0.4], 'days' => 3, 'linked' => true, 'deleted' => true],
        ['number' => 'RTN-UNRELATED', 'quantities' => [0.5], 'days' => 4, 'linked' => false, 'deleted' => false],
    ] as $data) {
        $amount = array_sum($data['quantities']) * 100;
        $return = ReturnDoc::create([
            'return_number' => $data['number'],
            'branch_id' => $branch->id,
            'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_APPROVED),
            'refund_method_id' => RefundMethod::resolveId('cash'),
            'refund_amount' => $amount,
            'total' => $amount,
        ]);
        $return->forceFill(['created_at' => now()->subDays($data['days'])])->save();

        foreach ($data['quantities'] as $quantity) {
            $return->items()->create([
                'invoice_id' => $data['linked'] ? $invoice->id : null,
                'invoice_item_id' => $data['linked'] ? $item->id : null,
                'product_id' => $item->product_id,
                'unit_id' => $item->unit_id,
                'quantity' => $quantity,
                'unit_price' => 100,
                'line_total' => $quantity * 100,
                'grand_total' => $quantity * 100,
            ]);
        }

        if ($data['deleted']) {
            $return->delete();
        }
    }

    $result = posCall('returnLookup', $invoice->invoice_number);
    $history = $result['sale']['previous_returns'];

    expect($result['ok'])->toBeTrue()
        ->and(array_column($history, 'return_number'))->toBe(['RTN-EARLIER', 'RTN-RECENT'])
        ->and($history[0]['amount'])->toBe(20.0)
        ->and($history[0]['method'])->toBe('Cash')
        ->and($history[0]['status'])->toBe(Status::find(Status::CTX_RETURN, Status::RETURN_APPROVED)->name)
        ->and($history[0]['items'])->toHaveCount(2)
        ->and($history[0]['items'][0]['product'])->toBe($item->product_name)
        ->and($history[0]['items'][0]['quantity'])->toBe(0.1)
        ->and($result['sale']['already_refunded'])->toBe(30.0)
        ->and($result['sale']['refundable'])->toBe(70.0)
        ->and($result['sale']['lines'][0]['returned'])->toBe(0.3)
        ->and($result['sale']['lines'][0]['returnable'])->toBe(0.7);
});

it('takes a return at the till: goods back on the shelf, cash out of the drawer', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create', 'pos.view_till_cash'));
    [$invoice, $session] = posCashSale($branch);
    $item = $invoice->items()->firstOrFail();
    $soldStock = (float) BranchStock::where('product_id', $item->product_id)->value('quantity');

    expect((float) app(CashMovementService::class)->expectedBalance($session))->toBe(200.0);

    $result = posCall('createReturn', [
        'invoice_id' => $invoice->id,
        'lines' => [['invoice_item_id' => $item->id, 'quantity' => 1]],
        'refund_method' => 'cash',
        'reason_code' => ReturnReason::first()->code,
        'add_back_to_stock' => true,
    ]);

    expect($result['ok'])->toBeTrue()
        ->and($result['refund_amount'])->toBe(100.0)
        ->and($result['return_number'])->toStartWith('RTN')
        ->and($result['credit_note'])->toBeNull()
        // Nothing left to give back on that line.
        ->and($result['sale']['lines'][0]['returnable'])->toBe(0.0);

    // The goods are back and the money is gone: 200 in the drawer less the
    // 100 handed over the counter.
    expect((float) BranchStock::where('product_id', $item->product_id)->value('quantity'))->toBe($soldStock + 1)
        ->and((float) app(CashMovementService::class)->expectedBalance($session))->toBe(100.0)
        ->and($result['reconciliation']['expected_balance'])->toBe(100.0)
        ->and($result['stock_quantities'])->toBe([['product_id' => $item->product_id, 'quantity' => $soldStock + 1]]);
});

it('refunds cash from the connected till even when another drawer opened later', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice, $session] = posCashSale($branch);
    $otherSession = posOpenSession($branch, posTill($branch), 500);
    $otherSession->forceFill(['created_at' => now()->addMinute()])->save();
    session(['pos_till_id' => $session->till_id]);

    $payload = ['request_key' => 'refund-active-drawer', 'invoice_id' => $invoice->id,
        'lines' => [['invoice_item_id' => $invoice->items()->first()->id, 'quantity' => 1]], 'refund_method' => 'cash'];
    expect(posCall('createReturn', $payload)['ok'])->toBeTrue();
    expect(posCall('createReturn', $payload)['ok'])->toBeTrue();
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(100.0)
        ->and(app(CashMovementService::class)->expectedBalance($otherSession))->toBe(500.0)
        ->and(CashMovement::where('source', CashMovement::SOURCE_REFUND)->count())->toBe(1);
});

it('finds POS return invoices by customer and by product with inclusive dates', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);
    $customer = posCustomer();
    $invoice->forceFill(['customer_id' => $customer->id, 'created_at' => '2026-11-10 23:59:59'])->save();
    $customer->update(['is_active' => false]);
    expect(posCall('returnCustomers', $customer->phone)[0]['id'])->toBe($customer->id);
    $productId = $invoice->items()->first()->product_id;

    $customerResult = posCall('returnSearch', ['basis' => 'customer', 'customer_id' => $customer->id]);
    expect($customerResult['ok'])->toBeTrue()
        ->and(array_column($customerResult['invoices'], 'id'))->toBe([$invoice->id]);
    expect(posCall('returnSearch', ['basis' => 'customer', 'customer_id' => posCustomer()->id])['invoices'])->toBe([]);

    $productResult = posCall('returnSearch', ['basis' => 'product', 'product_id' => $productId,
        'from' => '2026-11-10', 'until' => '2026-11-10']);
    expect($productResult['ok'])->toBeTrue()
        ->and($productResult['invoices'][0]['code'])->toBe($invoice->invoice_number);
    expect(posCall('returnSearch', ['basis' => 'product', 'product_id' => $productId, 'from' => '2026-11-11'])['invoices'])->toBe([]);
    expect(posCall('returnSearch', ['basis' => 'product', 'product_id' => $productId, 'until' => '2026-11-10'])['invoices'])->toHaveCount(1);
    expect(posCall('returnSearch', ['basis' => 'product', 'product_id' => $productId,
        'from' => '2026-11-11', 'until' => '2026-11-10'])['ok'])->toBeFalse();

    $invoice->update(['order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CANCELLED)]);
    expect(posCall('returnSearch', ['basis' => 'customer', 'customer_id' => $customer->id])['invoices'])->toBe([]);
    expect(posCall('returnLookup', $invoice->invoice_number)['ok'])->toBeFalse();
});

it('filters POS return invoices by both date and time with inclusive minutes', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);
    $invoice->forceFill(['created_at' => '2026-11-10 10:30:59'])->save();
    $filters = ['basis' => 'product', 'product_id' => $invoice->items()->first()->product_id,
        'from' => '2026-11-10T10:30', 'until' => '2026-11-10T10:30'];
    $result = posCall('returnSearch', $filters);
    expect($result['ok'])->toBeTrue()->and(array_column($result['invoices'], 'id'))->toBe([$invoice->id]);
    expect(posCall('returnSearch', array_merge($filters, ['from' => '2026-11-10T10:31', 'until' => '2026-11-10T11:00']))['invoices'])->toBe([]);
    expect(posCall('returnSearch', array_merge($filters, ['from' => null, 'until' => '2026-11-10T10:29']))['invoices'])->toBe([]);
    expect(posCall('returnSearch', array_merge($filters, ['from' => '2026-11-10T11:00']))['ok'])->toBeFalse();
});

it('searches sold products for returns even after a product is deactivated or deleted', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);
    $product = Product::findOrFail($invoice->items()->first()->product_id);
    $product->update(['is_active' => false, 'barcode' => 'RETURN-SCAN-123']);
    $product->delete();
    expect(posCall('returnProducts', 'RETURN-SCAN-123')[0]['id'])->toBe($product->id);

    $this->actingAs(posUser($branch, 'pos.access'));
    expect(fn () => posCall('returnSearch', ['basis' => 'customer', 'customer_id' => 1]))->toThrow(HttpException::class);
    expect(fn () => posCall('returnProducts', 'shoe'))->toThrow(HttpException::class);
});

it('resolves a printed product label for a return after its stock has sold out', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);
    $source = $invoice->items()->first();
    $label = BarcodeLabel::create(['code' => 'LBL-SOLD-QR-123', 'product_id' => $source->product_id,
        'branch_id' => $branch->id, 'stock_batch_id' => $source->stock_batch_id, 'is_active' => false]);
    StockBatch::whereKey($source->stock_batch_id)->update(['available_quantity' => 0]);
    $result = posCall('returnProducts', $label->code);
    expect($result)->toHaveCount(1)->and($result[0]['id'])->toBe($source->product_id)
        ->and($result[0]['scan_code'])->toBe($label->code);

    $unsold = posProduct();
    $unavailable = BarcodeLabel::create(['code' => 'LBL-UNSOLD-123', 'product_id' => $unsold->id]);
    expect(posCall('returnProducts', $unavailable->code))->toBe([]);
});

it('requires the reason for holding returned goods and leaves stock and cash untouched on refusal', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice, $session] = posCashSale($branch);
    $source = $invoice->items()->first();
    $stock = (float) BranchStock::where('product_id', $source->product_id)->value('quantity');
    $payload = ['invoice_id' => $invoice->id, 'lines' => [['invoice_item_id' => $source->id, 'quantity' => 1]],
        'refund_method' => 'cash', 'add_back_to_stock' => false, 'in_return_box' => true];
    expect(posCall('createReturn', $payload)['ok'])->toBeFalse();
    expect(ReturnDoc::count())->toBe(0)
        ->and(app(CashMovementService::class)->expectedBalance($session))->toBe(200.0);

    expect(posCall('createReturn', $payload + ['stock_reason' => 'Hold for inspection'])['ok'])->toBeTrue();
    $item = ReturnDoc::latest('id')->first()->items->first();
    expect($item->reason_note)->toBe('Hold for inspection')->and($item->is_in_return_box)->toBeTrue()
        ->and((float) BranchStock::where('product_id', $source->product_id)->value('quantity'))->toBe($stock)
        ->and(app(CashMovementService::class)->expectedBalance($session))->toBe(100.0);
    $item->update(['invoice_item_id' => null]);
    expect(posCall('returnLookup', $invoice->invoice_number)['sale']['lines'][0]['returnable'])->toBe(0.0);
});

it('refuses a credit note at the till for a sale nobody is named on', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);

    $result = posCall('createReturn', [
        'invoice_id' => $invoice->id,
        'lines' => [['invoice_item_id' => $invoice->items()->firstOrFail()->id, 'quantity' => 1]],
        'refund_method' => 'credit_note',
    ]);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('belong to somebody');
    expect(ReturnDoc::count())->toBe(0);
});

it('names a walk-in till sale at the counter, which is what the credit note belongs to', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create', 'isms_credit_notes.create'));
    [$invoice] = posCashSale($branch);
    $customer = posCustomer();

    $named = posCall('nameSaleCustomer', $invoice->id, $customer->id);

    expect($named['ok'])->toBeTrue()
        ->and($named['sale']['has_customer'])->toBeTrue()
        ->and($named['sale']['credit_note_allowed'])->toBeTrue()
        ->and(collect($named['sale']['refunds'])->pluck('code'))->toContain('credit_note')
        // The name is on the sale, not just on the return about to be raised.
        ->and((int) $invoice->refresh()->customer_id)->toBe($customer->id);

    $result = posCall('createReturn', [
        'invoice_id' => $invoice->id,
        'lines' => [['invoice_item_id' => $invoice->items()->firstOrFail()->id, 'quantity' => 1]],
        'refund_method' => 'credit_note',
        'reason_code' => ReturnReason::first()->code,
    ]);

    expect($result['ok'])->toBeTrue()
        ->and($result['credit_note'])->not->toBeNull()
        ->and($result['refund_amount'])->toBe(100.0);

    // A credit note, so no cash left the drawer.
    expect(CashMovement::where('source', CashMovement::SOURCE_REFUND)->count())->toBe(0);
});

it('never renames a till sale that already belongs to somebody', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);
    $first = posCustomer();
    $second = posCustomer();

    expect(posCall('nameSaleCustomer', $invoice->id, $first->id)['ok'])->toBeTrue();

    $result = posCall('nameSaleCustomer', $invoice->id, $second->id);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('already belongs to');
    expect((int) $invoice->refresh()->customer_id)->toBe($first->id);
});

it('refuses to take back more of a line than it has left', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);

    $result = posCall('createReturn', [
        'invoice_id' => $invoice->id,
        'lines' => [['invoice_item_id' => $invoice->items()->firstOrFail()->id, 'quantity' => 4]],
        'refund_method' => 'cash',
    ]);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('remain returnable');
    expect(ReturnDoc::count())->toBe(0);
});

it('needs the returns permission to take a return at the till', function (): void {
    $branch = testBranch();
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout', 'isms_returns.create'));
    [$invoice] = posCashSale($branch);

    // A cashier who may sell but not take returns.
    $this->actingAs(posUser($branch, 'pos.access', 'pos.checkout'));

    expect(fn () => posCall('returnLookup', $invoice->invoice_number))->toThrow(HttpException::class);
    expect(fn () => posCall('createReturn', [
        'invoice_id' => $invoice->id,
        'lines' => [['invoice_item_id' => $invoice->items()->firstOrFail()->id, 'quantity' => 1]],
        'refund_method' => 'cash',
    ]))->toThrow(HttpException::class);
});
