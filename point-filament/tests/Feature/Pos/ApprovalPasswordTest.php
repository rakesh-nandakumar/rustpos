<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Exceptions\CheckoutRejected;
use App\Filament\Pages\Pos;
use App\Filament\Resources\ApprovalPasswordResource;
use App\Filament\Resources\ApprovalPasswordResource\Pages\ManageApprovalPasswords;
use App\Filament\Resources\GrnResource;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Central\Tenant;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Promotions\DiscountAuthorizationUse;
use App\Models\Purchasing\Supplier;
use App\Models\Sales\Invoice;
use App\Models\Sales\Till;
use App\Models\Settings\ApprovalPassword;
use App\Models\User;
use App\Services\ApprovalPasswords;
use App\Services\CashierMaxDiscount;
use App\Services\CurrentContext;
use App\Services\MenuRenderer;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The till rings an item up with its Max. Cashier Discount already off. A
 * cashier may give less on their own; more needs someone's approval password
 * (Administration → Approval Passwords) or an authorization code.
 *
 * The product costs 100 with 20% markup and sells at 150, so its minimum is
 * 120. Received from Alpha, whose Max. Cashier Discount on it is 10, so its
 * lot's limit is 140.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // A business that uses approval passwords (Master Control → POS), as VISVAM does.
    setTenantSettings(['inventory_cost_price_mode' => 'calculated', 'pos_approval_passwords_enabled' => true]);
    // Sales are left on a customer's account so a test need not work out the total.
    setTenantSettings(['pos_credit_sales_enabled' => true]);

    $this->branch = testBranch();
    $this->cashier = spCashier($this->branch, 'pos.access', 'pos.checkout', 'pos.line_discount', 'pos.edit_price');
    $this->actingAs($this->cashier);
    $this->shift = spOpenShift($this->branch);

    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    $this->alpha = Supplier::create(['name' => 'Alpha Traders', 'status_id' => $active]);
    $this->beta = Supplier::create(['name' => 'Beta Imports', 'status_id' => $active]);

    $this->product = dpProduct($this->branch, ['discount_limit_price' => 140, 'grn_id' => dpReceipt($this->branch, $this->alpha)]);
    $this->product->update(['supplier_id' => $this->alpha->id]);
    ProductSupplier::create(['product_id' => $this->product->id, 'supplier_id' => $this->alpha->id, 'sale_price' => 150, 'max_discount' => 10]);
});

/** @param  array<string, mixed>  $lot */
function dpProduct(Branch $branch, array $lot = []): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'DPM'], ['name' => 'Password', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Kettle '.uniqid(),
        'sku' => 'DP-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => true,
        'markup_percentage' => 20,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: 20,
        unitCost: 100,
    );

    StockBatch::create(array_merge([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'B-DP-'.uniqid(),
        'received_quantity' => 20,
        'available_quantity' => 20,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 150,
        'batch_cost' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ], $lot));

    return $product;
}

