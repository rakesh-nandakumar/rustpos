<?php

/**
 * Converts point-filament's Blade views to the Jinja templates of `rustpos-app/resources/views`.
 *
 *   php migration/tools/blade-to-jinja.php [--into=<app folder>] [--force] [view ...]
 *
 *   view     names like `invoices.print.a4`, or a beginning like `invoices.`; all views if there's none
 *   --into   the copy of the app to write to, such as .work/kit-views (default: this app)
 *   --force  writes also over views that were finished by hand
 *
 * Laravel's compiler turns a view into PHP, and the syntax tree of that PHP is translated: see
 * tools/blade/. What a view can't work out itself comes with its data: migration/views/needs.tsv
 * lists those names with the PHP that made them. What can't be translated stays in the template as
 * `{# TODO(port): .. #}`.
 *
 * migration/views/converted.tsv keeps the checksums of each Blade view and of the template made from
 * it. A template that's no longer what this script wrote was finished by hand: it's left alone, and
 * reported when its Blade view changed since.
 */

require __DIR__.'/boot-point-filament.php';

$options = getopt('', ['into:', 'force'], $rest);
$wanted = array_slice($argv, $rest);
$main = str_replace('\\', '/', dirname(__DIR__, 2));
$into = isset($options['into']) ? str_replace('\\', '/', (string) realpath($options['into'])) : $main;
is_dir("{$into}/resources") || exit("There's no app in {$into}\n");
$started = microtime(true);

$app = boot_point_filament("{$main}/../point-filament");
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, fn ($app) => $app['config']->set([
    'livewire.inject_morph_markers' => false,
    'livewire.smart_wire_keys' => false,
]));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (['Code', 'Source', 'Tree', 'Rewrite', 'Needs', 'Calls', 'Expressions', 'View', 'Output', 'Writer'] as $class) {
    require_once __DIR__."/blade/{$class}.php";
}

$views = open_views(resource_path('views'), retired($main));
$written = write_views($views, $wanted, $into, $main, isset($options['force']));
report($written, microtime(true) - $started);

/** @return array<string,true> the views that the ledger retires */
function retired(string $main): array
{
    $retired = [];
    foreach (file("{$main}/migration/ledger.tsv") as $line) {
        $row = explode("\t", $line);
        if (($row[8] ?? '') === 'retire' && preg_match('~^resources/views/(.*)\.blade\.php$~', $row[6], $match)) {
            $retired[str_replace('/', '.', $match[1])] = true;
        }
    }

    return $retired;
}

/** @return array<string,string> Blade text by view name, with the line endings it has in production */
function open_views(string $root, array $retired): array
{
    $views = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = str_replace(['\\', '/'], '.', substr($file->getPathname(), strlen($root) + 1, -strlen('.blade.php')));
        if (! isset($retired[$name])) {
            $views[$name] = str_replace("\r\n", "\n", file_get_contents($file->getPathname()));
        }
    }
    ksort($views);

    return $views;
}

/** Views know the functions of the views that include them, and those read what the included ones need. */
final class Library
{
    /** @var array<string,View> */
    private array $open = [];

    /** @var array<string,Source> */
    private array $sources = [];

    /** @var array<string,true> */
    private array $opening = [];

    public function __construct(private array $blades) {}

    public function view(string $name): ?View
    {
        if (! isset($this->blades[$name]) || isset($this->opening[$name])) {
            return null;
        }
        if (isset($this->open[$name])) {
            return $this->open[$name];
        }
        $this->opening[$name] = true;
        try {
            $view = new View($this->source($name), $this->functionsFor($name), $this->given(...));
        } finally {
            unset($this->opening[$name]);
        }

        return $this->open[$name] = $view;
    }

    private function source(string $name): Source
    {
        return $this->sources[$name] ??= new Source($name, $this->blades[$name], app('blade.compiler'));
    }

    /** @return list<string> */
    private function given(PhpParser\Node\Expr $view): array
    {
        return $view instanceof PhpParser\Node\Scalar\String_ ? $this->about($view->value)['given'] : [];
    }

    /** @return array<string,PhpParser\Node\Expr> functions that a view's text calls and its includers define */
    private function functionsFor(string $name): array
    {
        $functions = [];
        foreach ($this->blades as $parent => $blade) {
            if ($parent !== $name && str_contains($blade, "'{$name}'") && preg_match_all('/\$(\w+)\s*=\s*(?:static\s+)?(?:fn|function)\b/', $blade, $defined)) {
                foreach ($defined[1] as $function) {
                    if (preg_match('/\$'.$function.'\(/', $this->blades[$name])) {
                        $functions += array_intersect_key($this->view($parent)->functions ?? [], [$function => true]);
                    }
                }
            }
        }

        return $functions;
    }

