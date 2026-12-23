<?php

/**
 * Checks the `path:line` sources in a flow list: the file must exist in
 * point-filament and have that many lines. Short names are read from
 * **XX** = `path` definitions. It can't tell whether the line says what the
 * rule claims.
 *
 *   php tools/check-citations.php parity/flows/W3.md
 */
$root = dirname(__DIR__, 3).'/point-filament';
$text = (string) file_get_contents($argv[1] ?? exit("Usage: php check-citations.php <flows.md>\n"));
preg_match_all('/\*\*([A-Za-z0-9]+)\*\*\s*=\s*`([^`]+)`/', $text, $m, PREG_SET_ORDER);
$short = array_column($m, 2, 1);
$all = [];
foreach (['app', 'config', 'database', 'resources', 'routes', 'tests', 'public/js', 'docs'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        $all[] = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    }
}
$lines = [];
$checked = $bad = 0;
preg_match_all('/`([A-Za-z0-9_.\/-]+):(\d+)(?:-:?(\d+))?`/', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
foreach ($m as $c) {
    $path = $short[$c[1][0]] ?? $c[1][0];
    if (! is_file("$root/$path")) { // a bare or partial path counts if it is unique
        $matches = array_values(array_filter($all, fn ($p) => str_ends_with($p, "/$path")));
        $path = count($matches) === 1 ? $matches[0] : $path;
    }
    $lines[$path] ??= is_file("$root/$path") ? count(file("$root/$path")) : null;
    $checked++;
    $line = (int) ($c[3][0] ?? $c[2][0]);
    if ($lines[$path] === null || $line > $lines[$path] || $line < 1) {
        $bad++;
        $at = substr_count($text, "\n", 0, $c[0][1]) + 1;
        echo "line $at: {$c[0][0]} ".($lines[$path] === null ? 'file not found (use a full path or a short name)' : "file has {$lines[$path]} lines")."\n";
    }
}
echo "$checked sources checked, $bad bad\n";
exit($bad ? 1 : 0);