/** A receipt from a supplier, for a lot to have come in on. */
function dpReceipt(Branch $branch, Supplier $supplier): int
{
    return DB::table('grns')->insertGetId([
        'tenant_id' => app(CurrentContext::class)->tenantId(),
        'grn_number' => 'GRN-DP-'.uniqid(),
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'grn_status_id' => GrnStatus::CONFIRMED,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function dpAsAdmin(Closure $callback): mixed
{
    $actor = auth()->user();
    auth()->setUser(fullAdmin());

    try {
        return $callback();
    } finally {
        auth()->setUser($actor);
    }
}

function dpUser(string $name): User
{
    return User::where('name', $name)->first() ?? tap(userWithPermissions(), fn (User $user) => $user->update(['name' => $name]));
}

/** Gives a person (made up when needed) an approval password. */
function dpPassword(string $password, string $category = ApprovalPasswords::DISCOUNT, string $holder = 'Maya Manager', ?array $tillIds = null): ApprovalPassword
{
    $data = [
        'user_id' => dpUser($holder)->id,
        'category' => $category,
        'password' => $password,
    ];
    if ($tillIds !== null) {
        $data['till_ids'] = $tillIds;
    }

    return dpAsAdmin(fn () => app(ApprovalPasswords::class)->create($data));
}

/** @param  array<string, mixed>  $line */
function dpSell($test, array $line = [], array $extra = []): array
{
    $line = spLine($test->product, qty: $line['quantity'] ?? 1, price: $line['price'] ?? 150, overrides: $line);

    // Left on account, so a test need not work out the total.
    $customer = Customer::firstOrCreate(['business_name' => 'Account customer'], ['phone' => '0770000000']);

    return spPos()->completeCheckout(spPayload([$line], cash: 0, extra: $extra + ['payments' => [], 'customer_id' => $customer->id]));
}

function dpLot(Product $product): StockBatch
{
    return StockBatch::where('product_id', $product->id)->sole();
}

// ── The discount taken off as the item is rung up ──────────────────────────

it('sends the terminal each lot with its Max. Cashier Discount', function (): void {
    $page = Livewire::test(Pos::class);
    $sent = collect(posProducts($page))->firstWhere('id', $this->product->id);
    expect((float) $sent['front_lot']['max_discount'])->toBe(10.0)
        ->and((float) $sent['front_lot']['limit_price'])->toBe(140.0);

    $lots = $page->instance()->productLots($this->product->id, $this->branch->id);
    expect((float) $lots[0]['lots'][0]['max_discount'])->toBe(10.0);
});

it('takes the product\'s discount for lots from its supplier, as an amount or a percentage', function (): void {
    $max = fn (): ?float => app(CashierMaxDiscount::class)->forLots([dpLot($this->product)])[dpLot($this->product)->id] ?? null;

    expect($max())->toBe(10.0);

    // A lot received from another supplier (before the product had one) takes none.
    dpLot($this->product)->update(['grn_id' => dpReceipt($this->branch, $this->beta), 'discount_limit_price' => 140]);
    expect($max())->toBeNull();

    // Moved to that supplier, the product takes its prices along.
    $this->product->update(['supplier_id' => $this->beta->id]);
    expect(ProductSupplier::where('product_id', $this->product->id)->sole()->supplier_id)->toBe($this->beta->id)
        ->and($max())->toBe(10.0);

    ProductSupplier::where('product_id', $this->product->id)->update(['max_discount' => 5, 'max_discount_type' => 'percentage']);
    expect($max())->toBe(7.5);
});

it('never takes more off than the room down to the limit', function (): void {
    ProductSupplier::where('supplier_id', $this->alpha->id)->update(['max_discount' => 25]);

    expect(app(CashierMaxDiscount::class)->forLots([dpLot($this->product)]))->toBe([dpLot($this->product)->id => 10.0]);
});

it('takes the product discount for a lot with no receipt, and none once its supplier is taken off', function (): void {
    dpLot($this->product)->update(['grn_id' => null]);
    expect(app(CashierMaxDiscount::class)->forLots([dpLot($this->product)]))->toBe([dpLot($this->product)->id => 10.0]);

    // No supplier, no supplier prices.
    $this->product->update(['supplier_id' => null]);
    expect(ProductSupplier::where('product_id', $this->product->id)->exists())->toBeFalse()
        ->and(app(CashierMaxDiscount::class)->forLots([dpLot($this->product)]))->toBe([]);
});

it('takes nothing off while the tills are not held to limits, or for a product with none', function (): void {
    ProductSupplier::query()->update(['max_discount' => 0]);
    expect(app(CashierMaxDiscount::class)->forLots([dpLot($this->product)]))->toBe([]);

    ProductSupplier::query()->update(['max_discount' => 10]);
    setTenantSettings(['pos_discount_limits_enabled' => false]);
    expect(app(CashierMaxDiscount::class)->forLots([dpLot($this->product)]))->toBe([]);
    expect(collect(posProducts())->firstWhere('id', $this->product->id)['front_lot']['max_discount'])->toBeNull();
});

it('sells with the discount, or less of it, without a password', function (float $off): void {
    expect(dpSell($this, ['quantity' => 2, 'discount_type' => 'fixed', 'discount_value' => $off])['ok'])->toBeTrue();
    expect((float) Invoice::sole()->net_total)->toBe(round(2 * (150 - $off), 2));
})->with([10.0, 4.0, 0.0]);

it('lets a cashier with no discount permission sell with the discount, and no more', function (): void {
    $this->actingAs(spCashier($this->branch, 'pos.access', 'pos.checkout'));

    expect(dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 10])['ok'])->toBeTrue();
    expect(dpSell($this, ['discount_type' => 'percentage', 'discount_value' => 6])['ok'])->toBeTrue();
    expect(dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 10.5]))->toMatchArray(['ok' => false, 'reason' => CheckoutRejected::PERMISSION]);

    // A product with no Max. Cashier Discount still needs the permission.
    ProductSupplier::query()->delete();
    expect(dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 1]))->toMatchArray(['ok' => false, 'reason' => CheckoutRejected::PERMISSION]);
});

