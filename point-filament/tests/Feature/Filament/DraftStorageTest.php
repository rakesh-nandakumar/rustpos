<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\GrnResource\Pages\ListGrns;
use App\Filament\Resources\PurchaseOrderResource;
use App\Filament\Resources\SalesOrderResource\Pages\CreateSalesOrder;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\Grn;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PurchaseOrderService;
use App\Support\DraftKey;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Unsaved-work drafts kept in the browser (window.VellixDraft — see
 * resources/views/filament/partials/draft-storage-script.blade.php). The
 * storage and restore logic is client-side JS; what the server owns, and what
 * is pinned here, is: the key each surface is handed (whose draft is whose),
 * the script and mount point actually reaching the page, that restoring a GRN
 * draft through Livewire leaves the restored state intact, and the hand-off
 * that deletes a GRN's draft once the GRN is saved.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function draftUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...$permissions);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

const DRAFT_GRN_PERMISSIONS = [
    'isms_grn.access', 'isms_grn.view', 'isms_grn.create',
    'isms_suppliers.access', 'isms_purchase_orders.access',
];

it('gives every user, branch and surface a draft key of its own', function (): void {
    $branchA = testBranch(['name' => 'A']);
    $branchB = testBranch(['name' => 'B']);

    $this->actingAs(draftUser($branchA, 'pos.access'));
    $mine = DraftKey::for('pos.cart', $branchA->id);

    expect(DraftKey::for('pos.cart', $branchA->id))->toBe($mine, 'stable across calls')
        ->and(DraftKey::for('pos.cart', $branchB->id))->not->toBe($mine, 'a branch never sees another branch\'s cart')
        ->and(DraftKey::for('sales-order.cart', $branchA->id))->not->toBe($mine, 'a surface never sees another surface\'s draft')
        ->and(DraftKey::for('grn.create'))->not->toBe($mine);

    // A shared till PC: the next login must not be handed this cashier's cart.
    $this->actingAs(draftUser($branchA, 'pos.access'));

    expect(DraftKey::for('pos.cart', $branchA->id))->not->toBe($mine);
});

it('separates drafts by tenant, because path tenancy shares one browser origin', function (): void {
    $branch = testBranch();
    $this->actingAs(draftUser($branch, 'pos.access'));
    $first = DraftKey::for('grn.create');

    // Same user id and branch shape in a second workspace — only the tenant differs.
    $other = testTenant();
    app(CurrentContext::class)->setTenant($other);

    expect(DraftKey::for('grn.create'))->not->toBe($first);
});

it('hands the POS terminal a branch-scoped draft key, and none while no branch is chosen', function (): void {
    $first = testBranch(['name' => 'First']);
    $second = testBranch(['name' => 'Second']);
    $user = userWithPermissions('pos.access', 'pos.checkout');
    $user->warehouses()->attach([$first->id, $second->id]);
    $this->actingAs($user);

    // Two branches, none picked yet: the terminal is blocked, so nothing to keep.
    expect(Livewire::test(Pos::class)->viewData('draftKey'))->toBeNull();

    session([Pos::BRANCH_SESSION_KEY => $second->id]);

    expect(Livewire::test(Pos::class)->viewData('draftKey'))->toBe(DraftKey::for('pos.cart', $second->id));
});

it('hands the sales order desk a branch-scoped draft key, and none while no branch is chosen', function (): void {
    $first = testBranch(['name' => 'First']);
    $second = testBranch(['name' => 'Second']);
    $user = userWithPermissions('isms_sales_orders.access', 'isms_sales_orders.create');
    $user->warehouses()->attach([$first->id, $second->id]);
    $this->actingAs($user);

    expect(Livewire::test(CreateSalesOrder::class)->viewData('draftKey'))->toBeNull();

    session([CreateSalesOrder::BRANCH_SESSION_KEY => $first->id]);

    expect(Livewire::test(CreateSalesOrder::class)->viewData('draftKey'))->toBe(DraftKey::for('sales-order.cart', $first->id));
});

it('ships the draft script on tenant pages and mounts the keeper on the GRN form', function (): void {
    $branch = testBranch();
    $this->actingAs(draftUser($branch, ...DRAFT_GRN_PERMISSIONS));

    // A real request: panel render hooks only exist once the panel has booted,
    // which Livewire::test() never does.
    $this->get(CreateGrn::getUrl())
        ->assertOk()
        ->assertSee('window.VellixDraft', false)
        ->assertSee('window.vellixFormDraft', false)
        ->assertSee('x-data="vellixFormDraft(', false)
        ->assertSee(DraftKey::for('grn.create'), false);
});

