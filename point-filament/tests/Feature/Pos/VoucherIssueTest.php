<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\VoucherResource\Pages\CreateVoucher;
use App\Filament\Resources\VoucherTypeResource;
use App\Filament\Resources\VoucherTypeResource\Pages\ManageVoucherTypes;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\Status;
use App\Models\Lookups\VoucherType;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Services\ApprovalPasswords;
use App\Services\CurrentContext;
use App\Services\VoucherService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Voucher types are a master the business maintains (Promotions & Loyalty →
 * Voucher Types), and a till can issue a voucher on the spot — after an
 * Administrator approval password — which is applied to the sale on screen.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    setTenantSettings(['pos_approval_passwords_enabled' => true]);

    $this->branch = testBranch();
});

function viUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: ['pos.access', 'pos.checkout', 'pos.voucher']));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** Gives a made-up person an approval password of the category. */
function viPassword(string $password, string $category = ApprovalPasswords::ADMINISTRATOR): void
{
    $actor = auth()->user();
    auth()->setUser(fullAdmin());

    try {
        app(ApprovalPasswords::class)->create([
            'user_id' => tap(userWithPermissions(), fn (User $u) => $u->update(['name' => 'Ada Admin']))->id,
            'category' => $category,
            'password' => $password,
        ]);
    } finally {
        $actor ? auth()->setUser($actor) : auth()->forgetUser();
    }
}

function viCall(string $method, mixed ...$args): mixed
{
    return Livewire::test(Pos::class)->instance()->{$method}(...$args);
}

function viDiscountType(): VoucherType
{
    return VoucherType::findByCode(VoucherType::DISCOUNT);
}

// ── The master ──────────────────────────────────────────────────────────

it('lets a manager create a voucher type with its defaults, making a code from the name', function (): void {
    $this->actingAs(viUser($this->branch, 'isms_voucher_types.access', 'isms_voucher_types.create', 'isms_voucher_types.edit', 'isms_voucher_types.delete'));

    Livewire::test(ManageVoucherTypes::class)
        ->assertOk()
        ->callAction('create', [
            'name' => 'Birthday Treat',
            'is_balance_based' => false,
            'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE),
            'default_value' => 15,
            'maximum_discount' => 500,
            'minimum_purchase' => 0,
            'usage_limit' => 1,
            'validity_days' => 30,
            'is_stackable' => false,
            'is_active' => true,
            'sort_order' => 60,
        ])
        ->assertHasNoActionErrors();

    $type = VoucherType::where('name', 'Birthday Treat')->firstOrFail();
    expect($type->code)->toBe('birthday_treat')
        ->and((float) $type->default_value)->toBe(15.0)
        ->and($type->isPercentage())->toBeTrue()
        ->and($type->validity_days)->toBe(30);
});

it('refuses the voucher types page without its permission', function (): void {
    $this->actingAs(viUser($this->branch, 'isms_vouchers.access'));

    expect(VoucherTypeResource::canViewAny())->toBeFalse();
});