// ── More than the discount: an approval password ───────────────────────────

it('asks for an approval password or a code to give more than the discount', function (): void {
    $result = dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 15]);

    expect($result)->toMatchArray(['ok' => false, 'reason' => CheckoutRejected::DISCOUNT_LIMIT, 'needs_code' => true])
        ->and($result['errors'][0])->toContain('approval password');
});

it('sells below the limit with a person\'s password, without spending anything, and records who approved it', function (string $category): void {
    $manager = dpPassword('4821', $category, 'Maya Manager');

    expect(dpSell($this, ['quantity' => 2, 'discount_type' => 'fixed', 'discount_value' => 25], ['discount_code' => '4821'])['ok'])->toBeTrue();

    $invoice = Invoice::sole();
    expect((float) $invoice->net_total)->toBe(250.0)->and(DiscountAuthorizationUse::count())->toBe(0);

    $log = AuditLogModel::where('action', 'approval_password.used')->sole();
    expect($log->actor_id)->toBe($this->cashier->id)
        ->and($log->context['holder'])->toBe('Maya Manager')
        ->and($log->context['holder_id'])->toBe($manager->user_id)
        ->and($log->context['category'])->toBe(ApprovalPasswords::categoryLabel($category))
        ->and($log->context['invoice'])->toBe($invoice->invoice_number)
        // 2 x 15 below the limit of 140.
        ->and((float) $log->context['below_limit_total'])->toBe(30.0)
        ->and($log->description)->toStartWith('Maya Manager approved')
        ->and(json_encode($log->context))->not->toContain('4821');
    expect($manager->fresh()->last_used_at)->not->toBeNull();

    // Not used up.
    expect(dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 25], ['discount_code' => '4821'])['ok'])->toBeTrue();
})->with([ApprovalPasswords::DISCOUNT, ApprovalPasswords::ADMINISTRATOR]);

it('tells each person\'s password apart', function (): void {
    dpPassword('4821', ApprovalPasswords::DISCOUNT, 'Maya Manager');
    dpPassword('7350', ApprovalPasswords::ADMINISTRATOR, 'Ade Admin');

    dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => '7350']);
    dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => '4821']);

    expect(AuditLogModel::where('action', 'approval_password.used')->orderBy('id')->get()->map(fn ($log) => $log->context['holder'])->all())
        ->toBe(['Ade Admin', 'Maya Manager']);
});

it('refuses a password whose category does not approve this', function (): void {
    $password = dpPassword('4821', ApprovalPasswords::DISCOUNT, 'Maya Manager');
    // A category that approves only somewhere else.
    expect(DB::table('approval_passwords')->where('id', $password->id)->update(['category' => 'returns']))->toBe(1);

    $result = dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => '4821']);
    expect($result['ok'])->toBeFalse()->and($result['errors'][0])->toContain('cannot approve this');
    expect(ApprovalPasswords::covers(ApprovalPasswords::ADMINISTRATOR, 'anything at all'))->toBeTrue()
        ->and(ApprovalPasswords::covers(ApprovalPasswords::DISCOUNT, 'anything at all'))->toBeFalse();
});

it('stops working when its holder is no longer an active user', function (): void {
    $password = dpPassword('4821', ApprovalPasswords::DISCOUNT, 'Maya Manager');
    $password->user->update(['status' => 'inactive']);

    expect(dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => '4821'])['ok'])->toBeFalse();
});

