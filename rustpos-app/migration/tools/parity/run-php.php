<?php

/**
 * Runs parity scenarios against point-filament and records what happened:
 * each step's return value or exception, the rows the run inserted, updated
 * and deleted, mail sent and jobs queued. Everything runs inside a database
 * transaction that is rolled back, so the fixture database is left unchanged.
 *
 *   php run-php.php <point-filament> record <scenario.json|dir>... [--force]
 *   php run-php.php <point-filament> check  <scenario.json|dir>...
 *   php run-php.php <point-filament> twice  <scenario.json|dir>...   determinism check
 *   php run-php.php <point-filament> show   <scenario.json|dir>...   prints the record and writes nothing
 *   php run-php.php <point-filament> cover  <scenario.json|dir>... [--engine=pcov|xdebug]
 *       code coverage of point-filament/app, written to parity/coverage/<engine>.json
 *       (pcov: lines, fast; xdebug: lines and branches, slow). Needs ../get-coverage-tools.sh.
 *       With --for=app/Services/X.php (repeatable) it prints the uncovered lines of those files instead.
 *
 * Scenarios run in parallel, one per database copy (--jobs=N, default 4; make
 * copies with COPIES=4 load-fixture.sh).
 *
 * Every database copy has a lock file, shared with the Rust runner, so runs started at the same
 * time wait for each other.
 *
 * Env: PARITY_DB (default vellix_point_parity), DB_PORT (default 3307, tools/mysql8.sh).
 * Scenario and golden formats: ../../parity/README.md
 */

const EXCLUDED_TABLES = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'];
const PARITY_DIR = __DIR__.'/../../parity';

[$self, $root, $mode] = array_pad($argv, 3, '');
$args = array_slice($argv, 3);
// Absolute, because booting point-filament changes the working directory.
$root = (string) realpath($root);

if ($mode === 'one') {
    exit(run_one($root, $args[0], $args[1], $args[2] ?? ''));
}
if (! in_array($mode, ['record', 'check', 'twice', 'show', 'cover'], true) || $args === []) {
    fwrite(STDERR, "Usage: php run-php.php <point-filament> record|check|twice|show|cover <scenario.json|dir>... [--force] [--engine=pcov|xdebug]\n");
    exit(64);
}
exit(run_many($root, $mode, $args));

// ---------------------------------------------------------------- parent ---

function run_many(string $root, string $mode, array $args): int
{
    $force = in_array('--force', $args, true);
    $engine = in_array('--engine=xdebug', $args, true) ? 'xdebug' : 'pcov';
    $jobs = 4;
    $files = $for = [];
    foreach ($args as $arg) {
        if (preg_match('/^--jobs=(\d+)$/', $arg, $m)) {
            $jobs = max(1, (int) $m[1]);
        } elseif (str_starts_with($arg, '--for=')) {
            $for[] = substr($arg, 6);
        } elseif (! str_starts_with($arg, '--')) {
            $files = array_merge($files, is_dir($arg) ? scenario_files($arg) : [$arg]);
        }
    }

    // In "twice" mode each scenario is two tasks, usually on different database copies.
    $repeat = $mode === 'twice' ? 2 : 1;
    $tasks = [];
    foreach ($files as $file) {
        array_push($tasks, ...array_fill(0, $repeat, $file));
    }
    $runs = run_pool($root, $tasks, $jobs, $mode === 'cover' ? $engine : '');

    $coverage = [];
    $failed = 0;
    foreach ($files as $i => $file) {
        $scenario = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $golden = PARITY_DIR.'/golden/php/'.$scenario['id'].'.json';
        $first = $runs[$i * $repeat];
        if (is_string($first)) {
            echo "ERROR  {$scenario['id']}: {$first}\n";
            $failed++;
            continue;
        }

        if ($mode === 'cover') {
            merge_coverage($coverage, $first['coverage']);
            echo "COVER  {$scenario['id']}\n";
            continue;
        }

        if ($mode === 'twice') {
            $second = $runs[$i * $repeat + 1];
            $diff = is_string($second) ? "second run: {$second}" : first_difference($first, $second);
            echo ($diff === null ? 'SAME   ' : 'DIFFERS').' '.$scenario['id'].($diff ? "  at {$diff}" : '')."\n";
            $failed += $diff === null ? 0 : 1;
            continue;
        }

        if ($mode === 'show') {
            echo encode($first);
            continue;
        }

        $existing = is_file($golden) ? json_decode((string) file_get_contents($golden), true) : null;
        $diff = $existing === null ? null : first_difference($existing, $first);
        if ($mode === 'check') {
            $status = $existing === null ? 'MISSING' : ($diff === null ? 'PASS   ' : 'DIFF   ');
            echo "{$status} {$scenario['id']}".($diff ? "  at {$diff}" : '')."\n";
            $failed += $status === 'PASS   ' ? 0 : 1;
            continue;
        }

        if ($existing !== null && $diff !== null && ! $force) {
            echo "KEPT   {$scenario['id']}: differs from golden at {$diff} (use --force to replace)\n";
            $failed++;
            continue;
        }
        @mkdir(dirname($golden), 0777, true);
        file_put_contents($golden, encode($first));
        echo ($existing === null ? 'NEW    ' : ($diff === null ? 'SAME   ' : 'REPLACED')).' '.$scenario['id']."\n";
    }
    if ($mode === 'cover') {
        $for === [] ? write_coverage($engine, $coverage) : print_uncovered($root, $coverage, $for);
    }

    return $failed === 0 ? 0 : 1;
}

