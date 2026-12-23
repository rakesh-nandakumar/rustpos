<?php

/**
 * Gives each work package its own copy of the Rust code, so that several agents can work at once
 * without breaking each other's build. Scenarios and golden files stay in the main folder.
 *
 *   php migration/tools/work.php open    <package>   makes .work/<package>
 *   php migration/tools/work.php sync    <package>   merges what others published into the copy
 *   php migration/tools/work.php publish <package>   syncs, checks that everything compiles, then
 *                                                    copies the package's changes to the main folder
 *   php migration/tools/work.php changes <package>   lists what publish would copy
 *
 *   php migration/tools/work.php build   <package>   gives an open copy its own build folder
 *
 * Each copy builds into .work/.target/<package>: Cargo gives the same crate in two copies one build
 * id, so in a shared folder they'd undo each other's builds. The libraries, which are the same for
 * everyone, are hard links to the main folder's.
 */
const COPIED = ['crates', 'src', 'tests', 'database', 'resources', 'public', 'Cargo.toml', 'Cargo.lock',
    '.env', 'build.rs', 'package.json', 'tsconfig.json', 'vite.config.ts', 'components.json'];

[$self, $command, $package] = array_pad($argv, 3, '');
if (! in_array($command, ['open', 'sync', 'publish', 'changes', 'build'], true) || preg_match('/^[\w-]+$/', $package) !== 1) {
    fwrite(STDERR, "Usage: php work.php open|sync|publish|changes|build <package>\n");
    exit(64);
}
$main = str_replace('\\', '/', dirname(__DIR__, 2));
$work = "{$main}/.work/{$package}";
$base = "{$main}/.work/.base/{$package}";
if ($command !== 'open' && ! is_dir($work)) {
    fwrite(STDERR, "{$work} doesn't exist: run `open` first\n");
    exit(1);
}
@mkdir($base, 0777, true);
file_put_contents("{$main}/.work/.gitignore", "*\n");
$lock = fopen("{$main}/.work/.lock", 'c');
flock($lock, LOCK_EX);

exit(match ($command) {
    'open' => open($main, $work, $base),
    'sync' => sync($main, $work, $base) ? 0 : 1,
    'changes' => show(array_keys(changes($work, $base))),
    'publish' => publish($main, $work, $base),
    'build' => own_build_folder($main, $work),
});

/** @return array<string,string> hashes by relative path */
function files(string $root): array
{
    $files = [];
    foreach (COPIED as $name) {
        if (is_file("{$root}/{$name}")) {
            $files[$name] = md5_file("{$root}/{$name}");
        } elseif (is_dir("{$root}/{$name}")) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$name}", FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = md5_file($file->getPathname());
            }
        }
    }
    ksort($files);

    return $files;
}

function put(string $from, string $to, string $path): void
{
    if (! is_file("{$from}/{$path}")) {
        @unlink("{$to}/{$path}");

        return;
    }
    @mkdir(dirname("{$to}/{$path}"), 0777, true);
    copy("{$from}/{$path}", "{$to}/{$path}") || throw new RuntimeException("can't write {$to}/{$path}");
}

/** @return array<string,true> paths that differ, added and deleted ones included */
function changes(string $root, string $base): array
{
    [$now, $before] = [files($root), files($base)];

    return array_fill_keys(array_filter(array_keys($now + $before), fn ($path) => ($now[$path] ?? null) !== ($before[$path] ?? null)), true);
}

/** @param  list<string>  $paths */
function show(array $paths): int
{
    echo implode("\n", $paths)."\n";

    return 0;
}

function open(string $main, string $work, string $base): int
{
    if (is_dir("{$work}/crates")) {
        echo "{$work} is already open; use sync\n";

        return 0;
    }
    foreach (array_keys(files($main)) as $path) {
        put($main, $work, $path);
        put($main, $base, $path);
    }
    own_build_folder($main, $work);
    echo "opened {$work}\n";

    return 0;
}

