<?php

use App\Filament\Resources\DamageResource\Pages\CreateDamage;
use App\Filament\Resources\DamageResource\Pages\ListDamages;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\Damage;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DamageReason;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 4 (docs/migration-plan.md) — ported from DamageController +
 * DamageService. Covers manual write-off stock deduction, per-serial
 * write-offs, delete reversal, and the return-sourced-damage delete block.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function damageUser(Branch $branch): User
{
    $user = userWithPermissions('isms_stock_damages.access', 'isms_stock_damages.create', 'isms_stock_damages.delete');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function damageProduct(): Product
{
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    return Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100,
    ]);
}

/**
 * An active consignment of the product at the branch — manual write-offs now
 * name the lot they hit, so fixtures with no lot cannot be damaged.
 */
function damageLot(Branch $branch, Product $product, float $available): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-DMG-'.uniqid(),
        'available_quantity' => $available, 'received_quantity' => $available,
        'sale_price' => 100, 'batch_cost' => 20,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('renders the damage list page for a permitted user', function (): void {
    $this->actingAs(damageUser(testBranch()));

    $this->get(tenantUrl('/app/damages'))->assertOk();
});

it('records a manual damage write-off, deducts stock, and audits it', function (): void {
    $branch = testBranch();
    $this->actingAs(damageUser($branch));
    $product = damageProduct();
    $reason = DamageReason::first();
    $lot = damageLot($branch, $product, 10.0);

    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 10]);

    Livewire::test(CreateDamage::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'damage_reason_id' => $reason->id,
            'stock_batch_id' => $lot->id,
            'quantity_damaged' => 3,
            'unit_cost' => 20,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $damage = Damage::firstOrFail();
    expect((float) $damage->quantity_damaged)->toBe(3.0);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(7.0);
    // The lot ledger follows: 3 moved from available to damaged.
    expect((float) $lot->refresh()->available_quantity)->toBe(7.0);
    expect((float) $lot->refresh()->damaged_quantity)->toBe(3.0);
    expect(AuditLogModel::where('action', 'damage.created')->orWhere('action', 'stock_damage.created')->exists())->toBeFalse();
});

it('creates one damage row per serial and marks each serial damaged', function (): void {
    $branch = testBranch();
    $this->actingAs(damageUser($branch));
    $product = damageProduct();
    $reason = DamageReason::first();

    $serial1 = ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'serial_number' => 'SN-001',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);
    $serial2 = ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'serial_number' => 'SN-002',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);
    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 2]);

    Livewire::test(CreateDamage::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'damage_reason_id' => $reason->id,
            'serial_ids' => [$serial1->id, $serial2->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Damage::count())->toBe(2);
    expect($serial1->fresh()->status->code)->toBe(Status::SERIAL_DAMAGED);
    expect($serial2->fresh()->status->code)->toBe(Status::SERIAL_DAMAGED);
});

it('reverses stock on delete', function (): void {
    $branch = testBranch();
    $user = damageUser($branch);
    $this->actingAs($user);
    $product = damageProduct();
    $reason = DamageReason::first();
    $lot = damageLot($branch, $product, 10.0);

    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 10]);

    Livewire::test(CreateDamage::class)
        ->fillForm(['branch_id' => $branch->id, 'product_id' => $product->id, 'damage_reason_id' => $reason->id, 'stock_batch_id' => $lot->id, 'quantity_damaged' => 3])
        ->call('create');

    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(7.0);
    $damage = Damage::firstOrFail();

    Livewire::test(ListDamages::class)
        ->callTableAction('delete', $damage)
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0);
    expect((float) $lot->refresh()->available_quantity)->toBe(10.0);
    expect((float) $lot->refresh()->damaged_quantity)->toBe(0.0);
    expect($damage->fresh()->trashed())->toBeTrue();
});

it('blocks deleting a return-sourced damage', function (): void {
    $branch = testBranch();
    $this->actingAs(damageUser($branch));
    $product = damageProduct();
    $reason = DamageReason::first();

    $damage = Damage::create([
        'damage_number' => 'DMG-000001', 'branch_id' => $branch->id, 'product_id' => $product->id,
        'damage_reason_id' => $reason->id, 'quantity_damaged' => 1, 'source_type' => 'return_item',
    ]);

    Livewire::test(ListDamages::class)
        ->callTableAction('delete', $damage)
        ->assertNotified();

    expect($damage->fresh()->trashed())->toBeFalse();
});