/**
 * Runs the tasks in child processes, one per database copy at a time, so two
 * scenarios never share a database.
 *
 * @param  list<string>  $tasks  scenario files
 * @return list<array<string,mixed>|string> per task: the recorded run, or an error message
 */
function run_pool(string $root, array $tasks, int $jobs, string $engine): array
{
    [$free, $locks] = lock_databases(array_slice(parity_databases(), 0, $jobs), count($tasks));
    $bin = str_replace('/', '\\', dirname(__DIR__)).'\\.bin\\';
    $flags = match ($engine) {
        'pcov' => ['-d', "extension={$bin}php_pcov.dll", '-d', 'pcov.enabled=1', '-d', 'pcov.directory='.str_replace('\\', '/', realpath($root)).'/app'],
        'xdebug' => ['-d', "zend_extension={$bin}php_xdebug.dll", '-d', 'xdebug.mode=coverage', '-d', 'memory_limit=1G'],
        default => [],
    };
    $results = $running = [];
    $next = 0;
    while ($next < count($tasks) || $running !== []) {
        while ($free !== [] && $next < count($tasks)) {
            $db = array_shift($free);
            $out = tempnam(sys_get_temp_dir(), 'parity');
            $process = proc_open([PHP_BINARY, ...$flags, __FILE__, $root, 'one', $tasks[$next], $out, $engine],
                [1 => ['file', "{$out}.log", 'w'], 2 => ['file', "{$out}.log", 'a']], $pipes, null, ['PARITY_DB' => $db] + getenv());
            $running[$next++] = [$process, $db, $out];
        }
        foreach ($running as $i => [$process, $db, $out]) {
            $status = proc_get_status($process);
            if ($status['running']) {
                continue;
            }
            proc_close($process);
            $result = $status['exitcode'] === 0 ? json_decode((string) file_get_contents($out), true) : null;
            $results[$i] = is_array($result) ? $result
                : "exit {$status['exitcode']}: ".trim(substr((string) @file_get_contents("{$out}.log"), -1500));
            @unlink($out);
            @unlink("{$out}.log");
            unset($running[$i]);
            $free[] = $db;
        }
        usleep(20_000);
    }

    return $results;
}

/**
 * Waits for one database copy, and takes up to $wanted that nobody else is using.
 *
 * @return array{list<string>, list<resource>} the databases, and the lock files to keep open
 */
function lock_databases(array $databases, int $wanted): array
{
    $dir = dirname(__DIR__).'/.bin/parity-locks';
    @mkdir($dir, 0777, true);
    $files = array_map(fn (string $db) => fopen("{$dir}/{$db}", 'c'), array_combine($databases, $databases));
    while (true) {
        $locks = [];
        foreach ($files as $db => $file) {
            if (count($locks) < $wanted && flock($file, LOCK_EX | LOCK_NB)) {
                $locks[$db] = $file;
            }
        }
        if ($locks !== [] || $wanted === 0) {
            return [array_keys($locks), array_values($locks)];
        }
        usleep(200_000);
    }
}