it('restores a GRN draft over the form without any field hook clobbering it', function (): void {
    $branch = testBranch();
    $this->actingAs(draftUser($branch, ...DRAFT_GRN_PERMISSIONS));

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100, 'is_batch_tracked' => true,
    ]);
    $supplier = Supplier::create(['name' => 'Acme Gems', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);

    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50]],
    );
    app(PurchaseOrderService::class)->confirm($po, 1);
    app(PurchaseOrderService::class)->send($po);

    // What the browser hands back: the WHOLE form state, set in one go — the
    // supplier's hook nulls the PO and the PO's hook replaces every item with
    // the PO's own lines, so either firing would visibly lose this draft. The
    // rows are keyed by uuid exactly as Filament's repeater keys them.
    $rowKey = (string) Str::uuid();

    $page = Livewire::test(CreateGrn::class)
        ->set('data', [
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $po->id,
            'reference' => 'DN-4471',
            'note' => 'Restored from the browser',
            'items' => [
                $rowKey => ['product_id' => $product->id, 'quantity' => 8, 'unit_cost' => 55, 'sale_price' => 100],
            ],
        ])
        ->assertFormSet([
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $po->id,
            'reference' => 'DN-4471',
        ]);

    // The quantity is the draft's 8, not the purchase order's 10.
    expect(collect($page->get('data.items'))->pluck('quantity')->map(fn ($q) => (float) $q)->all())->toBe([8.0]);

    // And it is a real, saveable form: created through the normal path…
    $page->call('create')->assertHasNoFormErrors();

    $grn = Grn::firstOrFail();
    expect((float) $grn->items()->firstOrFail()->quantity)->toBe(8.0)
        ->and($grn->reference)->toBe('DN-4471');

    // …which leaves a note for the next page to delete the draft.
    expect(session('vellix_draft_clear'))->toContain(DraftKey::for('grn.create'));
});

it('does not ask for the draft to be cleared when the GRN fails to save', function (): void {
    $branch = testBranch();
    $this->actingAs(draftUser($branch, ...DRAFT_GRN_PERMISSIONS));

    // No items: validation refuses, nothing is created — the draft is all the
    // user has left, so it must survive.
    Livewire::test(CreateGrn::class)
        ->set('data.branch_id', $branch->id)
        ->call('create')
        ->assertHasFormErrors();

    expect(Grn::count())->toBe(0)
        ->and(session('vellix_draft_clear'))->toBeNull();
});

it('tells the next rendered page to delete a saved form\'s draft — once', function (): void {
    $branch = testBranch();
    $this->actingAs(draftUser($branch, ...DRAFT_GRN_PERMISSIONS));
    $key = DraftKey::for('grn.create');

    // Queued twice (a double submit) — emitted once.
    DraftKey::clearOnNextPage($key);
    DraftKey::clearOnNextPage($key);

    $this->get(ListGrns::getUrl())
        ->assertOk()
        ->assertSee("window.VellixDraft.clear('{$key}')", false);

    // Consumed by that page: the following one does not re-issue it.
    $this->get(ListGrns::getUrl())
        ->assertOk()
        ->assertDontSee("window.VellixDraft.clear('{$key}')", false);

    expect(DraftKey::pullCleared())->toBe([]);
});

it('keeps a draft on the purchase order form, and does not restore over an AI hand-off', function (): void {
    $branch = testBranch();
    $this->actingAs(draftUser($branch, 'isms_purchase_orders.access', 'isms_purchase_orders.view', 'isms_purchase_orders.create', 'isms_suppliers.access'));
    $key = DraftKey::for('purchase-order.create');

    $this->get(PurchaseOrderResource::getUrl('create'))
        ->assertOk()
        ->assertSee('x-data="vellixFormDraft(', false)
        ->assertSee($key, false)
        ->assertSee('skipRestore: false', false);

    // Opened pre-filled by the AI Recommendations link: never restore over it.
    $this->get(PurchaseOrderResource::getUrl('create').'?ai=1')
        ->assertOk()
        ->assertSee('skipRestore: true', false);
});
