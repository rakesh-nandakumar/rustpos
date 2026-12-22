<?php

use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogResource\Pages\ViewAuditLog;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 11 (docs/migration-plan.md) — ported from AuditLogController. The one
 * non-obvious rule: full admins' own activity is excluded from the viewer, so
 * an owner sees their staff's actions, not a wall of their own.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function auditUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'audit_logs.access', 'audit_logs.view', 'audit_logs.export',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

it('renders the audit log list for a permitted user', function (): void {
    $this->actingAs(auditUser(testBranch()));

    $this->get(tenantUrl('/app/audit-logs'))->assertOk();
});

it('blocks the audit log list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/audit-logs'))->assertForbidden();
});

it('excludes a full admin\'s own activity from the log listing', function (): void {
    $branch = testBranch();
    $viewer = auditUser($branch);
    $this->actingAs($viewer);

    $admin = fullAdmin();
    $admin->warehouses()->attach($branch->id);

    $adminEntry = AuditLogModel::create([
        'actor_id' => $admin->id, 'action' => 'noise.by_admin', 'context' => [], 'created_at' => now(),
    ]);
    $staffEntry = AuditLogModel::create([
        'actor_id' => $viewer->id, 'action' => 'signal.by_staff', 'context' => [], 'created_at' => now(),
    ]);

    Livewire::test(ListAuditLogs::class)
        ->assertCanSeeTableRecords([$staffEntry])
        ->assertCanNotSeeTableRecords([$adminEntry]);
});

it('stores a derived description via AuditLog::record and renders it on the view page', function (): void {
    $branch = testBranch();
    $this->actingAs(auditUser($branch));

    $till = Till::create([
        'identifier' => 'AUD-1', 'name' => 'Audited Till',
        'is_active' => true,
    ]);

    // AuditLog::record() derives and stores a description itself — the
    // resource's own fallback (record.description ?: describe(record)) exists
    // for rows written some other way (e.g. a manual insert with none).
    AuditLog::record('till.created', $till, ['name' => $till->name]);

    $log = AuditLogModel::where('action', 'till.created')->where('subject_id', $till->id)->firstOrFail();
    expect($log->description)->not->toBeEmpty();

    Livewire::test(ViewAuditLog::class, ['record' => $log->getKey()])->assertOk();
});

it('derives a description on the view page for a row stored with none', function (): void {
    $branch = testBranch();
    $this->actingAs(auditUser($branch));

    $log = AuditLogModel::create([
        'actor_id' => null, 'action' => 'till.created', 'context' => ['name' => 'Manual Row'], 'created_at' => now(),
    ]);
    expect($log->description)->toBeNull();

    Livewire::test(ViewAuditLog::class, ['record' => $log->getKey()])->assertOk();
});

it('derives detailed descriptions for the newly covered events', function (): void {
    $branch = testBranch();
    $this->actingAs(auditUser($branch));

    $cases = [
        ['stock_adjustment.created', ['product' => 'Paracetamol', 'branch' => 'Colombo', 'before_stock' => 10, 'new_stock' => 6], 'stock 10 → 6'],
        ['stock_transfer.created', ['product' => 'Aspirin', 'quantity' => 5, 'from' => 'Colombo', 'to' => 'Kandy'], '5 unit(s) of "Aspirin"'],
        ['sales_order.created', ['reference' => 'SO-1001', 'customer' => 'Acme', 'items' => 3, 'total' => '1500.00'], 'sales order SO-1001'],
        ['branch.deleted', ['name' => 'Jaffna'], 'deleted branch "Jaffna"'],
        ['till.updated', ['name' => 'Till 2'], 'updated till "Till 2"'],
        ['serial.lost', ['serial_number' => 'SN-77'], 'serial SN-77 as lost'],
        ['purchase_order.cancelled', ['po_number' => 'PO-9', 'reason' => 'Supplier delay'], 'purchase order PO-9'],
        ['tenant.entitlements_updated', ['count' => 147], '147 permission(s) granted'],
        ['voucher.voided', ['code' => 'V10', 'reason' => 'Mistake'], 'voided voucher V10'],
        ['user.impersonated', ['central_admin' => 'platform@vellix.com'], 'impersonated by central admin platform@vellix.com'],
        ['batch.recalled', ['batch_number' => 'B-3', 'reason' => 'Quality issue'], 'recalled batch B-3'],
        ['loyalty.adjusted', ['points' => -20, 'reason' => 'Correction'], 'loyalty points by -20'],
    ];

    foreach ($cases as [$action, $context, $needle]) {
        $log = AuditLog::record($action, null, $context);

        expect($log->description)->not->toBeEmpty()
            ->and($log->description)->toContain($needle);
    }
});

it('filters the log by action and by date range', function (): void {
    $branch = testBranch();
    $this->actingAs(auditUser($branch));

    $recent = AuditLogModel::create([
        'actor_id' => null, 'action' => 'wanted.action', 'context' => [], 'created_at' => now(),
    ]);
    $old = AuditLogModel::create([
        'actor_id' => null, 'action' => 'wanted.action', 'context' => [], 'created_at' => now()->subYear(),
    ]);
    $otherAction = AuditLogModel::create([
        'actor_id' => null, 'action' => 'unwanted.action', 'context' => [], 'created_at' => now(),
    ]);

    Livewire::test(ListAuditLogs::class)
        ->filterTable('action', ['wanted.action'])
        ->assertCanSeeTableRecords([$recent, $old])
        ->assertCanNotSeeTableRecords([$otherAction]);

    // standardTableDefaults() persists filters in the session, so a second
    // component picks the action filter back up and would never show
    // unwanted.action again. Clear it explicitly rather than relying on a
    // fresh instance starting clean.
    Livewire::test(ListAuditLogs::class)
        ->removeTableFilters()
        ->filterTable('created_at', ['from' => now()->subDay()->toDateString()])
        ->assertCanSeeTableRecords([$recent, $otherAction])
        ->assertCanNotSeeTableRecords([$old]);
});

it('hides the export action from a user without the export permission', function (): void {
    $branch = testBranch();
    $this->actingAs(auditUser($branch, 'audit_logs.access', 'audit_logs.view'));

    Livewire::test(ListAuditLogs::class)->assertActionHidden('export');
});

it('refuses a CSV export attempted without the export permission', function (): void {
    $branch = testBranch();
    $this->actingAs(auditUser($branch, 'audit_logs.access', 'audit_logs.view'));

    expect(fn () => Livewire::test(ListAuditLogs::class)->instance()->exportCsv())
        ->toThrow(HttpException::class);
});

it('streams a CSV export with the source column set', function (): void {
    $branch = testBranch();
    $this->actingAs(auditUser($branch));

    AuditLogModel::create([
        'actor_id' => null, 'action' => 'csv.check', 'description' => 'A CSV-worthy event.', 'context' => [], 'created_at' => now(),
    ]);

    $response = Livewire::test(ListAuditLogs::class)->instance()->exportCsv();

    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();

    expect($response->headers->get('Content-Type'))->toContain('text/csv');
    expect($csv)->toContain('When,Actor,Email,Action,Description,IP,"Subject Type","Subject ID"');
    expect($csv)->toContain('csv.check');
    expect($csv)->toContain('A CSV-worthy event.');
});