/** @return list<string> PARITY_DB and its numbered copies (load-fixture.sh, COPIES=n) */
function parity_databases(): array
{
    $first = getenv('PARITY_DB') ?: 'vellix_point_parity';
    $pdo = new PDO(sprintf('mysql:host=%s;port=%s', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '3307'),
        getenv('DB_USERNAME') ?: 'root', getenv('DB_PASSWORD') ?: '');
    $copies = $pdo->query('SELECT schema_name FROM information_schema.schemata WHERE schema_name REGEXP '
        .$pdo->quote('^'.preg_replace('/_parity$/', '', $first).'_[0-9]+_parity$').' ORDER BY schema_name')->fetchAll(PDO::FETCH_COLUMN);

    return [$first, ...$copies];
}
function scenario_files(string $dir): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (str_ends_with($f->getFilename(), '.json')) {
            $files[] = str_replace('\\', '/', $f->getPathname());
        }
    }
    sort($files);

    return $files;
}

function first_difference(mixed $a, mixed $b, string $path = '$'): ?string
{
    if (is_array($a) && is_array($b)) {
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $key) {
            if (! array_key_exists($key, $a) || ! array_key_exists($key, $b)) {
                return "{$path}.{$key} (missing on one side)";
            }
            if (($d = first_difference($a[$key], $b[$key], "{$path}.{$key}")) !== null) {
                return $d;
            }
        }

        return null;
    }

    return $a === $b ? null : $path.' ('.json_encode($a).' vs '.json_encode($b).')';
}

