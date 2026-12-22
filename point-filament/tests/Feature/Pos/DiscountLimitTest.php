<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Exceptions\CheckoutRejected;
use App\Filament\Pages\Pos;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Lookups\VoucherType;
use App\Models\Promotions\CartDiscount;
use App\Models\Promotions\Deal;
use App\Models\Promotions\DiscountAuthorization;
use App\Models\Promotions\DiscountAuthorizationUse;
use App\Models\Sales\Invoice;
use App\Models\Sales\QueuedSale;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Services\CurrentContext;
use App\Services\DiscountAuthorizationService;
use App\Services\DiscountLimits;
use App\Services\Pos\QueuedSaleDiagnoser;
use App\Services\Pos\QueuedSaleResolver;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * A till sale is held to the price levels of its goods: a cashier may go down
 * to the Cashier Discount Limit, a discount authorization code takes it down to
 * the Minimum Selling Price, and nothing takes it lower.
 *
 * Unless a test says otherwise the product costs 100 with 20% markup and sells
 * at 150, so its minimum is 120 and (half the room) its cashier limit 135.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // Entered costs are the default; everything here is calculated costs.
    setTenantSettings(['inventory_cost_price_mode' => 'calculated']);
    // Sales are left on a customer's account so a test need not work out the total.
    setTenantSettings(['pos_credit_sales_enabled' => true]);

    $this->branch = testBranch();
    $this->cashier = spCashier($this->branch, 'pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount', 'pos.voucher', 'pos.edit_price');
    $this->actingAs($this->cashier);
    $this->shift = spOpenShift($this->branch);
    $this->product = dlProduct($this->branch);
});

/** @param  array<string, mixed>  $lot  columns of its stock batch */
function dlProduct(Branch $branch, array $product = [], array $lot = [], float $qty = 20): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'DLM'], ['name' => 'Limits', 'is_active' => true]);

    $model = Product::create(array_merge([
        'name' => 'Governed '.uniqid(),
        'sku' => 'DL-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => true,
        'markup_percentage' => 20,
    ], $product));

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $model->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $qty,
        unitCost: 100,
    );
    dlLot($model, $branch, $lot, $qty);

    return $model;
}

/** @param  array<string, mixed>  $lot */
function dlLot(Product $product, Branch $branch, array $lot = [], float $qty = 20): StockBatch
{
    return StockBatch::create(array_merge([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'B-DL-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 150,
        'batch_cost' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ], $lot));
}

/** Rings up one line of the test's product. Paid in cash unless told otherwise. */
function dlSell($test, array $line = [], array $extra = [], ?float $cash = null): array
{
    $line = spLine($test->product, qty: $line['quantity'] ?? 1, price: $line['price'] ?? 150, overrides: $line);

    return spPos()->completeCheckout(spPayload([$line], cash: $cash ?? 0.01, extra: $extra + ($cash === null ? ['payments' => [], 'customer_id' => dlCustomer()->id] : [])));
}

/** Somebody to leave an unpaid balance with, so a test need not work out the total. */
function dlCustomer(): Customer
{
    return Customer::firstOrCreate(['business_name' => 'Account customer'], ['phone' => '0770000000']);
}

