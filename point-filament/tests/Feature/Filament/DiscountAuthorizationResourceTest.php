<?php

use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\DiscountAuthorizationResource;
use App\Filament\Resources\DiscountAuthorizationResource\Pages\ManageDiscountAuthorizations;
use App\Filament\Support\Perm;
use App\Models\AuditLog;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\MenuItem;
use App\Models\Permission;
use App\Models\Promotions\DiscountAuthorization;
use App\Models\Promotions\DiscountAuthorizationUse;
use App\Models\Sales\Invoice;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\DiscountAuthorizationService;
use App\Services\PriceSettings;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The Discount Authorization Codes screen, the settings the discount limits are
 * governed by, and the permissions that go with them. What a code does at the
 * till is Feature\Pos\DiscountLimitTest's.
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->branch = testBranch();
    // Entered costs are the default; everything here is calculated costs.
    setTenantSettings(['inventory_cost_price_mode' => 'calculated']);
});

/** Every permission on codes unless told otherwise, at the test's branch. */
function codesUser($test, string ...$actions): User
{
    $user = userWithPermissions(...array_map(
        fn (string $action): string => 'pos_discount_codes.'.$action,
        $actions ?: ['access', 'create', 'reveal', 'revoke'],
    ));
    $user->warehouses()->attach($test->branch->id);
    $test->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setBranch($test->branch->id);

    return $user;
}

/** @param  array<string, mixed>  $data */
function codesIssue($test, array $data = []): DiscountAuthorization
{
    return app(DiscountAuthorizationService::class)->generate(['branch_id' => $test->branch->id] + $data)->first();
}

function codesPlain(DiscountAuthorization $authorization): string
{
    return str_replace(' ', '', app(DiscountAuthorizationService::class)->issued(new Collection([$authorization]))[0]);
}

// ── Who may see and do what ────────────────────────────────────────────────

it('opens for whoever may see codes, and is in the menu only while tills ask for them', function (): void {
    $user = codesUser($this, 'access');
    $this->get(tenantUrl('/app/discount-authorizations'))->assertOk();
    // The sidebar is the app's own menu (MenuRenderer): it follows the same rule.
    \Illuminate\Support\Facades\URL::defaults(['workspace' => currentTestTenant()->slug]);
    $routes = function (array $items) use (&$routes): array {
        return collect($items)->flatMap(fn (array $item): array => [$item['route'], ...$routes($item['children'])])->filter()->values()->all();
    };
    $inSidebar = fn (): bool => in_array('filament.app.resources.discount-authorizations.index', $routes(\App\Services\MenuRenderer::forUser($user)), true);
    expect(DiscountAuthorizationResource::shouldRegisterNavigation())->toBeTrue()
        ->and($inSidebar())->toBeTrue();

    setTenantSettings(['pos_discount_limits_enabled' => false]);
    expect(DiscountAuthorizationResource::shouldRegisterNavigation())->toBeFalse()
        ->and($inSidebar())->toBeFalse();

    codesUser($this, 'create', 'reveal', 'revoke');
    expect(DiscountAuthorizationResource::canViewAny())->toBeFalse();
    $this->get(tenantUrl('/app/discount-authorizations'))->assertForbidden();
});

it('offers each action only to whoever holds it', function (): void {
    codesUser($this);
    $code = codesIssue($this);

    codesUser($this, 'access');
    Livewire::test(ManageDiscountAuthorizations::class)
        ->assertCanSeeTableRecords([$code])
        ->assertActionHidden('generate')
        ->assertTableActionHidden('reveal', $code)
        ->assertTableActionHidden('revoke', $code);

    codesUser($this, 'access', 'reveal');
    Livewire::test(ManageDiscountAuthorizations::class)->assertTableActionVisible('reveal', $code)->assertTableActionHidden('revoke', $code);
});

it('checks the permission again wherever a code is handled', function (): void {
    codesUser($this);
    $code = codesIssue($this);
    codesUser($this, 'access');
    $service = app(DiscountAuthorizationService::class);

    foreach ([fn () => $service->generate(['branch_id' => $this->branch->id]), fn () => $service->reveal($code), fn () => $service->revoke($code)] as $call) {
        expect($call)->toThrow(HttpException::class);
    }
    expect(DiscountAuthorization::count())->toBe(1)->and($code->fresh()->revoked_at)->toBeNull();
});

