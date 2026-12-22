<?php

use App\Filament\Resources\PurchaseOrderResource\Pages\CreatePurchaseOrder;
use App\Filament\Resources\PurchaseOrderResource\Pages\ListPurchaseOrders;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\Supplier;
use App\Models\User;
use App\Models\Inventory\Grn;
use App\Models\Inventory\GrnItem;
use App\Models\Lookups\GrnStatus;
use App\Services\Ai\OrderRecommendationEngine;
use App\Services\PurchaseOrderService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 3 (docs/migration-plan.md) — ported from PurchaseOrderController +
 * PurchaseOrderService. Covers po_number generation, branch-access
 * enforcement, and the draft→sent / draft-or-sent→cancelled transitions
 * (never received→cancelled).
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function poUser(): User
{
    return userWithPermissions(
        'isms_purchase_orders.access', 'isms_purchase_orders.create', 'isms_purchase_orders.confirm',
        'isms_purchase_orders.send', 'isms_purchase_orders.cancel', 'isms_purchase_orders.ai_recommend',
    );
}

function poSupplier(): Supplier
{
    return Supplier::create(['name' => 'Acme Gems', 'phone' => '+94 77 123 4567', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
}

function poProduct(): Product
{
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    return Product::create(['name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100]);
}

it('renders the purchase order list page for a permitted user', function (): void {
    $this->actingAs(poUser());

    $this->get(tenantUrl('/app/purchase-orders'))->assertOk();
});

it('creates a draft PO with a generated po_number and audits it', function (): void {
    $user = poUser();
    $branch = testBranch();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $supplier = poSupplier();
    $product = poProduct();

    Livewire::test(CreatePurchaseOrder::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'branch_id' => $branch->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $po = PurchaseOrder::where('supplier_id', $supplier->id)->firstOrFail();
    expect($po->po_number)->toStartWith('PO-'.now()->year.'-');
    expect($po->status->code)->toBe(Status::PO_DRAFT);
    expect($po->items()->count())->toBe(1);
    expect((int) $po->items()->firstOrFail()->unit_id)->toBe((int) $product->base_unit_id);
    expect(AuditLogModel::where('action', 'purchase_order.created')->where('subject_id', $po->id)->exists())->toBeTrue();
});

it('rejects creating a PO for a branch the user cannot access', function (): void {
    $user = poUser();
    $this->actingAs($user);

    // CurrentContext::accessibleBranchIds() treats a user with ZERO
    // user_warehouse_access rows as unrestricted (a deliberate "just works"
    // fallback for simple deployments — see CurrentContext's docblock), so
    // the test must give the user an *explicit* access row to a DIFFERENT
    // branch to actually exercise the restriction.
    $branch = testBranch();
    $otherBranch = Branch::create(['name' => 'Other Branch', 'is_active' => true]);
    $user->warehouses()->attach($otherBranch->id);

    $supplier = poSupplier();
    $product = poProduct();

    Livewire::test(CreatePurchaseOrder::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'branch_id' => $branch->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10]],
        ])
        ->call('create')
        ->assertHasFormErrors(['branch_id']);

    expect(PurchaseOrder::count())->toBe(0);
});

it('hides send on a draft PO and confirms it before sending', function (): void {
    $user = poUser();
    $branch = testBranch();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => poSupplier()->id, 'branch_id' => $branch->id],
        lines: [['product_id' => poProduct()->id, 'quantity' => 5]],
    );

    // A draft can't be sent — it must be confirmed first.
    Livewire::test(ListPurchaseOrders::class)
        ->assertTableActionHidden('send', $po)
        ->assertTableActionVisible('confirm', $po);

    expect(fn () => app(PurchaseOrderService::class)->send($po))
        ->toThrow(RuntimeException::class, 'Only confirmed purchase orders can be sent.');
});

