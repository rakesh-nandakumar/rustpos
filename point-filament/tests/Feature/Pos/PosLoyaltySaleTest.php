<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Models\Customers\Customer;
use App\Models\Loyalty\LoyaltyEarnRule;
use App\Models\Loyalty\LoyaltyPointTransaction;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Sales\Invoice;
use App\Models\Sales\QueuedSale;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

/**
 * A till sale must post whatever the loyalty programme is set to. Two crashes
 * once parked every such sale for a manager (and failed the same sale online):
 * a walk-in sale under a programme that earns "when paid" handed a null
 * customer to the points ledger, and an earn rule could not be read at all.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    currentTestTenant()->settingsRow()->updateOrCreate([], ['pos' => ['loyalty_enabled' => true]]);
});

function plProgram(string $trigger): LoyaltyProgram
{
    return LoyaltyProgram::create([
        'name' => 'Rewards',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
        'earn_trigger' => $trigger,
    ]);
}

it('posts a walk-in sale under a programme that earns when paid', function (): void {
    plProgram(LoyaltyProgram::TRIGGER_PAID);

    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);

    $this->postJson(tenantUrl('pos/sales'), spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100))
        ->assertOk()
        ->assertJsonPath('status', 'posted');

    expect(QueuedSale::firstOrFail()->status)->toBe(QueuedSale::POSTED)
        ->and(Invoice::count())->toBe(1)
        ->and(LoyaltyPointTransaction::count())->toBe(0);
});

it('posts a customer sale that an earn rule applies to, and awards the points', function (string $trigger): void {
    $program = plProgram($trigger);

    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $customer = Customer::create(['business_name' => 'Loyal Customer', 'phone' => '0770000000', 'is_active' => true]);

    LoyaltyEarnRule::create([
        'uuid' => (string) Str::uuid(),
        'program_id' => $program->id,
        'name' => 'Double points',
        'scope_type' => LoyaltyEarnRule::SCOPE_PRODUCT,
        'scope_id' => $product->id,
        'mode' => LoyaltyEarnRule::MODE_MULTIPLIER,
        'multiplier' => 2,
        'is_active' => true,
    ]);

    $body = spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100);
    $body['payload']['customer_id'] = $customer->id;

    $this->postJson(tenantUrl('pos/sales'), $body)
        ->assertOk()
        ->assertJsonPath('status', 'posted');

    expect(LoyaltyPointTransaction::where('customer_id', $customer->id)->sum('points'))->toBeGreaterThan(0);
})->with([LoyaltyProgram::TRIGGER_INVOICED, LoyaltyProgram::TRIGGER_PAID]);