function encode(array $data): string
{
    return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/** Adds one run's hits: a line or branch is covered if any scenario reaches it. */
function merge_coverage(array &$total, array $run): void
{
    foreach ($run as $file => $data) {
        foreach (['lines', 'branches'] as $kind) {
            foreach ($data[$kind] ?? [] as $key => $hit) {
                $total[$file][$kind][$key] = max($hit, $total[$file][$kind][$key] ?? 0);
            }
        }
    }
}

/** @param  list<string>  $files  relative to point-filament */
function print_uncovered(string $root, array $coverage, array $files): void
{
    foreach ($files as $file) {
        $lines = $coverage[$file]['lines'] ?? [];
        echo "\n{$file}: ".count(array_filter($lines)).' of '.count($lines)." lines reached\n";
        $source = file("{$root}/{$file}");
        foreach (array_keys(array_filter($lines, fn ($hit) => $hit === 0)) as $line) {
            echo sprintf("%6d  %s\n", $line, rtrim($source[$line - 1]));
        }
    }
}

/** Uncovered lines and branches per file; app files no scenario loaded are absent. */
function write_coverage(string $engine, array $coverage): void
{
    ksort($coverage);
    $report = [];
    foreach ($coverage as $file => $data) {
        foreach (['lines', 'branches'] as $kind) {
            if (($all = $data[$kind] ?? []) !== []) {
                ksort($all, SORT_NATURAL);
                $report[$file][$kind] = ['covered' => count(array_filter($all)), 'total' => count($all),
                    'uncovered' => array_keys(array_filter($all, fn ($hit) => $hit === 0))];
            }
        }
    }
    @mkdir(PARITY_DIR.'/coverage', 0777, true);
    file_put_contents(PARITY_DIR."/coverage/{$engine}.json", encode($report));
    echo count($report)." files -> parity/coverage/{$engine}.json\n";
}

// ----------------------------------------------------------------- child ---

function start_coverage(string $engine, string $root): void
{
    if ($engine === 'pcov') {
        pcov\clear();
        pcov\start();
    } elseif ($engine === 'xdebug') {
        xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
    }
}

/** @return array<string,array{lines:array<int,int>,branches?:array<string,int>}> 1 = reached, 0 = not */
function collect_coverage(string $engine, string $root): array
{
    if ($engine === 'pcov') {
        pcov\stop();
        $raw = array_map(fn ($lines) => ['lines' => $lines], pcov\collect());
    } else {
        $raw = xdebug_get_code_coverage();
        xdebug_stop_code_coverage();
    }
    $base = str_replace('\\', '/', realpath($root)).'/';
    $out = [];
    foreach ($raw as $file => $data) {
        $entry = [];
        foreach ($data['lines'] as $line => $hits) {
            if ($hits !== -2) { // -2: unreachable code (Xdebug)
                $entry['lines'][$line] = $hits > 0 ? 1 : 0;
            }
        }
        foreach ($data['functions'] ?? [] as $name => $function) {
            foreach ($function['branches'] as $i => $b) {
                $entry['branches']["{$b['line_start']}-{$b['line_end']} {$name} #{$i}"] = $b['hit'] ? 1 : 0;
            }
        }
        $out[str_replace($base, '', str_replace('\\', '/', $file))] = $entry;
    }

    return $out;
}

function run_one(string $root, string $file, string $out, string $engine = ''): int
{
    if ($engine === 'xdebug') { // before any file loads: Xdebug filters at compile time
        xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [realpath($root.'/app').DIRECTORY_SEPARATOR]);
    }
    $scenario = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

    foreach ([
        'DB_DATABASE' => getenv('PARITY_DB') ?: 'vellix_point_parity',
        'DB_PORT' => getenv('DB_PORT') ?: '3307',
        'MAIL_MAILER' => 'array',
        'BROADCAST_CONNECTION' => 'null',
        'SESSION_DRIVER' => 'array',
        'APP_ENV' => 'local',
    ] as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    require_once __DIR__.'/../boot-point-filament.php';
    $app = boot_point_filament($root);
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    $db = Illuminate\Support\Facades\DB::connection();
    if (! str_ends_with($db->getDatabaseName(), '_parity')) {
        fwrite(STDERR, "refusing to run against {$db->getDatabaseName()}: parity databases end in _parity\n");

        return 2;
    }

    // Every disk becomes an empty folder of this run: point-filament's own
    // storage stays untouched and the files written can be recorded.
    $storage = "{$out}.files";
    foreach (array_keys(config('filesystems.disks')) as $disk) {
        config(["filesystems.disks.{$disk}" => ['driver' => 'local', 'root' => "{$storage}/{$disk}", 'url' => "/{$disk}", 'throw' => true]]);
    }

    // Deterministic clock, ids and random strings (mirrored by the Rust runner).
    $now = Illuminate\Support\Carbon::parse($scenario['now'] ?? '2026-06-15 10:00:00', 'UTC');
    Illuminate\Support\Carbon::setTestNow($now);
    Carbon\CarbonImmutable::setTestNow($now->toImmutable());
    $db->unprepared('SET timestamp = '.$now->getTimestamp());
    $seq = 0;
    // By reference: an arrow function would copy $seq and repeat the first value.
    Illuminate\Support\Str::createUuidsUsing(function () use (&$seq) {
        return Ramsey\Uuid\Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$seq));
    });
    Illuminate\Support\Str::createUlidsUsing(function () use (&$seq) {
        return new Symfony\Component\Uid\Ulid(sprintf('01J%023d', ++$seq));
    });
    Illuminate\Support\Str::createRandomStringsUsing(function (int $length) use (&$seq) {
        return substr(str_repeat(sprintf('%08d', ++$seq), intdiv($length, 8) + 1), 0, $length);
    });
    mt_srand((int) ($scenario['seed'] ?? 1));
    Illuminate\Support\Facades\Queue::fake();

    // Outer transaction, as Laravel's DatabaseTransactions test trait does it,
    // so after-commit callbacks of the code under test still fire.
    $manager = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([$db->getName()]);
    $app->instance('db.transactions', $manager);
    $db->setTransactionManager($manager);
    $quietly = function (callable $fn) use ($db): void {
        $dispatcher = $db->getEventDispatcher();
        $db->unsetEventDispatcher();
        $fn();
        $db->setEventDispatcher($dispatcher);
    };
    $quietly(fn () => $db->beginTransaction());

    $written = [];
    $db->listen(function ($query) use (&$written): void {
        if (preg_match('/^\s*(?:insert(?:\s+ignore)?\s+into|replace\s+into|update|delete\s+from|delete\s+[`"]?\w+[`"]?\s+from|truncate(?:\s+table)?)\s+[`"]?(\w+)/i', $query->sql, $m)) {
            $written[$m[1]] = true;
        }
    });

    $at = function (?string $time) use ($db): void {
        if ($time !== null) {
            $now = Illuminate\Support\Carbon::parse($time, 'UTC');
            Illuminate\Support\Carbon::setTestNow($now);
            Carbon\CarbonImmutable::setTestNow($now->toImmutable());
            $db->unprepared('SET timestamp = '.$now->getTimestamp());
        }
    };
    $sent = fn () => app('mail.manager')->mailer()->getSymfonyTransport()->messages();
    $setup = null;

    $tenant = App\Models\Central\Tenant::query()->where('slug', $scenario['tenant'] ?? 'vellix')->firstOrFail();
    $steps = app(App\Services\CurrentContext::class)->runForTenant($tenant, function () use ($scenario, $engine, $root, $db, $at, $sent, $now, &$written, &$setup): array {
        if ($actor = $scenario['actor'] ?? null) {
            Illuminate\Support\Facades\Auth::setUser(App\Models\User::query()->where('email', $actor)->firstOrFail());
        }
        if (isset($scenario['branch'])) {
            app(App\Services\CurrentContext::class)->setBranch((int) $scenario['branch']);
        }
        foreach ($scenario['session'] ?? [] as $key => $value) {
            session()->put($key, $value);
        }

        $results = [];
        foreach ($scenario['setup'] ?? [] as $step) {
            $at($step['now'] ?? null);
            $results['setup'][] = ['result' => call_step($step['call'], resolve_arg($step['args'] ?? [], $results))];
        }
        if (isset($scenario['setup'])) {
            $at($now->toDateTimeString());
            $setup = after_setup($db, $results['setup'], array_keys($written));
            $setup['mail'] = count($sent());
            $setup['jobs'] = array_map(count(...), Illuminate\Support\Facades\Queue::pushedJobs());
        }

        if ($admin = $scenario['central'] ?? null) {
            // The landlord's panel: its own guard, and no tenant.
            app(App\Services\CurrentContext::class)->forgetTenant();
            app(App\Services\CurrentContext::class)->markCentral();
            Illuminate\Support\Facades\Auth::shouldUse('central');
            Illuminate\Support\Facades\Auth::guard('central')->setUser(App\Models\Central\CentralAdmin::query()->where('email', $admin)->firstOrFail());
        }

        start_coverage($engine, $root);
        foreach ($scenario['steps'] as $i => $step) {
            $at($step['now'] ?? null);
            try {
                $args = resolve_arg($step['args'] ?? [], $results);
                $value = call_step($step['call'], $args);
                $results[$i] = ['result' => $value];
            } catch (Throwable $e) {
                $results[$i] = ['exception' => describe_exception($e, $scenario['rejections'] ?? false)];
                break;
            }
        }

        unset($results['setup']);

        return $results;
    });

    $coverage = $engine === '' ? null : collect_coverage($engine, $root);

    $mail = [];
    foreach ($sent()->slice($setup['mail'] ?? 0) as $message) {
        $email = $message->getOriginalMessage();
        $mail[] = [
            'to' => array_map(fn ($a) => $a->getAddress(), method_exists($email, 'getTo') ? $email->getTo() : []),
            'subject' => method_exists($email, 'getSubject') ? $email->getSubject() : null,
        ];
    }
    $jobs = [];
    foreach (Illuminate\Support\Facades\Queue::pushedJobs() as $class => $pushed) {
        if (($count = count($pushed) - ($setup['jobs'][$class] ?? 0)) > 0) {
            $job = ['class' => $class, 'count' => $count];
            if ($class === Illuminate\Notifications\SendQueuedNotifications::class) {
                // The panel's bell: who gets which message.
                $job['messages'] = array_map(fn (array $push): array => [
                    'to' => $push['job']->notifiables->modelKeys(),
                    'data' => $push['job']->notification->toArray(),
                ], array_slice($pushed, -$count));
            }
            $jobs[] = $job;
        }
    }

    // Every table is compared, not only those named in the SQL seen above:
    // foreign keys with ON DELETE CASCADE / SET NULL change others silently.
    $tables = array_values(array_diff(base_tables($db), EXCLUDED_TABLES));
    $after = [];
    foreach ($tables as $t) {
        $after[$t] = snapshot($db, $t);
    }
    $quietly(fn () => $db->rollBack());
    $diff = $setupDiff = [];
    foreach ($tables as $t) {
        $before = snapshot($db, $t);
        if ($setup !== null) {
            if (($tableDiff = diff_rows($before, $setup['rows'][$t], primary_key($db, $t))) !== []) {
                $setupDiff[$t] = $tableDiff;
            }
            $before = $setup['rows'][$t];
        }
        $tableDiff = diff_rows($before, $after[$t], primary_key($db, $t));
        if ($tableDiff !== []) {
            $diff[$t] = $tableDiff;
        }
    }
    foreach (array_keys($written + $diff + $setupDiff) as $t) {
        $db->unprepared("ALTER TABLE `{$t}` AUTO_INCREMENT = 1");
    }
    $db->unprepared('SET timestamp = DEFAULT');

    $record = [
        'id' => $scenario['id'],
        ...($setup === null ? [] : ['setup' => ['results' => $setup['results'], 'db' => $setupDiff, 'next_ids' => $setup['next_ids']]]),
        'steps' => array_map(fn ($r) => isset($r['result']) || array_key_exists('result', $r)
            ? ['result' => normalize($r['result'])] : $r, $steps),
        'db' => $diff,
        'mail' => $mail,
        'jobs' => $jobs,
        'files' => written_files($storage),
    ];
    foreach ($scenario['mask'] ?? [] as $path) {
        mask($record, explode('.', $path));
    }
    if (getenv('PARITY_MEMORY')) {
        fwrite(STDERR, sprintf("peak memory %d MB\n", memory_get_peak_usage(true) >> 20));
    }
    file_put_contents($out, encode($coverage === null ? $record : $record + ['coverage' => $coverage]));

    return 0;
}