function dlVoucher(string $code, float $off): Voucher
{
    return Voucher::create([
        'code' => $code, 'name' => $code,
        'voucher_type_id' => VoucherType::where('code', VoucherType::DISCOUNT)->firstOrFail()->id,
        'discount_type_id' => DiscountType::idOf(DiscountType::FIXED), 'discount_value' => $off, 'minimum_purchase' => 0,
        'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);
}

/** @param  array<string, mixed>  $data */
function dlCode(array $data = []): string
{
    $actor = auth()->user();
    auth()->setUser(fullAdmin());

    try {
        $service = app(DiscountAuthorizationService::class);

        return $service->issued($service->generate($data))[0];
    } finally {
        auth()->setUser($actor);
    }
}

function dlRefused(array $result, bool $needsCode): void
{
    expect($result['ok'])->toBeFalse()
        ->and($result['reason'])->toBe(CheckoutRejected::DISCOUNT_LIMIT)
        ->and($result['needs_code'])->toBe($needsCode)
        ->and(Invoice::count())->toBe(0)
        ->and(DiscountAuthorizationUse::count())->toBe(0);
}

// ── What a cashier may give alone ──────────────────────────────────────────

it('lets a cashier discount a line down to the limit and not a cent further', function (string $type, float $value, bool $allowed): void {
    $result = dlSell($this, ['quantity' => 4, 'discount_type' => $type, 'discount_value' => $value]);

    if ($allowed) {
        expect($result['ok'])->toBeTrue();
        expect((float) Invoice::sole()->net_total)->toBe(round(4 * ($type === 'fixed' ? 150 - $value : 150 * (1 - $value / 100)), 2));

        return;
    }

    dlRefused($result, needsCode: true);
    expect($result['errors'][0])->toContain($this->product->name)->toContain('135.00')->not->toContain('120')
        ->and((float) BranchStock::where('product_id', $this->product->id)->value('quantity'))->toBe(20.0);
})->with([
    'Rs. 15 off each' => ['fixed', 15.0, true],
    'Rs. 15.02 off each' => ['fixed', 15.02, false],
    '10%' => ['percentage', 10.0, true],
    '10.1%' => ['percentage', 10.1, false],
]);

it('holds an edited price to the limit, and leaves the shelf price alone when it is refused', function (): void {
    $lot = StockBatch::where('product_id', $this->product->id)->sole();

    $refused = dlSell($this, ['price' => 134.5, 'price_override' => true]);
    dlRefused($refused, needsCode: true);
    expect((float) $lot->fresh()->sale_price)->toBe(150.0);

    expect(dlSell($this, ['price' => 135, 'price_override' => true])['ok'])->toBeTrue();
    expect((float) $lot->fresh()->sale_price)->toBe(135.0)->and((float) Invoice::sole()->net_total)->toBe(135.0);

    // Re-priced, it now sells at 135 with nothing left to give: the limit does
    // not come down with the price.
    expect(dlSell($this, ['price' => 135])['ok'])->toBeTrue();
    expect(dlSell($this, ['price' => 135, 'discount_type' => 'fixed', 'discount_value' => 1])['needs_code'])->toBeTrue();
    expect(dlSell($this, ['price' => 134, 'price_override' => true])['needs_code'])->toBeTrue();
});

it('works a raised price out afresh, and keeps a limit that was entered', function (): void {
    $lot = StockBatch::where('product_id', $this->product->id)->sole();

    expect(dlSell($this, ['price' => 200, 'price_override' => true])['ok'])->toBeTrue();
    expect($lot->fresh()->discount_limit_price)->toBeNull();
    expect(app(DiscountLimits::class)->forLot($lot->fresh())->limit)->toBe(160.0);

    $lot->update(['discount_limit_price' => 190]);
    expect(dlSell($this, ['price' => 195, 'price_override' => true])['ok'])->toBeTrue();
    expect((float) $lot->fresh()->discount_limit_price)->toBe(190.0);
});

it('keeps the limit of every lot of a pool whose price is edited', function (): void {
    $this->product = dlProduct($this->branch, ['is_batch_tracked' => false]);
    dlLot($this->product, $this->branch);

    expect(dlSell($this, ['price' => 140, 'price_override' => true])['ok'])->toBeTrue();
    expect(StockBatch::where('product_id', $this->product->id)->get()->map(fn ($lot): array => [(float) $lot->sale_price, (float) $lot->discount_limit_price])->all())
        ->toBe([[140.0, 135.0], [140.0, 135.0]]);
    expect(dlSell($this, ['price' => 140, 'discount_type' => 'fixed', 'discount_value' => 6])['needs_code'])->toBeTrue();
});

it('adds an edited price and a discount on it together', function (): void {
    dlRefused(dlSell($this, ['price' => 140, 'price_override' => true, 'discount_type' => 'fixed', 'discount_value' => 5.5]), needsCode: true);
    expect(dlSell($this, ['price' => 140, 'price_override' => true, 'discount_type' => 'fixed', 'discount_value' => 5])['ok'])->toBeTrue();
});

it('judges a bill discount by the share of it that falls on governed goods', function (float $discount, bool $allowed): void {
    // 150 of governed goods (15 of room) beside 150 of goods with no levels (no known cost).
    $free = dlProduct($this->branch, ['markup_percentage' => null], ['batch_cost' => null]);
    $payload = spPayload([spLine($this->product, 1, 150), spLine($free, 1, 150)], cash: 0.01, extra: [
        'payments' => [], 'customer_id' => dlCustomer()->id, 'discount' => $discount,
    ]);

    $result = spPos()->completeCheckout($payload);
    $allowed ? expect($result['ok'])->toBeTrue() : dlRefused($result, needsCode: true);
    if (! $allowed) {
        expect($result['errors'][0])->toContain('30.00');
    }
})->with([
    'half of 30 lands on them' => [30.0, true],
    'half of 30.10 is too much' => [30.1, false],
]);

it('lets a line discount and a bill discount share the same room', function (): void {
    dlRefused(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 10], ['discount' => 5.5]), needsCode: true);
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 10], ['discount' => 5])['ok'])->toBeTrue();
});

