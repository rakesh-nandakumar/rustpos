<?php

/**
 * Runs point-filament's Demo\* seeders inside the default tenant, logged in as
 * the Full Administrator, without editing point-filament (PHP is frozen).
 *
 * The Demo seeders are not wired into DatabaseSeeder, so this script supplies
 * the context DatabaseSeeder would: a bound tenant (TenantScope fails closed
 * without one) and a full-admin actor (BranchScoped only bypasses for one).
 *
 * Usage: php seed-demo.php <path-to-point-filament> [tenant-slug] [admin-email]
 * Stops at the first failing seeder: later seeders build on earlier ones.
 */

require __DIR__.'/boot-point-filament.php';

$slug = $argv[2] ?? 'vellix';
$email = $argv[3] ?? 'admin@vellix.com';

$app = boot_point_filament($argv[1] ?? '');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Harness copies of point-filament's Demo seeders, fixed where the app has
// moved on since they were written. Every change is logged in
// demo-seeders/CHANGES.md.
spl_autoload_register(function (string $class): void {
    $prefix = 'Migration\\DemoSeeders\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__.'/demo-seeders/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// Order follows each seeder's docblock: branches/tills first, then people and
// catalogue, then stock in (purchasing), stock moves, sales, and the flows that
// layer on top of sales.
$seeders = [
    Migration\DemoSeeders\BranchSeeder::class,
    Migration\DemoSeeders\StaffSeeder::class,
    Migration\DemoSeeders\SupplierSeeder::class,
    Migration\DemoSeeders\CatalogSeeder::class,
    Migration\DemoSeeders\CustomerSeeder::class,
    Migration\DemoSeeders\PurchasingSeeder::class,
    Migration\DemoSeeders\StockOpsSeeder::class,
    Migration\DemoSeeders\LoyaltyVoucherSeeder::class,
    Migration\DemoSeeders\SalesSeeder::class,
    Migration\DemoSeeders\PaymentSeeder::class,
    Migration\DemoSeeders\ReturnSeeder::class,
    Migration\DemoSeeders\CreditNoteSeeder::class,
    Migration\DemoSeeders\ReversalSeeder::class,
];

$tenant = App\Models\Central\Tenant::query()->where('slug', $slug)->first();
if (! $tenant) {
    fwrite(STDERR, "Tenant '{$slug}' not found. Run migrate + db:seed first.\n");
    exit(65);
}

// A fresh install grants the default tenant only the permissions that existed
// when its migration ran (21), so modules like the POS are switched off. Give
// it the full ceiling the way Master Control does for a real business.
app(App\Services\Tenancy\TenantProvisioner::class)->grantEntitlements($tenant);

// Collection::random() uses PHP's unseedable secure engine; the seeder copies
// call demoRandom() instead, which draws from mt_rand (seeded via SEED).
Illuminate\Support\Collection::macro('demoRandom', function (?int $number = null) {
    $items = $this->values()->all();
    if ($items === []) {
        throw new InvalidArgumentException('demoRandom() on an empty collection');
    }
    if ($number === null) {
        return $items[mt_rand(0, count($items) - 1)];
    }
    $keys = array_keys($items);
    shuffle($keys);

    return new static(array_map(fn ($k) => $items[$k], array_slice($keys, 0, $number)));
});

$suppliers = fn () => Illuminate\Support\Facades\DB::table('suppliers')->where('tenant_id', $tenant->id);

$exit = app(App\Services\CurrentContext::class)->runForTenant($tenant, function () use ($seeders, $email, $suppliers): int {
    $admin = App\Models\User::query()->where('email', $email)->first();
    if (! $admin) {
        fwrite(STDERR, "Admin user '{$email}' not found in this tenant.\n");

        return 66;
    }
    Illuminate\Support\Facades\Auth::login($admin);

    foreach ($seeders as $class) {
        $started = microtime(true);
        echo str_pad(class_basename($class), 24).' ... ';
        try {
            app($class)->setContainer(app())->__invoke();
        } catch (Throwable $e) {
            echo "FAILED\n";
            fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n  at ".$e->getFile().':'.$e->getLine()."\n");
            fwrite(STDERR, implode("\n", array_slice(explode("\n", $e->getTraceAsString()), 0, 12))."\n");

            return 1;
        }
        printf("ok (%.1fs)\n", microtime(true) - $started);

        // The Demo seeders predate GrnService's supplier credit-limit check:
        // opening-stock GRNs run to tens of millions against random limits of
        // at most Rs. 1M. Lift the limits (0 = no limit) while the rest seed,
        // then put the seeded limits back so the data still shows them.
        if ($class === Migration\DemoSeeders\SupplierSeeder::class) {
            $limits = $suppliers()->pluck('credit_limit', 'id')->all();
            $suppliers()->update(['credit_limit' => 0]);
        }
    }

    foreach ($limits ?? [] as $id => $limit) {
        $suppliers()->where('id', $id)->update(['credit_limit' => $limit]);
    }
    echo 'restored credit limits on '.count($limits ?? [])." suppliers\n";

    Illuminate\Support\Facades\Auth::logout();

    return 0;
});

exit($exit);