it('goes no lower than the minimum selling price with a password either', function (): void {
    dpPassword('4821');

    $result = dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 31], ['discount_code' => '4821']);
    expect($result)->toMatchArray(['ok' => false, 'needs_code' => false])
        ->and($result['errors'][0])->toContain('120.00')
        ->and(Invoice::count())->toBe(0);
});

it('checks a password against the cart, and tells the terminal whose it was', function (): void {
    dpPassword('4821', ApprovalPasswords::DISCOUNT, 'Maya Manager');
    $payload = spPayload([spLine($this->product, 1, 150, ['discount_type' => 'fixed', 'discount_value' => 20])], cash: 0);

    expect(spPos()->authorizeDiscount('4821', $payload))->toBe(['ok' => true, 'hint' => 'password', 'approver' => 'Maya Manager']);
    expect(spPos()->authorizeDiscount('1234', $payload))->toMatchArray(['ok' => false, 'needs_code' => true]);
    expect(spPos()->authorizeDiscount('1234', $payload)['message'])->toContain('not an approval password');
});

it('counts wrong passwords against the lockout for wrong codes', function (): void {
    dpPassword('4821');
    $try = fn (string $password): array => dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => $password]);

    foreach (range(1, 6) as $guess) {
        expect($try('99'.$guess.'0')['ok'])->toBeFalse();
    }

    expect($try('4821')['errors'][0])->toContain('Too many wrong codes');

    $this->travel(6)->minutes();
    expect($try('4821')['ok'])->toBeTrue();
});

it('no longer accepts a password that was changed or removed', function (): void {
    $password = dpPassword('4821');
    $sell = fn (string $entered): array => dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => $entered]);

    dpAsAdmin(fn () => app(ApprovalPasswords::class)->changePassword($password, '7350'));
    expect($sell('4821')['ok'])->toBeFalse()->and($sell('7350')['ok'])->toBeTrue();

    dpAsAdmin(fn () => app(ApprovalPasswords::class)->remove($password->fresh()));
    expect($sell('7350')['ok'])->toBeFalse();
});

// ── Administration → Approval Passwords ────────────────────────────────────

it('keeps only a keyed hash of each password, digits only, and never two the same', function (): void {
    $maya = dpPassword('4821', ApprovalPasswords::DISCOUNT, 'Maya Manager');

    $row = (array) DB::table('approval_passwords')->sole();
    expect($row['user_id'])->toBe($maya->user_id)
        ->and($row['category'])->toBe(ApprovalPasswords::DISCOUNT)
        ->and($row['password_hash'])->not->toContain('4821')
        ->and($maya->toArray())->not->toHaveKey('password_hash');

    // The same password for someone else would not say whose it is.
    expect(fn () => dpPassword('4821', ApprovalPasswords::DISCOUNT, 'Ade Admin'))->toThrow(ValidationException::class);
    // One password per person per category.
    expect(fn () => dpAsAdmin(fn () => app(ApprovalPasswords::class)->create(['user_id' => $maya->user_id, 'category' => ApprovalPasswords::DISCOUNT, 'password' => '5555'])))
        ->toThrow(ValidationException::class);
    // A person may hold passwords of several categories.
    dpAsAdmin(fn () => app(ApprovalPasswords::class)->create(['user_id' => $maya->user_id, 'category' => ApprovalPasswords::ADMINISTRATOR, 'password' => '5555']));
    expect(ApprovalPassword::where('user_id', $maya->user_id)->count())->toBe(2);

    foreach (['123', '12345', '1234567890123', 'abcd', '12 34x'] as $bad) {
        expect(fn () => dpPassword($bad))->toThrow(ValidationException::class);
    }

    expect(fn () => dpAsAdmin(fn () => app(ApprovalPasswords::class)->create(['user_id' => $maya->user_id, 'category' => 'no_such_category', 'password' => '6666'])))
        ->toThrow(ValidationException::class);
});