it('pools the room of every governed item for a bill discount', function (): void {
    // One item given away to its limit, the other untouched: 15 left between them.
    $other = dlProduct($this->branch);
    $lines = [spLine($this->product, 1, 150, ['discount_type' => 'fixed', 'discount_value' => 15]), spLine($other, 1, 150)];
    $sell = fn (float $discount): array => spPos()->completeCheckout(spPayload($lines, cash: 0.01, extra: ['payments' => [], 'customer_id' => dlCustomer()->id, 'discount' => $discount]));

    dlRefused($sell(15.5), needsCode: true);
    expect($sell(15)['ok'])->toBeTrue();
});

it('never asks for a code for a deal, a spend & save rule or a voucher', function (): void {
    $deal = Deal::create(['name' => 'Half price', 'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE), 'discount_value' => 50, 'is_active' => true]);
    $deal->products()->sync([$this->product->id]);
    CartDiscount::create(['name' => 'Spend & save', 'min_cart_value' => 0, 'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE), 'discount_value' => 10, 'is_active' => true]);
    dlVoucher('SAVE20', 20);

    $result = dlSell($this, extra: ['voucher_codes' => ['SAVE20']]);
    expect($result['errors'] ?? [])->toBe([])->and($result['ok'])->toBeTrue();
    // 150 - 75 deal - 7.50 rule - 20 voucher.
    expect((float) Invoice::sole()->net_total)->toBe(47.5);
});

it('asks for a code when the cashier adds to a deal that is already below the limit', function (): void {
    $deal = Deal::create(['name' => 'Deal', 'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE), 'discount_value' => 18, 'is_active' => true]);
    $deal->products()->sync([$this->product->id]);

    // 150 - 27 = 123 by the deal alone; one more from the cashier is 122.
    $result = dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 1]);
    dlRefused($result, needsCode: true);
    expect(dlSell($this)['ok'])->toBeTrue();
});

it('holds goods with no markup to their cost, as 0% markup', function (): void {
    // Cost 100, no markup: the minimum is 100 and the cashier limit (half the room) 125.
    $this->product = dlProduct($this->branch, ['markup_percentage' => null]);

    dlRefused(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 25.5]), needsCode: true);
    // 15 is below the cost: not even a code allows it.
    dlRefused(dlSell($this, ['discount_type' => 'percentage', 'discount_value' => 90]), needsCode: false);
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 25])['ok'])->toBeTrue();
});

it('leaves goods with no known cost and no limit unrestricted', function (): void {
    $this->product = dlProduct($this->branch, ['markup_percentage' => null], ['batch_cost' => null]);

    expect(dlSell($this, ['discount_type' => 'percentage', 'discount_value' => 90])['ok'])->toBeTrue();
});

it('uses the limit a lot was received with before the usual share', function (): void {
    StockBatch::where('product_id', $this->product->id)->update(['discount_limit_price' => 145]);

    dlRefused(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 6]), needsCode: true);
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 5])['ok'])->toBeTrue();
});

it('gives cashiers the share of the room the workspace set', function (int $share, float $most): void {
    setTenantSettings(['pos_cashier_discount_share' => $share]);

    dlRefused(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => $most + 0.5]), needsCode: $share < 100);
    if ($most > 0) {
        expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => $most])['ok'])->toBeTrue();
    }
})->with(['none of it' => [0, 0.0], 'a quarter' => [25, 7.5], 'all of it' => [100, 30.0]]);

it('works the minimum of a unified pool out from its weighted average cost', function (): void {
    // 20 @ 100 and 20 @ 110: average 105, minimum 126, limit 138.
    $this->product = dlProduct($this->branch, ['is_batch_tracked' => false]);
    StockBatch::where('product_id', $this->product->id)->update(['created_at' => now()->subDay()]);
    dlLot($this->product, $this->branch, ['batch_cost' => 110]);

    dlRefused(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 12.5]), needsCode: true);
    dlRefused(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 24.5]), needsCode: false);
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 12])['ok'])->toBeTrue();
});

it('holds a line that names no lot to the lot it is sold from', function (): void {
    dlRefused(dlSell($this, ['batch_id' => null, 'discount_type' => 'fixed', 'discount_value' => 20]), needsCode: true);
});

it('holds fractional quantities to the same price per unit', function (): void {
    dlRefused(dlSell($this, ['quantity' => 2.5, 'discount_type' => 'fixed', 'discount_value' => 15.5]), needsCode: true);
    expect(dlSell($this, ['quantity' => 2.5, 'discount_type' => 'fixed', 'discount_value' => 15])['ok'])->toBeTrue();
});

it('holds nothing while the workspace has limits switched off', function (): void {
    setTenantSettings(['pos_discount_limits_enabled' => false]);

    expect(Livewire::test(Pos::class)->viewData('discountLimitsEnabled'))->toBeFalse();
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 100])['ok'])->toBeTrue();
});

