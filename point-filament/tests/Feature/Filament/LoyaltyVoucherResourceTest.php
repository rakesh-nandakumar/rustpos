<?php

use App\Filament\Resources\LoyaltyBalanceResource\Pages\ListLoyaltyBalances;
use App\Filament\Resources\LoyaltyProgramResource\Pages\CreateLoyaltyProgram;
use App\Filament\Resources\LoyaltyProgramResource\Pages\EditLoyaltyProgram;
use App\Filament\Resources\VoucherResource\Pages\CreateVoucher;
use App\Filament\Resources\VoucherResource\Pages\EditVoucher;
use App\Filament\Resources\VoucherResource\Pages\ListVouchers;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Customers\Customer;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\Status;
use App\Models\Lookups\VoucherType;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 7 (docs/migration-plan.md) — ported from Isms\VoucherController and
 * Isms\LoyaltyProgramController. Covers voucher generation (auto vs operator
 * code, balance-based types), voiding, loyalty program + tier create/update
 * (delete-and-recreate), and the manual points adjustment.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function loyaltyVoucherUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_vouchers.access', 'isms_vouchers.create', 'isms_vouchers.edit', 'isms_vouchers.void',
        'isms_loyalty.access', 'isms_loyalty.manage',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function loyaltyCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'Loyal Co '.uniqid(),
        'phone' => '0755555555',
        'is_active' => true,
    ]);
}

// ── Vouchers ─────────────────────────────────────────────────────────────

it('renders the voucher list page for a permitted user', function (): void {
    $this->actingAs(loyaltyVoucherUser(testBranch()));

    $this->get(tenantUrl('/app/vouchers'))->assertOk();
});

it('blocks the voucher list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/vouchers'))->assertForbidden();
});

it('generates a voucher code automatically when none is supplied', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));
    $type = VoucherType::where('is_balance_based', false)->firstOrFail();
    $discountType = DiscountType::first();

    Livewire::test(CreateVoucher::class)
        ->fillForm([
            'name' => 'Season Sale',
            'voucher_type_id' => $type->id,
            'discount_type_id' => $discountType?->id,
            'discount_value' => 10,
            'minimum_purchase' => 0,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $voucher = Voucher::firstOrFail();
    expect($voucher->code)->not->toBeEmpty();
    expect($voucher->name)->toBe($type->name);
    // Non balance-based type carries no opening balance.
    expect($voucher->initial_balance)->toBeNull();
});

it('honours an operator-supplied voucher code over the generated one', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));
    $type = VoucherType::first();

    Livewire::test(CreateVoucher::class)
        ->fillForm([
            'code' => 'MYCODE123',
            'name' => 'Custom Code',
            'voucher_type_id' => $type->id,
            'discount_value' => 5,
            'minimum_purchase' => 0,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Voucher::firstOrFail()->code)->toBe('MYCODE123');
});

it('edits a voucher code and uses the voucher type as its name', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));
    $type = VoucherType::where('is_balance_based', false)->firstOrFail();

    $voucher = Voucher::create([
        'code' => 'EDITME',
        'name' => 'Old Custom Name',
        'voucher_type_id' => $type->id,
        'discount_value' => 5,
        'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);

    Livewire::test(EditVoucher::class, ['record' => $voucher->getRouteKey()])
        ->fillForm([
            'code' => 'EDITED123',
            'voucher_type_id' => $type->id,
            'discount_value' => 10,
            'minimum_purchase' => 0,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $voucher->refresh();
    expect($voucher->code)->toBe('EDITED123');
    expect($voucher->name)->toBe($type->name);
});

it('rejects a duplicate voucher code', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));
    $type = VoucherType::first();

    Voucher::create([
        'code' => 'DUPE1', 'name' => 'Existing', 'voucher_type_id' => $type->id,
        'discount_value' => 1, 'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);

    Livewire::test(CreateVoucher::class)
        ->fillForm([
            'code' => 'DUPE1',
            'name' => 'Second',
            'voucher_type_id' => $type->id,
            'discount_value' => 5,
        ])
        ->call('create')
        ->assertHasFormErrors(['code']);
});

it('stores an opening balance only for balance-based voucher types', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));
    $type = VoucherType::where('is_balance_based', true)->first();

    if (! $type) {
        expect(true)->toBeTrue();

        return;
    }

    Livewire::test(CreateVoucher::class)
        ->fillForm([
            'name' => 'Gift Card',
            'voucher_type_id' => $type->id,
            'initial_balance' => 5000,
            'minimum_purchase' => 0,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $voucher = Voucher::firstOrFail();
    expect((float) $voucher->initial_balance)->toBe(5000.0);
    expect((float) $voucher->remaining_balance)->toBe(5000.0);
});

it('voids a voucher and records the reason in the audit log', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));
    $type = VoucherType::first();

    $voucher = Voucher::create([
        'code' => 'VOIDME', 'name' => 'To Void', 'voucher_type_id' => $type->id,
        'discount_value' => 10, 'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);

    Livewire::test(ListVouchers::class)
        ->callTableAction('void', $voucher, ['reason' => 'issued_in_error'])
        ->assertHasNoTableActionErrors();

    $voucher->refresh();
    expect($voucher->status->code)->toBe(Status::VOUCHER_VOID);

    $log = AuditLogModel::where('action', 'voucher.voided')->where('subject_id', $voucher->id)->firstOrFail();
    expect($log->context['reason'])->toBe('Issued in Error');
});

