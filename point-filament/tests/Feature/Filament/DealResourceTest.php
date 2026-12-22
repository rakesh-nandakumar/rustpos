<?php

use App\Filament\Resources\DealResource\Pages\CreateDeal;
use App\Filament\Resources\DealResource\Pages\EditDeal;
use App\Filament\Resources\DealResource\Pages\ListDeals;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Lookups\VoucherType;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Promotions\Deal;
use App\Models\Sales\Invoice;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Services\CurrentContext;
use App\Services\DealService;
use App\Services\InvoiceService;
use App\Services\LoyaltyService;
use App\Services\StockMovementService;
use App\Services\VoucherService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * New item-level promotional engine (the source Inertia app has no deals —
 * see docs/migration-plan.md Decisions Log). Covers the DealResource CRUD,
 * the DealService evaluation rules (schedule window, lowest-id-wins tiebreak,
 * percentage vs fixed per-unit), the authoritative InvoiceService::create()
 * integration, the voucher is_active kill switch, and the loyalty program's
 * schedule window.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function dealUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_deals.access', 'isms_deals.create', 'isms_deals.edit', 'isms_deals.delete',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function dealProduct(float $salePrice = 100): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'DEAL'], ['name' => 'Deals', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Deal Item '.uniqid(),
        'sku' => 'DEAL-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so dealStock()'s lot prices itself from it (the lot IS the price).
    $product->setAttribute('sale_price', $salePrice);

    return $product;
}

function dealModel(string $discountTypeCode = DiscountType::PERCENTAGE, float $value = 10, array $overrides = []): Deal
{
    $type = DiscountType::where('code', $discountTypeCode)->firstOrFail();

    return Deal::create(array_merge([
        'name' => 'Deal '.uniqid(),
        'discount_type_id' => $type->id,
        'discount_value' => $value,
        'is_active' => true,
    ], $overrides));
}

function dealStock(Product $product, Branch $branch, float $qty = 10): void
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
        'internal_batch_number' => 'DEAL-B-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function dealInvoice(Branch $branch, Product $product, float $quantity = 1, array $lineOverrides = []): Invoice
{
    dealStock($product, $branch, $quantity);

    return app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [array_merge([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => $quantity,
            'unit_price' => (float) $product->sale_price,
        ], $lineOverrides)],
    );
}

// ── DealResource CRUD ────────────────────────────────────────────────────

it('renders the deal list page for a permitted user', function (): void {
    $this->actingAs(dealUser(testBranch()));

    $this->get(tenantUrl('/app/deals'))->assertOk();
});

it('blocks the deal list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/deals'))->assertForbidden();
});