/**
 * What the setup left behind, for the Rust runner to put back without running the setup itself.
 *
 * @param  list<string>  $written  the tables it wrote to
 */
function after_setup(Illuminate\Database\Connection $db, array $results, array $written): array
{
    $db->unprepared('SET SESSION information_schema_stats_expiry = 0');
    $nextIds = $rows = [];
    foreach ($db->select('SELECT table_name AS t, auto_increment AS n FROM information_schema.tables
        WHERE table_schema = DATABASE() AND auto_increment IS NOT NULL') as $table) {
        if (in_array($table->t, $written, true)) {
            $nextIds[$table->t] = $table->n;
        }
    }
    ksort($nextIds);
    foreach (array_diff(base_tables($db), EXCLUDED_TABLES) as $t) {
        $rows[$t] = snapshot($db, $t);
    }

    return ['results' => normalize($results), 'rows' => $rows, 'next_ids' => $nextIds];
}

/** @return array<string,array{bytes:int,sha1:string}> by "disk/path"; empties the folder */
function written_files(string $storage): array
{
    $files = [];
    if (is_dir($storage)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
                continue;
            }
            $path = str_replace('\\', '/', substr($item->getPathname(), strlen($storage) + 1));
            $files[$path] = ['bytes' => $item->getSize(), 'sha1' => sha1_file($item->getPathname())];
            unlink($item->getPathname());
        }
        unset($items, $item);
        rmdir($storage);
    }
    ksort($files);

    return $files;
}