it('does not accept an existing approval password longer than four digits', function (): void {
    $tenantId = (int) app(CurrentContext::class)->tenantId();
    $user = dpUser('Legacy Long Password Holder');
    $password = '12345';

    ApprovalPassword::create([
        'tenant_id' => $tenantId,
        'user_id' => $user->id,
        'category' => ApprovalPasswords::ADMINISTRATOR,
        'password_hash' => hash_hmac('sha256', 'approval|'.$tenantId.'|'.$password, (string) config('app.key')),
        'set_by' => auth()->id(),
    ]);

    expect(app(ApprovalPasswords::class)->approverFor(ApprovalPasswords::GRN_PRICE_EDIT, $password))->toBeNull();
});

it('lets a manager create, change and remove each person\'s password from the menu', function (): void {
    $this->actingAs(fullAdmin());
    $maya = dpUser('Maya Manager');

    Livewire::test(ManageApprovalPasswords::class)
        ->callAction('createPassword', ['user_id' => $maya->id, 'category' => ApprovalPasswords::DISCOUNT, 'password' => '4821', 'password_confirmation' => '4821'])
        ->assertHasNoActionErrors()
        ->assertSee('Maya Manager')
        ->assertSee('Discount approval');

    $password = ApprovalPassword::sole();
    expect(app(ApprovalPasswords::class)->approverFor(ApprovalPasswords::POS_DISCOUNT, '4821')?->is($password))->toBeTrue();
    expect(AuditLogModel::where('action', 'approval_password.created')->sole()->description)->toContain('Discount approval approval password for Maya Manager');

    $otherTill = Till::create([
        'identifier' => 'DP-'.uniqid(),
        'name' => 'Second till',
        'branch_id' => $this->branch->id,
        'is_active' => true,
    ]);
    Livewire::test(ManageApprovalPasswords::class)
        ->callAction(TestAction::make('setTills')->table($password), ['till_ids' => [$this->shift->till_id]])
        ->assertHasNoActionErrors();
    expect($password->tills()->pluck('tills.id')->map(fn ($id): int => (int) $id)->all())
        ->toBe([(int) $this->shift->till_id])
        ->and($otherTill->is_active)->toBeTrue();

    Livewire::test(ManageApprovalPasswords::class)
        ->callAction('createPassword', ['user_id' => $maya->id, 'category' => ApprovalPasswords::ADMINISTRATOR, 'password' => '5555', 'password_confirmation' => '5556'])
        ->assertHasActionErrors(['password_confirmation']);
    Livewire::test(ManageApprovalPasswords::class)
        ->callAction('createPassword', ['user_id' => $maya->id, 'category' => ApprovalPasswords::ADMINISTRATOR, 'password' => '12ab', 'password_confirmation' => '12ab'])
        ->assertHasActionErrors(['password']);

    Livewire::test(ManageApprovalPasswords::class)
        ->callAction(TestAction::make('changePassword')->table($password), ['password' => '7350', 'password_confirmation' => '7350'])
        ->assertHasNoActionErrors();
    expect(app(ApprovalPasswords::class)->approverFor(ApprovalPasswords::POS_DISCOUNT, '7350'))->not->toBeNull();

    Livewire::test(ManageApprovalPasswords::class)->callAction(TestAction::make('remove')->table($password));
    expect(ApprovalPassword::count())->toBe(0);
    expect(AuditLogModel::where('action', 'approval_password.removed')->count())->toBe(1);
});

it('shows the menu only to whoever may see it, and lets only whoever may manage passwords do so', function (): void {
    $this->actingAs(spCashier($this->branch, 'pos.access'));
    expect(ApprovalPasswordResource::canViewAny())->toBeFalse();

    $password = dpPassword('4821');
    $this->actingAs(spCashier($this->branch, 'approval_passwords.access'));
    expect(ApprovalPasswordResource::canViewAny())->toBeTrue()->and(ApprovalPasswordResource::shouldRegisterNavigation())->toBeTrue();

    Livewire::test(ManageApprovalPasswords::class)
        ->assertActionHidden('createPassword')
        ->assertActionHidden(TestAction::make('changePassword')->table($password))
        ->assertActionHidden(TestAction::make('remove')->table($password));

    expect(fn () => app(ApprovalPasswords::class)->create(['user_id' => $this->cashier->id, 'category' => ApprovalPasswords::DISCOUNT, 'password' => '5555']))->toThrow(HttpException::class);
    expect(fn () => app(ApprovalPasswords::class)->changePassword($password, '5555'))->toThrow(HttpException::class);
    expect(fn () => app(ApprovalPasswords::class)->remove($password))->toThrow(HttpException::class);
});

