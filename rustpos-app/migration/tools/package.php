<?php

/**
 * Lists a work package's PHP files, their sizes and ledger status, and the open TODO(port)s of its models.
 *
 *   php migration/tools/package.php                 every package's totals, and files that no package owns
 *   php migration/tools/package.php C-catalogue     one package's files
 */
$migration = dirname(__DIR__);
$app = dirname($migration, 2).'/point-filament/app';
$owners = [];
foreach (file("{$migration}/packages.tsv", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if ($line[0] !== '#') {
        [$package, $prefix] = explode("\t", $line);
        $owners[$prefix] = $package;
    }
}
uksort($owners, fn ($a, $b) => strlen($b) <=> strlen($a));

$status = [];
foreach (file("{$migration}/ledger.tsv", FILE_IGNORE_NEW_LINES) as $line) {
    $row = explode("\t", $line);
    $status[$row[6]] = $row[8];
}

$packages = [];
foreach (['Services', 'Support', 'Models'] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$app}/{$folder}", FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($app) + 1));
        $package = '(none)';
        foreach ($owners as $prefix => $owner) {
            if (str_starts_with($path, $prefix)) {
                $package = $owner;
                break;
            }
        }
        $todo = 0;
        if ($folder === 'Models') {
            $rust = dirname($migration).'/crates/data/src/models/'.strtolower(preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1_$2', substr($path, 7, -4))).'.rs';
            $todo = is_file($rust) ? substr_count(file_get_contents($rust), 'TODO(port)') : 0;
        }
        $packages[$package][$path] = [count(file($file->getPathname())), $todo, $status["app/{$path}"] ?? '?'];
    }
}
ksort($packages);

$only = $argv[1] ?? null;
foreach ($packages as $package => $files) {
    if ($only !== null && $only !== $package) {
        continue;
    }
    $services = array_filter($files, fn ($path) => ! str_starts_with($path, 'Models/'), ARRAY_FILTER_USE_KEY);
    printf("%-16s %3d services and support classes, %6d lines, %3d models with %3d TODO(port)\n", $package, count($services),
        array_sum(array_column($services, 0)), count($files) - count($services), array_sum(array_column($files, 1)));
    if ($only !== null || $package === '(none)') {
        ksort($files);
        foreach ($files as $path => [$lines, $todo, $state]) {
            if ($package !== '(none)' || $lines > 0) {
                printf("  %-62s %5d lines  %-8s%s\n", "app/{$path}", $lines, $state, $todo ? "  {$todo} TODO(port)" : '');
            }
        }
    }
}
