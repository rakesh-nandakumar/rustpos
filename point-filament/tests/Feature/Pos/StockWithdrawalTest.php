<?php

use App\Filament\Resources\StockWithdrawalResource;
use App\Filament\Resources\StockWithdrawalResource\Pages\CreateStockWithdrawal;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Inventory\StockWithdrawal;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\MenuItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use App\Services\StockWithdrawalService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function withdrawalStock(): array
{
    $branch = testBranch();
    $category = MainCategory::create(['name' => 'Withdrawal test', 'sort_code' => 'WDT', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Test stock item', 'sku' => 'WD-001', 'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::firstOrFail()->id, 'sale_price' => 200,
    ]);
    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'WD-LOT-001', 'available_quantity' => 10,
        'received_quantity' => 10, 'sale_price' => 200,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 10]);

    return [$branch, $product, $lot];
}

it('deducts stock and records a separate withdrawal without a sale', function (): void {
    [$branch, $product, $lot] = withdrawalStock();
    $manager = userWithPermissions('pos.access', 'pos.stock_withdrawal', 'pos_stock_withdrawals.access');
    $manager->warehouses()->attach($branch->id);
    $this->actingAs($manager);
    app(CurrentContext::class)->setBranch($branch->id);

    Livewire::test(CreateStockWithdrawal::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'recipient_user_id' => $manager->id,
            'reason' => 'personal_use',
            'items' => [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 5]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $withdrawal = StockWithdrawal::with('items')->firstOrFail();
    expect($withdrawal->recipient_name)->toBe($manager->name)
        ->and($withdrawal->created_by)->toBe($manager->id)
        ->and($withdrawal->performed_by_name)->toBe($manager->name)
        ->and((float) $withdrawal->items->first()->quantity)->toBe(5.0)
        ->and((float) $lot->refresh()->available_quantity)->toBe(5.0)
        ->and((float) BranchStock::quantityFor($branch->id, $product->id))->toBe(5.0)
        ->and(MovementType::findByCode(MovementType::STOCK_WITHDRAWAL))->not->toBeNull()
        ->and(Invoice::count())->toBe(0);

    $this->get(tenantUrl('/app/stock-withdrawals'))->assertOk()->assertSee('Test stock item');
});

it('shows a separate withdrawal history menu and lets a full administrator use it', function (): void {
    $this->artisan('menu:sync')->assertSuccessful();

    $menu = MenuItem::where('module_key', 'pos_stock_withdrawals')->firstOrFail();
    $adminRole = Role::where('name', 'Full Administrator')->firstOrFail();
    $admin = fullAdmin();
    $this->actingAs($admin);

    expect($menu->name)->toBe('Stock Withdrawals')
        ->and($menu->route_name)->toBe('filament.app.resources.stock-withdrawals.index')
        // Everything but the opt-in permissions (TillCash::OPT_IN).
        ->and($adminRole->permissions()->count())->toBe(Permission::whereNotIn('name', \App\Support\TillCash::OPT_IN)->count())
        ->and($admin->hasPermissionTo('pos.stock_withdrawal'))->toBeTrue()
        ->and($admin->hasPermissionTo('pos_stock_withdrawals.access'))->toBeTrue();

    $this->get(tenantUrl('/app/stock-withdrawals'))->assertOk()
        ->assertSee('New Stock Withdrawal');
});

it('allows history access without granting the ability to create a withdrawal', function (): void {
    $viewer = userWithPermissions('pos_stock_withdrawals.access');
    $this->actingAs($viewer);

    expect(StockWithdrawalResource::canViewAny())->toBeTrue()
        ->and(StockWithdrawalResource::canCreate())->toBeFalse();

    $this->get(tenantUrl('/app/stock-withdrawals'))->assertOk();
    $this->get(tenantUrl('/app/stock-withdrawals/create'))->assertForbidden();
});

it('backfills existing POS tenant entitlements and custom withdrawal roles', function (): void {
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::where('name', 'pos.access')->pluck('id'));
    $tenant->flushEntitlementCache();

    $admin = fullAdmin();
    $manager = userWithPermissions('pos.stock_withdrawal');
    expect($admin->hasPermissionTo('pos.stock_withdrawal'))->toBeFalse()
        ->and($admin->hasPermissionTo('pos_stock_withdrawals.access'))->toBeFalse();

    $migration = require database_path('migrations/2026_10_11_000004_grant_stock_withdrawal_permissions.php');
    $migration->up();

    expect($admin->hasPermissionTo('pos.stock_withdrawal'))->toBeTrue()
        ->and($admin->hasPermissionTo('pos_stock_withdrawals.access'))->toBeTrue()
        ->and($manager->hasPermissionTo('pos_stock_withdrawals.access'))->toBeTrue();
});

it('rejects an overdrawn lot and rolls back the whole withdrawal', function (): void {
    [$branch, $product, $lot] = withdrawalStock();
    $manager = userWithPermissions('pos.stock_withdrawal');
    $manager->warehouses()->attach($branch->id);
    $this->actingAs($manager);

    expect(fn () => app(StockWithdrawalService::class)->create(
        $branch->id, $manager->id, 'staff_use',
        [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 11]],
    ))->toThrow(ValidationException::class);

    expect(StockWithdrawal::count())->toBe(0)
        ->and((float) $lot->refresh()->available_quantity)->toBe(10.0);
});

it('requires the dedicated permission to perform a withdrawal', function (): void {
    [$branch, $product, $lot] = withdrawalStock();
    $cashier = userWithPermissions('pos.access', 'pos.checkout');
    $cashier->warehouses()->attach($branch->id);
    $this->actingAs($cashier);

    $this->get(tenantUrl('/app/stock-withdrawals'))->assertForbidden();
    expect(fn () => app(StockWithdrawalService::class)->create(
        $branch->id, $cashier->id, 'staff_use',
        [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 1]],
    ))->toThrow(HttpException::class);

    expect(StockWithdrawal::count())->toBe(0);
});

it('requires an available matching serial and records its exit from stock', function (): void {
    [$branch, $product, $lot] = withdrawalStock();
    $manager = userWithPermissions('pos.stock_withdrawal');
    $manager->warehouses()->attach($branch->id);
    $this->actingAs($manager);
    $product->update(['is_batch_tracked' => true, 'is_serial_tracked' => true]);
    expect($product->refresh()->is_serial_tracked)->toBeTrue();
    $serial = ProductSerial::create([
        'product_id' => $product->id, 'stock_batch_id' => $lot->id, 'branch_id' => $branch->id,
        'serial_number' => 'WD-SERIAL-001',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    $withdrawal = app(StockWithdrawalService::class)->create(
        $branch->id, $manager->id, 'donation',
        [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'product_serial_id' => $serial->id, 'quantity' => 1]],
    );

    expect($withdrawal->items->first()->product_serial_id)->toBe($serial->id)
        ->and($withdrawal->items->first()->serial?->serial_number)->toBe('WD-SERIAL-001')
        ->and($serial->refresh()->status->code)->toBe(Status::SERIAL_WRITTEN_OFF)
        ->and((float) $lot->refresh()->available_quantity)->toBe(9.0)
        ->and((float) BranchStock::quantityFor($branch->id, $product->id))->toBe(9.0);
});