it('rebuilds a table left by the first, per-place version as per-person passwords', function (): void {
    Schema::drop('approval_passwords');
    Schema::create('approval_passwords', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('purpose', 50);
        $table->string('password');
        $table->unsignedBigInteger('set_by')->nullable();
        $table->timestamps();
    });

    (require database_path('migrations/2026_11_27_170000_make_approval_passwords_per_user.php'))->up();

    expect(Schema::hasColumns('approval_passwords', ['user_id', 'category', 'password_hash', 'last_used_at']))->toBeTrue()
        ->and(Schema::hasColumn('approval_passwords', 'purpose'))->toBeFalse();
    dpPassword('4821');
    expect(dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => '4821'])['ok'])->toBeTrue();

    // Run again on the new shape: nothing is lost.
    (require database_path('migrations/2026_11_27_170000_make_approval_passwords_per_user.php'))->up();
    expect(ApprovalPassword::count())->toBe(1);
});

it('never limits a workspace that may use everything, and repairs one the first version limited', function (): void {
    $tenantId = (int) app(CurrentContext::class)->tenantId();
    $other = Tenant::create(['name' => 'Limited shop', 'slug' => 'limited-'.uniqid()]);
    $id = fn (string $name): int => (int) DB::table('permissions')->where('name', $name)->value('id');
    DB::table('permissions')->insertOrIgnore(['name' => 'approval_passwords.update', 'created_at' => now(), 'updated_at' => now()]);

    // The first version gave this (unlimited) workspace rows of its own.
    DB::table('tenant_permissions')->where('tenant_id', $tenantId)->delete();
    foreach (['approval_passwords.access', 'approval_passwords.update'] as $name) {
        DB::table('tenant_permissions')->insert(['tenant_id' => $tenantId, 'permission_id' => $id($name), 'created_at' => now(), 'updated_at' => now()]);
    }
    // A workspace limited to a list of modules.
    DB::table('tenant_permissions')->insert(['tenant_id' => $other->id, 'permission_id' => $id('pos.access'), 'created_at' => now(), 'updated_at' => now()]);

    (require database_path('migrations/2026_11_27_170000_make_approval_passwords_per_user.php'))->up();

    expect(DB::table('tenant_permissions')->where('tenant_id', $tenantId)->count())->toBe(0)
        ->and(Tenant::entitledPermissionNamesFor($tenantId))->toBe([]);
    expect(Tenant::entitledPermissionNamesFor($other->id))
        ->toContain('pos.access', 'approval_passwords.access', 'approval_passwords.create', 'approval_passwords.edit', 'approval_passwords.delete');
});

// ── Only where the business uses approval passwords ─────────────────────────

it('asks for a password at the till and on a GRN only where the business uses approval passwords', function (): void {
    $asked = fn (): array => Livewire::test(Pos::class)->viewData('approvalNeeded');
    $places = [ApprovalPasswords::POS_RETURN, ApprovalPasswords::POS_QUICK_PRODUCT, ApprovalPasswords::POS_CASH_OUT, ApprovalPasswords::POS_STOCK_WITHDRAWAL, ApprovalPasswords::POS_VOUCHER_ISSUE, ApprovalPasswords::POS_VOUCHER_ENCASH, ApprovalPasswords::POS_PRICE_CHANGE, ApprovalPasswords::POS_TILL_MANAGEMENT];
    dpPassword('1357', ApprovalPasswords::ADMINISTRATOR, 'Owen Owner');

    expect(array_keys($asked()))->toBe($places)
        ->and($asked())->each->toBeTrue()
        ->and(GrnResource::hasApprovalPasswordAccess())->toBeFalse();

    // Switched off (every business, until a landlord switches it on): nothing asks.
    setTenantSettings(['pos_approval_passwords_enabled' => false]);

    expect($asked())->each->toBeFalse()
        ->and(GrnResource::hasApprovalPasswordAccess())->toBeTrue();
});

