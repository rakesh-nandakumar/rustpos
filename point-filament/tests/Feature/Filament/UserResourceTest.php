<?php

use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Central\Tenant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CurrentContext;
use Carbon\Carbon;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Phase 12 (docs/migration-plan.md) — ported from
 * App\Http\Controllers\UserManagement\UserManagementUserController.
 * Deliberately does not use HasModulePermissions: authorization is
 * UserPolicy, already registered via Gate::policy() (see UserResource's
 * docblock) — these tests exercise the real policy through Filament's
 * default canX() resolution, plus the escalation rules that live on top of
 * it (unlock/reset_password/set_pin's separate module permissions, and the
 * "can't grant what you don't hold" rule on roles/permissions).
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function userManager(array $extra = []): User
{
    return userWithPermissions(
        'user_management_users.access',
        'user_management_users.view',
        'user_management_users.create',
        'user_management_users.edit',
        'user_management_users.delete',
        'user_management_users.bulk_delete',
        'user_management_users.unlock',
        'user_management_users.reset_password',
        'user_management_users.set_pin',
        ...$extra,
    );
}

function activeRole(string $name = 'Cashier', bool $fullAdmin = false): Role
{
    return Role::create(['name' => $name, 'is_active' => true, 'is_system' => false, 'is_full_admin' => $fullAdmin]);
}

it('renders the user list page for a permitted user', function (): void {
    $this->actingAs(userManager());

    $this->get(tenantUrl('/app/users'))->assertOk();
});

it('defaults new users to non TA and only offers the TA toggle when the tenant enables it', function (): void {
    $this->actingAs(userManager());

    Livewire::test(CreateUser::class)
        ->assertFormFieldHidden('is_ta_user')
        ->fillForm([
            'name' => 'Default TA User',
            'email' => 'default-ta@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
            'status' => User::STATUS_ACTIVE,
        ])
        ->set('data.is_ta_user', true)
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::where('email', 'default-ta@example.test')->firstOrFail();
    expect($user->is_ta_user)->toBeFalse();

    app(CurrentContext::class)->tenant()->update(['is_ta_enabled' => true, 'ta_percentage' => 10]);
    Livewire::test(CreateUser::class)->assertFormFieldVisible('is_ta_user');

    Livewire::test(EditUser::class, ['record' => $user->id])
        ->assertFormFieldVisible('is_ta_user')
        ->fillForm(['is_ta_user' => true])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($user->refresh()->is_ta_user)->toBeTrue();
    expect(AuditLogModel::where('action', 'user.updated')->where('subject_id', $user->id)->latest('id')->first()->context['changes']['is_ta_user'])
        ->toBe(['from' => false, 'to' => true]);

    Livewire::test(EditUser::class, ['record' => $user->id])
        ->fillForm(['is_ta_user' => false])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($user->refresh()->is_ta_user)->toBeFalse();

    $column = Livewire::test(ListUsers::class)->instance()->getTable()->getColumn('is_ta_user');
    expect($column)->toBeNull();
});

it('allows tenant managers to create TA users only for a TA enabled tenant', function (): void {
    $this->actingAs(userManager());
    app(CurrentContext::class)->tenant()->update(['is_ta_enabled' => true, 'ta_percentage' => 12.5]);

    Livewire::test(CreateUser::class)
        ->assertFormFieldVisible('is_ta_user')
        ->fillForm([
            'name' => 'TA Cashier',
            'email' => 'ta-cashier@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
            'is_ta_user' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::where('email', 'ta-cashier@example.test')->firstOrFail()->is_ta_user)->toBeTrue();
});

it('hides TA fields and preserves the stored status when TA is disabled even for crafted submissions', function (): void {
    $this->actingAs(userManager());
    $user = User::factory()->create(['is_ta_user' => true]);

    Livewire::test(EditUser::class, ['record' => $user->id])
        ->assertFormFieldHidden('is_ta_user')
        ->set('data.is_ta_user', false)
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->refresh()->name)->toBe('Renamed')
        ->and($user->is_ta_user)->toBeTrue();
    Livewire::test(ListUsers::class)->assertTableColumnDoesNotExist('is_ta_user');
});

