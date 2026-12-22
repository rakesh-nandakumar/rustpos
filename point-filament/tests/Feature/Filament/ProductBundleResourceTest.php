<?php

use App\Filament\Resources\ProductBundleResource\Pages\CreateProductBundle;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\User;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 2 (docs/migration-plan.md) — ported from ProductBundleController.
 * Covers permission gating, auto-generated SKU, item sync, the
 * ends_at >= starts_at rule, and audit logging.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function bundleUser(): User
{
    return userWithPermissions('isms_bundles.access', 'isms_bundles.create');
}

/**
 * A sellable consignment of the component at the branch — the bundle form's
 * live pricing reads the component's FEFO-front lot price (never the product
 * row), so fixtures with no lot price at 0.
 */
function bundleLot(Branch $branch, Product $product, float $salePrice): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BDL-TEST-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $salePrice,
        'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function bundleUserAt(Branch $branch): User
{
    $user = bundleUser();
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

it('blocks the bundle list without isms_bundles.access', function (): void {
    $user = userWithPermissions('dashboard.access');

    $this->actingAs($user)
        ->get(tenantUrl('/app/product-bundles'))
        ->assertForbidden();
});

it('renders the bundle list page for a permitted user', function (): void {
    $this->actingAs(bundleUser());

    $this->get(tenantUrl('/app/product-bundles'))->assertOk();
});

it('auto-generates an SKU on create when left blank and audits it', function (): void {
    $this->actingAs(bundleUser());

    $product = Product::create(['name' => 'Component A', 'sku' => 'CMPA-001', 'sale_price' => 100, 'is_active' => true]);

    Livewire::test(CreateProductBundle::class)
        ->fillForm([
            'name' => 'Starter Pack',
            'sale_price' => 250,
            'is_active' => true,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $bundle = ProductBundle::where('name', 'Starter Pack')->firstOrFail();
    expect($bundle->sku)->toStartWith('BDL-');
    expect($bundle->items()->count())->toBe(1);
    expect(AuditLogModel::where('action', 'product_bundle.created')->where('subject_id', $bundle->id)->exists())->toBeTrue();
});

it('rejects an end date before the start date', function (): void {
    $this->actingAs(bundleUser());

    $product = Product::create(['name' => 'Component B', 'sku' => 'CMPB-001', 'sale_price' => 100, 'is_active' => true]);

    Livewire::test(CreateProductBundle::class)
        ->fillForm([
            'name' => 'Seasonal Pack',
            'sale_price' => 250,
            'is_active' => true,
            'starts_at' => '2025-06-01',
            'ends_at' => '2025-05-01',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['ends_at']);
});

it('shows live pricing per item and a dynamically updated normal total rate', function (): void {
    $branch = testBranch();
    $this->actingAs(bundleUserAt($branch));

    $a = Product::create(['name' => 'Component A', 'sku' => 'CMPA-002', 'sale_price' => 100, 'is_active' => true]);
    $b = Product::create(['name' => 'Component B', 'sku' => 'CMPB-002', 'sale_price' => 300, 'is_active' => true]);
    // The component price comes from the sellable lot, not the product row.
    bundleLot($branch, $a, 100.0);
    bundleLot($branch, $b, 300.0);

    $instance = Livewire::test(CreateProductBundle::class)
        ->fillForm([
            'name' => 'Live Pricing Pack',
            'sale_price' => 400,
            'is_active' => true,
            'items' => [
                ['product_id' => $a->id, 'quantity' => 2],
                ['product_id' => $b->id, 'quantity' => 1],
            ],
        ])
        ->instance();

    // Row 1: product A at Rs. 100 × 2 → subtotal Rs. 200.
    expect($instance->getSchemaComponent('form.items.0.unit_price')->getState())->toBe(100.0);
    expect($instance->getSchemaComponent('form.items.0.subtotal')->getState())->toBe(200.0);
    // Row 2: product B at Rs. 300 × 1 → subtotal Rs. 300.
    expect($instance->getSchemaComponent('form.items.1.unit_price')->getState())->toBe(300.0);
    expect($instance->getSchemaComponent('form.items.1.subtotal')->getState())->toBe(300.0);
    // Normal Total Rate = 200 + 300.
    expect($instance->getSchemaComponent('form.normal_total')->getState())->toBe(500.0);
});
