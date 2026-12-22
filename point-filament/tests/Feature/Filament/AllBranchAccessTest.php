<?php

use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Central\Resources\TenantResource\RelationManagers\UsersRelationManager;
use App\Filament\Resources\DamageResource;
use App\Filament\Resources\GrnResource;
use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ProductBundleResource;
use App\Filament\Resources\ProductBundleResource\Pages\CreateProductBundle;
use App\Filament\Resources\ProductBundleResource\Pages\EditProductBundle;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\PurchaseOrderResource;
use App\Filament\Resources\ReturnGrnResource;
use App\Filament\Resources\ReturnGrnResource\Pages\CreateReturnGrn;
use App\Filament\Resources\ReturnResource;
use App\Filament\Resources\ReturnResource\Pages\CreateReturn;
use App\Filament\Resources\StockAdjustmentResource;
use App\Filament\Resources\StockTransferResource;
use App\Filament\Resources\StockTransferResource\Pages\CreateStockTransfer;
use App\Filament\Resources\TillResource;
use App\Filament\Resources\TillResource\Pages\EditTill;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\VoucherResource;
use App\Filament\Resources\VoucherResource\Pages\CreateVoucher;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Central\CentralAdmin;
use App\Models\Inventory\Grn;
use App\Models\Inventory\StockTransfer;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Lookups\VoucherType;
use App\Models\Role;
use App\Models\Sales\Till;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The explicit "All-Branch Access" grant (is_all_branches on users/roles) —
 * independent of isFullAdmin() — and its two enforcement choke points,
 * CurrentContext::accessibleBranchIds() and BranchScope. Also covers the two
 * bespoke scopes for models a single branch_id column can't describe
 * (StockTransfer's from/to, ProductBundle/Voucher's nullable "applies to
 * every branch") and the migration that makes today's accidental
 * "empty access list = unrestricted" fallback an explicit grant before that
 * fallback is removed from CurrentContext.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('grants unrestricted branch access via the explicit flag, with zero explicit rows', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);

    $user = User::factory()->create(['is_all_branches' => true]);
    $this->actingAs($user);

    expect(app(CurrentContext::class)->accessibleBranchIds())->toBeNull();

    $ids = app(CurrentContext::class)->branches()->pluck('id')->all();
    expect($ids)->toContain($branchA->id, $branchB->id);
});

it('treats an empty access list as zero branches, not unrestricted', function (): void {
    testBranch(['name' => 'Branch A']);
    $user = User::factory()->create(['is_all_branches' => false]);
    $this->actingAs($user);

    $accessible = app(CurrentContext::class)->accessibleBranchIds();

    expect($accessible)->not->toBeNull();
    expect($accessible)->toBeEmpty();
    expect(app(CurrentContext::class)->branches())->toHaveCount(0);
});

it('grants all-branch access through an active role, and revokes it when the role is deactivated', function (): void {
    $branch = testBranch();
    $role = Role::create(['name' => 'Regional Manager', 'is_active' => true, 'is_system' => false, 'is_full_admin' => false, 'is_all_branches' => true]);

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);
    $user->flushPermissionCache();

    expect($user->hasAllBranchAccess())->toBeTrue();

    $role->update(['is_active' => false]);
    $user->flushPermissionCache();

    expect($user->hasAllBranchAccess())->toBeFalse();
});

it('blocks a non-privileged actor from granting All-Branch Access to another user', function (): void {
    $actor = userWithPermissions('user_management_users.access', 'user_management_users.edit');
    $this->actingAs($actor);

    $target = User::factory()->create();

    Livewire::test(EditUser::class, ['record' => $target->getKey()])
        ->fillForm(['is_all_branches' => true])
        ->call('save')
        ->assertHasFormErrors(['is_all_branches']);

    expect($target->refresh()->is_all_branches)->toBeFalse();
});

