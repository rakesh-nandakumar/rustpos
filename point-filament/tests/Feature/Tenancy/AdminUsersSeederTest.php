<?php

use App\Models\User;
use Database\Seeders\AdminUsersSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;

it('creates only the superadmin convenience account', function () {
    $this->seed(MenuSeeder::class);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->seed(AdminUsersSeeder::class);

    expect(User::query()->count())->toBe(1);
    expect(User::query()->where('email', 'admin@vellix.com')->exists())->toBeTrue();
    expect(User::query()->where('email', 'manager@vellix.lk')->exists())->toBeFalse();
});

it('upserts a cloned superadmin in place instead of colliding with the tenant unique index', function () {
    // The clone engine already copied admin@vellix.com into this tenant — the
    // upsert must resolve to this tenant's row, not INSERT a colliding one.
    User::factory()->create([
        'tenant_id' => currentTestTenant()->id,
        'email' => 'admin@vellix.com',
        'name' => 'Cloned',
    ]);

    $this->seed(MenuSeeder::class);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->seed(AdminUsersSeeder::class);

    expect(User::query()->count())->toBe(1);
    expect(User::query()->where('email', 'admin@vellix.com')->value('name'))->toBe('Admin User');
});