it('confirms a draft PO, audits it, and only then allows sending', function (): void {
    $user = poUser();
    $branch = testBranch();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => poSupplier()->id, 'branch_id' => $branch->id],
        lines: [['product_id' => poProduct()->id, 'quantity' => 5]],
    );

    Livewire::test(ListPurchaseOrders::class)
        ->callTableAction('confirm', $po)
        ->assertHasNoTableActionErrors();

    $po->refresh();
    expect($po->status->code)->toBe(Status::PO_CONFIRMED);
    expect($po->confirmed_by)->toBe($user->id);
    expect($po->confirmed_at)->not->toBeNull();
    expect(AuditLogModel::where('action', 'purchase_order.confirmed')->where('subject_id', $po->id)->exists())->toBeTrue();

    // Confirmed → can now be sent, and can't be confirmed again.
    Livewire::test(ListPurchaseOrders::class)
        ->assertTableActionHidden('confirm', $po->refresh())
        ->assertTableActionVisible('send', $po->refresh())
        ->callTableAction('send', $po)
        ->assertHasNoTableActionErrors();

    expect($po->refresh()->status->code)->toBe(Status::PO_SENT);

    Livewire::test(ListPurchaseOrders::class)
        ->assertTableActionHidden('send', $po->refresh());
});

it('refuses to confirm a purchase order with no items', function (): void {
    $branch = testBranch();
    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => poSupplier()->id, 'branch_id' => $branch->id],
        lines: [['product_id' => poProduct()->id, 'quantity' => 5]],
    );
    $po->items()->delete();

    expect(fn () => app(PurchaseOrderService::class)->confirm($po, 1))
        ->toThrow(RuntimeException::class, 'Add at least one item before confirming this purchase order.');
});

it('hides the send option for a supplier with no phone number on file', function (): void {
    $user = poUser();
    $branch = testBranch();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $supplier = Supplier::create(['name' => 'Quiet Trading', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [['product_id' => poProduct()->id, 'quantity' => 5]],
    );

    Livewire::test(ListPurchaseOrders::class)
        ->assertTableActionHidden('send', $po);
});

it('builds a pre-filled WhatsApp message and wa.me link for a PO', function (): void {
    $branch = testBranch();
    $product = poProduct();
    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => poSupplier()->id, 'branch_id' => $branch->id, 'notes' => 'Urgent'],
        lines: [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50],
        ],
    );

    $message = app(PurchaseOrderService::class)->whatsappMessage($po);
    expect($message)->toContain('*PURCHASE ORDER '.$po->po_number.'*');
    expect($message)->toContain("Branch: {$branch->name}");
    expect($message)->toContain('Gold Ring');
    expect($message)->toContain('Total: Rs.500.00');

    $link = app(PurchaseOrderService::class)->whatsappLink($po);
    expect($link)->toStartWith('https://wa.me/94771234567?text=');
    expect(rawurldecode(parse_url($link, PHP_URL_QUERY)))->toContain('PURCHASE ORDER');
});

it('returns no WhatsApp link when the supplier has no phone', function (): void {
    $supplier = Supplier::create(['name' => 'Quiet Trading', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => testBranch()->id],
        lines: [['product_id' => poProduct()->id, 'quantity' => 5]],
    );

    expect(app(PurchaseOrderService::class)->whatsappLink($po))->toBeNull();
});

it('blocks cancelling a fully received PO', function (): void {
    $user = poUser();
    $branch = testBranch();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => poSupplier()->id, 'branch_id' => $branch->id],
        lines: [['product_id' => poProduct()->id, 'quantity' => 5]],
    );
    $po->update(['status_id' => Status::idOf(Status::CTX_PURCHASE_ORDER, Status::PO_RECEIVED)]);

    Livewire::test(ListPurchaseOrders::class)
        ->assertTableActionHidden('cancel', $po);
});

/**
 * A confirmed GRN linking $product to $supplier — the minimal fixture
 * OrderRecommendationEngine's candidate resolution reads (GrnItem ⋈
 * Grn.supplier_id, status CONFIRMED).
 */
