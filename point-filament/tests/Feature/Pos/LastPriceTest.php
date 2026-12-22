<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Exceptions\CheckoutRejected;
use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Customers\Customer;
use App\Models\Inventory\GrnItem;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\Sales\Invoice;
use App\Services\ApprovalPasswords;
use App\Services\DiscountLimits;
use App\Services\GrnService;
use App\Services\LotPricingService;
use App\Services\PriceSettings;
use App\Services\StockMovementService;
use App\Services\SupplierPricing;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Entered costs' Last Price: the lowest a cashier may sell an item at on their
 * own, kept as the lot's Cashier Discount Limit. Entered as a price or as the
 * Max. Cashier Discount off the Selling Price; none entered is the Selling
 * Price itself. Below it the till asks for an approval password (or a code), so
 * it applies only where the business uses approval passwords.
 *
 * The product sells at 150 and cost 100 (entered costs: the cost plays no part).
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // Entered costs are the default; this business uses approval passwords.
    setTenantSettings(['pos_approval_passwords_enabled' => true]);
    // Sales are left on a customer's account so a test need not work out the total.
    setTenantSettings(['pos_credit_sales_enabled' => true]);

    $this->branch = testBranch();
    $this->cashier = spCashier($this->branch, 'pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount', 'pos.edit_price');
    $this->actingAs($this->cashier);
    $this->shift = spOpenShift($this->branch);
    $this->product = lpProduct($this->branch);
});

/** @param  array<string, mixed>  $lot */
function lpProduct(Branch $branch, array $lot = []): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'LPM'], ['name' => 'Last prices', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Teapot '.uniqid(),
        'sku' => 'LP-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => true,
        'markup_percentage' => 20,
    ]);

    app(StockMovementService::class)->record(branchId: $branch->id, productId: $product->id, movementTypeCode: MovementType::PURCHASE, quantityChange: 20, unitCost: 100);
    StockBatch::create(array_merge([
        'branch_id' => $branch->id, 'product_id' => $product->id, 'internal_batch_number' => 'B-LP-'.uniqid(),
        'received_quantity' => 20, 'available_quantity' => 20, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
        'sale_price' => 150, 'batch_cost' => 100, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ], $lot));

    return $product;
}

function lpLot(Product $product): StockBatch
{
    return StockBatch::where('product_id', $product->id)->latest('id')->firstOrFail();
}

/** Rings up one of the product with a fixed discount, left on account. */
function lpSell($test, float $off, array $extra = []): array
{
    $line = spLine($test->product, qty: 1, price: 150, overrides: ['discount_type' => 'fixed', 'discount_value' => $off]);
    $customer = Customer::firstOrCreate(['business_name' => 'Account customer'], ['phone' => '0770000000']);

    return spPos()->completeCheckout(spPayload([$line], cash: 0, extra: $extra + ['payments' => [], 'customer_id' => $customer->id]));
}

function lpRefused(array $result): void
{
    expect($result['ok'])->toBeFalse()
        ->and($result['reason'])->toBe(CheckoutRejected::DISCOUNT_LIMIT)
        ->and(Invoice::count())->toBe(0);
}

// ── Only where approval passwords are used ─────────────────────────────────

it('leaves an entered-cost till as it was while the business does not use approval passwords', function (): void {
    setTenantSettings(['pos_approval_passwords_enabled' => false]);
    lpLot($this->product)->update(['discount_limit_price' => 145]);

    $page = Livewire::test(Pos::class);
    expect(app(PriceSettings::class)->lastPrices())->toBeFalse()
        ->and($page->viewData('discountLimitsEnabled'))->toBeFalse()
        ->and(collect(posProducts($page))->firstWhere('id', $this->product->id)['front_lot']['limit_price'])->toBeNull()
        ->and(lpSell($this, 100)['ok'])->toBeTrue();
});

it('leaves calculated costs to their own limits', function (): void {
    setTenantSettings(['inventory_cost_price_mode' => 'calculated']);

    // 150, cost 100 + 20% = minimum 120, half the room: 135.
    expect(app(PriceSettings::class)->lastPrices())->toBeFalse()
        ->and(app(DiscountLimits::class)->forLot(lpLot($this->product))->limit)->toBe(135.0);
});

// ── The Last Price at the till ──────────────────────────────────────────────

it('takes no Last Price as the Selling Price: any discount then needs a password', function (): void {
    $page = Livewire::test(Pos::class);

    expect(app(PriceSettings::class)->lastPrices())->toBeTrue()
        ->and($page->viewData('discountLimitsEnabled'))->toBeTrue()
        ->and(collect(posProducts($page))->firstWhere('id', $this->product->id)['front_lot']['limit_price'])->toBe(150.0);

    lpRefused(lpSell($this, 1));
    expect(lpSell($this, 0)['ok'])->toBeTrue();
});

