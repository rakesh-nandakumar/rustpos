<?php

use App\Filament\Resources\TillSessionResource;
use App\Filament\Resources\TillSessionResource\Pages\ListTillSessions;
use App\Filament\Resources\TillSessionResource\Pages\ViewTillSession;
use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\Lookups\CashMovementReason;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Services\TillHistoryService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Till History: every till session, open or closed, with its open-to-close
 * activity, printable per session (80mm / A4 / PDF) and reportable for a
 * date range.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/**
 * A branch, a signed-in user holding the given permissions there, and a till.
 *
 * @return array{0: Branch, 1: Till}
 */
function tillHistorySetup(string ...$permissions): array
{
    $branch = testBranch();
    $user = userWithPermissions(...$permissions);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    test()->actingAs($user);

    $till = Till::create(['identifier' => 'T-HIST', 'name' => 'Front Till', 'branch_id' => $branch->id, 'is_active' => true]);

    return [$branch, $till];
}

/**
 * A closed shift: 100 float, 40 paid in, 25 paid out, counted 110 against
 * 115 expected — a 5 shortage with a reason.
 */
function closedTillSession(Branch $branch, Till $till): PosSession
{
    $sessions = app(PosSessionService::class);
    $movements = app(CashMovementService::class);
    $reason = CashMovementReason::where('is_active', true)->firstOrFail();

    $session = $sessions->open(branchId: $branch->id, tillId: $till->id, openingBalance: 100);
    $movements->cashIn($session, 40, 'float top-up');
    $movements->withdraw($session, 25, $reason->id, 'bought milk');

    return $sessions->close($session->fresh(), 110, 'counted twice', 'other');
}

it('renders Till History for a user with cash-movement access', function (): void {
    tillHistorySetup('pos_cash_movements.access');

    $this->get(tenantUrl('/app/till-sessions'))->assertOk();
});

it('blocks Till History without cash-movement access', function (): void {
    tillHistorySetup('pos.access');

    $this->get(tenantUrl('/app/till-sessions'))->assertForbidden();
});

it('lists open and closed sessions with their cash totals', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    $closed = closedTillSession($branch, $till);
    $open = app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 110);
    app(CashMovementService::class)->cashIn($open, 15, 'change');

    Livewire::test(ListTillSessions::class)
        ->assertCanSeeTableRecords([$closed, $open])
        ->assertTableColumnStateSet('state', 'Closed', $closed)
        ->assertTableColumnStateSet('state', 'Open', $open)
        ->assertTableColumnStateSet('cash_in_total', 40, $closed)
        ->assertTableColumnStateSet('cash_out_total', 25, $closed)
        ->assertTableColumnStateSet('expected', 115.0, $closed)
        ->assertTableColumnStateSet('variance', '-5.00', $closed)
        // An open till shows its running expected cash.
        ->assertTableColumnStateSet('expected', 125.0, $open);
});

it('filters sessions by the date range they were opened in', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    $otherTill = Till::create(['identifier' => 'T-HIST-2', 'name' => 'Back Till', 'branch_id' => $branch->id, 'is_active' => true]);

    $today = closedTillSession($branch, $till);
    $old = closedTillSession($branch, $otherTill);
    $old->forceFill(['opened_at' => now()->subMonths(2), 'closed_at' => now()->subMonths(2)->addHours(8)])->save();

    Livewire::test(ListTillSessions::class)
        ->filterTable('date', ['range' => 'today'])
        ->assertCanSeeTableRecords([$today])
        ->assertCanNotSeeTableRecords([$old])
        ->filterTable('date', ['range' => 'custom', 'from' => now()->subMonths(3)->toDateString(), 'to' => now()->toDateString()])
        ->assertCanSeeTableRecords([$today, $old]);
});

it('opens on every session ever run, not just today\'s, newest first', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    // One till per session: reopening a till is held to its previous closing
    // balance, which is not what is being tested here.
    $tills = [$till];
    foreach (range(2, 5) as $n) {
        $tills[] = Till::create(['identifier' => "T-HIST-{$n}", 'name' => "Till {$n}", 'branch_id' => $branch->id, 'is_active' => true]);
    }

    // Created out of order on purpose, so "newest first" can only come from
    // the sort and never from the order the rows happened to be inserted in.
    $twoMonthsAgo = closedTillSession($branch, $tills[0]);
    $twoMonthsAgo->forceFill(['opened_at' => now()->subMonths(2), 'closed_at' => now()->subMonths(2)->addHours(8)])->save();

    $today = closedTillSession($branch, $tills[1]);

    $lastYear = closedTillSession($branch, $tills[2]);
    $lastYear->forceFill(['opened_at' => now()->subYear(), 'closed_at' => now()->subYear()->addHours(8)])->save();

    $yesterday = closedTillSession($branch, $tills[3]);
    $yesterday->forceFill(['opened_at' => now()->subDay(), 'closed_at' => now()->subDay()->addHours(8)])->save();

    // An open shift is the most recent of all: it started last.
    $open = app(PosSessionService::class)->open(branchId: $branch->id, tillId: $tills[4]->id, openingBalance: 50);

    Livewire::test(ListTillSessions::class)
        // Nothing is dropped for being old ...
        ->assertCanSeeTableRecords([$open, $today, $yesterday, $twoMonthsAgo, $lastYear])
        // ... and the order is latest to oldest.
        ->assertCanSeeTableRecords([$open, $today, $yesterday, $twoMonthsAgo, $lastYear], inOrder: true);
});