it('lets an actor who already has All-Branch Access grant it to someone else', function (): void {
    $actor = userWithPermissions('user_management_users.access', 'user_management_users.edit');
    $actor->update(['is_all_branches' => true]);
    $this->actingAs($actor);

    $target = User::factory()->create();

    Livewire::test(EditUser::class, ['record' => $target->getKey()])
        ->fillForm(['is_all_branches' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($target->refresh()->is_all_branches)->toBeTrue();
});

it('lets a full admin grant All-Branch Access even without holding the flag themselves', function (): void {
    $this->actingAs(fullAdmin());

    $target = User::factory()->create();

    Livewire::test(EditUser::class, ['record' => $target->getKey()])
        ->fillForm(['is_all_branches' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($target->refresh()->is_all_branches)->toBeTrue();
});

it('lets Master Control grant All-Branch Access unconditionally, matching its no-RBAC trust model', function (): void {
    $centralAdminForThisTest = CentralAdmin::create([
        'name' => 'Landlord',
        'email' => 'landlord-'.uniqid().'@vellix.test',
        'password' => bcrypt('password'),
    ]);

    $context = app(CurrentContext::class);
    $tenant = $context->tenant();
    $context->forgetTenant();
    $context->markCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $this->actingAs($centralAdminForThisTest, 'central');

    $user = $context->runForTenant($tenant, fn () => User::factory()->create());

    Livewire::test(UsersRelationManager::class, ['ownerRecord' => $tenant, 'pageClass' => EditTenant::class])
        ->callTableAction('edit', $user, data: [
            'name' => $user->name,
            'email' => $user->email,
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [],
            'permissions' => [],
            'is_all_branches' => true,
            'warehouses' => [],
            'tills' => [],
        ])
        ->assertHasNoTableActionErrors();

    expect($user->refresh()->is_all_branches)->toBeTrue();
});

it('blocks assigning a role that carries All-Branch Access to a non-privileged actor\'s target', function (): void {
    $actor = userWithPermissions('user_management_users.access', 'user_management_users.edit');
    $this->actingAs($actor);

    $allBranchRole = Role::create(['name' => 'Regional', 'is_active' => true, 'is_system' => false, 'is_all_branches' => true]);
    $target = User::factory()->create();

    Livewire::test(EditUser::class, ['record' => $target->getKey()])
        ->fillForm(['role_ids' => [$allBranchRole->id]])
        ->call('save')
        ->assertHasFormErrors(['role_ids']);

    expect($target->refresh()->roles()->pluck('roles.id')->all())->not->toContain($allBranchRole->id);
});

it('shows a StockTransfer if the user can access either its from or to branch', function (): void {
    $accessible = testBranch(['name' => 'Mine']);
    $otherA = Branch::create(['name' => 'Other A', 'is_active' => true]);
    $otherB = Branch::create(['name' => 'Other B', 'is_active' => true]);

    $inbound = StockTransfer::create(['from_branch_id' => $otherA->id, 'to_branch_id' => $accessible->id, 'quantity' => 1]);
    $outbound = StockTransfer::create(['from_branch_id' => $accessible->id, 'to_branch_id' => $otherB->id, 'quantity' => 1]);
    $unrelated = StockTransfer::create(['from_branch_id' => $otherA->id, 'to_branch_id' => $otherB->id, 'quantity' => 1]);

    $user = userWithPermissions('isms_stock_transfer.access');
    $user->warehouses()->attach($accessible->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($accessible->id);

    $ids = StockTransfer::query()->pluck('id')->all();

    expect($ids)->toContain($inbound->id, $outbound->id);
    expect($ids)->not->toContain($unrelated->id);
});

it('always shows global (NULL branch) ProductBundle and Voucher rows, restricting branch-specific ones', function (): void {
    $accessible = testBranch(['name' => 'Mine']);
    $other = Branch::create(['name' => 'Other', 'is_active' => true]);

    $global = ProductBundle::create(['name' => 'Global Pack', 'sku' => 'BDL-'.uniqid(), 'sale_price' => 10, 'is_active' => true]);
    $mine = ProductBundle::create(['name' => 'Mine Pack', 'sku' => 'BDL-'.uniqid(), 'sale_price' => 10, 'is_active' => true, 'branch_id' => $accessible->id]);
    $theirs = ProductBundle::create(['name' => 'Their Pack', 'sku' => 'BDL-'.uniqid(), 'sale_price' => 10, 'is_active' => true, 'branch_id' => $other->id]);

    $voucherType = VoucherType::first();
    $activeStatusId = Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE);
    $globalVoucher = Voucher::create(['code' => 'GLOBAL1', 'name' => 'Global', 'voucher_type_id' => $voucherType->id, 'discount_value' => 1, 'status_id' => $activeStatusId]);
    $mineVoucher = Voucher::create(['code' => 'MINE1', 'name' => 'Mine', 'voucher_type_id' => $voucherType->id, 'discount_value' => 1, 'status_id' => $activeStatusId, 'branch_id' => $accessible->id]);
    $theirVoucher = Voucher::create(['code' => 'THEIRS1', 'name' => 'Theirs', 'voucher_type_id' => $voucherType->id, 'discount_value' => 1, 'status_id' => $activeStatusId, 'branch_id' => $other->id]);

    $user = userWithPermissions('isms_bundles.access', 'isms_vouchers.access');
    $user->warehouses()->attach($accessible->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($accessible->id);

    $bundleIds = ProductBundle::query()->pluck('id')->all();
    expect($bundleIds)->toContain($global->id, $mine->id);
    expect($bundleIds)->not->toContain($theirs->id);

    $voucherIds = Voucher::query()->pluck('id')->all();
    expect($voucherIds)->toContain($globalVoucher->id, $mineVoucher->id);
    expect($voucherIds)->not->toContain($theirVoucher->id);
});

it('reflects only the accessible branches\' stock in the "All branches" aggregate total', function (): void {
    $accessible = testBranch(['name' => 'Mine']);
    $other = Branch::create(['name' => 'Other', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Widget', 'sku' => 'WID-'.uniqid(), 'sale_price' => 10,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);
    BranchStock::create(['branch_id' => $accessible->id, 'product_id' => $product->id, 'quantity' => 5]);
    BranchStock::create(['branch_id' => $other->id, 'product_id' => $product->id, 'quantity' => 100]);

    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($accessible->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setAllBranches();

    $stock = Product::query()->withStockFor(null)->findOrFail($product->id)->stock;

    expect((float) $stock)->toBe(5.0);
});

it('backfill migration makes full-admin status and the empty-access-list fallback explicit', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);

    $fullAdminRole = Role::create(['name' => 'Backfill Full Admin', 'is_active' => true, 'is_system' => false, 'is_full_admin' => true]);
    $fullAdminUser = User::factory()->create(['is_all_branches' => false]);
    $fullAdminUser->roles()->sync([$fullAdminRole->id]);

    $emptyAccessUser = User::factory()->create(['is_all_branches' => false]);

    $alreadyRestrictedUser = User::factory()->create(['is_all_branches' => false]);
    $alreadyRestrictedUser->warehouses()->sync([$branchA->id]);

    $migration = require database_path('migrations/2026_08_11_150002_backfill_branch_access_for_existing_users.php');
    $migration->up();

    expect($fullAdminUser->refresh()->is_all_branches)->toBeTrue();
    expect($fullAdminUser->warehouses()->count())->toBe(0);

    expect($emptyAccessUser->refresh()->is_all_branches)->toBeFalse();
    expect($emptyAccessUser->warehouses()->pluck('warehouses.id')->sort()->values()->all())->toBe([$branchA->id, $branchB->id]);

    expect($alreadyRestrictedUser->refresh()->is_all_branches)->toBeFalse();
    expect($alreadyRestrictedUser->warehouses()->pluck('warehouses.id')->all())->toBe([$branchA->id]);
});

it('never offers an inaccessible branch in any create page branch dropdown, and keeps StockTransfer destinations unrestricted', function (): void {
    $accessible = testBranch(['name' => 'Mine']);
    $other = Branch::create(['name' => 'Other', 'is_active' => true]);

    $user = userWithPermissions(
        'isms_grn.access', 'isms_grn.create', 'isms_grn.confirm',
        'isms_products.access', 'isms_products.create',
        'isms_return_grn.access', 'isms_return_grn.create',
        'isms_returns.access', 'isms_returns.create',
        'isms_vouchers.access', 'isms_vouchers.create',
        'isms_bundles.access', 'isms_bundles.create',
        'pos.access',
        'isms_stock_transfer.access', 'isms_stock_transfer.create',
    );
    $user->warehouses()->attach($accessible->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($accessible->id);

    $branchDropdowns = [
        CreateGrn::class => 'branch_id',
        CreateReturnGrn::class => 'branch_id',
        CreateReturn::class => 'branch_id',
        CreateVoucher::class => 'branch_id',
        CreateProductBundle::class => 'branch_id',
        CreateProduct::class => 'opening_stock.branch_id',
    ];

    foreach ($branchDropdowns as $page => $field) {
        $state = match ($page) {
            CreateProduct::class => ['add_opening_stock' => true, 'opening_stock' => ['branch_id' => $accessible->id]],
            CreateReturn::class => ['return_basis' => ReturnResource::BASIS_CUSTOMER, 'branch_id' => $accessible->id],
            default => ['branch_id' => $accessible->id],
        };

        $dropdown = Livewire::test($page)
            ->fillForm($state)
            ->instance()
            ->form
            ->getComponentByStatePath($field);

        expect($dropdown)->not->toBeNull("{$page} must expose its branch dropdown");
        $options = $dropdown->getOptions();

        expect(array_key_exists($accessible->id, $options))->toBeTrue("{$page} must offer the accessible branch");
        expect(array_key_exists($other->id, $options))->toBeFalse("{$page} must not offer an inaccessible branch");
    }

    $transfer = Livewire::test(CreateStockTransfer::class)
        ->fillForm(['from_branch_id' => $accessible->id, 'to_branch_id' => $accessible->id])
        ->instance();

    expect(array_key_exists($accessible->id, $transfer->form->getComponentByStatePath('from_branch_id')->getOptions()))->toBeTrue();
    expect(array_key_exists($other->id, $transfer->form->getComponentByStatePath('from_branch_id')->getOptions()))->toBeFalse();
    // Destinations are deliberately unrestricted: stock may be sent to any branch.
    expect(array_key_exists($other->id, $transfer->form->getComponentByStatePath('to_branch_id')->getOptions()))->toBeTrue();
});

it('enforces branch access server-side on every resource that writes a branch_id', function (): void {
    $accessible = testBranch(['name' => 'Mine']);
    $other = Branch::create(['name' => 'Other', 'is_active' => true]);

    $user = userWithPermissions(
        'isms_grn.access',
        'isms_return_grn.access',
        'isms_returns.access',
        'isms_vouchers.access',
        'isms_bundles.access',
        'pos.access',
        'isms_stock_transfer.access',
        'isms_damage.access',
        'isms_invoices.access',
        'isms_purchase_orders.access',
        'isms_stock_adjustments.access',
    );
    $user->warehouses()->attach($accessible->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($accessible->id);

    foreach ([
        GrnResource::class,
        ReturnGrnResource::class,
        ReturnResource::class,
        VoucherResource::class,
        ProductBundleResource::class,
        TillResource::class,
        DamageResource::class,
        InvoiceResource::class,
        PurchaseOrderResource::class,
        StockAdjustmentResource::class,
    ] as $resource) {
        $resource::assertBranchAccessible($accessible->id);

        expect(fn () => $resource::assertBranchAccessible($other->id))
            ->toThrow(fn (HttpException $e) => $e->getStatusCode() === 403);
    }

    StockTransferResource::assertSourceBranchAccessible($accessible->id);

    expect(fn () => StockTransferResource::assertSourceBranchAccessible($other->id))
        ->toThrow(fn (HttpException $e) => $e->getStatusCode() === 403);
});

it('rejects creating a GRN against an inaccessible branch', function (): void {
    $accessible = testBranch(['name' => 'Mine']);
    $other = Branch::create(['name' => 'Other', 'is_active' => true]);

    $user = userWithPermissions('isms_grn.access', 'isms_grn.create');
    $user->warehouses()->attach($accessible->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($accessible->id);

    $product = Product::create([
        'name' => 'Widget', 'sku' => 'WID-'.uniqid(), 'sale_price' => 10,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);

    Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $other->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 50, 'sale_price' => 75]],
        ])
        ->call('create')
        ->assertHasFormErrors(['branch_id']);

    expect(Grn::count())->toBe(0);
});

it('rejects creating a till from the tenant panel (master-control only)', function (): void {
    $branch = testBranch(['name' => 'Mine']);

    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    // Tenant TillResource no longer exposes creation — master control owns it.
    expect(TillResource::canCreate())->toBeFalse();
    expect(TillResource::getPages())->not->toHaveKey('create');
});

it('rejects moving a till to an inaccessible branch on edit', function (): void {
    $accessible = testBranch(['name' => 'Mine']);
    $other = Branch::create(['name' => 'Other', 'is_active' => true]);

    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($accessible->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($accessible->id);

    $till = Till::create(['identifier' => 'T-MOVE', 'name' => 'Movable', 'branch_id' => $accessible->id, 'is_active' => true]);
    $user->tills()->attach($till->id);

    Livewire::test(EditTill::class, ['record' => $till->getKey()])
        ->fillForm(['branch_id' => $other->id])
        ->call('save')
        ->assertHasFormErrors(['branch_id']);

    expect($till->refresh()->branch_id)->toBe($accessible->id);
});

it('rejects moving a bundle to an inaccessible branch on edit', function (): void {
    $accessible = testBranch(['name' => 'Mine']);
    $other = Branch::create(['name' => 'Other', 'is_active' => true]);

    $user = userWithPermissions('isms_bundles.access', 'isms_bundles.edit');
    $user->warehouses()->attach($accessible->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($accessible->id);

    $bundle = ProductBundle::create(['name' => 'Mine Pack', 'sku' => 'BDL-'.uniqid(), 'sale_price' => 10, 'is_active' => true, 'branch_id' => $accessible->id]);

    Livewire::test(EditProductBundle::class, ['record' => $bundle->getKey()])
        ->fillForm(['branch_id' => $other->id])
        ->call('save')
        ->assertHasFormErrors(['branch_id']);

    expect($bundle->refresh()->branch_id)->toBe($accessible->id);
});

it('shows every branch-accessible till when the user has no explicit till rows (master-created tills are immediately visible)', function (): void {
    $branch = testBranch();
    $till = Till::create(['identifier' => 'T-EMPTY', 'name' => 'Lonely', 'branch_id' => $branch->id, 'is_active' => true]);

    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);

    expect(app(CurrentContext::class)->accessibleTillIds())->toBeEmpty();
    // Empty till access is now permissive — every branch-accessible till is visible so master tills appear immediately.
    expect(TillResource::getEloquentQuery()->pluck('id'))->toContain($till->id);
    expect(app(CurrentContext::class)->tillsForBranch($branch->id)->pluck('id'))->toContain($till->id);
});

it('restricts the till list to the user\'s accessible tills', function (): void {
    $branch = testBranch();
    $mine = Till::create(['identifier' => 'T-MINE', 'name' => 'Mine', 'branch_id' => $branch->id, 'is_active' => true]);
    $theirs = Till::create(['identifier' => 'T-THRS', 'name' => 'Theirs', 'branch_id' => $branch->id, 'is_active' => true]);

    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    $user->tills()->attach($mine->id);
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);

    $ids = TillResource::getEloquentQuery()->pluck('id');

    expect($ids)->toContain($mine->id);
    expect($ids)->not->toContain($theirs->id);
});
