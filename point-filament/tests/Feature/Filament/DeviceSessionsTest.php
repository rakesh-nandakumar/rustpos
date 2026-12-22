<?php

use App\Filament\Central\Resources\CentralAdminResource\Pages\ListCentralAdmins;
use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Central\Resources\TenantResource\RelationManagers\UsersRelationManager;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\MenuItem;
use App\Models\Permission;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\DeviceSessions;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function deviceSessionRow(User|CentralAdmin $user, string $id, string $ip, string $guard = 'web', ?int $activity = null): array
{
    $data = [Auth::guard($guard)->getName() => $user->getAuthIdentifier()];
    $payload = config('session.serialization', 'php') === 'json' ? json_encode($data) : serialize($data);

    return [
        'id' => $id,
        'user_id' => $user->getAuthIdentifier(),
        'ip_address' => $ip,
        'user_agent' => 'Test Browser on '.($guard === 'web' ? 'Windows' : 'Linux'),
        'last_activity' => $activity ?? now()->timestamp,
        'payload' => base64_encode(config('session.encrypt') ? Crypt::encryptString($payload) : $payload),
    ];
}

it('lists each active device separately and excludes expired, guest and other guard sessions', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $admin = CentralAdmin::create(['name' => 'Operator', 'email' => 'operator@test.test', 'password' => 'password']);
    // Explicitly align IDs to reproduce the two authentication tables colliding.
    $admin->forceFill(['id' => $user->id])->save();
    DB::table('sessions')->insert([
        deviceSessionRow($user, session()->getId(), '192.0.2.1'),
        deviceSessionRow($user, 'phone', '2001:db8::1'),
        deviceSessionRow($user, 'same-ip-device', '192.0.2.1'),
        deviceSessionRow($user, 'expired', '192.0.2.99', activity: now()->subMinutes(config('session.lifetime') + 1)->timestamp),
        deviceSessionRow($other, 'other-user', '192.0.2.98'),
        deviceSessionRow($admin, 'central-guard', '192.0.2.97', 'central'),
        array_replace(deviceSessionRow($user, 'guest', '192.0.2.96'), ['payload' => base64_encode(serialize([]))]),
    ]);

    $sessions = app(DeviceSessions::class)->forUser($user);
    expect($sessions)->toHaveCount(3)
        ->and(array_column($sessions, 'ip_address'))->toEqualCanonicalizing(['192.0.2.1', '2001:db8::1', '192.0.2.1'])
        ->and(collect($sessions)->where('is_current', true))->toHaveCount(1)
        ->and($sessions[0])->not->toHaveKey('id');
    expect(array_column(app(DeviceSessions::class)->forUser($admin, 'central'), 'ip_address'))->toBe(['192.0.2.97']);
});

it('reads encrypted and JSON session payloads', function (bool $encrypted, string $serialization): void {
    config(['session.driver' => 'database', 'session.encrypt' => $encrypted, 'session.serialization' => $serialization]);
    $user = User::factory()->create();
    DB::table('sessions')->insert(deviceSessionRow($user, 'encoded-session', '192.0.2.10'));

    expect(app(DeviceSessions::class)->forUser($user))->toHaveCount(1);
})->with([[true, 'php'], [false, 'json'], [true, 'json']]);

it('guards own and other user sessions with separate permissions', function (): void {
    $actor = userWithPermissions('user_management_users.access', 'user_management_users.view_sessions');
    $other = User::factory()->create();
    $this->actingAs($actor);

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('sessions', $actor)
        ->assertTableActionHidden('sessions', $other)
        ->mountTableAction('sessions', $other)
        ->assertSet('mountedActions', []);
    expect($actor->can('viewSessions', $actor))->toBeTrue()
        ->and($actor->can('viewSessions', $other))->toBeFalse();

    $withoutSessionPermission = userWithPermissions('user_management_users.access', 'user_management_users.view', 'user_management_users.edit');
    $this->actingAs($withoutSessionPermission);
    Livewire::test(ListUsers::class)->assertTableActionHidden('sessions', $other);
});

it('caps session permissions for full admins at the tenant entitlement ceiling', function (): void {
    $admin = fullAdmin();
    $target = User::factory()->create();
    $tenant = app(CurrentContext::class)->tenant();
    TenantResource::updateEntitlements($tenant, ['user_management_users.access']);
    $this->actingAs($admin);

    expect($admin->can('viewSessions', $admin))->toBeFalse()
        ->and($admin->can('viewSessions', $target))->toBeFalse();
    Livewire::test(ListUsers::class)->assertTableActionHidden('sessions', $target);
});

