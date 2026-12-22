<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Filament\Resources\QueuedSaleResource;
use App\Filament\Resources\QueuedSaleResource\Pages\ListQueuedSales;
use App\Filament\Resources\QueuedSaleResource\Pages\ViewQueuedSale;
use App\Models\Inventory\StockAdjustment;
use App\Models\Sales\Invoice;
use App\Models\Sales\QueuedSale;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The manager's screen for till sales the server could not post: who can open
 * it, what it shows, the actions on it, and the alert that sends people to it.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // About the manager's screen, so the server must not heal the sale first
    // (QueuedSaleAutoResolutionTest covers that).
    config(['pos.auto_resolve_sync_issues' => false]);
});

/** A sale parked because the second till sold the last unit. */
function spParkedLastUnit($test, $branch): array
{
    $cashier = spCashier($branch);
    $test->actingAs($cashier);
    $session = spOpenShift($branch, 50);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    $line = spLine($product, qty: 1, price: 100);

    spSend($test, $session, [$line], 100);

    return [spSend($test, $session, [$line], 100), $cashier, $product];
}

it('renders the queue for a user who may see it', function (): void {
    $branch = testBranch();
    [$parked] = spParkedLastUnit($this, $branch);

    $this->actingAs(spManager($branch));

    $this->get(tenantUrl('/app/sale-sync-issues'))->assertOk();

    Livewire::test(ListQueuedSales::class)->assertCanSeeTableRecords([$parked]);
});

it('keeps the queue closed to a user without the access permission', function (): void {
    $branch = testBranch();
    spParkedLastUnit($this, $branch);

    $this->actingAs(spManager($branch, 'pos.access'));

    $this->get(tenantUrl('/app/sale-sync-issues'))->assertForbidden();
});

it('lists only the sales that need review by default', function (): void {
    $branch = testBranch();
    [$parked, $cashier, $product] = spParkedLastUnit($this, $branch);
    $posted = QueuedSale::where('status', QueuedSale::POSTED)->firstOrFail();

    $this->actingAs(spManager($branch));

    Livewire::test(ListQueuedSales::class)
        ->assertCanSeeTableRecords([$parked])
        ->assertCanNotSeeTableRecords([$posted])
        ->filterTable('status', QueuedSale::POSTED)
        ->assertCanSeeTableRecords([$posted])
        ->assertCanNotSeeTableRecords([$parked]);
});

it('shows the sale and what is wrong with it on its own page', function (): void {
    $branch = testBranch();
    [$parked] = spParkedLastUnit($this, $branch);

    $this->actingAs(spManager($branch));

    Livewire::test(ViewQueuedSale::class, ['record' => $parked->getKey()])
        ->assertSuccessful()
        ->assertSee('no longer available')
        ->assertSee('Total the customer paid');
});

it('resolves a sale from the screen with the missing stock added', function (): void {
    $branch = testBranch();
    [$parked] = spParkedLastUnit($this, $branch);

    $this->actingAs(spManager($branch));

    Livewire::test(ListQueuedSales::class)
        ->callTableAction('resolve', $parked, data: [
            'fix_stock' => true,
            'note' => 'Counted the shelf; it was sold.',
        ])
        ->assertHasNoTableActionErrors();

    expect($parked->refresh()->status)->toBe(QueuedSale::RESOLVED)
        ->and($parked->invoice_id)->not->toBeNull()
        ->and(Invoice::count())->toBe(2)
        ->and(StockAdjustment::count())->toBe(1);
});

it('keeps the sale in the queue when the screen cannot post it', function (): void {
    $branch = testBranch();
    [$parked] = spParkedLastUnit($this, $branch);

    $this->actingAs(spManager($branch));

    // "Add the missing stock first" is on by default; with it switched off
    // there is still nothing to sell, so the sale is refused again.
    Livewire::test(ListQueuedSales::class)
        ->callTableAction('resolve', $parked, data: ['fix_stock' => false, 'note' => 'switched the stock fix off']);

    expect($parked->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and(Invoice::count())->toBe(1);
});

it('cancels a sale from the screen and needs a reason to do it', function (): void {
    $branch = testBranch();
    [$parked] = spParkedLastUnit($this, $branch);

    $this->actingAs(spManager($branch));

    Livewire::test(ListQueuedSales::class)
        ->callTableAction('void', $parked, data: ['reason' => ''])
        ->assertHasTableActionErrors(['reason' => 'required']);

    expect($parked->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW);

    Livewire::test(ListQueuedSales::class)
        ->callTableAction('void', $parked, data: ['reason' => 'Goods came back.'])
        ->assertHasNoTableActionErrors();

    expect($parked->refresh()->status)->toBe(QueuedSale::VOIDED);
});

it('hides the actions from someone who can only look', function (): void {
    $branch = testBranch();
    [$parked] = spParkedLastUnit($this, $branch);

    $this->actingAs(spManager($branch, 'pos_sync_issues.access'));

    Livewire::test(ListQueuedSales::class)
        ->assertTableActionHidden('resolve', $parked)
        ->assertTableActionHidden('void', $parked)
        ->assertTableActionHidden('retry', $parked);
});

it('tells the managers who can resolve it, and nobody else, when a sale is parked', function (): void {
    $branch = testBranch();
    $manager = spManager($branch);
    $viewer = spManager($branch, 'pos_sync_issues.access');
    $bystander = spManager($branch, 'pos.access');

    spParkedLastUnit($this, $branch);

    $titles = fn ($user): array => $user->fresh()->notifications
        ->map(fn ($n) => $n->data['title'] ?? null)->all();

    expect($titles($manager))->toContain('A till sale needs review')
        ->and($titles($viewer))->toBe([])
        ->and($titles($bystander))->toBe([]);
});

it('counts the sales waiting in the sidebar badge', function (): void {
    $branch = testBranch();
    spParkedLastUnit($this, $branch);

    $this->actingAs(spManager($branch));
    expect(QueuedSaleResource::getNavigationBadge())->toBe('1');

    $this->actingAs(spManager($branch, 'pos.access'));
    expect(QueuedSaleResource::getNavigationBadge())->toBeNull();
});