function call_step(string $call, array $args): mixed
{
    if ($call === 'screen') {
        require_once __DIR__.'/screen.php';

        return press_screen(...$args);
    }
    if (str_contains($call, '@')) {
        [$class, $method] = explode('@', $call, 2);

        return app($class)->{$method}(...$args);
    }
    [$class, $method] = explode('::', $call, 2);

    return $class::{$method}(...$args);
}

function resolve_arg(mixed $v, array $results): mixed
{
    if (! is_array($v)) {
        return $v;
    }
    if (array_key_exists('$ref', $v)) {
        return data_get($results, $v['$ref']);
    }
    if (array_key_exists('$model', $v)) {
        $query = $v['$model']::query();
        foreach ($v['where'] ?? [] as $column => $value) {
            $query->where($column, resolve_arg($value, $results));
        }

        return $query->orderBy($query->getModel()->getKeyName())->firstOrFail();
    }
    if (array_key_exists('$query', $v)) {
        $row = Illuminate\Support\Facades\DB::selectOne($v['$query'], $v['bindings'] ?? []);

        return $row === null ? null : array_values((array) $row)[0];
    }
    if (array_key_exists('$new', $v)) {
        return new ($v['$new'])(...resolve_arg($v['args'] ?? [], $results));
    }
    if (array_key_exists('$carbon', $v)) {
        return Illuminate\Support\Carbon::parse($v['$carbon']);
    }

    return array_map(fn ($a) => resolve_arg($a, $results), $v);
}