it('registers session permissions on upgrade without granting them to existing managers', function (): void {
    $actor = userWithPermissions('user_management_users.access', 'user_management_users.edit');
    $menuId = MenuItem::where('module_key', 'user_management_users')->value('id');
    Permission::whereIn('name', ['user_management_users.view_sessions', 'user_management_users.view_all_sessions'])->forceDelete();
    $upgrade = require database_path('migrations/2026_11_17_000002_register_user_session_permissions.php');
    $upgrade->up();
    $upgrade->up();

    expect(MenuItem::where('module_key', 'user_management_users')->value('id'))->toBe($menuId)
        ->and(Permission::whereIn('name', ['user_management_users.view_sessions', 'user_management_users.view_all_sessions'])->count())->toBe(2)
        ->and($actor->hasPermissionTo('user_management_users.view_sessions'))->toBeFalse()
        ->and($actor->hasPermissionTo('user_management_users.view_all_sessions'))->toBeFalse();
});

it('shows authorized tenant sessions without leaking another user or tenant', function (): void {
    $actor = userWithPermissions('user_management_users.access', 'user_management_users.view_all_sessions');
    $target = User::factory()->create();
    $otherTenant = Tenant::create(['name' => 'Other', 'slug' => 'other-sessions', 'status' => Tenant::STATUS_ACTIVE]);
    $outsider = app(CurrentContext::class)->runForTenant($otherTenant, fn () => User::factory()->create());
    $this->actingAs($actor);
    DB::table('sessions')->insert([
        deviceSessionRow($target, 'target-session', '192.0.2.20'),
        deviceSessionRow($actor, 'actor-session', '192.0.2.21'),
        deviceSessionRow($outsider, 'outsider-session', '192.0.2.22'),
    ]);
    // Set after mounting so Livewire tests continue to use their in-memory session.
    $component = Livewire::test(ListUsers::class);
    config(['session.driver' => 'database']);
    $component->mountTableAction('sessions', $target)->assertSet('mountedActions.0.name', 'sessions');
    $html = $component->instance()->getMountedAction()->getModalContent()->render();
    expect($html)->toContain('192.0.2.20', 'Test Browser on Windows')
        ->not->toContain('192.0.2.21', '192.0.2.22');
    expect($actor->can('viewSessions', $outsider))->toBeFalse();
});

it('offers sessions to central admins for central accounts and tenant users', function (): void {
    $tenant = app(CurrentContext::class)->tenant();
    $user = User::factory()->create();
    asCentral();
    $admin = CentralAdmin::create(['name' => 'Operator', 'email' => 'central-sessions@test.test', 'password' => 'password', 'is_active' => true]);
    $this->actingAs($admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    DB::table('sessions')->insert([
        deviceSessionRow($user, 'tenant-device', '192.0.2.30'),
        deviceSessionRow($admin, 'admin-device', '192.0.2.31', 'central'),
    ]);
    $admins = Livewire::test(ListCentralAdmins::class);
    $users = Livewire::test(UsersRelationManager::class, ['ownerRecord' => $tenant, 'pageClass' => EditTenant::class]);
    config(['session.driver' => 'database']);
    $admins->mountTableAction('sessions', $admin)->assertSet('mountedActions.0.name', 'sessions');
    expect($admins->instance()->getMountedAction()->getModalContent()->render())
        ->toContain('192.0.2.31')->not->toContain('192.0.2.30');
    $users->mountTableAction('sessions', $user)->assertSet('mountedActions.0.name', 'sessions');
    expect($users->instance()->getMountedAction()->getModalContent()->render())
        ->toContain('192.0.2.30')->not->toContain('192.0.2.31');
});

it('includes both authenticated guards when a browser shares a central and tenant login', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $admin = CentralAdmin::create(['name' => 'Operator', 'email' => 'shared-sessions@test.test', 'password' => 'password']);
    $row = deviceSessionRow($user, 'shared-browser', '192.0.2.40');
    $row['payload'] = base64_encode(serialize([
        Auth::guard('web')->getName() => $user->id,
        Auth::guard('central')->getName() => $admin->id,
    ]));
    DB::table('sessions')->insert($row);

    expect(app(DeviceSessions::class)->forUser($user))->toHaveCount(1)
        ->and(app(DeviceSessions::class)->forUser($admin, 'central'))->toHaveCount(1);
});