it('holds nothing while the workspace enters its costs', function (): void {
    StockBatch::where('product_id', $this->product->id)->update(['discount_limit_price' => 145]);
    setTenantSettings(['inventory_cost_price_mode' => 'entered']);

    $page = Livewire::test(Pos::class);
    expect($page->viewData('discountLimitsEnabled'))->toBeFalse();
    expect(collect(posProducts($page))->firstWhere('id', $this->product->id)['front_lot']['limit_price'])->toBeNull();
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 100])['ok'])->toBeTrue();
    expect(spPos()->createBatch(['product_id' => $this->product->id, 'quantity' => 5, 'sale_price' => 1])['ok'])->toBeTrue();
});

it('has no minimum while the workspace hides purchase costs, only the limits entered', function (): void {
    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    $entered = dlProduct($this->branch, lot: ['discount_limit_price' => 140]);

    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 100])['ok'])->toBeTrue();
    $this->product = $entered;
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 11])['needs_code'])->toBeTrue();
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 100], ['discount_code' => dlCode()])['ok'])->toBeTrue();
});

// ── Authorization codes ────────────────────────────────────────────────────

it('sells below the limit with a code, spends it, and records what it allowed', function (): void {
    $code = dlCode(['reason' => 'Damaged box']);

    expect(dlSell($this, ['quantity' => 2, 'discount_type' => 'fixed', 'discount_value' => 25], ['discount_code' => $code])['ok'])->toBeTrue();

    $invoice = Invoice::sole();
    $authorization = DiscountAuthorization::sole();
    $use = DiscountAuthorizationUse::sole();
    expect((float) $invoice->net_total)->toBe(250.0)
        ->and($authorization->used_count)->toBe(1)
        ->and($authorization->status())->toBe(DiscountAuthorization::USED)
        ->and($use->invoice_id)->toBe($invoice->id)
        ->and($use->used_by)->toBe($this->cashier->id)
        ->and($use->branch_id)->toBe($this->branch->id)
        // 2 x 10 below the limit of 135.
        ->and((float) $use->below_limit_total)->toBe(20.0)
        ->and($use->details)->toBe([['product' => $this->product->name, 'quantity' => 2, 'selling' => 150, 'limit' => 135, 'minimum' => 120, 'charged' => 125]]);

    $log = AuditLogModel::where('action', 'discount_code.used')->sole();
    expect($log->actor_id)->toBe($this->cashier->id)->and(json_encode($log->context))->not->toContain(str_replace(' ', '', $code));

    // Spent: the same code does not work again.
    $again = dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 25], ['discount_code' => $code]);
    expect($again['ok'])->toBeFalse()->and($again['errors'][0])->toContain('already been used')->and(Invoice::count())->toBe(1);
});

it('names the item in the record as the catalogue does, whatever the terminal sent', function (): void {
    expect(dlSell($this, ['name' => 'Something else', 'discount_type' => 'fixed', 'discount_value' => 25], ['discount_code' => dlCode()])['ok'])->toBeTrue();
    expect(DiscountAuthorizationUse::sole()->details[0]['product'])->toBe($this->product->name);
});

it('covers a bill discount and an edited price with a code as well', function (): void {
    expect(dlSell($this, extra: ['discount' => 25, 'discount_code' => dlCode()])['ok'])->toBeTrue();
    expect(DiscountAuthorizationUse::sole()->details)->toBe([['bill_discount' => 25]]);

    expect(dlSell($this, ['price' => 125, 'price_override' => true], ['discount_code' => dlCode()])['ok'])->toBeTrue();
    expect((float) StockBatch::where('product_id', $this->product->id)->value('sale_price'))->toBe(125.0);
});

it('goes no lower than the minimum selling price, code or no code', function (): void {
    $code = dlCode();

    $result = dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 30.5], ['discount_code' => $code]);
    dlRefused($result, needsCode: false);
    expect($result['errors'][0])->toContain('minimum selling price is 120.00');

    $bill = dlSell($this, extra: ['discount' => 31, 'discount_code' => $code]);
    dlRefused($bill, needsCode: false);
    expect($bill['errors'][0])->toContain('30.00');

    expect(DiscountAuthorization::sole()->used_count)->toBe(0);
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 30], ['discount_code' => $code])['ok'])->toBeTrue();
});

it('tells how low the goods may go only to someone with a code', function (array $line, float $bill): void {
    $blind = dlSell($this, $line, ['discount' => $bill]);
    dlRefused($blind, needsCode: false);
    expect(implode(' ', $blind['errors']))->not->toContain('120')->not->toContain('30.00')->toContain('no code can allow');

    // A made-up code is refused as one, before anything is said about prices.
    $guess = dlSell($this, $line, ['discount' => $bill, 'discount_code' => '12345678']);
    dlRefused($guess, needsCode: true);
    expect(implode(' ', $guess['errors']))->toContain('not valid')->not->toContain('120')->not->toContain('30.00');
})->with([
    'a line' => [['discount_type' => 'fixed', 'discount_value' => 60], 0.0],
    'the bill' => [[], 60.0],
]);

