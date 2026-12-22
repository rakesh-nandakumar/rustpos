<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\CurrentContext;
use Database\Seeders\AccessControlSeeder;

/**
 * Regression coverage for the /seed route:
 *
 *  1. Duplicate-key failure — AccessControlSeeder upserts by email/name, but
 *     users.email and roles.name are unique PER TENANT
 *     (users_tenant_id_email_unique).
 *     ("Duplicate entry '2-rep4@vellix.lk'"). The match must include tenant_id.
 *
 *  2. Superadmin-only provisioning — the exported state carries the live
 *     tenant's whole operations staff (reps, cashiers, stock keepers,
 *     managers). A fresh install gets ONLY the Full
 *     Administrator; staff rows are never created, touched or deleted.
 */
function exportedAdminRows(): array
{
    $data = json_decode(file_get_contents(database_path('seeders/data/access-control.json')), true);

    return array_values(array_filter(
        $data['users'],
        fn (array $row): bool => ($row['primary_role'] ?? null) === 'Full Administrator',
    ));
}

function exportedStaffRows(): array
{
    $data = json_decode(file_get_contents(database_path('seeders/data/access-control.json')), true);

    return array_values(array_filter(
        $data['users'],
        fn (array $row): bool => ($row['primary_role'] ?? null) !== 'Full Administrator',
    ));
}

function clonedUsersFor(Tenant $tenant): void
{
    foreach (array_merge(exportedAdminRows(), exportedStaffRows()) as $row) {
        User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => $row['email'],
            'name' => "Cloned {$row['email']}",
        ]);
    }
}

    clonedUsersFor(currentTestTenant());

    $this->seed(AccessControlSeeder::class);

    foreach (exportedAdminRows() as $row) {
        $user = User::query()
            ->where('email', $row['email'])
            ->first();

        expect($user)->not->toBeNull();
        // The exported name overwrote the cloned placeholder — i.e. the upsert
        // resolved to THIS tenant's row, not the live tenant's.
        expect($user->name)->toBe($row['name']);
    }
});

it('never seeds the live staff (reps, cashiers, stock keepers, managers)', function () {
    $this->seed(AccessControlSeeder::class);

    foreach (exportedStaffRows() as $row) {
        expect(User::query()->where('email', $row['email'])->exists())->toBeFalse();
    }
});

it('leaves cloned staff rows untouched', function () {
    clonedUsersFor(currentTestTenant());

    $this->seed(AccessControlSeeder::class);

    foreach (exportedStaffRows() as $row) {
        $user = User::query()
            ->where('email', $row['email'])
            ->first();

        expect($user)->not->toBeNull();
        // Still the clone's placeholder — the seeder must not touch staff.
        expect($user->name)->toBe("Cloned {$row['email']}");
    }
});

it('is idempotent across repeated runs', function () {
    $this->seed(AccessControlSeeder::class);
    $this->seed(AccessControlSeeder::class);
    $this->seed(AccessControlSeeder::class);

    expect(User::query()->count())->toBe(count(exportedAdminRows()));
});

it('restores and updates a soft-deleted superadmin instead of colliding with the unique index', function () {
    // A soft-deleted row still occupies the (tenant_id, email) unique index, so
    // a plain updateOrCreate misses the lookup, tries to INSERT, and hits a
    // duplicate-key error — the "Duplicate entry '2-rep4@vellix.lk'" failure.
    $admin = exportedAdminRows()[0];
    $user = User::factory()->create([
        'tenant_id' => currentTestTenant()->id,
        'email' => $admin['email'],
        'name' => "Cloned {$admin['email']}",
    ]);
    $user->delete();
    $userId = $user->id;

    $this->seed(AccessControlSeeder::class);

    $restored = User::query()
        ->withTrashed()
        ->where('id', $userId)
        ->first();

    expect($restored)->not->toBeNull();
    expect($restored->trashed())->toBeFalse();
    // The exported data overwrote the cloned placeholder, i.e. the upsert
    // resolved to the trashed row instead of colliding with it.
    expect($restored->name)->toBe($admin['name']);
});

it('seeds two tenants sharing the same exported emails without cross-tenant collisions', function () {
    $tenantB = Tenant::create([
        'name' => 'Second Tenant',
        'slug' => 'second-tenant-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    clonedUsersFor(currentTestTenant());
    clonedUsersFor($tenantB);

    app(CurrentContext::class)->runForTenant($tenantB, fn () => $this->seed(AccessControlSeeder::class));

    // Seeding added nothing — the cloned superadmin was upserted in place.
    expect(
        User::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantB->id)
            ->count(),
    )->toBe(count(exportedAdminRows()) + count(exportedStaffRows()));

    $admin = exportedAdminRows()[0];
    expect(
        User::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantB->id)
            ->where('email', $admin['email'])
            ->value('name'),
    )->toBe($admin['name']);

    // The live tenant keeps exactly what the clone-simulation created — the
    // seeder ran only for tenant B.
    expect(
        User::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', currentTestTenant()->id)
            ->count(),
    )->toBe(count(exportedAdminRows()) + count(exportedStaffRows()));
});