function poConfirmedGrnFor(Supplier $supplier, Branch $branch, Product $product): Grn
{
    $grn = Grn::create([
        'grn_number' => 'GRN-TEST-'.uniqid(),
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'grn_status_id' => GrnStatus::CONFIRMED,
    ]);

    GrnItem::create(['grn_id' => $grn->id, 'product_id' => $product->id, 'quantity' => 20, 'unit_cost' => 10, 'sale_price' => 15]);

    return $grn;
}

it('the AI Recommendations action fills the items repeater and marks the order AI-generated', function (): void {
    $user = poUser();
    $branch = testBranch();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $supplier = poSupplier();
    // Below its reorder level with zero sales history — guaranteed a
    // recommendation regardless of velocity (see OrderRecommendationEngineTest
    // for the maths; this test is about the Filament plumbing, not the maths).
    $product = Product::create([
        'name' => 'Silver Chain', 'sku' => 'JWL-GEN-002',
        'main_category_id' => poProduct()->main_category_id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 80,
        'reorder_level' => 20,
    ]);
    poConfirmedGrnFor($supplier, $branch, $product);

    Livewire::test(CreatePurchaseOrder::class)
        ->fillForm(['supplier_id' => $supplier->id, 'branch_id' => $branch->id])
        ->callAction('aiRecommend')
        ->assertHasNoActionErrors();

    // The action's own submit merges accepted rows into the outer form's
    // `items` repeater and flags the order as AI-generated.
    $state = Livewire::test(CreatePurchaseOrder::class)
        ->fillForm(['supplier_id' => $supplier->id, 'branch_id' => $branch->id])
        ->callAction('aiRecommend')
        ->get('data');

    expect($state['ai_generated'])->toBeTrue();
    expect($state['items'])->not->toBeEmpty();
    $line = collect($state['items'])->firstWhere('product_id', $product->id);
    expect($line)->not->toBeNull();
    expect((float) $line['quantity'])->toBeGreaterThan(0);
    expect($line['ai_reason'])->not->toBeNull();
});

it('persists ai_generated and per-line ai_recommended_quantity/ai_reason through to the saved PO', function (): void {
    $user = poUser();
    $branch = testBranch();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $supplier = poSupplier();
    $product = poProduct();

    Livewire::test(CreatePurchaseOrder::class)
        ->fillForm([
            'supplier_id' => $supplier->id,
            'branch_id' => $branch->id,
            'ai_generated' => true,
            'ai_summary' => ['mode' => OrderRecommendationEngine::MODE_AI, 'generated_at' => now()->toIso8601String()],
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 12,
                    'unit_cost' => 50,
                    'ai_recommended_quantity' => 12,
                    'ai_reason' => ['signal' => 'below_reorder_level', 'reasons' => ['Below reorder level (10).'], 'metrics' => []],
                ],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $po = PurchaseOrder::where('supplier_id', $supplier->id)->firstOrFail();
    expect($po->ai_generated)->toBeTrue();
    expect($po->ai_summary['mode'])->toBe(OrderRecommendationEngine::MODE_AI);

    $item = $po->items()->firstOrFail();
    expect((float) $item->ai_recommended_quantity)->toBe(12.0);
    expect($item->ai_reason['signal'])->toBe('below_reorder_level');

    expect(AuditLogModel::where('action', 'purchase_order.ai_recommended')->where('subject_id', $po->id)->exists())->toBeTrue();
});

it('deep-links from the AI hub into a pre-filled create form', function (): void {
    $user = poUser();
    $branch = testBranch();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $supplier = poSupplier();
    $product = Product::create([
        'name' => 'Gold Chain', 'sku' => 'JWL-GEN-003',
        'main_category_id' => poProduct()->main_category_id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 200,
        'reorder_level' => 20,
    ]);
    poConfirmedGrnFor($supplier, $branch, $product);

    $url = CreatePurchaseOrder::getUrl().'?branch='.$branch->id.'&supplier='.$supplier->id.'&ai=1&mode=ai';

    $response = $this->get($url);
    $response->assertOk();
    $response->assertSee('pre-filled', escape: false);
});