it('refuses a code that is not for this sale', function (Closure $code, string $message): void {
    $result = dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => $code->call($this)]);

    dlRefused($result, needsCode: true);
    expect($result['errors'][0])->toContain($message);
    expect(AuditLogModel::where('action', 'discount_code.rejected')->count())->toBe($message === 'only covers' ? 0 : 1);
})->with([
    'wrong' => [fn () => '87654321', 'not valid'],
    'too short' => [fn () => '123', 'not valid'],
    'expired' => [function () {
        $code = dlCode(['expires_at' => now()->addHour()]);
        DiscountAuthorization::query()->update(['expires_at' => now()->subMinute()]);

        return $code;
    }, 'expired'],
    'cancelled' => [function () {
        $code = dlCode();
        DiscountAuthorization::query()->update(['revoked_at' => now()]);

        return $code;
    }, 'cancelled'],
    'another branch' => [fn () => dlCode(['branch_id' => testBranch(['name' => 'Elsewhere'])->id]), 'another branch'],
    'another cashier' => [fn () => dlCode(['user_id' => User::factory()->create()->id]), 'another cashier'],
    'another product' => [fn () => dlCode(['product_id' => dlProduct($this->branch)->id]), 'only covers'],
]);

it('accepts a code that names this branch, cashier and product', function (): void {
    $code = dlCode(['branch_id' => $this->branch->id, 'user_id' => $this->cashier->id, 'product_id' => $this->product->id, 'expires_at' => now()->addHour()]);

    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => $code])['ok'])->toBeTrue();
});

it('does not let a one-product code cover the bill or anything else on it', function (): void {
    $code = dlCode(['product_id' => $this->product->id]);
    dlRefused(dlSell($this, extra: ['discount' => 20, 'discount_code' => $code]), needsCode: true);

    $other = dlProduct($this->branch);
    $lines = array_map(fn (Product $product): array => spLine($product, 1, 150, ['discount_type' => 'fixed', 'discount_value' => 20]), [$this->product, $other]);
    dlRefused(spPos()->completeCheckout(spPayload($lines, cash: 260, extra: ['discount_code' => $code])), needsCode: true);
});

it('never honours a code of another workspace', function (): void {
    $mine = currentTestTenant();
    testTenant();
    $foreign = dlCode();
    app(CurrentContext::class)->setTenant($mine);
    app(CurrentContext::class)->setBranch($this->branch->id);

    $result = dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => $foreign]);
    dlRefused($result, needsCode: true);
    expect($result['errors'][0])->toContain('not valid');
});

it('works for as many sales as it was issued for', function (): void {
    $code = dlCode(['max_uses' => 2]);
    $sell = fn (): array => dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => $code]);

    expect($sell()['ok'])->toBeTrue()->and($sell()['ok'])->toBeTrue()->and($sell()['errors'][0])->toContain('already been used');
    expect(DiscountAuthorization::sole()->used_count)->toBe(2)->and(DiscountAuthorizationUse::count())->toBe(2);
});

it('does not spend a code the sale turned out not to need', function (): void {
    $code = dlCode();

    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 10], ['discount_code' => $code])['ok'])->toBeTrue();
    expect(DiscountAuthorization::sole()->used_count)->toBe(0)->and(DiscountAuthorizationUse::count())->toBe(0);
});

it('does not spend a code on a sale that is refused for something else', function (): void {
    $code = dlCode();

    // Pays more than the 130 the sale comes to.
    $result = dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => $code], cash: 500);
    expect($result['ok'])->toBeFalse()->and(Invoice::count())->toBe(0)->and(DiscountAuthorization::sole()->used_count)->toBe(0);
});

it('locks out a cashier who keeps guessing, even one holding a good code', function (): void {
    $good = dlCode(['max_uses' => 10]);
    $try = fn (string $code): array => dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => $code]);

    // A right code in between does not buy more guesses.
    foreach (range(1, 5) as $guess) {
        expect($try('1111111'.$guess)['errors'][0])->toContain('not valid');
    }
    expect($try($good)['ok'])->toBeTrue();
    expect($try('22222222')['errors'][0])->toContain('not valid');
    expect($try('33333333')['errors'][0])->toContain('Too many wrong codes');
    expect($try($good)['errors'][0])->toContain('Too many wrong codes');

    $this->travel(6)->minutes();
    expect($try($good)['ok'])->toBeTrue();
});

// ── Checking a code while the sale is still being rung up ──────────────────

