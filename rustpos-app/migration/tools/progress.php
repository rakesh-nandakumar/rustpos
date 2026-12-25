<?php

/**
 * How much of point-filament is ported, worked out from the ledger and the Rust code.
 *
 *   php migration/tools/progress.php [wave]     by kind of source file, or only for one wave
 *
 * A PHP class counts as
 *   started    when a Rust file's `//!` documentation names it: `App\Services\BatchService`. A file
 *              that ports more than one class lists the others after "Also ports", up to an empty
 *              `//!` line
 *   ported     when no TODO(port) or not_ported(..) is left in that file
 *   compared   when a parity scenario that calls it gives PHP's answer. That comes from the output
 *              of the last run, which this command saves:
 *              cargo test --test parity -- --nocapture > migration/logs/parity.txt
 * Tests, routes and other items without a class count once the ledger marks them `done`.
 */
$migration = dirname(__DIR__);
$root = dirname($migration);
$only = $argv[1] ?? null;

function files(string $folder, string $extension): iterable
{
    if (! is_dir($folder)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === $extension) {
            yield $file->getPathname();
        }
    }
}

$left = [];
foreach (['crates', 'src'] as $folder) {
    foreach (files("{$root}/{$folder}", 'rs') as $path) {
        $text = file_get_contents($path);
        $todo = substr_count($text, 'TODO(port)') + preg_match_all('/not_ported\(\s*"/', $text);
        preg_match_all('/^\s*\/\/!.*$/m', $text, $documentation);
        $documentation = implode("\n", $documentation[0]);
        // Of the classes named in passing only the first counts: later ones are mentions.
        $ported = preg_match('/`(App\\\\[\w\\\\]+)/', $documentation, $class) ? [$class[1]] : [];
        preg_match_all('/Also ports(.*?)(?=^\s*\/\/!\s*$|\z)/ms', $documentation, $also);
        preg_match_all('/`(App\\\\[\w\\\\]+)`/', implode("\n", $also[1]), $others);
        foreach (array_unique([...$ported, ...$others[1]]) as $name) {
            $left[$name] = ($left[$name] ?? 0) + $todo;
        }
    }
}

$compared = [];
$passed = [];
if (is_file("{$migration}/logs/parity.txt")) {
    preg_match_all('/^PASS\s+(\S+)/m', file_get_contents("{$migration}/logs/parity.txt"), $lines);
    $passed = array_unique($lines[1]);
}
foreach ($passed as $id) {
    $scenario = @file_get_contents("{$migration}/parity/scenarios/{$id}.json") ?: '';
    preg_match_all('/"(App\\\\\\\\[\w\\\\]+)(?:::|@|")/', $scenario, $classes);
    foreach ($classes[1] as $class) {
        $compared[str_replace('\\\\', '\\', $class)] = true;
    }
}

$lines = array_map(fn ($line) => explode("\t", rtrim($line, "\r\n")), file("{$migration}/ledger.tsv"));
$head = array_flip(array_shift($lines));
$kinds = [];
$totals = ['items' => 0, 'lines' => 0, 'started' => 0, 'ported' => 0, 'portedLines' => 0, 'compared' => 0, 'comparedLines' => 0];
foreach ($lines as $row) {
    [$kind, $wave, $size, $path, $status] = array_map(fn ($name) => $row[$head[$name]], ['kind', 'wave', 'lines', 'path', 'status']);
    if (in_array($status, ['reference', 'retire'], true) || ($only !== null && $wave !== $only)) {
        continue;
    }
    $class = preg_match('/^app\/(.+)\.php$/', $path, $match) ? 'App\\'.str_replace('/', '\\', $match[1]) : null;
    $ported = $status === 'done' || ($class !== null && ($left[$class] ?? 1) === 0);
    $size = $kind === 'test-case' ? 0 : (int) $size;
    $kinds[$kind] ??= $totals;
    foreach ([
        'items' => 1,
        'lines' => $size,
        'started' => (int) ($ported || isset($left[$class])),
        'ported' => (int) $ported,
        'portedLines' => $ported ? $size : 0,
        'compared' => (int) isset($compared[$class]),
        'comparedLines' => isset($compared[$class]) ? $size : 0,
    ] as $name => $amount) {
        $kinds[$kind][$name] += $amount;
    }
}

uasort($kinds, fn ($a, $b) => $b['lines'] <=> $a['lines']);
$percent = fn (int $part, int $all) => $all === 0 ? '' : sprintf('%.1f%%', 100 * $part / $all);
$row = '%-16s %6s %9s %8s %8s %9s %9s'."\n";
printf($row, 'kind', 'items', 'lines', 'started', 'ported', 'of lines', 'compared');
foreach ($kinds as $kind => $n) {
    printf($row, $kind, $n['items'], $n['lines'], $n['started'], $n['ported'], $percent($n['portedLines'], $n['lines']), $n['compared']);
    foreach ($n as $name => $amount) {
        $totals[$name] += $amount;
    }
}
printf($row, 'all', $totals['items'], $totals['lines'], $totals['started'], $totals['ported'], $percent($totals['portedLines'], $totals['lines']), $totals['compared']);
printf("compared with PHP: %s of the lines, by %d scenarios that pass\n", $percent($totals['comparedLines'], $totals['lines']), count($passed));
printf("left in started Rust files: %d TODO(port) or not_ported\n", array_sum($left));