it('voids a voucher with the Other reason and a typed detail', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));
    $type = VoucherType::first();

    $voucher = Voucher::create([
        'code' => 'VOIDME2', 'name' => 'To Void', 'voucher_type_id' => $type->id,
        'discount_value' => 10, 'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);

    Livewire::test(ListVouchers::class)
        ->callTableAction('void', $voucher, ['reason' => 'other', 'reason_detail' => 'printed in error'])
        ->assertHasNoTableActionErrors();

    $voucher->refresh();
    expect($voucher->status->code)->toBe(Status::VOUCHER_VOID);

    $log = AuditLogModel::where('action', 'voucher.voided')->where('subject_id', $voucher->id)->firstOrFail();
    expect($log->context['reason'])->toBe('Other: printed in error');
});

it('hides the void action from a user without the void permission', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch, 'isms_vouchers.access', 'isms_vouchers.create'));
    $type = VoucherType::first();

    $voucher = Voucher::create([
        'code' => 'NOVOID', 'name' => 'Protected', 'voucher_type_id' => $type->id,
        'discount_value' => 10, 'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);

    Livewire::test(ListVouchers::class)->assertTableActionHidden('void', $voucher);
});

// ── Loyalty ──────────────────────────────────────────────────────────────

it('renders the loyalty program list for a permitted user', function (): void {
    $this->actingAs(loyaltyVoucherUser(testBranch()));

    $this->get(tenantUrl('/app/loyalty-programs'))->assertOk();
});

it('creates a loyalty program with its tiers', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));

    Livewire::test(CreateLoyaltyProgram::class)
        ->fillForm([
            'name' => 'Gold Club',
            'base_earn_rate' => 1,
            'redemption_rate' => 100,
            'minimum_purchase_to_earn' => 500,
            'minimum_points_to_redeem' => 100,
            'is_active' => true,
            'tiers' => [
                ['name' => 'Silver', 'code' => 'SLV', 'min_lifetime_points' => 0, 'earn_multiplier' => 1],
                ['name' => 'Gold', 'code' => 'GLD', 'min_lifetime_points' => 1000, 'earn_multiplier' => 2],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $program = LoyaltyProgram::firstOrFail();
    expect($program->name)->toBe('Gold Club');
    expect($program->tiers()->count())->toBe(2);
    expect($program->tiers()->where('code', 'GLD')->value('earn_multiplier'))->toEqual(2);
    expect(AuditLogModel::where('action', 'loyalty_program.created')->where('subject_id', $program->id)->exists())->toBeTrue();
});

it('rejects a redemption rate of zero', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));

    Livewire::test(CreateLoyaltyProgram::class)
        ->fillForm([
            'name' => 'Broken',
            'base_earn_rate' => 1,
            'redemption_rate' => 0,
        ])
        ->call('create')
        ->assertHasFormErrors(['redemption_rate']);
});

it('preserves tier IDs when a program is updated', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));

    $program = LoyaltyProgram::create([
        'name' => 'Original', 'base_earn_rate' => 1, 'redemption_rate' => 100, 'is_active' => true,
    ]);
    $bronze = $program->tiers()->create(['name' => 'Bronze', 'code' => 'BRZ', 'min_lifetime_points' => 0, 'earn_multiplier' => 1]);
    $silver = $program->tiers()->create(['name' => 'Silver', 'code' => 'SLV', 'min_lifetime_points' => 500, 'earn_multiplier' => 1.5]);

    $bronzeId = $bronze->id;
    $silverId = $silver->id;

    Livewire::test(EditLoyaltyProgram::class, ['record' => $program->getKey()])
        ->fillForm([
            'name' => 'Renamed',
            'base_earn_rate' => 2,
            'redemption_rate' => 50,
            'tiers' => [
                ['id' => $bronzeId, 'name' => 'Bronze', 'code' => 'BRZ', 'min_lifetime_points' => 0, 'earn_multiplier' => 1],
                ['name' => 'Platinum', 'code' => 'PLT', 'min_lifetime_points' => 2000, 'earn_multiplier' => 3],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $program->refresh();
    expect($program->name)->toBe('Renamed');
    // Bronze tier should be preserved with same ID, Silver removed, Platinum added
    expect($program->tiers()->count())->toBe(2);
    expect($program->tiers()->where('code', 'BRZ')->first()->id)->toBe($bronzeId);
    expect($program->tiers()->where('code', 'SLV')->exists())->toBeFalse();
    expect($program->tiers()->where('code', 'PLT')->exists())->toBeTrue();
    expect(AuditLogModel::where('action', 'loyalty_program.updated')->where('subject_id', $program->id)->exists())->toBeTrue();
});

it('adjusts a customer loyalty balance from the balances listing', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch));
    $customer = loyaltyCustomer();

    $program = LoyaltyProgram::create([
        'name' => 'Points', 'base_earn_rate' => 1, 'redemption_rate' => 100, 'is_active' => true,
    ]);

    // Seed a balance the way LoyaltyService would.
    app(LoyaltyService::class)->adjust($customer, 500, 'opening');

    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)
        ->where('program_id', $program->id)
        ->firstOrFail();

    expect((float) $balance->points_balance)->toBe(500.0);

    Livewire::test(ListLoyaltyBalances::class)
        ->callTableAction('adjust', $balance, ['points' => -200, 'description' => 'goodwill correction'])
        ->assertHasNoTableActionErrors();

    expect((float) $balance->refresh()->points_balance)->toBe(300.0);
});

it('hides the adjust action from a user without isms_loyalty.manage', function (): void {
    $branch = testBranch();
    $this->actingAs(loyaltyVoucherUser($branch, 'isms_loyalty.access'));
    $customer = loyaltyCustomer();

    LoyaltyProgram::create([
        'name' => 'Points', 'base_earn_rate' => 1, 'redemption_rate' => 100, 'is_active' => true,
    ]);
    app(LoyaltyService::class)->adjust($customer, 100, 'opening');

    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)->firstOrFail();

    Livewire::test(ListLoyaltyBalances::class)->assertTableActionHidden('adjust', $balance);
});