it('checks a code against the cart without spending it', function (): void {
    $code = dlCode();
    $payload = spPayload([spLine($this->product, 1, 150, ['discount_type' => 'fixed', 'discount_value' => 20])], cash: 0);

    expect(spPos()->authorizeDiscount($code, $payload))->toBe(['ok' => true, 'hint' => substr(str_replace(' ', '', $code), -3)]);
    expect(DiscountAuthorization::sole()->used_count)->toBe(0)->and(Invoice::count())->toBe(0);

    expect(spPos()->authorizeDiscount('99999999', $payload))->toMatchArray(['ok' => false, 'needs_code' => true]);
});

it('says when no code is needed, and when none can help', function (): void {
    $code = dlCode();
    $cart = fn (float $off): array => spPayload([spLine($this->product, 1, 150, ['discount_type' => 'fixed', 'discount_value' => $off])], cash: 0);

    expect(spPos()->authorizeDiscount($code, $cart(10)))->toBe(['ok' => true, 'hint' => null]);

    $refused = spPos()->authorizeDiscount($code, $cart(40));
    expect($refused)->toMatchArray(['ok' => false, 'needs_code' => false])->and($refused['message'])->toContain('120.00');
});

it('checks an edited price at the price entered, before it reaches the lot', function (): void {
    $cart = fn (float $price): array => spPayload([spLine($this->product, 1, $price, ['price_override' => true])], cash: 0);

    expect(spPos()->authorizeDiscount(dlCode(), $cart(125))['ok'])->toBeTrue();
    expect(spPos()->authorizeDiscount(dlCode(), $cart(119))['ok'])->toBeFalse();
    expect((float) StockBatch::where('product_id', $this->product->id)->value('sale_price'))->toBe(150.0);
});

it('never lets a code stand in for the permission to discount at all', function (array $line, array $extra): void {
    $plain = spCashier($this->branch, 'pos.access', 'pos.checkout');
    $code = dlCode();
    $this->actingAs($plain);
    app(CurrentContext::class)->setBranch($this->branch->id);

    $payload = spPayload([spLine($this->product, 1, $line['price'] ?? 150, $line)], cash: 130, extra: $extra);
    expect(spPos()->authorizeDiscount($code, $payload)['ok'])->toBeFalse();
    expect(spPos()->completeCheckout(['discount_code' => $code] + $payload))->toMatchArray(['ok' => false, 'reason' => CheckoutRejected::PERMISSION]);
    expect(DiscountAuthorization::sole()->used_count)->toBe(0);
})->with([
    'line discount' => [['discount_type' => 'fixed', 'discount_value' => 20], []],
    'bill discount' => [[], ['discount' => 20]],
    'edited price' => [['price' => 130, 'price_override' => true], []],
]);

it('refuses a cart it cannot read instead of failing on it', function (array $payload): void {
    expect(spPos()->authorizeDiscount(dlCode(), $payload)['ok'])->toBeFalse();
})->with([
    'no items' => [[]],
    'nothing in them' => [['items' => [[]]]],
    'not a list' => [['items' => 'x']],
    'a bad quantity' => [['items' => [['product_id' => 1, 'quantity' => 'x', 'price' => 1]]]],
    'a bad discount' => [['items' => [['product_id' => 1, 'quantity' => 1, 'price' => 1]], 'discount' => 'x']],
]);

// ── What the terminal is told ──────────────────────────────────────────────

it('sends the terminal each limit and never the minimum or the cost', function (): void {
    $this->cashier = spCashier($this->branch, 'pos.access', 'pos.checkout', 'pos.line_discount', 'inventory_batches.override');
    $this->actingAs($this->cashier);
    StockBatch::where('product_id', $this->product->id)->update(['sale_price' => 973.25, 'batch_cost' => 611.17]);
    // Minimum 733.40, limit 853.33 (halfway, to the cent).
    $levels = app(DiscountLimits::class)->forLot(StockBatch::where('product_id', $this->product->id)->sole());
    expect($levels->minimum)->toBe(733.4)->and($levels->limit)->toBe(853.33);

    $page = Livewire::test(Pos::class);
    expect($page->viewData('discountLimitsEnabled'))->toBeTrue();
    $sent = collect(posProducts($page))->firstWhere('id', $this->product->id);
    expect((float) $sent['front_lot']['limit_price'])->toBe(853.33);
    expect($page->html().json_encode($sent))->not->toContain('733.4')->not->toContain('611.17');

    $lots = $page->instance()->productLots($this->product->id, $this->branch->id);
    expect((float) $lots[0]['lots'][0]['limit_price'])->toBe(853.33)->and(json_encode($lots))->not->toContain('733.4');

    setTenantSettings(['pos_discount_limits_enabled' => false]);
    $page = Livewire::test(Pos::class);
    expect(collect(posProducts($page))->firstWhere('id', $this->product->id)['front_lot']['limit_price'])->toBeNull();
    expect($page->instance()->productLots($this->product->id, $this->branch->id)[0]['lots'][0]['limit_price'])->toBeNull();
});

