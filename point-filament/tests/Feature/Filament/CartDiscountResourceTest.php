<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\CartDiscountResource\Pages\CreateCartDiscount;
use App\Filament\Resources\CartDiscountResource\Pages\EditCartDiscount;
use App\Filament\Resources\CartDiscountResource\Pages\ListCartDiscounts;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Promotions\CartDiscount;
use App\Models\Sales\Invoice;
use App\Models\User;
use App\Services\CartDiscountService;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * New order-level promotional engine (the source Inertia app has no cart
 * rules — see docs/migration-plan.md Decisions Log). Covers the
 * CartDiscountResource CRUD, the CartDiscountService evaluation rules
 * (schedule window, highest-threshold-wins, percentage vs flat cart-level,
 * max-deduction ceiling), the authoritative InvoiceService::create()
 * integration, and the POS payload the terminal previews the rule from.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function cartUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_cart_discounts.access', 'isms_cart_discounts.create', 'isms_cart_discounts.edit', 'isms_cart_discounts.delete',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function cartRule(string $discountTypeCode = DiscountType::PERCENTAGE, float $value = 10, array $overrides = []): CartDiscount
{
    $type = DiscountType::where('code', $discountTypeCode)->firstOrFail();

    return CartDiscount::create(array_merge([
        'name' => 'Spend & Save '.uniqid(),
        'min_cart_value' => 0,
        'discount_type_id' => $type->id,
        'discount_value' => $value,
        'is_active' => true,
    ], $overrides));
}

function cartProduct(float $salePrice = 100): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'CDR'], ['name' => 'Cart Rules', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Cart Item '.uniqid(),
        'sku' => 'CDR-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so cartStock()'s lot prices itself from it (the lot IS the price).
    $product->setAttribute('sale_price', $salePrice);

    return $product;
}

function cartStock(Product $product, Branch $branch, float $qty = 10): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $qty,
        unitCost: 40,
    );

    // The lot IS the price: invoices reprice from the sellable lot.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'CDR-B-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function cartInvoice(Branch $branch, Product $product, float $quantity = 1): Invoice
{
    cartStock($product, $branch, $quantity);

    return app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [
            [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => $quantity,
                'unit_price' => (float) $product->sale_price,
            ],
        ],
    );
}

// ── CartDiscountResource CRUD ────────────────────────────────────────────

it('renders the cart discount list page for a permitted user', function (): void {
    $this->actingAs(cartUser(testBranch()));

    $this->get(tenantUrl('/app/cart-discounts'))->assertOk();
});

it('blocks the cart discount list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/cart-discounts'))->assertForbidden();
});

