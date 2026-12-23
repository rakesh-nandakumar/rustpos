<?php

/**
 * `php artisan`, but booted through boot-point-filament.php so the
 * MARIADB_COMPAT fixes apply. Usage:
 *   php artisan.php <path-to-point-filament> <artisan command and options...>
 */

require __DIR__.'/boot-point-filament.php';

$app = boot_point_filament($argv[1] ?? '');

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$input = new Symfony\Component\Console\Input\ArgvInput(array_merge(['artisan'], array_slice($argv, 2)));
$status = $kernel->handle($input, new Symfony\Component\Console\Output\ConsoleOutput);
$kernel->terminate($input, $status);

exit($status);