it('sends the limit of a unified pool', function (): void {
    $pool = dlProduct($this->branch, ['is_batch_tracked' => false]);

    $sent = collect(posProducts())->firstWhere('id', $pool->id);
    expect((float) $sent['front_lot']['limit_price'])->toBe(135.0);
});

it('brings the limit back with a held sale, and checks it when it is rung up', function (): void {
    $line = spLine($this->product, 1, 150, ['discount_type' => 'fixed', 'discount_value' => 20]);
    $held = spPos()->holdSale(['items' => [$line], 'discount_type' => 'fixed', 'discount_value' => 0, 'customer_id' => dlCustomer()->id]);
    expect($held['ok'])->toBeTrue();

    $resumed = spPos()->resumeSale($held['held_sale']['id']);
    expect((float) $resumed['payload']['items'][0]['limit_price'])->toBe(135.0)->and(json_encode($resumed))->not->toContain('minimum');

    dlRefused(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 20]), needsCode: true);
    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => dlCode()])['ok'])->toBeTrue();
});

it('brings the limit with a scanned label', function (): void {
    $lot = StockBatch::where('product_id', $this->product->id)->sole();
    $label = BarcodeLabel::create(['code' => 'LBL-LIMIT-1', 'product_id' => $this->product->id, 'branch_id' => $this->branch->id, 'stock_batch_id' => $lot->id, 'is_active' => true]);

    $result = spPos()->resolveScan($label->code, $this->branch->id);
    expect($result['ok'])->toBeTrue()->and((float) $result['lot']['limit_price'])->toBe(135.0);
});

// ── Exchange / fix ─────────────────────────────────────────────────────────

it('lets a corrected sale keep the discount its code allowed, without spending it again', function (): void {
    dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 25], ['discount_code' => dlCode()]);
    $original = Invoice::sole();

    $amended = spPos()->amendSale($original->id);
    expect($amended['ok'])->toBeTrue();
    expect((float) $amended['payload']['items'][0]['limit_price'])->toBe(135.0);

    expect(dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 25])['ok'])->toBeTrue();

    $replacement = Invoice::sole();
    expect($replacement->amended_from_invoice_id)->toBe($original->id)->and((float) $replacement->net_total)->toBe(125.0);
    expect(DiscountAuthorization::sole()->used_count)->toBe(1);
    expect(DiscountAuthorizationUse::pluck('invoice_id')->all())->toBe([$original->id, $replacement->id]);
});

it('asks again when a corrected sale goes further than its code allowed', function (array $line): void {
    dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 25], ['discount_code' => dlCode()]);
    spPos()->amendSale(Invoice::sole()->id);

    $deeper = dlSell($this, $line);
    expect($deeper)->toMatchArray(['ok' => false, 'needs_code' => true])->and(Invoice::count())->toBe(0);
    expect(dlSell($this, $line, ['discount_code' => dlCode()])['ok'])->toBeTrue();
})->with([
    'a deeper discount' => [['discount_type' => 'fixed', 'discount_value' => 26]],
    'more of the goods' => [['quantity' => 2, 'discount_type' => 'fixed', 'discount_value' => 25]],
]);

it('puts only the cashier bill discount back on a corrected bill', function (): void {
    $deal = Deal::create(['name' => 'Deal', 'discount_type_id' => DiscountType::idOf(DiscountType::FIXED), 'discount_value' => 2, 'is_active' => true]);
    $deal->products()->sync([$this->product->id]);
    CartDiscount::create(['name' => 'Spend & save', 'min_cart_value' => 0, 'discount_type_id' => DiscountType::idOf(DiscountType::FIXED), 'discount_value' => 3, 'is_active' => true]);
    dlVoucher('SAVE4', 4);

    expect(dlSell($this, ['quantity' => 2, 'discount_type' => 'fixed', 'discount_value' => 5], ['discount' => 6, 'voucher_codes' => ['SAVE4']])['ok'])->toBeTrue();
    $invoice = Invoice::sole();
    // 300 - 10 line - 4 deal - 3 rule - 4 voucher - 6 bill.
    expect((float) $invoice->discount)->toBe(27.0)->and((float) $invoice->net_total)->toBe(273.0);

    $header = fn (): array => spPos()->amendSale($invoice->id)['payload']['header'];
    expect($header())->toMatchArray(['discount_type' => 'fixed', 'discount_value' => 6.0]);
    // The same after a page refresh, when the sale is already taken back.
    expect($header())->toMatchArray(['discount_type' => 'fixed', 'discount_value' => 6.0]);
});