it('creates a cart discount rule and audits it', function (): void {
    $branch = testBranch();
    $this->actingAs(cartUser($branch));
    $type = DiscountType::where('code', DiscountType::PERCENTAGE)->firstOrFail();

    Livewire::test(CreateCartDiscount::class)
        ->fillForm([
            'name' => 'Festive Friday',
            'min_cart_value' => 5000,
            'discount_type_id' => $type->id,
            'discount_value' => 10,
            'max_discount_amount' => 1500,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = CartDiscount::firstOrFail();
    expect($rule->name)->toBe('Festive Friday');
    expect((float) $rule->min_cart_value)->toBe(5000.0);
    expect((float) $rule->max_discount_amount)->toBe(1500.0);
    expect(AuditLogModel::where('action', 'cart_discount.created')->where('subject_id', $rule->id)->exists())->toBeTrue();
});

it('rejects an end date before the start date', function (): void {
    $branch = testBranch();
    $this->actingAs(cartUser($branch));
    $type = DiscountType::where('code', DiscountType::PERCENTAGE)->firstOrFail();

    Livewire::test(CreateCartDiscount::class)
        ->fillForm([
            'name' => 'Backwards Window',
            'min_cart_value' => 1000,
            'discount_type_id' => $type->id,
            'discount_value' => 10,
            'starts_at' => '2026-01-10',
            'ends_at' => '2026-01-01',
        ])
        ->call('create')
        ->assertHasFormErrors(['ends_at']);
});

it('edits a rule and audits the change', function (): void {
    $branch = testBranch();
    $this->actingAs(cartUser($branch));
    $rule = cartRule();

    Livewire::test(EditCartDiscount::class, ['record' => $rule->getRouteKey()])
        ->fillForm(['name' => 'Renamed Rule'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->refresh()->name)->toBe('Renamed Rule');
    expect(AuditLogModel::where('action', 'cart_discount.updated')->where('subject_id', $rule->id)->exists())->toBeTrue();
});

it('deletes a rule and audits it', function (): void {
    $branch = testBranch();
    $this->actingAs(cartUser($branch));
    $rule = cartRule();

    Livewire::test(ListCartDiscounts::class)->callTableAction('delete', $rule);

    expect(CartDiscount::withTrashed()->find($rule->id))->not->toBeNull();
    expect(CartDiscount::find($rule->id))->toBeNull();
    expect(AuditLogModel::where('action', 'cart_discount.deleted')->where('subject_id', $rule->id)->exists())->toBeTrue();
});

// ── CartDiscountService evaluation rules ─────────────────────────────────

it('ignores rules that are switched off, not started, or expired', function (): void {
    $off = cartRule(overrides: ['is_active' => false]);
    $future = cartRule(overrides: ['starts_at' => now()->addDay()]);
    $expired = cartRule(overrides: ['ends_at' => now()->subDay()]);
    $live = cartRule();

    $active = app(CartDiscountService::class)->activeRules();

    expect($active->pluck('id'))->not->toContain($off->id);
    expect($active->pluck('id'))->not->toContain($future->id);
    expect($active->pluck('id'))->not->toContain($expired->id);
    expect($active->pluck('id'))->toContain($live->id);
});

it('picks the highest threshold the cart clears, ties broken by lowest id', function (): void {
    $lower = cartRule(DiscountType::PERCENTAGE, 5, ['min_cart_value' => 500]);
    $higher = cartRule(DiscountType::PERCENTAGE, 10, ['min_cart_value' => 1000]);

    // A Rs. 1,200 cart clears both thresholds: the bigger reward wins.
    expect(app(CartDiscountService::class)->bestRule(1200)->id)->toBe($higher->id);
    // A Rs. 600 cart only clears the lower one.
    expect(app(CartDiscountService::class)->bestRule(600)->id)->toBe($lower->id);
    // A Rs. 400 cart clears nothing.
    expect(app(CartDiscountService::class)->bestRule(400))->toBeNull();

    // Same threshold: the first-created rule wins, deterministically.
    CartDiscount::query()->delete();
    $first = cartRule(DiscountType::PERCENTAGE, 10, ['min_cart_value' => 1000]);
    $second = cartRule(DiscountType::PERCENTAGE, 15, ['min_cart_value' => 1000]);

    expect(app(CartDiscountService::class)->bestRule(1200)->id)->toBe($first->id);
});

it('computes a percentage rule off the whole cart and clamps to the cart', function (): void {
    $rule = cartRule(DiscountType::PERCENTAGE, 10);

    $service = app(CartDiscountService::class);
    expect($service->computeDiscount($rule, 5000))->toBe(500.0);
    // A discount can never exceed what the cart is worth.
    $huge = cartRule(DiscountType::PERCENTAGE, 200);
    expect($service->computeDiscount($huge, 100))->toBe(100.0);
});

it('computes a flat rule as a cart-level amount and honours the max ceiling', function (): void {
    $service = app(CartDiscountService::class);

    $flat = cartRule(DiscountType::FIXED, 800);
    expect($service->computeDiscount($flat, 5000))->toBe(800.0);

    $capped = cartRule(DiscountType::PERCENTAGE, 20, ['min_cart_value' => 1000, 'max_discount_amount' => 300]);
    expect($service->computeDiscount($capped, 5000))->toBe(300.0);
});

// ── InvoiceService authoritative integration ─────────────────────────────

it('applies the live rule to the invoice and snapshots name and amount', function (): void {
    $branch = testBranch();
    $product = cartProduct(salePrice: 100);
    $rule = cartRule(DiscountType::PERCENTAGE, 10, ['min_cart_value' => 400]);

    $invoice = cartInvoice($branch, $product, quantity: 5); // 500 cart

    expect((float) $invoice->cart_discount_amount)->toBe(50.0);
    expect($invoice->cart_discount_name)->toBe($rule->name);
    expect((float) $invoice->discount)->toBe(50.0);
    expect((float) $invoice->net_total)->toBe(450.0);
});

it('applies no rule when the cart does not clear the threshold', function (): void {
    $branch = testBranch();
    $product = cartProduct(salePrice: 100);
    cartRule(DiscountType::PERCENTAGE, 10, ['min_cart_value' => 400]);

    $invoice = cartInvoice($branch, $product, quantity: 2); // 200 cart

    expect((float) $invoice->cart_discount_amount)->toBe(0.0);
    expect($invoice->cart_discount_name)->toBeNull();
    expect((float) $invoice->discount)->toBe(0.0);
    expect((float) $invoice->net_total)->toBe(200.0);
});

it('ignores a rule that was deactivated or taken out of its window', function (): void {
    $branch = testBranch();
    $product = cartProduct(salePrice: 100);
    cartRule(DiscountType::PERCENTAGE, 10, ['min_cart_value' => 0, 'is_active' => false]);

    $invoice = cartInvoice($branch, $product, quantity: 5);

    expect((float) $invoice->cart_discount_amount)->toBe(0.0);
    expect($invoice->cart_discount_name)->toBeNull();
});

// ── POS page payload ─────────────────────────────────────────────────────

it('hands the terminal the live rules for preview, highest threshold first', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $lower = cartRule(DiscountType::PERCENTAGE, 5, ['min_cart_value' => 500]);
    $higher = cartRule(DiscountType::FIXED, 200, ['min_cart_value' => 1000]);
    cartRule(DiscountType::PERCENTAGE, 10, ['min_cart_value' => 10, 'is_active' => false]);

    $page = Livewire::test(Pos::class)->instance();
    $data = (fn (): array => $this->getViewData())->call($page);

    $rules = $data['cartRules'];
    expect(count($rules))->toBe(2);
    expect(array_column($rules, 'id'))->toBe([$higher->id, $lower->id]);
    expect($rules[0]['discount_type'])->toBe(DiscountType::FIXED);
    expect($rules[0]['max_discount_amount'])->toBeNull();
});