it('never asks whoever manages approval passwords', function (): void {
    $this->actingAs(spCashier($this->branch, 'pos.access', 'pos.checkout', 'approval_passwords.access'));

    $asked = Livewire::test(Pos::class)->viewData('approvalNeeded');
    // POS_PRICE_CHANGE uses enabled() instead of asks(), so it may be true even for password managers
    $excluded = [ApprovalPasswords::POS_PRICE_CHANGE];
    foreach ($asked as $purpose => $value) {
        if (! in_array($purpose, $excluded)) {
            expect($value)->toBeFalse();
        }
    }

    expect(Livewire::test(Pos::class)->viewData('hasApprovalPasswordAccess'))->toBeTrue()
        ->and(GrnResource::hasApprovalPasswordAccess())->toBeTrue();
});

it('accepts no password, for a discount either, and hides the menu while switched off', function (): void {
    dpPassword('4821', ApprovalPasswords::DISCOUNT, 'Maya Manager');
    setTenantSettings(['pos_approval_passwords_enabled' => false]);

    expect(app(ApprovalPasswords::class)->approverFor(ApprovalPasswords::POS_DISCOUNT, '4821'))->toBeNull()
        ->and(app(ApprovalPasswords::class)->anyFor(ApprovalPasswords::POS_DISCOUNT))->toBeFalse()
        ->and(dpSell($this, ['discount_type' => 'fixed', 'discount_value' => 20], ['discount_code' => '4821'])['ok'])->toBeFalse();

    $admin = fullAdmin();
    $this->actingAs($admin);
    $routes = function (array $items) use (&$routes): array {
        return collect($items)->flatMap(fn (array $item): array => [$item['route'], ...$routes($item['children'])])->filter()->values()->all();
    };
    $inMenu = fn (): bool => collect($routes(MenuRenderer::forUser($admin)))->contains(fn (string $route): bool => str_contains($route, 'approval-passwords'));

    expect(ApprovalPasswordResource::shouldRegisterNavigation())->toBeFalse()
        ->and($inMenu())->toBeFalse();

    setTenantSettings(['pos_approval_passwords_enabled' => true]);
    expect(ApprovalPasswordResource::shouldRegisterNavigation())->toBeTrue()
        ->and($inMenu())->toBeTrue();
});

