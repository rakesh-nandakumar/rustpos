<?php

/**
 * Boots point-filament from outside its folder (PHP is frozen: we never edit it).
 *
 * MARIADB_COMPAT=1 applies local-only fixes for running the MySQL 8 app on
 * XAMPP MariaDB 10.4. Never set it against MySQL 8.
 *   - SQL modes: production sessions use Laravel's strict set, including
 *     ONLY_FULL_GROUP_BY. MariaDB 10.4's version of that check rejects valid
 *     MySQL 8 SQL (e.g. the daily_sales_summary view selects DATE(created_at)
 *     while grouping by DATE(created_at)), so it is dropped. The other five
 *     strict modes stay on.
 *
 * On MySQL 8, one old migration (2026_05_31_021534) fails: it uses CAST(.. AS INTEGER), which only
 * MariaDB accepts. The harness runs it as CAST(.. AS SIGNED), the same thing. Always on, since no
 * other query contains it.
 */

function boot_point_filament(string $root): Illuminate\Foundation\Application
{
    // Absolute before chdir(): a relative path would be resolved a second time after it.
    $root = str_replace('\\', '/', (string) realpath($root));
    if ($root === '' || ! is_file($root.'/artisan')) {
        fwrite(STDERR, "Not a point-filament folder: {$root}\n");
        exit(64);
    }

    chdir($root);
    require_once $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';

    Illuminate\Database\Connection::resolverFor('mysql', fn ($pdo, $database, $prefix, $config) => new class($pdo, $database, $prefix, $config) extends Illuminate\Database\MySqlConnection
    {
        protected function run($query, $bindings, Closure $callback)
        {
            return parent::run(str_replace(' AS INTEGER)', ' AS SIGNED)', $query), $bindings, $callback);
        }
    });

    if (getenv('MARIADB_COMPAT') === '1') {
        $app->afterBootstrapping(
            Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
            function ($app): void {
                $app['config']->set('database.connections.mysql.modes', [
                    'STRICT_TRANS_TABLES',
                    'NO_ZERO_IN_DATE',
                    'NO_ZERO_DATE',
                    'ERROR_FOR_DIVISION_BY_ZERO',
                    'NO_ENGINE_SUBSTITUTION',
                ]);
            },
        );
    }

    // FREEZE_NOW / SEED make a run reproducible (used to build fixtures):
    // a fixed clock in PHP and in the database session, seeded mt_rand and
    // Faker, and counter-based UUIDs, ULIDs and random strings.
    if (($now = getenv('FREEZE_NOW')) !== false && $now !== '') {
        $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\BootProviders::class, function () use ($now): void {
            $frozen = Illuminate\Support\Carbon::parse($now, 'UTC');
            Illuminate\Support\Carbon::setTestNow($frozen);
            Carbon\CarbonImmutable::setTestNow($frozen->toImmutable());
            Illuminate\Support\Facades\DB::connection()->unprepared('SET timestamp = '.$frozen->getTimestamp());
        });
    }
    if (($seed = getenv('SEED')) !== false && $seed !== '') {
        $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\BootProviders::class, function () use ($seed): void {
            mt_srand((int) $seed);
            fake()->seed((int) $seed);
            // One counter per process (by reference: arrow functions would copy
            // it). Each artisan process of a build passes its own SEED_STAGE so
            // ids issued by `migrate` never repeat in `db:seed`.
            $n = (int) getenv('SEED_STAGE') * 1_000_000_000;
            Illuminate\Support\Str::createUuidsUsing(function () use (&$n) {
                return Ramsey\Uuid\Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$n));
            });
            Illuminate\Support\Str::createUlidsUsing(function () use (&$n) {
                return new Symfony\Component\Uid\Ulid(sprintf('01J%023d', ++$n));
            });
            Illuminate\Support\Str::createRandomStringsUsing(function (int $length) use (&$n) {
                return substr(str_repeat(sprintf('%010d', ++$n), intdiv($length, 10) + 1), 0, $length);
            });
        });
    }

    return $app;
}