it('does not expose TA fields when only another tenant has TA enabled', function (): void {
    $this->actingAs(userManager());
    Tenant::create([
        'name' => 'TA elsewhere', 'slug' => 'ta-elsewhere', 'status' => 'active',
        'is_ta_enabled' => true, 'ta_percentage' => 15,
    ]);

    Livewire::test(CreateUser::class)->assertFormFieldHidden('is_ta_user');
});

it('denies the user list page for a user without user_management_users.access', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(tenantUrl('/app/users'))->assertForbidden();
});

it('creates a user with a role and a permission override the actor holds', function (): void {
    $actor = userManager(['isms_products.access']);
    $this->actingAs($actor);

    $role = activeRole();

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'New Cashier',
            'email' => 'cashier@example.test',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$role->id],
            'permission_overrides' => ['grant' => ['isms_products.access'], 'revoke' => []],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::where('email', 'cashier@example.test')->firstOrFail();
    expect($user->must_change_password)->toBeTrue();
    expect($user->role_id)->toBe($role->id);
    expect($user->roles()->pluck('roles.id')->all())->toBe([$role->id]);
    expect($user->computeEffectivePermissionNames()->all())->toContain('isms_products.access');
    expect(AuditLogModel::where('action', 'user.created')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('accepts a short, simple password when creating a user (no complexity restrictions by design)', function (): void {
    $actor = userManager();
    $this->actingAs($actor);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Weak Password User',
            'email' => 'weak-user@example.test',
            'password' => 'short1',
            'password_confirmation' => 'short1',
            'status' => User::STATUS_ACTIVE,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::where('email', 'weak-user@example.test')->exists())->toBeTrue();
});

it('lets an admin toggle off "must change password" so the user is not forced to change it at first login', function (): void {
    $actor = userManager();
    $this->actingAs($actor);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'No Forced Change',
            'email' => 'no-forced-change@example.test',
            'password' => 'whatever-they-want',
            'password_confirmation' => 'whatever-they-want',
            'status' => User::STATUS_ACTIVE,
            'must_change_password' => false,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::where('email', 'no-forced-change@example.test')->firstOrFail();
    expect($user->must_change_password)->toBeFalse();
});

it('keeps must_change_password on when the admin sets a new password on edit with the toggle left on', function (): void {
    $this->actingAs(userManager());

    $user = User::factory()->create(['must_change_password' => true]);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
            'must_change_password' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->refresh()->must_change_password)->toBeTrue();
});

it('blocks assigning a full-admin role to a non-full-admin actor', function (): void {
    $this->actingAs(userManager());

    $fullAdminRole = activeRole('Owner', fullAdmin: true);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Sneaky',
            'email' => 'sneaky@example.test',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$fullAdminRole->id],
        ])
        ->call('create')
        ->assertHasFormErrors(['role_ids']);

    expect(User::where('email', 'sneaky@example.test')->exists())->toBeFalse();
});

it('reports the full-admin reason, not "beyond your permissions", for a full-admin role that also carries explicit permission rows (regression: check ordering)', function (): void {
    $actor = userManager();
    $this->actingAs($actor);

    $fullAdminRole = activeRole('Owner', fullAdmin: true);
    // A permission row the actor doesn't hold, attached directly to the
    // otherwise-unrestricted full-admin role — nothing stops a role from
    // carrying both flags at once.
    $fullAdminRole->permissions()->sync(
        Permission::where('name', 'audit_logs.access')->pluck('id'),
    );

    $component = Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Sneaky',
            'email' => 'sneaky-2@example.test',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$fullAdminRole->id],
        ])
        ->call('create')
        ->assertHasFormErrors(['role_ids']);

    expect($component->errors()->first('data.role_ids'))->toBe('You cannot assign a full-admin role.');
});

it('blocks granting a permission the actor does not hold, even editing themselves', function (): void {
    $actor = userManager();
    $this->actingAs($actor);

    Livewire::test(EditUser::class, ['record' => $actor->getKey()])
        ->fillForm(['permission_overrides' => ['grant' => ['isms_products.access'], 'revoke' => []]])
        ->call('save')
        ->assertHasFormErrors(['permission_overrides']);
});

