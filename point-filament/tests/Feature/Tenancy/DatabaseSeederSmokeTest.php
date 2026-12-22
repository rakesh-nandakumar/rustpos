<?php

use App\Models\Customers\Customer;
use App\Models\User;

/**
 * The /seed route runs the full DatabaseSeeder. It must provision a clean
 * install WITHOUT the live tenant's baggage: no customer
 * book, no sales reps / cashiers / stock keepers / managers — only the
 * superadmin.
 */
it('db:seed provisions only the superadmin and no customers', function () {
    $this->seed();

    expect(Customer::query()->count())->toBe(0);

    expect(User::query()->count())->toBe(1);
    expect(User::query()->where('email', 'admin@vellix.com')->exists())->toBeTrue();
});