function own_build_folder(string $main, string $work): int
{
    $target = "{$main}/.work/.target/".basename($work);
    $builds = "{$main}/target/debug/build";
    @mkdir("{$target}/debug/build", 0777, true);
    foreach (is_dir($builds) ? scandir($builds) : [] as $crate) {
        if ($crate[0] === '.' || str_starts_with($crate, 'rustpos') || is_dir("{$target}/debug/build/{$crate}")) {
            continue;
        }
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator("{$builds}/{$crate}", FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        @mkdir("{$target}/debug/build/{$crate}");
        foreach ($entries as $entry) {
            $to = "{$target}/debug/build/{$crate}/".$entries->getSubPathname();
            $entry->isDir() ? mkdir($to) : link($entry->getPathname(), $to);
        }
    }
    @mkdir("{$work}/.cargo");
    // Four jobs: seven copies on every thread at once ran the computer out of memory.
    // No line tables: they take a third of the disk space, and a panic names its line without them.
    file_put_contents("{$work}/.cargo/config.toml", "[build]\njobs = 4\ntarget-dir = \"{$target}\"\n\n[profile.dev]\ndebug = 0\n");
    echo "builds into {$target}\n";

    return 0;
}

function sync(string $main, string $work, string $base): bool
{
    $mine = changes($work, $base);
    $clean = true;
    foreach (array_keys(changes($main, $base)) as $path) {
        if (! isset($mine[$path])) {
            put($main, $work, $path);
        } elseif (is_file("{$main}/{$path}") && is_file("{$work}/{$path}") && md5_file("{$main}/{$path}") !== md5_file("{$work}/{$path}")) {
            $before = is_file("{$base}/{$path}") ? "{$base}/{$path}" : (string) tempnam(sys_get_temp_dir(), 'merge');
            if (add_lines("{$work}/{$path}", $before, "{$main}/{$path}")) {
                echo "merged   {$path}\n";
                put($main, $base, $path);
                continue;
            }
            exec(implode(' ', array_map(escapeshellarg(...), ['git', 'merge-file', '-L', 'yours', '-L', 'before', '-L', 'published', "{$work}/{$path}", $before, "{$main}/{$path}"])), $output, $conflicts);
            echo $conflicts === 0 ? "merged   {$path}\n" : "CONFLICT {$path}: resolve the <<<<<<< marks, then run this again\n";
            $clean = $clean && $conflicts === 0;
        }
        put($main, $base, $path);
    }
    foreach (array_keys(changes($work, $base)) as $path) {
        if (is_file("{$work}/{$path}") && preg_match('/^(<{7}|>{7}) /m', (string) file_get_contents("{$work}/{$path}"))) {
            echo "CONFLICT {$path} still has conflict marks\n";
            $clean = false;
        }
    }

    return $clean;
}

/**
 * Merges a file where both sides only added lines, as in a `mod.rs`: git would call two new lines
 * at the same place a conflict. Returns false, and changes nothing, when a side did more than that.
 */
function add_lines(string $mine, string $before, string $published): bool
{
    $read = fn (string $file) => explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($file)));
    $base = $read($before);
    $added = [];
    foreach ([$mine, $published] as $side => $file) {
        $at = 0;
        foreach ($read($file) as $line) {
            if ($line === ($base[$at] ?? null)) {
                $at++;
            } else {
                $added[$at][$side][] = $line;
            }
        }
        if ($at !== count($base)) {
            return false;
        }
    }
    $merged = [];
    for ($at = 0; $at <= count($base); $at++) {
        $lines = [...$added[$at][1] ?? [], ...array_diff($added[$at][0] ?? [], $added[$at][1] ?? [])];
        array_push($merged, ...$lines, ...array_slice($base, $at, 1));
    }
    file_put_contents($mine, implode("\n", $merged));

    return true;
}

function publish(string $main, string $work, string $base): int
{
    if (! sync($main, $work, $base)) {
        return 1;
    }
    $mine = array_keys(changes($work, $base));
    if ($mine === []) {
        echo "nothing to publish\n";

        return 0;
    }
    chdir($work);
    passthru('cargo check --workspace --tests --message-format short 2>&1', $failed);
    if ($failed !== 0) {
        echo "NOT PUBLISHED: fix the errors above and run this again\n";

        return 1;
    }
    foreach ($mine as $path) {
        put($work, $main, $path);
        put($work, $base, $path);
        echo "published {$path}\n";
    }

    return 0;
}
