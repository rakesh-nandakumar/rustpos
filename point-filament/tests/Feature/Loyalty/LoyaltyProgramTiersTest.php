<?php

use App\Filament\Resources\LoyaltyProgramResource\Pages\CreateLoyaltyProgram;
use App\Filament\Resources\LoyaltyProgramResource\Pages\EditLoyaltyProgram;
use App\Models\Branch;
use App\Models\Customers\Customer;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/Helpers.php';

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function loyaltyTierUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_loyalty.access', 'isms_loyalty.manage',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

test('edit keeps tier ids and members tier assignment', function () {
    $branch = testBranch();
    $this->actingAs(loyaltyTierUser($branch));

    // Create program with tiers
    Livewire::test(CreateLoyaltyProgram::class)
        ->fillForm([
            'name' => 'Test Program',
            'base_earn_rate' => 1,
            'redemption_rate' => 100,
            'minimum_purchase_to_earn' => 0,
            'minimum_points_to_redeem' => 0,
            'is_active' => true,
            'earn_trigger' => 'paid',
            'tiers' => [
                ['name' => 'Silver', 'code' => 'SLV', 'min_lifetime_points' => 0, 'earn_multiplier' => 1, 'color' => 'gray'],
                ['name' => 'Gold', 'code' => 'GLD', 'min_lifetime_points' => 1000, 'earn_multiplier' => 2, 'color' => 'yellow'],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $program = LoyaltyProgram::firstOrFail();
    $silverTier = $program->tiers()->where('code', 'SLV')->first();
    $goldTier = $program->tiers()->where('code', 'GLD')->first();

    // Create customer and assign to Gold tier
    $customer = loyaltyTestCustomer();
    app(LoyaltyService::class)->adjust($customer, 1500, 'opening balance');

    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)->first();
    $balance->update(['tier_id' => $goldTier->id]);

    $originalTierId = $balance->tier_id;

    // Edit program - tiers should be preserved, not deleted and recreated
    Livewire::test(EditLoyaltyProgram::class, ['record' => $program->getKey()])
        ->fillForm([
            'name' => 'Renamed Program',
            'base_earn_rate' => 2,
            'redemption_rate' => 50,
            'tiers' => [
                ['id' => $silverTier->id, 'name' => 'Silver', 'code' => 'SLV', 'min_lifetime_points' => 0, 'earn_multiplier' => 1, 'color' => 'gray'],
                ['id' => $goldTier->id, 'name' => 'Gold', 'code' => 'GLD', 'min_lifetime_points' => 1000, 'earn_multiplier' => 2, 'color' => 'yellow'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $program->refresh();
    $balance->refresh();

    // Tier IDs should be the same
    expect($program->tiers()->where('code', 'SLV')->first()->id)->toBe($silverTier->id);
    expect($program->tiers()->where('code', 'GLD')->first()->id)->toBe($goldTier->id);

    // Customer tier assignment should be preserved
    expect($balance->tier_id)->toBe($originalTierId);
});

test('overlapping second active program is refused', function () {
    $branch = testBranch();
    $this->actingAs(loyaltyTierUser($branch));

    // Create first active program
    Livewire::test(CreateLoyaltyProgram::class)
        ->fillForm([
            'name' => 'First Program',
            'base_earn_rate' => 1,
            'redemption_rate' => 100,
            'minimum_purchase_to_earn' => 0,
            'minimum_points_to_redeem' => 0,
            'is_active' => true,
            'started_at' => now()->subDays(10)->format('Y-m-d'),
            'ended_at' => now()->addDays(10)->format('Y-m-d'),
            'earn_trigger' => 'paid',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    // Try to create overlapping second active program
    Livewire::test(CreateLoyaltyProgram::class)
        ->fillForm([
            'name' => 'Second Program',
            'base_earn_rate' => 1,
            'redemption_rate' => 100,
            'minimum_purchase_to_earn' => 0,
            'minimum_points_to_redeem' => 0,
            'is_active' => true,
            'started_at' => now()->subDays(5)->format('Y-m-d'),
            'ended_at' => now()->addDays(15)->format('Y-m-d'),
            'earn_trigger' => 'paid',
        ])
        ->call('create')
        ->assertHasFormErrors(['started_at']);
});

test('removed tier on edit nulls customer tier assignment', function () {
    $branch = testBranch();
    $this->actingAs(loyaltyTierUser($branch));

    // Create program with tiers
    Livewire::test(CreateLoyaltyProgram::class)
        ->fillForm([
            'name' => 'Test Program',
            'base_earn_rate' => 1,
            'redemption_rate' => 100,
            'minimum_purchase_to_earn' => 0,
            'minimum_points_to_redeem' => 0,
            'is_active' => true,
            'earn_trigger' => 'paid',
            'tiers' => [
                ['name' => 'Silver', 'code' => 'SLV', 'min_lifetime_points' => 0, 'earn_multiplier' => 1, 'color' => 'gray'],
                ['name' => 'Gold', 'code' => 'GLD', 'min_lifetime_points' => 1000, 'earn_multiplier' => 2, 'color' => 'yellow'],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $program = LoyaltyProgram::firstOrFail();
    $goldTier = $program->tiers()->where('code', 'GLD')->first();

    // Create customer and assign to Gold tier
    $customer = loyaltyTestCustomer();
    app(LoyaltyService::class)->adjust($customer, 1500, 'opening balance');

    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)->first();
    $balance->update(['tier_id' => $goldTier->id]);

    // Edit program - remove Gold tier
    $silverTier = $program->tiers()->where('code', 'SLV')->first();
    Livewire::test(EditLoyaltyProgram::class, ['record' => $program->getKey()])
        ->fillForm([
            'name' => 'Renamed Program',
            'base_earn_rate' => 2,
            'redemption_rate' => 50,
            'tiers' => [
                ['id' => $silverTier->id, 'name' => 'Silver', 'code' => 'SLV', 'min_lifetime_points' => 0, 'earn_multiplier' => 1, 'color' => 'gray'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $balance->refresh();

    // Customer tier should be null (nullOnDelete)
    expect($balance->tier_id)->toBeNull();
});

test('new tier added on edit is persisted', function () {
    $branch = testBranch();
    $this->actingAs(loyaltyTierUser($branch));

    // Create program with one tier
    Livewire::test(CreateLoyaltyProgram::class)
        ->fillForm([
            'name' => 'Test Program',
            'base_earn_rate' => 1,
            'redemption_rate' => 100,
            'minimum_purchase_to_earn' => 0,
            'minimum_points_to_redeem' => 0,
            'is_active' => true,
            'earn_trigger' => 'paid',
            'tiers' => [
                ['name' => 'Silver', 'code' => 'SLV', 'min_lifetime_points' => 0, 'earn_multiplier' => 1, 'color' => 'gray'],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $program = LoyaltyProgram::firstOrFail();
    $silverTier = $program->tiers()->where('code', 'SLV')->first();

    // Edit program - add Gold tier
    Livewire::test(EditLoyaltyProgram::class, ['record' => $program->getKey()])
        ->fillForm([
            'name' => 'Renamed Program',
            'base_earn_rate' => 2,
            'redemption_rate' => 50,
            'tiers' => [
                ['id' => $silverTier->id, 'name' => 'Silver', 'code' => 'SLV', 'min_lifetime_points' => 0, 'earn_multiplier' => 1, 'color' => 'gray'],
                ['name' => 'Gold', 'code' => 'GLD', 'min_lifetime_points' => 1000, 'earn_multiplier' => 2, 'color' => 'yellow'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $program->refresh();

    // Should have 2 tiers now
    expect($program->tiers()->count())->toBe(2);
    expect($program->tiers()->where('code', 'GLD')->exists())->toBeTrue();
});