    public function about(string $name): array
    {
        try {
            $view = $this->view($name);
        } catch (PhpParser\Error) {
            $view = null;
        }

        return ['given' => $view?->given() ?? [], 'sets' => $view !== null && array_filter($view->blocks, fn (Block $b) => $b->kind !== 'text' && $b->kind !== 'out') !== []];
    }
}

/** @return list<array{view: string, state: string, todo: list<string>}> */
function write_views(array $blades, array $wanted, string $into, string $main, bool $force): array
{
    $library = new Library($blades);
    $record = read_table("{$main}/migration/views/converted.tsv");
    $needs = read_table("{$main}/migration/views/needs.tsv", grouped: true);
    $results = [];
    foreach ($blades as $name => $blade) {
        if ($wanted !== [] && array_filter($wanted, fn ($w) => $name === $w || (str_ends_with($w, '.') && str_starts_with($name, $w))) === []) {
            continue;
        }
        $path = "{$into}/resources/views/".str_replace('.', '/', $name).'.html';
        $before = $record[$name] ?? null;
        $now = is_file($path) ? md5(str_replace("\r\n", "\n", file_get_contents($path))) : null;
        if (! $force && $now !== null && $now !== ($before[1] ?? null)) {
            $changed = $before !== null && $before[0] !== md5($blade);
            $results[] = ['view' => $name, 'state' => $changed ? 'BLADE CHANGED since it was finished by hand' : 'by hand', 'todo' => leftovers($path)];

            continue;
        }
        try {
            $writer = new Writer($library->view($name), $library->about(...));
        } catch (PhpParser\Error $error) {
            $results[] = ['view' => $name, 'state' => 'SKIPPED: PHP itself can\'t run it: '.$error->getMessage(), 'todo' => []];

            continue;
        }
        try {
            $text = $writer->write();
        } catch (Throwable $error) {
            write_tables("{$main}/migration/views", $record, $needs);
            throw new RuntimeException("{$name} can't be converted", previous: $error);
        }
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $text);
        $record[$name] = [md5($blade), md5($text)];
        $needs[$name] = array_map(fn ($need, $path) => [$path, $need['php'], $need['line']], $writer->needs->rows(), array_keys($writer->needs->rows()));
        $results[] = ['view' => $name, 'state' => 'written', 'todo' => $writer->todo];
    }
    write_tables("{$main}/migration/views", $record, $needs);

    return $results;
}

/** @return list<string> */
function leftovers(string $path): array
{
    preg_match_all('/TODO\(port\): (.*?)#\}/s', file_get_contents($path), $found);

    return $found[1];
}

function read_table(string $path, bool $grouped = false): array
{
    $rows = [];
    foreach (is_file($path) ? array_slice(file($path, FILE_IGNORE_NEW_LINES), 1) : [] as $line) {
        $row = explode("\t", $line);
        $name = array_shift($row);
        $grouped ? $rows[$name][] = $row : $rows[$name] = $row;
    }

    return $rows;
}

function write_tables(string $folder, array $record, array $needs): void
{
    @mkdir($folder, 0777, true);
    ksort($record);
    ksort($needs);
    $lines = ["view\tblade_md5\ttemplate_md5"];
    foreach ($record as $name => $row) {
        $lines[] = "{$name}\t{$row[0]}\t{$row[1]}";
    }
    file_put_contents("{$folder}/converted.tsv", implode("\n", $lines)."\n");
    $lines = ["view\tname\tphp\tline"];
    foreach ($needs as $name => $rows) {
        foreach ($rows as [$path, $php, $line]) {
            $lines[] = "{$name}\t{$path}\t{$php}\t{$line}";
        }
    }
    file_put_contents("{$folder}/needs.tsv", implode("\n", $lines)."\n");
}

function report(array $results, float $seconds): void
{
    $left = array_filter($results, fn ($result) => $result['todo'] !== []);
    foreach ($results as $result) {
        if ($result['todo'] !== [] || $result['state'] !== 'written') {
            printf("%-70s %-10s %d TODO(port)\n", $result['view'], $result['state'], count($result['todo']));
        }
    }
    printf("%d views, %d complete, %d with leftovers, %d TODO(port), %.1f s\n", count($results), count($results) - count($left), count($left), array_sum(array_map(fn ($r) => count($r['todo']), $results)), $seconds);
}