it('still lets Till History be narrowed to a range, and widened back to everything', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    $otherTill = Till::create(['identifier' => 'T-HIST-2', 'name' => 'Back Till', 'branch_id' => $branch->id, 'is_active' => true]);

    $today = closedTillSession($branch, $till);
    $old = closedTillSession($branch, $otherTill);
    $old->forceFill(['opened_at' => now()->subMonths(2), 'closed_at' => now()->subMonths(2)->addHours(8)])->save();

    Livewire::test(ListTillSessions::class)
        ->assertCanSeeTableRecords([$today, $old])
        ->filterTable('date', ['range' => 'today'])
        ->assertCanSeeTableRecords([$today])
        ->assertCanNotSeeTableRecords([$old])
        ->filterTable('date', ['range' => 'this_year'])
        ->assertCanSeeTableRecords([$today])
        ->filterTable('date', ['range' => 'all'])
        ->assertCanSeeTableRecords([$today, $old]);
});

it('keeps Today as the date default everywhere except where a screen asks for All Time', function (): void {
    // Reports (and the cash movement ledger) are about a period: no "All Time",
    // and a blank state still means today.
    expect(ReportDateRange::options())->not->toHaveKey('all')
        ->and(ReportDateRange::options())->not->toHaveKey('selected_date')
        ->and(ReportDateRange::bounds([]))->not->toBeNull()
        ->and(ReportDateRange::describe([]))->toBe('Today');

    // A history that opts in gets the extra preset, first in the list, and an
    // explicit "all" applies no window at all.
    expect(array_key_first(ReportDateRange::options(withAll: true)))->toBe('all')
        ->and(ReportDateRange::options(withAll: true))->toHaveKeys(['all', 'today', 'custom'])
        ->and(ReportDateRange::bounds(['range' => 'all']))->toBeNull()
        ->and(ReportDateRange::describe(['range' => 'all']))->toBe('All Time');

    // Applied to a query, "all" leaves it exactly as it was.
    $query = PosSession::query();
    expect(ReportDateRange::apply($query, ['range' => 'all'], 'pos_sessions.opened_at')->toSql())
        ->toBe(PosSession::query()->toSql());
});

it('builds the open-to-close activity log with a running drawer balance', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    $session = closedTillSession($branch, $till);
    $activity = app(TillHistoryService::class)->activity($session->fresh());

    expect(array_column($activity, 'label'))->toBe(['Till opened', 'Cash in', 'Cash out', 'Till closed'])
        ->and(array_column($activity, 'balance'))->toBe([100.0, 140.0, 115.0, 110.0])
        ->and($activity[3]['detail'])->toContain('short by 5.00');
});

it('shows the session detail page with its activity', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    $session = closedTillSession($branch, $till);

    Livewire::test(ViewTillSession::class, ['record' => $session->getRouteKey()])
        ->assertOk()
        ->assertSee('Till opened')
        ->assertSee('bought milk')
        ->assertSee('Till closed');
});

it('prints a closed session as the 80mm closing report and as A4', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    $session = closedTillSession($branch, $till);

    $this->get(tenantUrl("/till-sessions/{$session->id}/print/thermal80"))
        ->assertOk()
        ->assertSee('TILL CLOSING REPORT')
        ->assertSee('Shortage');

    $this->get(tenantUrl("/till-sessions/{$session->id}/print/a4"))
        ->assertOk()
        ->assertSee('Till Closing Report')
        ->assertSee('bought milk')
        ->assertSee('Checked by (supervisor)');
});

it('prints an open session as a status report without a count', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    $session = app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 50);

    $this->get(tenantUrl("/till-sessions/{$session->id}/print/thermal80"))
        ->assertOk()
        ->assertSee('TILL STATUS REPORT')
        ->assertDontSee('Counted (Actual)');
});

it('downloads a session as an A4 PDF', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access');

    $session = closedTillSession($branch, $till);

    $response = $this->get(tenantUrl("/till-sessions/{$session->id}/pdf"))->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(substr((string) $response->getContent(), 0, 4))->toBe('%PDF');
});

it('refuses the printouts without cash-movement access', function (): void {
    [$branch, $till] = tillHistorySetup('pos.access');

    $session = app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 50);

    $this->get(tenantUrl("/till-sessions/{$session->id}/print/a4"))->assertForbidden();
    $this->get(tenantUrl("/till-sessions/{$session->id}/pdf"))->assertForbidden();
});

it('hides sessions from branches the user cannot access, printouts included', function (): void {
    tillHistorySetup('pos_cash_movements.access');

    $otherBranch = Branch::create(['name' => 'Other Branch', 'is_active' => true]);
    $otherTill = Till::create(['identifier' => 'T-OTHER', 'name' => 'Other', 'branch_id' => $otherBranch->id, 'is_active' => true]);
    $hidden = app(PosSessionService::class)->open(branchId: $otherBranch->id, tillId: $otherTill->id, openingBalance: 10);

    Livewire::test(ListTillSessions::class)->assertCanNotSeeTableRecords([$hidden]);

    $this->get(tenantUrl("/till-sessions/{$hidden->id}/print/a4"))->assertNotFound();
});

it('downloads the date-range activity report for the filtered list', function (): void {
    [$branch, $till] = tillHistorySetup('pos_cash_movements.access', 'pos_cash_movements.export');

    closedTillSession($branch, $till);

    Livewire::test(ListTillSessions::class)
        ->callTableAction('activityReport', data: ['include_activity' => true])
        ->assertFileDownloaded();
});

it('only offers the range report and export with the export permission', function (): void {
    tillHistorySetup('pos_cash_movements.access');

    expect(TillSessionResource::canExport())->toBeFalse();

    Livewire::test(ListTillSessions::class)
        ->assertTableActionHidden('activityReport')
        ->assertTableActionHidden('printReceipt');
});

it('offers no create, edit or delete surface', function (): void {
    expect(TillSessionResource::canCreate())->toBeFalse()
        ->and(TillSessionResource::canDeleteAny())->toBeFalse();
});