it('creates a deal with its target products and audits it', function (): void {
    $branch = testBranch();
    $this->actingAs(dealUser($branch));
    $product = dealProduct();
    $discountType = DiscountType::where('code', DiscountType::PERCENTAGE)->firstOrFail();

    Livewire::test(CreateDeal::class)
        ->fillForm([
            'name' => 'Mega Monday',
            'discount_type_id' => $discountType->id,
            'discount_value' => 15,
            'is_active' => true,
            'products' => [$product->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $deal = Deal::firstOrFail();
    expect($deal->name)->toBe('Mega Monday');
    expect((float) $deal->discount_value)->toBe(15.0);
    expect($deal->products()->pluck('products.id')->all())->toContain($product->id);
    expect(AuditLogModel::where('action', 'deal.created')->where('subject_id', $deal->id)->exists())->toBeTrue();
});

it('rejects an end date before the start date', function (): void {
    $branch = testBranch();
    $this->actingAs(dealUser($branch));
    $discountType = DiscountType::where('code', DiscountType::PERCENTAGE)->firstOrFail();

    Livewire::test(CreateDeal::class)
        ->fillForm([
            'name' => 'Backwards Window',
            'discount_type_id' => $discountType->id,
            'discount_value' => 10,
            'starts_at' => '2026-01-10',
            'ends_at' => '2026-01-01',
        ])
        ->call('create')
        ->assertHasFormErrors(['ends_at']);
});

it('edits a deal and audits the change', function (): void {
    $branch = testBranch();
    $this->actingAs(dealUser($branch));
    $deal = dealModel();

    Livewire::test(EditDeal::class, ['record' => $deal->getRouteKey()])
        ->fillForm(['name' => 'Renamed Deal'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($deal->refresh()->name)->toBe('Renamed Deal');
    expect(AuditLogModel::where('action', 'deal.updated')->where('subject_id', $deal->id)->exists())->toBeTrue();
});

it('deletes a deal and audits it', function (): void {
    $branch = testBranch();
    $this->actingAs(dealUser($branch));
    $deal = dealModel();

    Livewire::test(ListDeals::class)->callTableAction('delete', $deal);

    expect(Deal::withTrashed()->find($deal->id))->not->toBeNull();
    expect(Deal::find($deal->id))->toBeNull();
    expect(AuditLogModel::where('action', 'deal.deleted')->where('subject_id', $deal->id)->exists())->toBeTrue();
});

// ── DealService evaluation rules ─────────────────────────────────────────

it('computes a percentage deal off the line gross', function (): void {
    $deal = dealModel(DiscountType::PERCENTAGE, 10);

    expect(app(DealService::class)->computeDiscount($deal, 500, 5))->toBe(50.0);
});

it('computes a fixed deal as a per-unit amount times quantity', function (): void {
    $deal = dealModel(DiscountType::FIXED, 20);

    expect(app(DealService::class)->computeDiscount($deal, 500, 5))->toBe(100.0);
});

it('clamps a deal discount to the line total', function (): void {
    $deal = dealModel(DiscountType::FIXED, 800);

    expect(app(DealService::class)->computeDiscount($deal, 500, 1))->toBe(500.0);
});

it('ignores deals that are switched off, not started, or expired', function (): void {
    $off = dealModel(overrides: ['is_active' => false]);
    $future = dealModel(overrides: ['starts_at' => now()->addDay()]);
    $expired = dealModel(overrides: ['ends_at' => now()->subDay()]);
    $live = dealModel();

    expect($off->isCurrentlyActive())->toBeFalse();
    expect($future->isCurrentlyActive())->toBeFalse();
    expect($expired->isCurrentlyActive())->toBeFalse();
    expect($live->isCurrentlyActive())->toBeTrue();
});

it('resolves one deal per product with the lowest id winning the tiebreak', function (): void {
    $product = dealProduct();
    $first = dealModel();
    $second = dealModel();
    $first->products()->attach($product->id);
    $second->products()->attach($product->id);

    $dealsByProduct = app(DealService::class)->activeDealsForProducts([$product->id]);

    expect($dealsByProduct)->toHaveKey($product->id);
    expect($dealsByProduct[$product->id]->id)->toBe($first->id);
});

// ── InvoiceService authoritative integration ─────────────────────────────

it('applies a live deal to the sale line, item and header discount', function (): void {
    $branch = testBranch();
    $product = dealProduct(salePrice: 100);
    $deal = dealModel(DiscountType::PERCENTAGE, 10);
    $deal->products()->attach($product->id);

    $invoice = dealInvoice($branch, $product, quantity: 2);

    $item = $invoice->items()->firstOrFail();
    expect($item->deal_id)->toBe($deal->id);
    expect($item->deal_name)->toBe($deal->name);
    expect((float) $item->deal_discount_amount)->toBe(20.0); // 10% of 200
    expect((float) $item->discount_amount)->toBe(0.0);
    expect((float) $item->line_total)->toBe(180.0);
    expect((float) $invoice->discount)->toBe(20.0);
});

it('sells a product without a live deal with no deal fields', function (): void {
    $branch = testBranch();
    $product = dealProduct(salePrice: 100);

    $invoice = dealInvoice($branch, $product);

    $item = $invoice->items()->firstOrFail();
    expect($item->deal_id)->toBeNull();
    expect($item->deal_name)->toBeNull();
    expect((float) $item->deal_discount_amount)->toBe(0.0);
    expect((float) $invoice->discount)->toBe(0.0);
});

it('ignores a deal that was deactivated or taken out of its window', function (): void {
    $branch = testBranch();
    $product = dealProduct(salePrice: 100);
    $deal = dealModel(overrides: ['is_active' => false]);
    $deal->products()->attach($product->id);

    $invoice = dealInvoice($branch, $product);

    $item = $invoice->items()->firstOrFail();
    expect($item->deal_id)->toBeNull();
    expect((float) $item->deal_discount_amount)->toBe(0.0);
});

it('strips a client-supplied deal discount from a non-deal product', function (): void {
    $branch = testBranch();
    $product = dealProduct(salePrice: 100);

    $invoice = dealInvoice($branch, $product, lineOverrides: [
        'deal_id' => 999,
        'deal_name' => 'Smuggled',
        'deal_discount_amount' => 90,
    ]);

    $item = $invoice->items()->firstOrFail();
    expect($item->deal_id)->toBeNull();
    expect($item->deal_name)->toBeNull();
    expect((float) $item->deal_discount_amount)->toBe(0.0);
    expect((float) $item->line_total)->toBe(100.0);
});

it('keeps manual and deal discounts from pushing a line below zero', function (): void {
    $branch = testBranch();
    $product = dealProduct(salePrice: 100);
    $deal = dealModel(DiscountType::FIXED, 80);
    $deal->products()->attach($product->id);

    $invoice = dealInvoice($branch, $product, lineOverrides: [
        'discount_type' => 'fixed',
        'discount_value' => 50,
    ]);

    $item = $invoice->items()->firstOrFail();
    expect((float) $item->discount_amount)->toBe(50.0);
    expect((float) $item->deal_discount_amount)->toBe(50.0); // clamped to what the manual discount left
    expect((float) $item->line_total)->toBe(0.0);
});

// ── Voucher is_active kill switch ────────────────────────────────────────

it('rejects a deactivated voucher as inactive regardless of its lifecycle status', function (): void {
    $type = VoucherType::first();
    $voucher = Voucher::create([
        'code' => 'KILLED', 'name' => 'Killed', 'voucher_type_id' => $type->id,
        'discount_value' => 10, 'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
        'is_active' => false,
    ]);

    expect(fn () => app(VoucherService::class)->validate($voucher->code, null, null, 100))
        ->toThrow(RuntimeException::class, 'is inactive');
});

it('accepts an active voucher', function (): void {
    $type = VoucherType::where('is_balance_based', false)->firstOrFail();
    $voucher = Voucher::create([
        'code' => 'LIVE', 'name' => 'Live', 'voucher_type_id' => $type->id,
        'discount_value' => 10, 'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
        'is_active' => true,
    ]);

    expect(app(VoucherService::class)->validate($voucher->code, null, null, 100)->id)->toBe($voucher->id);
});

// ── Loyalty program schedule window ──────────────────────────────────────

it('exposes no active program when the window has closed', function (): void {
    LoyaltyProgram::create([
        'name' => 'Closed Club',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
        'started_at' => now()->subDays(30),
        'ended_at' => now()->subDay(),
    ]);

    expect(app(LoyaltyService::class)->activeProgram())->toBeNull();
});

it('exposes an active program inside its window', function (): void {
    $program = LoyaltyProgram::create([
        'name' => 'Open Club',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
        'started_at' => now()->subDay(),
        'ended_at' => now()->addDays(30),
    ]);

    expect(app(LoyaltyService::class)->activeProgram()?->id)->toBe($program->id);
});