it('lets a cashier go down to the Last Price on their own, and not a cent further', function (): void {
    lpLot($this->product)->update(['discount_limit_price' => 140]);

    // A cent over is allowed for rounding, as for calculated costs' limits.
    lpRefused(lpSell($this, 10.02));
    expect(lpSell($this, 10)['ok'])->toBeTrue();
});

it('works nothing out from the cost: no minimum below the Last Price', function (): void {
    $levels = app(DiscountLimits::class)->forLot(lpLot($this->product));

    expect($levels->selling)->toBe(150.0)->and($levels->limit)->toBe(150.0)->and($levels->minimum)->toBeNull();
});

it('goes below the Last Price with an approval password, as far as it is asked', function (): void {
    lpLot($this->product)->update(['discount_limit_price' => 140]);
    $actor = auth()->user();
    auth()->setUser(fullAdmin());
    app(ApprovalPasswords::class)->create(['user_id' => fullAdmin()->id, 'category' => ApprovalPasswords::DISCOUNT, 'password' => '4821']);
    auth()->setUser($actor);

    // Below the cost even: entered costs have no floor.
    expect(lpSell($this, 120, ['discount_code' => '4821'])['ok'])->toBeTrue();
});

it('never takes a discount off by itself, whatever a supplier price list says', function (): void {
    $supplier = Supplier::create(['name' => 'Alpha', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $supplier->id, 'sale_price' => 150, 'max_discount' => 10]);

    expect(collect(posProducts())->firstWhere('id', $this->product->id)['front_lot']['max_discount'])->toBeNull();
});

it('prices stock made at the till under a Last Price only where one was entered', function (): void {
    $limits = app(DiscountLimits::class);
    expect($limits->shelfLimit($this->product->id, $this->branch->id))->toBeNull();

    lpLot($this->product)->update(['discount_limit_price' => 140]);
    expect($limits->shelfLimit($this->product->id, $this->branch->id))->toBe(140.0);
});

// ── Setting it ──────────────────────────────────────────────────────────────

it('keeps a Last Price set on the product\'s stock, and refuses one above the Selling Price', function (): void {
    $this->actingAs(fullAdmin());
    $lot = lpLot($this->product);

    app(LotPricingService::class)->update($lot, 100, 150, fromProduct: true, discountLimit: 135);
    expect((float) $lot->fresh()->discount_limit_price)->toBe(135.0);

    app(LotPricingService::class)->update($lot, 100, 150, fromProduct: true, discountLimit: '');
    expect($lot->fresh()->discount_limit_price)->toBeNull();

    expect(fn () => app(LotPricingService::class)->update($lot, 100, 150, fromProduct: true, discountLimit: 151))
        ->toThrow(ValidationException::class, 'The last price cannot be above the selling price.');
});

it('carries a GRN\'s Last Price to its lot, and suggests the same discount on the next one', function (): void {
    $this->actingAs(fullAdmin());
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id], [[
        'product_id' => $this->product->id, 'unit_id' => null, 'min_sale_price' => null, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 160, 'discount_limit_price' => 152,
    ]]);
    app(GrnService::class)->confirm($grn, auth()->id());

    expect((float) GrnItem::where('grn_id', $grn->id)->value('discount_limit_price'))->toBe(152.0)
        ->and((float) lpLot($this->product)->discount_limit_price)->toBe(152.0);

    // The newest lot's: a Last Price of 152 on 160, so a Max. Cashier Discount of 8.
    $prefill = app(SupplierPricing::class)->prefill([$this->product->id], null, $this->branch->id)[$this->product->id];
    expect($prefill)->toMatchArray(['sale_price' => 160.0, 'discount_limit_price' => 152.0, 'max_discount' => 8.0, 'max_discount_type' => 'fixed']);

    expect(fn () => app(GrnService::class)->create(['branch_id' => $this->branch->id], [[
        'product_id' => $this->product->id, 'unit_id' => null, 'min_sale_price' => null, 'quantity' => 1, 'unit_cost' => 100, 'sale_price' => 160, 'discount_limit_price' => 170,
    ]]))->toThrow(ValidationException::class);
});

it('keeps no Last Price on a GRN while the business does not use approval passwords', function (): void {
    setTenantSettings(['pos_approval_passwords_enabled' => false]);
    $this->actingAs(fullAdmin());

    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id], [[
        'product_id' => $this->product->id, 'unit_id' => null, 'min_sale_price' => null, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 160, 'discount_limit_price' => 152,
    ]]);

    expect(GrnItem::where('grn_id', $grn->id)->value('discount_limit_price'))->toBeNull()
        ->and(app(SupplierPricing::class)->prefill([$this->product->id], null, $this->branch->id)[$this->product->id]['max_discount'])->toBeNull();
});
