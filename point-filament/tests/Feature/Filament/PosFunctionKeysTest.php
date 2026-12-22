<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * The till's keys, the same for every business: F1 start billing, F2 the last
 * bill, F3 reprint a bill, F4 hold, F5 held bills, F6 clear the bill.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function functionKeysCashier(Branch $branch): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

it('lists the same function keys for every business', function (): void {
    $this->actingAs(functionKeysCashier(testBranch()));

    $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee('Start billing: back to the entry row, from anywhere')
        ->assertSee('Clear the bill · Ctrl+Z brings it back');
});

it('lets a T be typed at the touch till unless TA is on for the cashier', function (): void {
    $this->actingAs(functionKeysCashier(testBranch()));

    // The terminal's script reaches the page HTML-escaped, inside an attribute.
    $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee("(e.key === 't' || e.key === 'T') && this.canMarkAsTa");
});