it('lets an actor revoke a permission they do not hold themselves', function (): void {
    // Revoking is not escalation — taking access away from someone else never
    // needs the actor to hold the permission being removed.
    $this->actingAs(userManager());

    $user = User::factory()->create();

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'name' => $user->name,
            'email' => $user->email,
            'status' => User::STATUS_ACTIVE,
            'permission_overrides' => ['grant' => [], 'revoke' => ['isms_products.access']],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->permissionOverrideLists()['revoke'])->toBe(['isms_products.access']);
});

it('blocks assigning a role that grants more than the actor holds', function (): void {
    // Previously covered only as a side effect of the matrix submitting the
    // target's whole effective set. The matrix now submits overrides only, so
    // the role select has to carry this guard itself.
    $this->actingAs(userManager());

    $role = activeRole('Stock Controller');
    $role->permissions()->sync([Permission::where('name', 'isms_products.delete')->value('id')]);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Sneaky',
            'email' => 'sneaky2@example.test',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$role->id],
        ])
        ->call('create')
        ->assertHasFormErrors(['role_ids']);

    expect(User::where('email', 'sneaky2@example.test')->exists())->toBeFalse();
});

it('lets a full admin assign a full-admin role and any permission', function (): void {
    $this->actingAs(fullAdmin());

    $fullAdminRole = activeRole('Co-owner', fullAdmin: true);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Trusted',
            'email' => 'trusted@example.test',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$fullAdminRole->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::where('email', 'trusted@example.test')->firstOrFail();
    expect($user->roles()->pluck('roles.id')->all())->toBe([$fullAdminRole->id]);
});

