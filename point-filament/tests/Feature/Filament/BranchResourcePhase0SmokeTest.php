<?php

use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Central\Tenant;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;

/**
 * Phase 0 done-criteria (docs/migration-plan.md): proves the foundation —
 * tenant identification, branch scoping, permission gating via
 * HasModulePermissions, and structured audit logging — works end-to-end
 * through a real Filament Resource, for both a full-admin and a
 * permission-restricted role.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
});

it('blocks a guest from the branch list', function (): void {
    $this->get(tenantUrl('/app/branches'))->assertRedirect();
});

it('blocks a user without isms_branches.access with a 403', function (): void {
    $user = userWithPermissions('dashboard.access');

    $this->actingAs($user)
        ->get(tenantUrl('/app/branches'))
        ->assertForbidden();
});

it('allows a user with isms_branches.access to see the branch list', function (): void {
    $user = userWithPermissions('isms_branches.access');
    $branch = testBranch(['name' => 'Colombo Branch']);
    $user->warehouses()->attach($branch->id);

    $this->actingAs($user)
        ->get(tenantUrl('/app/branches'))
        ->assertOk()
        ->assertSee('Colombo Branch');
});

it('lets a full admin through regardless of explicit grants', function (): void {
    $user = fullAdmin();
    testBranch(['name' => 'Kandy Branch']);

    $this->actingAs($user)
        ->get(tenantUrl('/app/branches'))
        ->assertOk()
        ->assertSee('Kandy Branch');
});

it('never leaks another tenant\'s branches into the list', function (): void {
    $user = userWithPermissions('isms_branches.access');
    $branch = testBranch(['name' => 'My Tenant Branch']);
    $user->warehouses()->attach($branch->id);

    // A second tenant with its own branch, created out-of-context.
    $otherTenant = Tenant::create(['name' => 'Other Co', 'slug' => 'other-co', 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($otherTenant, function () {
        Branch::create(['name' => 'Other Tenant Branch', 'is_active' => true]);
    });

    $this->actingAs($user)
        ->get(tenantUrl('/app/branches'))
        ->assertOk()
        ->assertSee('My Tenant Branch')
        ->assertDontSee('Other Tenant Branch');
});

it('auto-stamps tenant_id on create and writes a structured audit log entry', function (): void {
    $tenant = currentTestTenant();

    $branch = Branch::create(['name' => 'New Branch', 'is_active' => true]);

    expect($branch->tenant_id)->toBe($tenant->id);

    AuditLog::record('branch.created', $branch, [
        'name' => $branch->name,
        'description' => 'Created branch "'.$branch->name.'".',
    ]);

    $entry = AuditLogModel::where('action', 'branch.created')->first();

    expect($entry)->not->toBeNull()
        ->and($entry->tenant_id)->toBe($tenant->id)
        ->and($entry->subject_id)->toBe($branch->id)
        ->and($entry->context['name'])->toBe('New Branch');
});