it('puts no bill discount back on a corrected bill that had none', function (): void {
    dlSell($this, ['discount_type' => 'fixed', 'discount_value' => 15]);

    expect(spPos()->amendSale(Invoice::sole()->id)['payload']['header'])->toMatchArray(['discount_type' => null, 'discount_value' => 0.0]);
});

// ── Sales that reach the server later ──────────────────────────────────────

it('parks an offline sale below the limit until a manager approves it', function (): void {
    $line = spLine($this->product, 1, 150, ['discount_type' => 'fixed', 'discount_value' => 20]);
    $parked = spSend($this, $this->shift, [$line], 130);
    expect($parked->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($parked->reason_code)->toBe(CheckoutRejected::DISCOUNT_LIMIT)
        ->and(Invoice::count())->toBe(0);

    $manager = spManager($this->branch);
    $this->actingAs($manager);
    $issues = app(QueuedSaleDiagnoser::class)->diagnose($parked)['sale_issues'];
    expect(collect($issues)->pluck('code')->all())->toContain('permission');

    expect(fn () => app(QueuedSaleResolver::class)->resolve($parked->fresh(), $manager, ['note' => 'Not approving the discount']))
        ->toThrow(CheckoutRejected::class);
    expect($parked->fresh()->status)->toBe(QueuedSale::NEEDS_REVIEW);

    $invoice = app(QueuedSaleResolver::class)->resolve($parked->fresh(), $manager, ['note' => 'Customer has left with it', 'skip_discount_permissions' => true]);
    expect((float) $invoice->net_total)->toBe(130.0)->and($parked->fresh()->status)->toBe(QueuedSale::RESOLVED)->and(DiscountAuthorizationUse::count())->toBe(0);
});

it('posts an offline sale within the limit as usual', function (): void {
    $line = spLine($this->product, 1, 150, ['discount_type' => 'fixed', 'discount_value' => 15]);

    expect(spSend($this, $this->shift, [$line], 135)->status)->toBe(QueuedSale::POSTED);
});

// ── Stock made at the till ─────────────────────────────────────────────────

it('does not let a batch made at the till be a way around the limit', function (): void {
    $make = fn (float $price): array => spPos()->createBatch(['product_id' => $this->product->id, 'quantity' => 5, 'sale_price' => $price]);

    $refused = $make(100);
    expect($refused['ok'])->toBeFalse()->and($refused['errors'][0])->toContain('135.00');

    $made = $make(140);
    expect($made['ok'])->toBeTrue()->and((float) $made['batch']['limit_price'])->toBe(135.0);
    expect((float) StockBatch::find($made['batch']['id'])->discount_limit_price)->toBe(135.0);

    // Nor does re-pricing that batch with the sale.
    dlRefused(dlSell($this, ['batch_id' => $made['batch']['id'], 'price' => 50, 'price_override' => true]), needsCode: true);
});

it('lets whoever may issue codes price a batch below the limit, with nothing more to give', function (): void {
    $approver = spCashier($this->branch, 'pos.access', 'pos.checkout', 'pos_discount_codes.create');
    $this->actingAs($approver);

    $made = spPos()->createBatch(['product_id' => $this->product->id, 'quantity' => 5, 'sale_price' => 100]);
    expect($made['ok'])->toBeTrue()->and((float) StockBatch::find($made['batch']['id'])->discount_limit_price)->toBe(100.0);
});

it('holds a batch made at the till to the minimum entered for the stock beside it', function (): void {
    // Entered 140 in place of cost + markup (120): the limit is half of 150-140.
    StockBatch::where('product_id', $this->product->id)->update(['min_sale_price' => 140]);
    $made = spPos()->createBatch(['product_id' => $this->product->id, 'quantity' => 5, 'sale_price' => 150]);
    expect($made['ok'])->toBeTrue()->and((float) $made['batch']['limit_price'])->toBe(145.0);
    $lot = StockBatch::find($made['batch']['id']);
    expect((float) $lot->min_sale_price)->toBe(140.0)->and(app(DiscountLimits::class)->forLot($lot)->minimum)->toBe(140.0);
});

it('makes batches freely for products with no limit, and while limits are off', function (): void {
    $free = dlProduct($this->branch, ['markup_percentage' => null], ['batch_cost' => null]);
    $made = spPos()->createBatch(['product_id' => $free->id, 'quantity' => 5, 'sale_price' => 1]);
    expect($made['ok'])->toBeTrue()->and(StockBatch::find($made['batch']['id'])->discount_limit_price)->toBeNull();

    setTenantSettings(['pos_discount_limits_enabled' => false]);
    expect(spPos()->createBatch(['product_id' => $this->product->id, 'quantity' => 5, 'sale_price' => 1])['ok'])->toBeTrue();
});
