<?php

/**
 * Boots point-filament on the private MySQL's demo data, with a stopped clock. Its settings win
 * over the environment's, so that a fixture script can't reach another database.
 */
function boot_kit(string $root): Illuminate\Foundation\Application
{
    $settings = [
        'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3307',
        'DB_DATABASE' => 'vellix_point_scratch', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '',
        'FREEZE_NOW' => '2026-06-15 10:00:00', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array',
    ];
    foreach ($settings as $name => $value) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
    require_once dirname(__DIR__).'/boot-point-filament.php';
    $app = boot_point_filament($root);
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    return $app;
}

/** Runs the callback as the demo tenant's administrator. */
function as_admin(Closure $callback): mixed
{
    $tenant = App\Models\Central\Tenant::withoutGlobalScopes()->where('slug', 'vellix')->firstOrFail();

    return app(App\Services\CurrentContext::class)->runForTenant($tenant, function () use ($callback, $tenant): mixed {
        Illuminate\Support\Facades\Auth::setUser(App\Models\User::withoutGlobalScopes()->where('email', 'admin@vellix.com')->firstOrFail());

        return $callback($tenant);
    });
}

function write_fixture(string $target, mixed $data): void
{
    file_put_contents($target, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
}