/** @param  bool  $rejections  whether a refused checkout is recorded with all it says */
function describe_exception(Throwable $e, bool $rejections = false): array
{
    $out = ['class' => get_class($e), 'message' => $e->getMessage()];
    if ($e instanceof Illuminate\Validation\ValidationException) {
        $out['errors'] = $e->errors();
    }
    if ($rejections && $e instanceof App\Exceptions\CheckoutRejected) {
        $out += ['errors' => $e->errors, 'reason' => $e->reason, 'context' => $e->context];
    }

    return $out;
}

function normalize(mixed $v, int $depth = 0): mixed
{
    if ($depth > 8) {
        return '<too deep>';
    }

    return match (true) {
        $v instanceof Illuminate\Database\Eloquent\Model => array_filter([
            '$model' => get_class($v),
            'attributes' => normalize($v->getAttributes(), $depth + 1),
            'relations' => normalize($v->getRelations(), $depth + 1) ?: null,
        ], fn ($x) => $x !== null),
        $v instanceof Illuminate\Support\Collection => normalize($v->all(), $depth + 1),
        $v instanceof DateTimeInterface => $v->format('Y-m-d H:i:s'),
        $v instanceof BackedEnum => $v->value,
        $v instanceof UnitEnum => $v->name,
        $v instanceof JsonSerializable => normalize($v->jsonSerialize(), $depth + 1),
        is_object($v) => ['$object' => get_class($v), 'props' => normalize(get_object_vars($v), $depth + 1)],
        is_array($v) => array_map(fn ($x) => normalize($x, $depth + 1), $v),
        default => $v,
    };
}

/** @return list<array<string,mixed>> */
function snapshot(Illuminate\Database\Connection $db, string $table): array
{
    return array_map(fn ($row) => (array) $row, $db->select("SELECT * FROM `{$table}`"));
}

/** @return list<string> */
function base_tables(Illuminate\Database\Connection $db): array
{
    return array_map(fn ($r) => $r->t, $db->select("SELECT table_name AS t FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name"));
}

/** @return list<string> */
function primary_key(Illuminate\Database\Connection $db, string $table): array
{
    $rows = $db->select("SELECT column_name AS c FROM information_schema.key_column_usage
        WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = 'PRIMARY' ORDER BY ordinal_position", [$table]);

    return array_map(fn ($r) => $r->c, $rows);
}

/**
 * @param  list<array<string,mixed>>  $before
 * @param  list<array<string,mixed>>  $after
 */
function diff_rows(array $before, array $after, array $pk): array
{
    $key = fn (array $row): string => $pk === []
        ? json_encode($row)
        : json_encode(array_map(fn ($c) => $row[$c], $pk));
    $index = function (array $rows) use ($key): array {
        $out = [];
        foreach ($rows as $row) {
            $out[$key($row)][] = $row;
        }

        return $out;
    };
    $b = $index($before);
    $a = $index($after);
    $diff = ['inserted' => [], 'updated' => [], 'deleted' => []];
    foreach ($a as $k => $rows) {
        if (! isset($b[$k])) {
            array_push($diff['inserted'], ...$rows);
        } elseif ($pk !== [] && $rows[0] !== $b[$k][0]) {
            $changes = [];
            foreach ($rows[0] as $col => $val) {
                if ($b[$k][0][$col] !== $val) {
                    $changes[$col] = [$b[$k][0][$col], $val];
                }
            }
            $diff['updated'][] = ['key' => array_combine($pk, array_map(fn ($c) => $rows[0][$c], $pk)), 'changes' => $changes];
        }
    }
    foreach ($b as $k => $rows) {
        if (! isset($a[$k])) {
            array_push($diff['deleted'], ...$rows);
        }
    }

    return array_filter($diff);
}

/** Replaces the value at a dot path ("*" matches any key) with "<masked>". */
function mask(array &$data, array $path): void
{
    $head = array_shift($path);
    foreach ($head === '*' ? array_keys($data) : [$head] as $key) {
        if (! array_key_exists($key, $data)) {
            continue;
        }
        if ($path === []) {
            $data[$key] = '<masked>';
        } elseif (is_array($data[$key])) {
            mask($data[$key], $path);
        }
    }
}
