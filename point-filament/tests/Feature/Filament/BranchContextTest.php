<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The top-bar branch selector (BranchContextController + the tenant panel's
 * profile/2FA page). Ported from the source's BranchAccessTest/account-settings
 * behaviour, exercising the real HTTP routes the render hook posts to.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function branchContextUser(Branch ...$branches): User
{
    $user = userWithPermissions('dashboard.access');
    $user->warehouses()->sync(collect($branches)->pluck('id'));
    $user->flushPermissionCache();

    return $user;
}

it('stores a chosen accessible branch in the session', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = branchContextUser($branchA, $branchB);

    $this->actingAs($user)
        ->from(tenantUrl('/app/dashboard'))
        ->post(tenantUrl('/branch/select'), ['branch_id' => $branchB->id])
        ->assertRedirect(tenantUrl('/app/dashboard'));

    expect(session('selected_branch_id'))->toBe($branchB->id);
});

it('ignores a branch the user cannot access', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $hidden = testBranch(['name' => 'Hidden Branch']);
    $user = branchContextUser($branchA);

    $this->actingAs($user)
        ->from(tenantUrl('/app/dashboard'))
        ->post(tenantUrl('/branch/select'), ['branch_id' => $hidden->id]);

    expect(session('selected_branch_id'))->toBeNull();
});

it('clears the selection to return to the All-branches aggregate', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = branchContextUser($branchA, $branchB);

    session()->put('selected_branch_id', $branchA->id);

    $this->actingAs($user)
        ->from(tenantUrl('/app/dashboard'))
        ->post(tenantUrl('/branch/select'), ['branch_id' => null]);

    expect(session('selected_branch_id'))->toBeNull();
});

it('resolves the session choice through ResolveBranchContext on the next request', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = branchContextUser($branchA, $branchB);

    $this->actingAs($user)
        ->from(tenantUrl('/app/dashboard'))
        ->post(tenantUrl('/branch/select'), ['branch_id' => $branchB->id]);

    app(CurrentContext::class)->setAllBranches();

    $this->actingAs($user)->get(tenantUrl('/app'))->assertOk();

    expect(app(CurrentContext::class)->branchId())->toBe($branchB->id);
});

it('lets an all-branch-access user narrow to a single branch via the selector', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = userWithPermissions('dashboard.access');
    $user->update(['is_all_branches' => true]);

    $this->actingAs($user)
        ->from(tenantUrl('/app/dashboard'))
        ->post(tenantUrl('/branch/select'), ['branch_id' => $branchB->id])
        ->assertRedirect(tenantUrl('/app/dashboard'));

    expect(session('selected_branch_id'))->toBe($branchB->id);

    $this->actingAs($user)->get(tenantUrl('/app'))->assertOk();

    expect(app(CurrentContext::class)->branchId())->toBe($branchB->id);
    expect(app(CurrentContext::class)->branches()->pluck('id')->all())->toContain($branchA->id, $branchB->id);
});

it('exposes the profile page with the MFA management section to an authenticated user', function (): void {
    $branch = testBranch();
    $user = branchContextUser($branch);

    $this->actingAs($user)
        ->get(tenantUrl('/app/profile'))
        ->assertOk()
        ->assertSee('Profile');
});

it('renders the EditProfile page through Livewire without errors', function (): void {
    $branch = testBranch();
    $user = branchContextUser($branch);

    $this->actingAs($user, 'web');

    Livewire::test(EditProfile::class)
        ->assertOk()
        ->assertSee('Profile');
});