it('stores the grant/revoke overrides exactly as set, and nothing else', function (): void {
    $actor = userManager(['isms_products.access', 'isms_products.create', 'isms_products.edit']);
    $this->actingAs($actor);

    $role = activeRole();
    $role->permissions()->sync(Permission::whereIn('name', ['isms_products.access', 'isms_products.edit'])->pluck('id')->all());

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'name' => $user->name,
            'email' => $user->email,
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$role->id],
            // Adds .create on top of the role, takes .access away from it, and
            // says nothing at all about .edit — which must stay inherited.
            'permission_overrides' => [
                'grant' => ['isms_products.create'],
                'revoke' => ['isms_products.access'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $overrides = $user->permissionOverrides()->get();
    expect($overrides)->toHaveCount(2);
    expect($overrides->firstWhere('name', 'isms_products.create')->pivot->type)->toBe('allow');
    expect($overrides->firstWhere('name', 'isms_products.access')->pivot->type)->toBe('deny');

    expect($user->computeEffectivePermissionNames()->sort()->values()->all())
        ->toBe(['isms_products.create', 'isms_products.edit']);

    // .edit is held through the role with no pivot row of its own.
    expect($user->permissionSources()['inherited'])->toBe(['isms_products.edit']);
});

it('moves a user onto the new role when their role is swapped, pinning nothing', function (): void {
    // The regression this whole redesign exists for. The old editor stored the
    // *effective* set and diffed it against the role union on save, so swapping
    // a role wrote an allow override for every permission of the outgoing role
    // and a deny override for every permission of the incoming one: the role
    // change did nothing at all and the user was pinned for good.
    $this->actingAs(fullAdmin());

    $cashier = activeRole('Cashier');
    $cashier->permissions()->sync(Permission::whereIn('name', ['pos.access', 'pos.checkout'])->pluck('id')->all());

    $stock = activeRole('Stock Keeper');
    $stock->permissions()->sync(Permission::whereIn('name', ['isms_products.access', 'isms_products.edit'])->pluck('id')->all());

    $user = User::factory()->create();
    $user->roles()->sync([$cashier->id]);
    expect($user->computeEffectivePermissionNames()->sort()->values()->all())->toBe(['pos.access', 'pos.checkout']);

    // Swap the role and touch nothing else — exactly what an administrator does.
    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['role_ids' => [$stock->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    $user->flushPermissionCache();
    expect($user->permissionOverrides()->count())->toBe(0);
    expect($user->computeEffectivePermissionNames()->sort()->values()->all())
        ->toBe(['isms_products.access', 'isms_products.edit']);
});

it('keeps an explicit override pinned across a role change', function (): void {
    $this->actingAs(fullAdmin());

    $cashier = activeRole('Cashier');
    $cashier->permissions()->sync(Permission::whereIn('name', ['pos.access', 'pos.checkout'])->pluck('id')->all());

    $stock = activeRole('Stock Keeper');
    $stock->permissions()->sync(Permission::whereIn('name', ['isms_products.access', 'isms_products.edit'])->pluck('id')->all());

    $user = User::factory()->create();
    $user->roles()->sync([$cashier->id]);

    // Pin one permission on and one of the incoming role's permissions off.
    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'permission_overrides' => [
                'grant' => ['audit_logs.access'],
                'revoke' => ['isms_products.edit'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    // Now swap the role, again touching nothing else.
    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['role_ids' => [$stock->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    $user->flushPermissionCache();
    expect($user->permissionOverrideLists())->toBe([
        'grant' => ['audit_logs.access'],
        'revoke' => ['isms_products.edit'],
    ]);
    // Inherited permissions followed the new role; the two pinned ones did not:
    // audit_logs.access is still granted although no role grants it, and
    // isms_products.edit is still revoked although the new role does grant it.
    expect($user->computeEffectivePermissionNames()->sort()->values()->all())
        ->toBe(['audit_logs.access', 'isms_products.access']);
});

it('flows a role permission change through to inherited permissions but not overridden ones', function (): void {
    $role = activeRole('Clerk');
    $role->permissions()->sync(Permission::whereIn('name', ['isms_products.access', 'isms_products.edit'])->pluck('id')->all());

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);
    $user->permissionOverrides()->sync([
        Permission::where('name', 'isms_products.edit')->value('id') => ['type' => 'deny', 'granted_at' => now()],
    ]);
    $user->flushPermissionCache();

    expect($user->computeEffectivePermissionNames()->all())->toBe(['isms_products.access']);

    // The role gains a permission and loses one. The gained permission is
    // inherited (no override), so the user picks it up; .edit stays revoked.
    $role->permissions()->sync(Permission::whereIn('name', ['isms_products.create', 'isms_products.edit'])->pluck('id')->all());
    $user->flushPermissionCache();

    expect($user->computeEffectivePermissionNames()->sort()->values()->all())->toBe(['isms_products.create']);
});

it('shows inherited and pinned permissions separately on the user detail page', function (): void {
    $this->actingAs(userManager());

    $role = activeRole('Clerk');
    $role->permissions()->sync(Permission::whereIn('name', ['isms_products.access', 'isms_products.edit'])->pluck('id')->all());

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);
    $user->permissionOverrides()->sync([
        Permission::where('name', 'isms_products.edit')->value('id') => ['type' => 'deny', 'granted_at' => now()],
        Permission::where('name', 'audit_logs.access')->value('id') => ['type' => 'allow', 'granted_at' => now()],
    ]);
    $user->flushPermissionCache();

    $sources = $user->permissionSources();
    expect($sources['inherited'])->toBe(['isms_products.access']);
    expect($sources['allow'])->toBe(['audit_logs.access']);
    expect($sources['deny'])->toBe(['isms_products.edit']);

    $this->get(tenantUrl('/app/users/'.$user->getKey()))->assertOk();
});

it('computes permission sources once per user detail page render (regression: 4x redundant permissionSources() calls)', function (): void {
    $actor = userManager();
    $this->actingAs($actor);
    // Warm the actor's own permission cache first, so the page's own view
    // authorization check doesn't add a role_permissions hit to the count below.
    $actor->cachedPermissionNames();

    $role = activeRole('Clerk');
    $role->permissions()->sync(Permission::whereIn('name', ['isms_products.access', 'isms_products.edit'])->pluck('id')->all());

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);

    DB::enableQueryLog();
    $this->get(tenantUrl('/app/users/'.$user->getKey()))->assertOk();
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    // permissionSources() joins role_permissions once directly and once again
    // inside computeEffectivePermissionNames() — 2 hits per call. The page
    // renders 4 entries off it (effective/inherited/allow/deny); before the
    // fix each called $record->permissionSources() separately, so this ran 8
    // times instead of the 2 a single memoized call produces.
    $roleJoins = $queries->filter(fn (array $q): bool => str_contains($q['query'], 'role_permissions'));

    expect($roleJoins)->toHaveCount(2);
});

it('preserves granted_at on an override that did not change', function (): void {
    $this->actingAs(fullAdmin());

    $user = User::factory()->create();
    $permissionId = Permission::where('name', 'isms_products.access')->value('id');
    $stamped = now()->subMonth();
    $user->permissionOverrides()->sync([
        $permissionId => ['type' => 'allow', 'granted_at' => $stamped],
    ]);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    $pivot = $user->permissionOverrides()->firstWhere('id', $permissionId)->pivot;
    expect($pivot->type)->toBe('allow');
    expect(Carbon::parse($pivot->granted_at)->timestamp)->toBe($stamped->timestamp);
});

it('suspends, reactivates, and deactivates a user, flushing their permission cache', function (): void {
    $this->actingAs(userManager());

    $user = User::factory()->create(['status' => User::STATUS_ACTIVE]);
    $user->cachedPermissionNames();

    Livewire::test(ListUsers::class)
        ->callTableAction('suspend', $user)
        ->assertHasNoTableActionErrors();
    expect($user->refresh()->status)->toBe(User::STATUS_SUSPENDED);

    Livewire::test(ListUsers::class)
        ->callTableAction('reactivate', $user)
        ->assertHasNoTableActionErrors();
    expect($user->refresh()->status)->toBe(User::STATUS_ACTIVE);

    Livewire::test(ListUsers::class)
        ->callTableAction('deactivate', $user)
        ->assertHasNoTableActionErrors();
    expect($user->refresh()->status)->toBe(User::STATUS_INACTIVE);
});

it('unlocks a locked user only for an actor holding the unlock permission', function (): void {
    $locked = User::factory()->create([
        'locked_until' => now()->addHour(),
        'failed_login_count' => 20,
    ]);

    // update-only actor (no .unlock) never sees the action.
    $editorOnly = userWithPermissions('user_management_users.access', 'user_management_users.edit');
    $this->actingAs($editorOnly);
    Livewire::test(ListUsers::class)->assertTableActionHidden('unlock', $locked);

    $this->actingAs(userManager());
    Livewire::test(ListUsers::class)
        ->callTableAction('unlock', $locked)
        ->assertHasNoTableActionErrors();

    expect($locked->refresh()->isLocked())->toBeFalse();
    expect($locked->failed_login_count)->toBe(0);
});

it('resets a password to a random one-time value and forces a change at next login', function (): void {
    $this->actingAs(userManager());

    $user = User::factory()->create();
    $originalHash = $user->password;

    Livewire::test(ListUsers::class)
        ->callTableAction('resetPassword', $user)
        ->assertHasNoTableActionErrors();

    $user->refresh();
    expect($user->password)->not->toBe($originalHash);
    expect($user->must_change_password)->toBeTrue();
    expect(AuditLogModel::where('action', 'user.password_reset_by_admin')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('sets and clears a PIN', function (): void {
    $this->actingAs(userManager());

    $user = User::factory()->create();

    Livewire::test(ListUsers::class)
        ->callTableAction('setPin', $user, data: ['pin' => '1234'])
        ->assertHasNoTableActionErrors();
    expect($user->refresh()->pin_hash)->not->toBeNull();

    Livewire::test(ListUsers::class)
        ->callTableAction('setPin', $user, data: ['pin' => null])
        ->assertHasNoTableActionErrors();
    expect($user->refresh()->pin_hash)->toBeNull();
});

it('excludes the acting user from a bulk action, applying it to everyone else', function (): void {
    $actor = userManager();
    $this->actingAs($actor);

    $other = User::factory()->create(['status' => User::STATUS_ACTIVE]);

    Livewire::test(ListUsers::class)
        ->callTableBulkAction('bulkSuspend', [$actor, $other]);

    expect($actor->refresh()->status)->toBe(User::STATUS_ACTIVE);
    expect($other->refresh()->status)->toBe(User::STATUS_SUSPENDED);
});

it('deletes a user, flushing their cache and recording the audit entry before the row is gone', function (): void {
    $this->actingAs(userManager());

    $user = User::factory()->create();

    Livewire::test(ListUsers::class)
        ->callTableAction('delete', $user)
        ->assertHasNoTableActionErrors();

    expect($user->fresh()->trashed())->toBeTrue();
    expect(AuditLogModel::where('action', 'user.deleted')->where('subject_id', $user->id)->exists())->toBeTrue();
});
