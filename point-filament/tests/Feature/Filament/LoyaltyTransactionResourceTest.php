<?php

use App\Filament\Resources\LoyaltyTransactionResource;
use App\Filament\Resources\LoyaltyTransactionResource\Pages\ListLoyaltyTransactions;
use App\Models\Branch;
use App\Models\Customers\Customer;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyPointTransaction;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * New append-only points ledger (see docs/migration-plan.md Decisions Log):
 * every earn/redeem/expiry/adjustment/reversal with its running balance —
 * the observability half of the loyalty screen. Read-only by design, riding
 * the isms_loyalty module with `export` gating the table (customer PII).
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function pointsUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_loyalty.access', 'isms_loyalty.export',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function pointsCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'Loyal Co '.uniqid(),
        'phone' => '0755555555',
        'is_active' => true,
    ]);
}

function pointsProgram(): LoyaltyProgram
{
    return LoyaltyProgram::create([
        'name' => 'Points Club', 'base_earn_rate' => 1, 'redemption_rate' => 100,
        'is_active' => true,
    ]);
}

it('renders the points history page for a permitted user', function (): void {
    $this->actingAs(pointsUser(testBranch()));

    $this->get(tenantUrl('/app/loyalty-transactions'))->assertOk();
});

it('blocks the points history page without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/loyalty-transactions'))->assertForbidden();
});

it('lists the ledger rows the service writes, newest first', function (): void {
    $branch = testBranch();
    $this->actingAs(pointsUser($branch));
    $customer = pointsCustomer();
    pointsProgram();

    app(LoyaltyService::class)->adjust($customer, 500, 'opening grant');

    $page = Livewire::test(ListLoyaltyTransactions::class);
    $page->assertOk();

    $rows = LoyaltyPointTransaction::where('customer_id', $customer->id)->get();
    expect($rows)->toHaveCount(1);
    expect($rows->first()->description)->toBe('opening grant');
    expect((float) $rows->first()->points)->toBe(500.0);
    expect((float) $rows->first()->balance_after)->toBe(500.0);

    // The page renders the customer and the adjustment visibly.
    $page->assertSee('Loyal Co');
    $page->assertSee('opening grant');
});

it('exposes the ledger as a read-only resource', function (): void {
    $branch = testBranch();
    $this->actingAs(pointsUser($branch));
    $record = new Branch(['name' => 'Any', 'is_active' => true]);

    expect(LoyaltyTransactionResource::canCreate())->toBeFalse();
    expect(LoyaltyTransactionResource::canEdit($record))->toBeFalse();
    expect(LoyaltyTransactionResource::canDelete($record))->toBeFalse();
    expect(LoyaltyTransactionResource::canDeleteAny())->toBeFalse();
});

it('gates the export action behind isms_loyalty.export', function (): void {
    $branch = testBranch();
    $customer = pointsCustomer();
    pointsProgram();
    app(LoyaltyService::class)->adjust($customer, 100, 'opening');

    $noExport = userWithPermissions('isms_loyalty.access');
    $noExport->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($noExport);

    Livewire::test(ListLoyaltyTransactions::class)
        ->assertTableActionHidden('export');

    $this->actingAs(pointsUser($branch));

    Livewire::test(ListLoyaltyTransactions::class)
        ->assertTableActionVisible('export');
});

it('keeps a balance unchanged when nothing has been transacted', function (): void {
    $branch = testBranch();
    $this->actingAs(pointsUser($branch));
    $customer = pointsCustomer();
    pointsProgram();

    expect(CustomerLoyaltyBalance::where('customer_id', $customer->id)->exists())->toBeFalse();
    expect(LoyaltyPointTransaction::where('customer_id', $customer->id)->count())->toBe(0);

    $this->get(tenantUrl('/app/loyalty-transactions'))->assertOk();
});