it('can be neither edited nor deleted, so the record of its use stays', function (): void {
    codesUser($this);
    $code = codesIssue($this);

    expect(DiscountAuthorizationResource::canEdit($code))->toBeFalse()
        ->and(DiscountAuthorizationResource::canDelete($code))->toBeFalse()
        ->and(DiscountAuthorizationResource::canDeleteAny())->toBeFalse();
});

// ── Generating ─────────────────────────────────────────────────────────────

it('generates codes for one purpose and shows them to whoever asked', function (): void {
    $issuer = codesUser($this);
    $cashier = userWithPermissions('pos.access', 'pos.checkout');
    $product = Product::create([
        'name' => 'Dented kettle', 'sku' => 'KETTLE', 'base_unit_id' => UnitOfMeasure::first()->id,
        'main_category_id' => MainCategory::create(['name' => 'Codes', 'sort_code' => 'CDS', 'is_active' => true])->id,
    ]);

    $this->travelTo(now()->setTime(10, 0));
    Livewire::test(ManageDiscountAuthorizations::class)
        ->callAction('generate', [
            'validity' => '60', 'max_uses' => 3, 'quantity' => 2, 'branch_id' => $this->branch->id,
            'user_id' => $cashier->id, 'product_id' => $product->id, 'reason' => 'Dented box',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('2 codes generated');

    $codes = DiscountAuthorization::all();
    expect($codes)->toHaveCount(2);
    foreach ($codes as $code) {
        expect($code)->max_uses->toBe(3)->used_count->toBe(0)->reason->toBe('Dented box')
            ->branch_id->toBe($this->branch->id)->user_id->toBe($cashier->id)->product_id->toBe($product->id)->created_by->toBe($issuer->id)
            ->and($code->expires_at->equalTo(now()->addHour()->startOfSecond()))->toBeTrue()
            ->and($code->status())->toBe(DiscountAuthorization::ACTIVE);
    }
    expect(AuditLog::where('action', 'discount_code.generated')->count())->toBe(2);
});

it('works out when a code stops working', function (string $validity, ?string $expected): void {
    codesUser($this);
    $this->travelTo('2026-11-26 10:00:00');

    Livewire::test(ManageDiscountAuthorizations::class)
        ->callAction('generate', ['validity' => $validity, 'branch_id' => $this->branch->id])
        ->assertHasNoActionErrors();

    expect(DiscountAuthorization::sole()->expires_at?->format('Y-m-d H:i:s'))->toBe($expected);
})->with([
    'minutes' => ['15', '2026-11-26 10:15:00'],
    'a week' => ['10080', '2026-12-03 10:00:00'],
    'today' => ['today', '2026-11-26 23:59:59'],
    'no end' => ['none', null],
]);

it('takes a date and time of its own, as long as it is still to come', function (): void {
    codesUser($this);
    $this->travelTo('2026-11-26 10:00:00');

    Livewire::test(ManageDiscountAuthorizations::class)
        ->callAction('generate', ['validity' => 'custom', 'custom_expiry' => '2026-11-27 18:30:00', 'branch_id' => $this->branch->id])
        ->assertHasNoActionErrors();
    expect(DiscountAuthorization::sole()->expires_at->format('Y-m-d H:i'))->toBe('2026-11-27 18:30');

    expect(fn () => app(DiscountAuthorizationService::class)->generate(['branch_id' => $this->branch->id, 'expires_at' => now()->subMinute()]))
        ->toThrow(ValidationException::class);
});

it('refuses a senseless request', function (array $data): void {
    codesUser($this);

    expect(fn () => app(DiscountAuthorizationService::class)->generate(['branch_id' => $this->branch->id] + $data))->toThrow(ValidationException::class);
    expect(DiscountAuthorization::count())->toBe(0);
})->with([
    'no sales' => [['max_uses' => 0]],
    'too many sales' => [['max_uses' => 1001]],
    'too many codes' => [['quantity' => 51]],
    'unknown cashier' => [['user_id' => 999999]],
    'unknown product' => [['product_id' => 999999]],
    'long reason' => [['reason' => str_repeat('x', 201)]],
]);

it('keeps the code itself out of the database, the page and the log', function (): void {
    codesUser($this);
    $authorization = codesIssue($this, ['reason' => 'Loyal customer']);
    $code = codesPlain($authorization);

    expect($code)->toMatch('/^[1-9]\d{7}$/')->and($authorization->code_hint)->toBe(substr($code, -3));

    $row = (array) DB::table('discount_authorizations')->first();
    expect(json_encode($row))->not->toContain($code);
    expect($authorization->fresh()->toArray())->not->toHaveKeys(['code', 'code_hash']);
    expect(Livewire::test(ManageDiscountAuthorizations::class)->assertSee('Loyal customer')->html())
        ->not->toContain($code)->not->toContain($row['code_hash']);
    expect(AuditLog::get()->toJson())->not->toContain($code);
});

it('never hands out the same code twice in a workspace', function (): void {
    codesUser($this);
    $codes = app(DiscountAuthorizationService::class)->generate(['branch_id' => $this->branch->id, 'quantity' => 50]);

    expect($codes->pluck('code_hash')->unique())->toHaveCount(50);
});

// ── Branches and workspaces ────────────────────────────────────────────────

it('lets a branch manager issue codes for their own branch only', function (): void {
    codesUser($this);
    $service = app(DiscountAuthorizationService::class);
    $elsewhere = testBranch(['name' => 'Elsewhere']);

    expect(fn () => $service->generate([]))->toThrow(HttpException::class);
    expect(fn () => $service->generate(['branch_id' => $elsewhere->id]))->toThrow(HttpException::class);
    Livewire::test(ManageDiscountAuthorizations::class)
        ->callAction('generate', ['validity' => 'today', 'branch_id' => null])
        ->assertHasActionErrors(['branch_id']);
    expect(DiscountAuthorization::count())->toBe(0);

    $this->actingAs(fullAdmin());
    expect($service->generate([])->first()->branch_id)->toBeNull();
});

it('lists the codes of a branch and those for every branch', function (): void {
    $elsewhere = testBranch(['name' => 'Elsewhere']);
    $this->actingAs(fullAdmin());
    $service = app(DiscountAuthorizationService::class);
    $here = $service->generate(['branch_id' => $this->branch->id])->first();
    $there = $service->generate(['branch_id' => $elsewhere->id])->first();
    $anywhere = $service->generate([])->first();

    codesUser($this);
    Livewire::test(ManageDiscountAuthorizations::class)
        ->assertCanSeeTableRecords([$here, $anywhere])
        ->assertCanNotSeeTableRecords([$there]);
});

it('never ties a code to somebody or something in another workspace', function (): void {
    $mine = currentTestTenant();
    testTenant();
    $stranger = User::factory()->create();
    $product = Product::create([
        'name' => 'Theirs', 'sku' => 'THEIRS', 'base_unit_id' => DB::table('unit_of_measures')->value('id'),
        'main_category_id' => MainCategory::create(['name' => 'Theirs', 'sort_code' => 'THR', 'is_active' => true])->id,
    ]);
    app(CurrentContext::class)->setTenant($mine);
    codesUser($this);

    foreach ([['user_id' => $stranger->id], ['product_id' => $product->id]] as $data) {
        expect(fn () => codesIssue($this, $data))->toThrow(ValidationException::class);
    }
    expect(DiscountAuthorization::count())->toBe(0);
});

it('keeps each workspace to its own codes', function (): void {
    $mine = currentTestTenant();
    codesUser($this);
    $code = codesIssue($this);

    testTenant();
    expect(DiscountAuthorization::count())->toBe(0);
    expect(fn () => DiscountAuthorization::findOrFail($code->id))->toThrow(ModelNotFoundException::class);

    app(CurrentContext::class)->setTenant($mine);
    expect(DiscountAuthorization::count())->toBe(1);
});

// ── Showing and cancelling ─────────────────────────────────────────────────

it('shows a code again to whoever may see it, and records that', function (): void {
    codesUser($this);
    $authorization = codesIssue($this);
    $code = codesPlain($authorization);

    expect(app(DiscountAuthorizationService::class)->reveal($authorization->fresh()))->toBe(substr($code, 0, 4).' '.substr($code, 4));
    Livewire::test(ManageDiscountAuthorizations::class)->callTableAction('reveal', $authorization)->assertNotified('Discount authorization code');
    expect(AuditLog::where('action', 'discount_code.revealed')->count())->toBe(2);
});

it('says so when a code cannot be read back here', function (): void {
    codesUser($this);
    $authorization = codesIssue($this);
    DB::table('discount_authorizations')->update(['code' => 'encrypted somewhere else']);

    expect(app(DiscountAuthorizationService::class)->reveal($authorization->fresh()))->toBeNull();
    Livewire::test(ManageDiscountAuthorizations::class)->callTableAction('reveal', $authorization)->assertNotified('This code cannot be shown here');
});

it('cancels a code once, and shows and cancels nothing after that', function (): void {
    $user = codesUser($this);
    $code = codesIssue($this);

    Livewire::test(ManageDiscountAuthorizations::class)->callTableAction('revoke', $code, ['reason' => 'Given to the wrong person']);
    $cancelled = $code->fresh();
    expect($cancelled->status())->toBe(DiscountAuthorization::REVOKED)->and($cancelled->revoked_by)->toBe($user->id);
    expect(AuditLog::where('action', 'discount_code.revoked')->sole()->description)->toContain('Given to the wrong person')->toContain($code->code_hint);

    app(DiscountAuthorizationService::class)->revoke($cancelled);
    expect(AuditLog::where('action', 'discount_code.revoked')->count())->toBe(1);

    Livewire::test(ManageDiscountAuthorizations::class)->assertTableActionHidden('reveal', $code)->assertTableActionHidden('revoke', $code);
});

it('filters codes by what became of them', function (): void {
    codesUser($this);
    $active = codesIssue($this);
    $used = codesIssue($this);
    $used->update(['used_count' => 1]);
    $expired = codesIssue($this, ['expires_at' => now()->addHour()]);
    DB::table('discount_authorizations')->where('id', $expired->id)->update(['expires_at' => now()->subHour()]);
    $cancelled = codesIssue($this);
    app(DiscountAuthorizationService::class)->revoke($cancelled);
    $all = compact('active', 'used', 'expired', 'cancelled');

    foreach (['active' => 'active', 'used' => 'used', 'expired' => 'expired', 'revoked' => 'cancelled'] as $status => $name) {
        expect($all[$name]->fresh()->status())->toBe($status);
        Livewire::test(ManageDiscountAuthorizations::class)
            ->filterTable('status', $status)
            ->assertCanSeeTableRecords([$all[$name]])
            ->assertCanNotSeeTableRecords(array_values(array_diff_key($all, [$name => 1])));
    }
});

it('lists the sales a code was used on', function (): void {
    $user = codesUser($this);
    $code = codesIssue($this);
    $code->update(['used_count' => 1]);
    $invoice = Invoice::create([
        'invoice_number' => 'INV-CODE-1', 'branch_id' => $this->branch->id, 'channel' => 'till', 'subtotal' => 250, 'total' => 250, 'net_total' => 250,
        'invoice_payable' => 250, 'paid_amount' => 0, 'balance' => 250,
        'order_status_id' => DB::table('statuses')->value('id'), 'payment_status_id' => DB::table('statuses')->value('id'),
    ]);
    DiscountAuthorizationUse::create([
        'discount_authorization_id' => $code->id, 'invoice_id' => $invoice->id, 'branch_id' => $this->branch->id, 'used_by' => $user->id, 'used_at' => now(),
        'below_limit_total' => 20, 'details' => [['product' => 'Kettle <b>', 'quantity' => 2, 'selling' => 150, 'limit' => 135, 'minimum' => 120, 'charged' => 125], ['bill_discount' => 40]],
    ]);

    Livewire::test(ManageDiscountAuthorizations::class)
        ->mountTableAction('uses', $code)
        ->assertMountedActionModalSee(['INV-CODE-1', 'Kettle <b>', '125.00', 'Discount on the whole bill', '20.00']);

    $this->view('filament.partials.discount-authorization-uses', ['uses' => collect(), 'currency' => 'Rs.'])->assertSee('has not been used');
});

// ── Settings ───────────────────────────────────────────────────────────────

it('starts every workspace on entered costs, and calculated costs with limits on and half the room', function (): void {
    testTenant();
    $settings = app(PriceSettings::class);
    expect($settings->costCalculated())->toBeFalse()->and($settings->discountLimitsEnabled())->toBeFalse();

    setTenantSettings(['inventory_cost_price_mode' => 'calculated']);
    expect($settings->discountLimitsEnabled())->toBeTrue()
        ->and($settings->cashierDiscountShare())->toBe(50.0)
        ->and($settings->costCalculated())->toBeTrue()
        ->and($settings->freeGoodsAllocation())->toBe('item');
});

it('saves the cost price mode from Master Control, leaving the till limits to the business', function (string $mode): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $tenant = Tenant::create(['name' => 'Acme Corp', 'slug' => 'acme-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $tenant->settingsRow()->update(['pos_cashier_discount_share' => 30, 'inventory_free_goods_allocation' => 'bill']);

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->assertFormSet(['settings.inventory.cost_price_mode' => 'entered'])
        ->assertFormFieldDoesNotExist('settings.pos.discount_limits_enabled')
        ->assertFormFieldDoesNotExist('settings.inventory.free_goods_allocation')
        ->fillForm([
            'name' => $tenant->name, 'slug' => $tenant->slug,
            'settings' => ['inventory' => ['cost_price_mode' => $mode]],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $row = $tenant->refresh()->settingsRow;
    expect($row->inventory_cost_price_mode)->toBe($mode)
        // Set by the business in Business Settings, never reset from here.
        ->and((float) $row->pos_cashier_discount_share)->toBe(30.0)
        ->and($row->inventory_free_goods_allocation)->toBe('bill');
})->with(['calculated', 'entered']);

it('shows the free goods choice and the till limits only with calculated costs', function (): void {
    // Both live in the business's own Business Settings now.
    Filament::setCurrentPanel(Filament::getPanel('app'));
    setTenantSettings(['inventory_cost_price_mode' => 'entered', 'pos_approval_passwords_enabled' => false]);
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->assertFormFieldIsHidden('settings.inventory.free_goods_allocation')
        ->assertFormFieldIsDisabled('settings.pos.discount_limits_enabled');

    setTenantSettings(['inventory_cost_price_mode' => 'calculated']);

    Livewire::test(SiteSettings::class)
        ->assertFormFieldIsVisible('settings.inventory.free_goods_allocation')
        ->assertFormFieldIsEnabled('settings.pos.discount_limits_enabled');
});

it('never lets an unreadable setting reach the tills', function (mixed $share, float $used): void {
    expect(TenantSetting::cashierShare($share))->toBe($used);
})->with([
    'missing' => [null, 50.0], 'text' => ['lots', 50.0], 'below' => [-5, 0.0], 'above' => [150, 100.0], 'zero' => [0, 0.0], 'a string number' => ['12.5', 12.5],
]);

// ── Permissions ────────────────────────────────────────────────────────────

it('adds the menu and its permissions to workspaces that sell at a till, and grants them to nobody', function (): void {
    $seller = currentTestTenant();
    $seller->entitlements()->sync(Permission::where('name', 'pos.access')->pluck('id'));
    $other = Tenant::create(['name' => 'No till', 'slug' => 'no-till-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $other->entitlements()->sync(Permission::where('name', 'dashboard.access')->pluck('id'));
    $cashier = userWithPermissions('pos.access', 'pos.checkout');
    $seller->flushEntitlementCache();

    $names = ['pos_discount_codes.access', 'pos_discount_codes.create', 'pos_discount_codes.reveal', 'pos_discount_codes.revoke'];
    DB::table('tenant_permissions')->whereIn('permission_id', Permission::whereIn('name', $names)->pluck('id'))->delete();
    MenuItem::where('module_key', 'pos_discount_codes')->forceDelete();

    $migration = require database_path('migrations/2026_11_26_000005_register_discount_code_permissions.php');
    $migration->up();
    $migration->up();

    expect(MenuItem::where('module_key', 'pos_discount_codes')->count())->toBe(1)
        ->and(Permission::whereIn('name', $names)->count())->toBe(4)
        ->and($seller->fresh()->entitledPermissionNames())->toContain(...$names)
        ->and($other->fresh()->entitledPermissionNames())->toBe(['dashboard.access'])
        ->and($cashier->fresh()->hasPermissionTo('pos_discount_codes.create'))->toBeFalse();

    $this->actingAs(fullAdmin());
    expect(Perm::can('pos_discount_codes', 'create'))->toBeTrue();
});

// ── Schema ─────────────────────────────────────────────────────────────────

it('adds the department columns once, whoever added them first, and fills them from the main category', function (): void {
    $departmentId = DB::table('departments')->insertGetId(['tenant_id' => currentTestTenant()->id, 'name' => 'Hardware', 'is_active' => true]);
    $category = MainCategory::create(['name' => 'Tools', 'sort_code' => 'TLS', 'is_active' => true, 'department_id' => $departmentId]);
    $product = Product::create(['name' => 'Hammer', 'sku' => 'HAMMER', 'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id]);
    expect($product->fresh()->department_id)->toBeNull();

    $migration = require database_path('migrations/2026_11_26_000000_complete_department_columns.php');
    $migration->up();

    expect((int) $product->fresh()->department_id)->toBe($departmentId);
    expect(Schema::hasColumns('departments', ['created_by', 'updated_by', 'deleted_by']))->toBeTrue();
});
