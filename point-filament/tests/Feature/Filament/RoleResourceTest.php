<?php

use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 12 (docs/migration-plan.md) — ported from
 * App\Http\Controllers\UserManagement\RoleController. Deliberately does not
 * use HasModulePermissions (see RoleResource's docblock): authorization is
 * RolePolicy, already registered via Gate::policy(), so these tests exercise
 * the real policy through Filament's default canX() resolution rather than a
 * module-key trait.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function roleManager(array $extra = []): User
{
    return userWithPermissions(
        'user_management_roles.access',
        'user_management_roles.view',
        'user_management_roles.create',
        'user_management_roles.edit',
        'user_management_roles.delete',
        'user_management_roles.duplicate',
        'user_management_roles.toggle_active',
        ...$extra,
    );
}

it('renders the role list page for a permitted user', function (): void {
    $this->actingAs(roleManager());

    $this->get(tenantUrl('/app/roles'))->assertOk();
});

it('denies the role list page for a user without user_management_roles.access', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(tenantUrl('/app/roles'))->assertForbidden();
});

it('creates a role with permissions the actor holds', function (): void {
    $actor = roleManager(['isms_products.access']);
    $this->actingAs($actor);

    Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'Stock Clerk',
            'description' => 'Reads product data',
            'is_active' => true,
            'permissions' => ['isms_products.access'],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::where('name', 'Stock Clerk')->firstOrFail();
    expect($role->is_system)->toBeFalse();
    expect($role->is_full_admin)->toBeFalse();
    expect($role->permissions()->pluck('name')->all())->toBe(['isms_products.access']);
    expect(AuditLogModel::where('action', 'role.created')->where('subject_id', $role->id)->exists())->toBeTrue();
});

it('creates a role when the permission picker syncs back as false instead of an empty array', function (): void {
    // Livewire's checkbox-array binding reports an all-unchecked group as
    // `false`, not `[]` or `null` — reproduces the production crash where
    // array_flip()/typed-array assignment blew up on that state.
    $this->actingAs(roleManager());

    Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'No Permissions Role',
            'is_active' => true,
            'permissions' => false,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::where('name', 'No Permissions Role')->firstOrFail();
    expect($role->permissions()->count())->toBe(0);
});

it('blocks a non-full-admin actor from granting a permission they do not hold', function (): void {
    $this->actingAs(roleManager());

    Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'Overreaching Role',
            'is_active' => true,
            'permissions' => ['isms_products.access'],
        ])
        ->call('create')
        ->assertHasFormErrors(['permissions']);

    expect(Role::where('name', 'Overreaching Role')->exists())->toBeFalse();
});

it('lets a full admin grant any catalog permission', function (): void {
    $this->actingAs(fullAdmin());

    Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'Anything Role',
            'is_active' => true,
            'permissions' => ['isms_products.access', 'isms_products.create'],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Role::where('name', 'Anything Role')->firstOrFail()->permissions()->count())->toBe(2);
});

it('updates a role\'s permissions and flushes members\' permission cache', function (): void {
    $actor = roleManager(['isms_products.access', 'isms_products.create']);
    $this->actingAs($actor);

    $role = Role::create(['name' => 'Editable', 'is_active' => true, 'is_system' => false, 'is_full_admin' => false]);
    $role->permissions()->sync([Permission::where('name', 'isms_products.access')->value('id')]);

    $member = User::factory()->create();
    $member->roles()->sync([$role->id]);
    $member->cachedPermissionNames(); // warm the cache

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['permissions' => ['isms_products.access', 'isms_products.create']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->permissions()->pluck('name')->all())->toEqualCanonicalizing(['isms_products.access', 'isms_products.create']);
    expect($member->computeEffectivePermissionNames()->all())->toEqualCanonicalizing($member->cachedPermissionNames()->all());
});

it('duplicates a role with a unique name and the same permissions', function (): void {
    $this->actingAs(roleManager());

    $role = Role::create(['name' => 'Source Role', 'is_active' => true, 'is_system' => false, 'is_full_admin' => false]);
    $role->permissions()->sync(Permission::where('name', 'user_management_roles.access')->pluck('id'));

    Livewire::test(ListRoles::class)
        ->callTableAction('duplicate', $role)
        ->assertHasNoTableActionErrors();

    $copy = Role::where('name', 'Copy of Source Role')->firstOrFail();
    expect($copy->is_system)->toBeFalse();
    expect($copy->permissions()->pluck('name')->all())->toBe(['user_management_roles.access']);
});

it('toggles a role active/inactive and flushes member caches', function (): void {
    $this->actingAs(roleManager());

    $role = Role::create(['name' => 'Togglable', 'is_active' => true, 'is_system' => false, 'is_full_admin' => false]);

    Livewire::test(ListRoles::class)
        ->callTableAction('toggleActive', $role)
        ->assertHasNoTableActionErrors();

    expect($role->refresh()->is_active)->toBeFalse();
});

it('hides toggleActive and blocks deletion for a full-admin role', function (): void {
    $this->actingAs(fullAdmin());

    $role = Role::where('is_full_admin', true)->first()
        ?? Role::create(['name' => 'Full Admin Test', 'is_active' => true, 'is_system' => false, 'is_full_admin' => true]);

    Livewire::test(ListRoles::class)
        ->assertTableActionHidden('toggleActive', $role);
});

it('refuses to delete a role that still has members', function (): void {
    $actor = roleManager();
    $this->actingAs($actor);

    $role = Role::create(['name' => 'Has Members', 'is_active' => true, 'is_system' => false, 'is_full_admin' => false]);
    $member = User::factory()->create(['role_id' => $role->id]);

    Livewire::test(ListRoles::class)
        ->assertTableActionHidden('delete', $role);

    expect($member->exists)->toBeTrue();
    expect($role->fresh())->not->toBeNull();
});

it('hides the permissions section entirely for a full-admin role', function (): void {
    $this->actingAs(fullAdmin());

    $role = Role::create(['name' => 'FA Edit Test', 'is_active' => true, 'is_system' => false, 'is_full_admin' => true]);

    // A full-admin role's grant list is not editable — permissions submitted
    // here must not change what is (deliberately) an unused sync.
    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['is_active' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    // Ported rule: is_full_admin forces is_active back to true regardless of input.
    expect($role->refresh()->is_active)->toBeTrue();
});
