<?php

use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PosSettings;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The touch layout's checkout sheet comes in two shapes, by tenant (Master
 * Control → POS → "Checkout keypad"): wide, with taking the money in a column
 * of its own around an amount keypad — or the one narrow column it used to be,
 * the amount typed and Exact filling in what is owed. The sheet's markup is
 * drawn by Blade, so the server decides which one a till gets.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function keypadCashier(Branch $branch): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

it('gives the touch checkout its keypad until Master Control turns it off', function (): void {
    $this->actingAs(keypadCashier(testBranch()));

    expect(app(PosSettings::class)->checkoutKeypad())->toBeTrue()
        ->and(Livewire::test(Pos::class)->viewData('checkoutKeypad'))->toBeTrue();

    setTenantSettings(['pos_checkout_keypad' => false]);

    expect(app(PosSettings::class)->checkoutKeypad())->toBeFalse()
        ->and(Livewire::test(Pos::class)->viewData('checkoutKeypad'))->toBeFalse();
});

it('prefills exact cash only when received-amount confirmation is disabled', function (): void {
    $this->actingAs(keypadCashier(testBranch()));

    expect(app(PosSettings::class)->requireCashReceivedConfirmation())->toBeTrue()
        ->and(Livewire::test(Pos::class)->viewData('cashReceivedConfirmationRequired'))->toBeTrue();

    setTenantSettings(['pos_require_cash_received_confirmation' => false]);

    expect(app(PosSettings::class)->requireCashReceivedConfirmation())->toBeFalse()
        ->and(Livewire::test(Pos::class)->viewData('cashReceivedConfirmationRequired'))->toBeFalse();

    $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee('cashReceivedConfirmationRequired: false', false)
        ->assertSee("activeMethod === 'cash' && ! cashReceivedConfirmationRequired", false)
        ->assertSee('Exact cash is filled in with the amount owed.', false);
});

it('draws the wide checkout with the keypad, the order notes closing the left-hand column', function (): void {
    $this->actingAs(keypadCashier(testBranch()));

    $html = $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee('lg:max-w-5xl', false)
        ->assertSee('lg:grid lg:grid-cols-2', false)
        ->assertSee('x-on:click="pmKey(', false)
        ->assertSee('x-on:click="tenderQuick(remaining)"', false)
        ->assertDontSee('x-on:click="pmAmount = remaining.toFixed(2)"', false)
        ->getContent();

    expect(substr_count($html, 'Add a note to this sale'))->toBe(1)
        ->and(strpos($html, 'Add a note to this sale'))->toBeLessThan(strpos($html, 'Enter Amount Paid'));
});

it('draws the one-column checkout without the keypad, payment before the order notes', function (): void {
    $this->actingAs(keypadCashier(testBranch()));
    setTenantSettings(['pos_checkout_keypad' => false]);

    $html = $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertDontSee('lg:max-w-5xl', false)
        ->assertDontSee('lg:grid lg:grid-cols-2', false)
        ->assertDontSee('x-on:click="pmKey(', false)
        ->assertDontSee('x-on:click="tenderQuick(', false)
        ->assertSee('x-on:click="pmAmount = remaining.toFixed(2)"', false)
        ->getContent();

    expect(substr_count($html, 'Add a note to this sale'))->toBe(1)
        ->and(strpos($html, 'Enter Amount Paid'))->toBeLessThan(strpos($html, 'Add a note to this sale'));
});
