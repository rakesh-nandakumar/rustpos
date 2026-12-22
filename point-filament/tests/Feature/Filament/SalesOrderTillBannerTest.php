<?php

use App\Filament\Resources\SalesOrderResource\Pages\CreateSalesOrder;
use App\Filament\Resources\SalesOrderResource\Pages\ListSalesOrders;
use App\Models\Branch;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The order desk is told which till this device is connected to — or that
 * none is — before it keys a payment, on every sales order page.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function bannerUser(Branch $branch): User
{
    $user = userWithPermissions(
        'isms_sales_orders.access', 'isms_sales_orders.view', 'isms_sales_orders.view_all',
        'isms_sales_orders.create', 'isms_sales_orders.edit',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

it('warns on the order list when no till is connected on this device', function (): void {
    $branch = testBranch();
    $this->actingAs(bannerUser($branch));

    // A real request: panel render hooks are registered when the panel boots
    // (SetUpPanel middleware), which Livewire::test() never does.
    $this->get(ListSalesOrders::getUrl())
        ->assertOk()
        ->assertSee('No till connected on this device')
        ->assertSee('Connect a till');
});

it('names the connected till and its open shift on the order list', function (): void {
    $branch = testBranch();
    $this->actingAs(bannerUser($branch));
    openTestTill($branch, name: 'Counter Till 2');

    $this->get(ListSalesOrders::getUrl())
        ->assertOk()
        ->assertSee('Connected to till Counter Till 2')
        ->assertDontSee('Connect a till');
});

it('says the connected till has no shift open when it was closed', function (): void {
    $branch = testBranch();
    $this->actingAs(bannerUser($branch));
    $shift = openTestTill($branch, name: 'Counter Till 2');
    app(PosSessionService::class)->close($shift, closingBalance: 0);

    $this->get(ListSalesOrders::getUrl())
        ->assertOk()
        ->assertSee('Till Counter Till 2 is connected but its shift is not open');
});

it('hands the create terminal the till status so it can gate the advance sheet', function (): void {
    $branch = testBranch();
    $this->actingAs(bannerUser($branch));
    openTestTill($branch, name: 'Desk Till');

    $html = Livewire::test(CreateSalesOrder::class)->assertOk()->html();

    expect($html)->toContain('Connected to till Desk Till')
        ->and($html)->toContain('x-on:click="openAdvance()"');
});
