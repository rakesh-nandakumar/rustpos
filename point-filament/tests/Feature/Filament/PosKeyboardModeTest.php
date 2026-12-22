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
 * Keyboard billing (resources/views/filament/pos/keyboard/*) is a second
 * layout of the same POS component, chosen per device in the browser. These
 * cover what the server is responsible for: both layouts ship on the one page,
 * the keyboard behaviour is merged into the terminal component, the touch
 * layout's checkout sheet and receipt modal stand aside for it, and the
 * permission-gated parts of the keyboard layout follow the same grants as
 * their touch counterparts. The key handling itself is client-side Alpine.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function kbCashier(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: ['pos.access', 'pos.checkout']));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

it('ships the keyboard billing layout alongside the touch layout', function (): void {
    $this->actingAs(kbCashier(testBranch()));

    $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        // One component, two layouts: only the one in use is built.
        ->assertSee('<template x-if="keyboardMode">', false)
        ->assertSee('<template x-if="! keyboardMode">', false)
        // The behaviour is merged into posTerminal rather than run beside it.
        ->assertSee('withPosKeyboard', false)
        ->assertSee('function posKeyboard()', false)
        // The bill's entry row: its item cell owns its own Enter, so the
        // page-wide scan capture steps aside for it — a scan types straight
        // into it — and its quantity cell is how many of the next item.
        ->assertSee('data-kb-entry', false)
        ->assertSee('data-kb="search"', false)
        ->assertSee('data-scan-ignore', false)
        ->assertSee('data-kb="entry-qty"', false)
        // A line's product picture, small, beside its name when it has one.
        ->assertSee('<template x-if="kbLineImage(line)">', false)
        // The selected line's cost is kept in its own bounded strip above hints.
        ->assertSee('kbCostLabel(kbCostTarget)', false)
        ->assertSee('h-8 shrink-0 min-w-0', false)
        // The payment panel and its amount box.
        ->assertSee('data-kb="amount"', false)
        // The switch between the two, from the touch layout.
        ->assertSee('Switch to keyboard billing', false);
});

it('keeps the touch checkout sheet and receipt modal out of keyboard billing', function (): void {
    $this->actingAs(kbCashier(testBranch()));

    $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee('x-show="checkoutOpen && ! keyboardMode"', false)
        ->assertSee('x-show="saleCompleteOpen && ! keyboardMode"', false);
});

it('shows the TA invoice option above the scan-next prompt and updates this bill', function (): void {
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $user = kbCashier(testBranch(), 'pos.access', 'pos.checkout', 'isms_ta.mark_as_ta');
    $this->actingAs($user);

    $html = $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->getContent();
    $taControl = strpos($html, 'x-text="lastReceipt?.is_ta_invoice ?');
    $scanPrompt = strpos($html, 'Scan the next item to start a new bill.');

    expect(substr_count($html, 'x-text="lastReceipt?.is_ta_invoice ?'))->toBe(1)
        ->and($taControl)->not->toBeFalse()
        ->and($scanPrompt)->not->toBeFalse()
        ->and($taControl)->toBeLessThan($scanPrompt)
        ->and($html)->toContain('kbSetSaleTaStatus($event.target.checked)')
        ->and($html)->toContain(':checked="Boolean(lastReceipt?.is_ta_invoice ?? markAsTa)"')
        ->and($html)->toContain(':disabled="! lastReceipt?.invoice_id || taStatusSaving"')
        ->and($html)->toContain('x-show="! lastReceipt?.is_ta_invoice"')
        ->and($html)->toContain('x-if="canCheckout && cart.length > 0"')
        ->and($html)->toContain('markAsTa: true,')
        ->and($html)->not->toContain('Mark next bill as TA Invoice');
});

it('resets to the authorized TA default for the next sale without changing the saved local receipt status', function (): void {
    $this->actingAs(kbCashier(testBranch()));

    $html = $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('this.markAsTa = Boolean(this.canMarkAsTa);')
        ->and($html)->toContain('is_ta_invoice: Boolean(payload.is_ta_invoice)');
});

it('binds the shortcut handler to the terminal so its keys reach the component', function (): void {
    $this->actingAs(kbCashier(testBranch()));

    // Passed unbound, Alpine ran the handler with `this` as the window: F2,
    // F4 and F8 threw and Escape closed nothing. (The page's @script reaches
    // the browser JSON-encoded, so only quote-free fragments are compared.)
    $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee('this.onKeydown(e)', false)
        ->assertDontSee('this.onKeydown)', false);
});

it('opens tills in the layout Master Control sets for the tenant, touch until it says otherwise', function (): void {
    $this->actingAs(kbCashier(testBranch()));

    expect(app(PosSettings::class)->defaultLayout())->toBe('touch')
        ->and(Livewire::test(Pos::class)->viewData('defaultLayout'))->toBe('touch');

    setTenantSettings(['pos_default_layout' => 'keyboard']);

    expect(app(PosSettings::class)->defaultLayout())->toBe('keyboard')
        ->and(Livewire::test(Pos::class)->viewData('defaultLayout'))->toBe('keyboard');

    // Anything the terminal does not know reads as the default.
    setTenantSettings(['pos_default_layout' => 'grid']);

    expect(app(PosSettings::class)->defaultLayout())->toBe('touch');
});

it('stamps each change of the default layout, which tills compare their own choice against', function (): void {
    $this->actingAs(kbCashier(testBranch()));
    $this->travelTo(now()->startOfMinute());

    // Never changed: tills keep whatever their cashier picked.
    expect(app(PosSettings::class)->defaultLayoutChangedAt())->toBeNull();

    setTenantSettings(['pos_default_layout' => 'keyboard']);
    $first = app(PosSettings::class)->defaultLayoutChangedAt();

    expect($first)->toBe(now()->getTimestamp())
        ->and(Livewire::test(Pos::class)->viewData('defaultLayoutChangedAt'))->toBe($first);

    // Saving the same layout again, or any other POS setting, is not a change.
    $this->travel(5)->minutes();
    setTenantSettings(['pos_default_layout' => 'keyboard', 'pos_walkin_only' => true]);

    expect(app(PosSettings::class)->defaultLayoutChangedAt())->toBe($first);

    // A real change is — even one back to a layout it had before.
    setTenantSettings(['pos_default_layout' => 'touch']);
    $this->travel(5)->minutes();
    setTenantSettings(['pos_default_layout' => 'keyboard']);

    expect(app(PosSettings::class)->defaultLayoutChangedAt())->toBe(now()->getTimestamp())
        ->not->toBe($first);
});

it('offers the stock withdrawal shortcut in keyboard billing only to users the touch layout offers it to', function (): void {
    $branch = testBranch();

    $this->actingAs(kbCashier($branch));
    $this->get(tenantUrl('/app/pos'))->assertOk()->assertDontSee('Stock withdrawal', false);

    $this->actingAs(kbCashier($branch, 'pos.access', 'pos.checkout', 'pos.stock_withdrawal', 'pos_stock_withdrawals.access'));
    $this->get(tenantUrl('/app/pos'))->assertOk()->assertSee('Stock withdrawal', false);
});

it('shows the total stock, last price and cost price when something is searched or selected', function (): void {
    $this->actingAs(kbCashier(testBranch()));

    $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        // Keyboard billing's strip: the whole stock (every batch added up) and
        // the last price beside the cost price, for the result under the
        // cursor or the line selected on the bill.
        ->assertSee('kbStockLabel(kbCostTarget)', false)
        ->assertSee('kbLastPriceLabel(kbCostTarget)', false)
        ->assertSee('kbCostLabel(kbCostTarget)', false)
        // The lot picker both layouts share: the product's whole stock under
        // its title, and each batch's cost and last price under its price.
        ->assertSee('data-lot-total', false)
        ->assertSee('available in total across', false)
        ->assertSee('x-text="money(lot.cost_price)"', false)
        ->assertSee('x-text="money(lot.limit_price)"', false);
});
