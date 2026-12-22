<?php

use App\Filament\Resources\CustomerResource\Pages\ViewCustomer;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Loyalty\LoyaltyTier;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use App\Services\PosSettings;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/Helpers.php';

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function customerUser(Branch $branch, string ...$permissions): \App\Models\User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_customers.access', 'isms_customers.view',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}



test('renders loyalty section when loyalty is enabled', function () {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    // Enable loyalty
    currentTestTenant()->settingsRow()->updateOrCreate([], [
        'pos' => ['loyalty_enabled' => true],
    ]);

    $customer = loyaltyTestCustomer();

    Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
        ->assertOk()
        ->assertSee('Loyalty & benefits');
});

test('hides loyalty section when loyalty is disabled', function () {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    // Disable loyalty
    currentTestTenant()->settingsRow()->updateOrCreate([], [
        'pos' => ['loyalty_enabled' => false],
    ]);

    $customer = loyaltyTestCustomer();

    Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
        ->assertOk()
        ->assertDontSee('Loyalty & benefits');
});

test('shows tier badge when customer has tier', function () {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    currentTestTenant()->settingsRow()->updateOrCreate([], [
        'pos' => ['loyalty_enabled' => true],
    ]);

    $customer = loyaltyTestCustomer();
    $program = LoyaltyProgram::create([
        'name' => 'Test Program',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
    ]);

    $tier = LoyaltyTier::create([
        'program_id' => $program->id,
        'name' => 'Gold',
        'code' => 'GLD',
        'min_lifetime_points' => 0,
        'earn_multiplier' => 1,
        'color' => 'yellow',
    ]);

    $balance = CustomerLoyaltyBalance::create([
        'customer_id' => $customer->id,
        'program_id' => $program->id,
        'tier_id' => $tier->id,
        'points_balance' => 100,
        'lifetime_points' => 100,
    ]);

    Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
        ->assertOk()
        ->assertSee('Gold');
});

test('shows points balance', function () {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    currentTestTenant()->settingsRow()->updateOrCreate([], [
        'pos' => ['loyalty_enabled' => true],
    ]);

    $customer = loyaltyTestCustomer();
    $program = LoyaltyProgram::create([
        'name' => 'Test Program',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
    ]);

    $balance = CustomerLoyaltyBalance::create([
        'customer_id' => $customer->id,
        'program_id' => $program->id,
        'points_balance' => 500.50,
        'lifetime_points' => 1000,
    ]);

    Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
        ->assertOk()
        ->assertSee('500.50');
});

test('shows lifetime points', function () {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    currentTestTenant()->settingsRow()->updateOrCreate([], [
        'pos' => ['loyalty_enabled' => true],
    ]);

    $customer = loyaltyTestCustomer();
    $program = LoyaltyProgram::create([
        'name' => 'Test Program',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
    ]);

    $balance = CustomerLoyaltyBalance::create([
        'customer_id' => $customer->id,
        'program_id' => $program->id,
        'points_balance' => 100,
        'lifetime_points' => 2500.75,
    ]);

    Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
        ->assertOk()
        ->assertSee('2500.75');
});

test('shows expiring points within 30 days', function () {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    currentTestTenant()->settingsRow()->updateOrCreate([], [
        'pos' => ['loyalty_enabled' => true],
    ]);

    $customer = loyaltyTestCustomer();
    $program = LoyaltyProgram::create([
        'name' => 'Test Program',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'points_validity_days' => 365,
        'is_active' => true,
    ]);

    $balance = CustomerLoyaltyBalance::create([
        'customer_id' => $customer->id,
        'program_id' => $program->id,
        'points_balance' => 100,
        'lifetime_points' => 100,
    ]);

    // Create a transaction expiring in 15 days
    DB::table('loyalty_point_transactions')->insert([
        'customer_id' => $customer->id,
        'program_id' => $program->id,
        'loyalty_transaction_type_id' => DB::table('loyalty_transaction_types')->where('code', 'earn')->value('id'),
        'points' => 50,
        'balance_after' => 150,
        'expires_at' => now()->addDays(15)->toDateString(),
        'description' => 'Test earn',
        'is_reversed' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
        ->assertOk()
        ->assertSee('Expiring in 30 days');
});

test('shows store credit available', function () {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    currentTestTenant()->settingsRow()->updateOrCreate([], [
        'pos' => ['loyalty_enabled' => true],
    ]);

    $customer = loyaltyTestCustomer();

    // Add store credit
    app(\App\Services\CustomerCreditService::class)->credit($customer, 500, null);

    Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
        ->assertOk()
        ->assertSee('500.00');
});

test('renders loyalty tab with transaction history', function () {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    currentTestTenant()->settingsRow()->updateOrCreate([], [
        'pos' => ['loyalty_enabled' => true],
    ]);

    $customer = loyaltyTestCustomer();
    $program = LoyaltyProgram::create([
        'name' => 'Test Program',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
    ]);

    $balance = CustomerLoyaltyBalance::create([
        'customer_id' => $customer->id,
        'program_id' => $program->id,
        'points_balance' => 100,
        'lifetime_points' => 100,
    ]);

    Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
        ->assertOk()
        ->assertSee('Loyalty');
});