it('only deletes a voucher type no voucher uses', function (): void {
    $this->actingAs(viUser($this->branch, 'isms_voucher_types.access', 'isms_voucher_types.delete'));
    $unused = VoucherType::create(['name' => 'Spare', 'is_balance_based' => false]);
    $used = viDiscountType();
    Voucher::create(['code' => 'USED1', 'name' => 'x', 'voucher_type_id' => $used->id, 'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE)]);

    expect(VoucherTypeResource::canDelete($unused))->toBeTrue()
        ->and(VoucherTypeResource::canDelete($used))->toBeFalse();
});

it('fills a new voucher from the picked type\'s defaults', function (): void {
    $this->actingAs(viUser($this->branch, 'isms_vouchers.access', 'isms_vouchers.create'));
    $type = VoucherType::create([
        'name' => 'Ten Percent', 'is_balance_based' => false,
        'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE),
        'default_value' => 10, 'maximum_discount' => 250, 'usage_limit' => 3, 'validity_days' => 7,
    ]);

    Livewire::test(CreateVoucher::class)
        ->fillForm(['voucher_type_id' => $type->id])
        ->assertSchemaStateSet([
            'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE),
            'discount_value' => 10.0,
            'maximum_discount' => 250.0,
            'usage_limit' => 3,
            'valid_until' => now()->addDays(7)->toDateString(),
        ]);
});

// ── Issuing at the till ─────────────────────────────────────────────────

it('asks a cashier for an Administrator password before issuing', function (): void {
    viPassword('4321');
    $this->actingAs(viUser($this->branch));

    expect(Livewire::test(Pos::class)->instance()->voucherIssueMode())->toBe('password');

    $result = viCall('issueVoucher', ['voucher_type_id' => viDiscountType()->id, 'discount_type' => 'fixed', 'value' => 200], null, 1000);

    expect($result['ok'])->toBeFalse()
        ->and($result['approval_required'])->toBeTrue()
        ->and(Voucher::count())->toBe(0);
});

it('issues an approved voucher and hands it back applied to the cart', function (): void {
    viPassword('4321');
    $this->actingAs(viUser($this->branch));

    expect(viCall('verifyVoucherIssueApproval', '9999')['ok'])->toBeFalse();
    expect(viCall('verifyVoucherIssueApproval', '4321')['ok'])->toBeTrue();

    $result = viCall('issueVoucher', [
        'voucher_type_id' => viDiscountType()->id,
        'discount_type' => 'percentage',
        'value' => 10,
        'maximum_discount' => 50,
        'usage_limit' => 1,
        'code' => 'thanks-ada',
    ], null, 1000);

    expect($result['ok'])->toBeTrue()
        ->and($result['code'])->toBe('THANKS-ADA')
        ->and($result['discount'])->toBe(50.0)
        ->and($result['rule'])->toMatchArray(['type' => 'percentage', 'value' => 10.0, 'maximum' => 50.0]);

    $voucher = Voucher::where('code', 'THANKS-ADA')->firstOrFail();
    expect($voucher->voucher_type_id)->toBe(viDiscountType()->id)
        ->and($voucher->usage_limit)->toBe(1)
        ->and($voucher->notes)->toContain('approved by Ada Admin');

    // Usable at checkout exactly as the till was told.
    expect(app(VoucherService::class)->validate('THANKS-ADA', null, $this->branch->id, 1000)->id)->toBe($voucher->id);

    expect(AuditLogModel::where('action', 'pos.voucher.issued')->exists())->toBeTrue();

    // One approval, one voucher.
    $again = viCall('issueVoucher', ['voucher_type_id' => viDiscountType()->id, 'discount_type' => 'fixed', 'value' => 10], null, 1000);
    expect($again['approval_required'] ?? false)->toBeTrue();
});

it('issues a balance voucher with its value as the balance', function (): void {
    viPassword('4321');
    $this->actingAs(viUser($this->branch));
    viCall('verifyVoucherIssueApproval', '4321');

    $result = viCall('issueVoucher', ['voucher_type_id' => VoucherType::idOf(VoucherType::GIFT), 'value' => 300], null, 1000);

    expect($result['ok'])->toBeTrue()
        ->and($result['discount'])->toBe(300.0)
        ->and($result['rule']['type'])->toBe('balance');
    expect((float) Voucher::where('code', $result['code'])->value('remaining_balance'))->toBe(300.0);
});

it('does not accept a password of another category', function (): void {
    viPassword('1111', ApprovalPasswords::DISCOUNT);
    $this->actingAs(viUser($this->branch));

    $result = viCall('verifyVoucherIssueApproval', '1111');

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('cannot approve this');
});

it('keeps no voucher that the sale on screen could not use', function (): void {
    viPassword('4321');
    $this->actingAs(viUser($this->branch));
    viCall('verifyVoucherIssueApproval', '4321');

    $result = viCall('issueVoucher', ['voucher_type_id' => viDiscountType()->id, 'discount_type' => 'fixed', 'value' => 100, 'minimum_purchase' => 5000], null, 1000);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('minimum purchase')
        ->and(Voucher::count())->toBe(0);
});

it('refuses an inactive voucher type', function (): void {
    viPassword('4321');
    $this->actingAs(viUser($this->branch));
    viCall('verifyVoucherIssueApproval', '4321');
    viDiscountType()->update(['is_active' => false]);

    $result = viCall('issueVoucher', ['voucher_type_id' => viDiscountType()->id, 'discount_type' => 'fixed', 'value' => 100], null, 1000);

    expect($result['ok'])->toBeFalse()
        ->and(Voucher::count())->toBe(0);
});

it('lets whoever manages approval passwords issue without a prompt', function (): void {
    $this->actingAs(viUser($this->branch, 'pos.access', 'pos.checkout', 'pos.voucher', 'approval_passwords.access'));

    expect(Livewire::test(Pos::class)->instance()->voucherIssueMode())->toBe('direct');

    $result = viCall('issueVoucher', ['voucher_type_id' => viDiscountType()->id, 'discount_type' => 'fixed', 'value' => 150], null, 1000);

    expect($result['ok'])->toBeTrue()
        ->and($result['discount'])->toBe(150.0);
});

it('without approval passwords, only someone who may create vouchers can issue one', function (): void {
    setTenantSettings(['pos_approval_passwords_enabled' => false]);

    $this->actingAs(viUser($this->branch));
    expect(Livewire::test(Pos::class)->instance()->voucherIssueMode())->toBeNull();
    expect(viCall('issueVoucher', ['voucher_type_id' => viDiscountType()->id, 'discount_type' => 'fixed', 'value' => 150], null, 1000)['ok'])->toBeFalse();

    $this->actingAs(viUser($this->branch, 'pos.access', 'pos.checkout', 'pos.voucher', 'isms_vouchers.create'));
    expect(Livewire::test(Pos::class)->instance()->voucherIssueMode())->toBe('direct');
});

it('is not offered when vouchers are switched off', function (): void {
    setTenantSettings(['pos_vouchers_enabled' => false]);
    viPassword('4321');
    $this->actingAs(viUser($this->branch));

    expect(Livewire::test(Pos::class)->instance()->voucherIssueMode())->toBeNull();
});