it('switches approval passwords on only for a business that has set one up, never by name: its cashiers would be asked for one nobody holds', function (): void {
    $visvam = Tenant::forceCreate(['name' => 'VISVAM TRADERS', 'slug' => 'visvam-approvals', 'status' => Tenant::STATUS_ACTIVE]);
    $user = Tenant::forceCreate(['name' => 'Corner Pharmacy', 'slug' => 'pharmacy-approvals', 'status' => Tenant::STATUS_ACTIVE]);
    $other = Tenant::forceCreate(['name' => 'Corner Grocery', 'slug' => 'grocery-approvals', 'status' => Tenant::STATUS_ACTIVE]);
    DB::table('approval_passwords')->insert(['tenant_id' => $user->id, 'user_id' => dpUser('Owen Owner')->id, 'category' => ApprovalPasswords::ADMINISTRATOR,
        'password_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()]);

    (require database_path('migrations/2026_12_01_000001_add_approval_passwords_switch_to_tenant_settings.php'))->up();

    $enabled = fn (Tenant $tenant): bool => (bool) DB::table('tenant_settings')->where('tenant_id', $tenant->id)->value('pos_approval_passwords_enabled');
    expect($enabled($visvam))->toBeFalse()
        ->and($enabled($user))->toBeTrue()
        ->and($enabled($other))->toBeFalse();
});

it('does not let Administrator passwords approve exclusive categories like Till Management', function (): void {
    expect(ApprovalPasswords::covers(ApprovalPasswords::ADMINISTRATOR, ApprovalPasswords::POS_TILL_MANAGEMENT))->toBeFalse()
        ->and(ApprovalPasswords::covers(ApprovalPasswords::TILL_MANAGEMENT, ApprovalPasswords::POS_TILL_MANAGEMENT))->toBeTrue()
        ->and(ApprovalPasswords::covers(ApprovalPasswords::ADMINISTRATOR, ApprovalPasswords::POS_CASH_OUT))->toBeTrue()
        ->and(ApprovalPasswords::covers(ApprovalPasswords::TILL_MANAGEMENT, ApprovalPasswords::POS_CASH_OUT))->toBeTrue()
        ->and(ApprovalPasswords::covers(ApprovalPasswords::ADMINISTRATOR, ApprovalPasswords::POS_STOCK_WITHDRAWAL))->toBeTrue()
        ->and(ApprovalPasswords::covers(ApprovalPasswords::TILL_MANAGEMENT, ApprovalPasswords::POS_STOCK_WITHDRAWAL))->toBeTrue()
        ->and(ApprovalPasswords::covers(ApprovalPasswords::ADMINISTRATOR, ApprovalPasswords::POS_RETURN))->toBeTrue()
        ->and(ApprovalPasswords::covers(ApprovalPasswords::ADMINISTRATOR, ApprovalPasswords::POS_DISCOUNT))->toBeTrue();
});

it('limits Till management passwords to their assigned active tills and keeps Administrator passwords off open and close', function (): void {
    $otherTill = Till::create([
        'identifier' => 'DP-'.uniqid(),
        'name' => 'Second till',
        'branch_id' => $this->branch->id,
        'is_active' => true,
    ]);
    $disabledTill = Till::create([
        'identifier' => 'DP-'.uniqid(),
        'name' => 'Disabled till',
        'branch_id' => $this->branch->id,
        'is_active' => false,
    ]);
    $admin = dpPassword('1111', ApprovalPasswords::ADMINISTRATOR, 'Admin Password');
    $tillManagement = dpPassword('2222', ApprovalPasswords::TILL_MANAGEMENT, 'Till Password', [$this->shift->till_id]);
    $approvals = app(ApprovalPasswords::class);

    expect($approvals->approverFor(ApprovalPasswords::POS_TILL_MANAGEMENT, '2222', $this->shift->till_id)?->is($tillManagement))->toBeTrue()
        ->and(fn () => $approvals->approverFor(ApprovalPasswords::POS_TILL_MANAGEMENT, '1111', $this->shift->till_id))
        ->toThrow(RuntimeException::class, 'cannot approve')
        ->and(fn () => $approvals->approverFor(ApprovalPasswords::POS_TILL_MANAGEMENT, '2222', $otherTill->id))
        ->toThrow(RuntimeException::class, 'not assigned')
        ->and(fn () => $approvals->approverFor(ApprovalPasswords::POS_TILL_MANAGEMENT, '2222', $disabledTill->id))
        ->toThrow(RuntimeException::class, 'not active or available')
        ->and($approvals->approverFor(ApprovalPasswords::POS_CASH_OUT, '1111', $this->shift->till_id)?->is($admin))->toBeTrue()
        ->and($approvals->approverFor(ApprovalPasswords::POS_CASH_OUT, '2222', $this->shift->till_id)?->is($tillManagement))->toBeTrue()
        ->and($approvals->approverFor(ApprovalPasswords::POS_STOCK_WITHDRAWAL, '1111', $this->shift->till_id)?->is($admin))->toBeTrue()
        ->and($approvals->approverFor(ApprovalPasswords::POS_STOCK_WITHDRAWAL, '2222', $this->shift->till_id)?->is($tillManagement))->toBeTrue();
});

it('assigns existing passwords to active tills when the per-till setting is deployed', function (): void {
    $password = dpPassword('2468', ApprovalPasswords::TILL_MANAGEMENT);
    Schema::drop('approval_password_tills');

    (require database_path('migrations/2026_12_16_000001_create_approval_password_tills_table.php'))->up();

    expect($password->fresh()->tills()->pluck('tills.id')->map(fn ($id): int => (int) $id)->all())
        ->toBe([(int) $this->shift->till_id]);
});
