<?php

declare(strict_types=1);

const APP = __DIR__.'/../..';
const PHP_APP = APP.'/../point-filament';
const MIGRATION = APP.'/migration';

ini_set('memory_limit', '2G');

if (! is_file(PHP_APP.'/vendor/autoload.php')) {
    fwrite(STDERR, "Run `composer install` in point-filament first.\n");
    exit(2);
}

// Only the parser is wanted, so load Composer's class loader without the app's own `files` autoloads.
require_once PHP_APP.'/vendor/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader;
$loader->addPsr4('PhpParser\\', PHP_APP.'/vendor/nikic/php-parser/lib/PhpParser');
$loader->register();

require_once __DIR__.'/Csv.php';
require_once __DIR__.'/Risk.php';
require_once __DIR__.'/Inventory.php';
require_once __DIR__.'/Assignments.php';

/** @return list<string> */
function run(array $command, string $cwd, array $env = []): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env + getenv());
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);

    if (proc_close($process) !== 0) {
        fwrite(STDERR, implode(' ', $command)." failed:\n{$errors}{$output}\n");
        exit(2);
    }

    return array_values(array_filter(explode("\n", $output), fn (string $line): bool => $line !== ''));
}
