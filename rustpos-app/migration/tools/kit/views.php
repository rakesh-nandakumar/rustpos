<?php

/**
 * Renders point-filament's Blade views with made-up data and saves the data and the HTML, for the
 * Rust test that renders the converted views and compares every byte.
 *
 *   php migration/tools/kit/views.php [--into=<app folder>] [view ...]
 *
 *   view     names like `invoices.print.a4`, or a beginning like `pos.`; all that have cases if none
 *   --into   the copy of the app whose crates/views/tests/fixtures/views gets the files
 *
 * The cases are in tools/kit/views/*.php: `view name => [case name => fn () => data]`. PHP gets the
 * data as it is, with its objects. The JSON has their public properties and a model's columns and
 * relations, and what migration/views/needs.tsv lists: calls like `$doc->netSubtotal()` are run and
 * their values are put where the converted view reads them (`doc.net_subtotal`). A case can give a
 * value itself with the key `@json`: `path => value`.
 *
 * Views are rendered from a copy with LF line ends, which is what production has, and without a
 * database. The time is always 2026-06-15 10:00 UTC.
 */

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

require dirname(__DIR__).'/boot-point-filament.php';

$options = getopt('', ['into:'], $rest);
$wanted = array_slice($argv, $rest);
$main = str_replace('\\', '/', dirname(__DIR__, 3));
$into = isset($options['into']) ? str_replace('\\', '/', (string) realpath($options['into'])) : $main;
$copy = str_replace('\\', '/', sys_get_temp_dir()).'/rustpos-kit-views';

$app = boot_point_filament("{$main}/../point-filament");
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, fn ($app) => $app['config']->set([
    'livewire.inject_morph_markers' => false,
    'livewire.smart_wire_keys' => false,
    'view.paths' => ["{$copy}/views"],
    'view.compiled' => "{$copy}/compiled",
    'app.url' => 'http://localhost',
    'app.name' => 'Point & Sale',
]));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
copy_views(resource_path('views'), "{$copy}/views");
File::ensureDirectoryExists("{$copy}/compiled");
Carbon::setTestNow('2026-06-15 10:00:00');
\Carbon\CarbonImmutable::setTestNow('2026-06-15 10:00:00');
app('view')->share('errors', new Illuminate\Support\ViewErrorBag);
Illuminate\Support\Facades\URL::defaults(['workspace' => 'shop']);

$needs = read_needs("{$main}/migration/views/needs.tsv");
$rendered = [];
Illuminate\Support\Facades\View::composer('*', function ($view) use (&$rendered) {
    $rendered[] = [$view->name(), $view->getData()];
});

foreach (glob(__DIR__.'/views/*.php') as $file) {
    foreach (require $file as $view => $cases) {
        if ($wanted === [] || array_filter($wanted, fn ($w) => $view === $w || (str_ends_with($w, '.') && str_starts_with($view, $w))) !== []) {
            save($view, $cases, "{$into}/crates/views/tests/fixtures/views/{$view}.json");
        }
    }
}

function copy_views(string $from, string $to): void
{
    foreach (File::allFiles($from) as $file) {
        $path = "{$to}/".str_replace('\\', '/', $file->getRelativePathname());
        $text = str_replace("\r\n", "\n", $file->getContents());
        if (! is_file($path) || file_get_contents($path) !== $text) {
            File::ensureDirectoryExists(dirname($path));
            file_put_contents($path, $text);
        }
    }
}

/** @return array<string,list<array{string,string}>> the paths and PHP of each view */
function read_needs(string $path): array
{
    $needs = [];
    foreach (array_slice(file($path, FILE_IGNORE_NEW_LINES), 1) as $line) {
        [$view, $name, $php] = explode("\t", $line);
        $needs[$view][] = [$name, $php];
    }

    return $needs;
}

function save(string $view, array $cases, string $path): void
{
    global $rendered;
    $fixture = [];
    foreach ($cases as $name => $make) {
        $data = $make();
        $given = $data['@json'] ?? [];
        unset($data['@json']);
        $rendered = [];
        try {
            $html = view($view, $data)->render();
        } catch (Throwable $error) {
            $error = $error->getPrevious() ?? $error;
            fwrite(STDERR, "{$view} ({$name}): {$error->getMessage()} at ".basename($error->getFile()).":{$error->getLine()}\n");

            continue;
        }
        $json = [];
        foreach ($rendered as [$part, $shown]) {
            $json += collect_data($part, $shown);
        }
        foreach ($given as $at => $value) {
            data_set($json, $at, plain($value));
        }
        $fixture[$name] = ['data' => $json === [] ? new stdClass : $json, 'html' => $html];
    }
    File::ensureDirectoryExists(dirname($path));
    file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");
    printf("%-60s %d cases\n", $view, count($fixture));
}

/** The data that the converted view of `$view` gets for what Blade got. */
function collect_data(string $view, array $data): array
{
    global $needs;
    $data = array_filter($data, fn ($name) => ! str_starts_with($name, '__') && ! in_array($name, ['app', 'errors', 'loop'], true), ARRAY_FILTER_USE_KEY);
    $names = array_combine(array_map(Str::snake(...), array_keys($data)), array_keys($data));
    $json = array_map(plain(...), $data === [] ? [] : array_combine(array_map(Str::snake(...), array_keys($data)), $data));
    $roots = array_map(fn ($name) => $data[$name], $names);
    foreach ($needs[$view] ?? [] as [$path, $php]) {
        fill($json, $roots, explode('.', $path), $php, $data);
    }

    return $json;
}

/** Walks to each owner of the last name in the path, and gives it the value there. */
function fill(array &$json, array &$owner, array $path, string $php, array $variables): void
{
    $name = array_shift($path);
    $isList = str_ends_with($name, '[]');
    $key = $isList ? substr($name, 0, -2) : $name;
    if ($path === []) {
        if (! $isList && ! array_key_exists($key, $json) && preg_match('/\$(\w+)/', $php, $root)) {
            $value = value_of($php, $variables);
            if ($value !== null) {
                $json[$key] = plain($value[0]);
                $owner[$key] = $value[0];
            }
        } elseif (! array_key_exists($key, $json) && str_contains($php, '(') && ($value = value_of($php, $variables))) {
            $json[$key] = plain($value[0]);
            $owner[$key] = $value[0];
        }

        return;
    }
    $next = $owner[$key] ?? null;
    if ($next === null || ! is_array($json[$key] ?? null)) {
        return;
    }
    foreach ($isList ? $next : [null => $next] as $index => $item) {
        $target = &$json[$key];
        if ($isList) {
            $target = &$target[$index];
        }
        if (is_array($target)) {
            $inner = is_object($item) ? inside($item, $target) : (array) $item;
            fill($target, $inner, $path, $php, $isList ? [...$variables, '@item' => $item] : $variables);
        }
        unset($target);
    }
}

/** An object's values by the names that its JSON has. */
function inside(object $item, array $json): array
{
    $values = [];
    foreach (array_keys($json) as $name) {
        $values[$name] = $item->$name ?? $json[$name];
    }

    return $values;
}

/** Runs the PHP of a need. A variable that isn't the view's own is the item of the innermost loop. */
function value_of(string $php, array $variables): ?array
{
    $item = $variables['@item'] ?? null;
    unset($variables['@item']);
    preg_match_all('/\$(\w+)/', $php, $used);
    foreach ($used[1] as $name) {
        if (! array_key_exists($name, $variables)) {
            if ($item === null) {
                return null;
            }
            $variables[$name] = $item;
        }
    }
    try {
        return [(function () use ($php, $variables) {
            extract($variables);

            return eval("return {$php};");
        })()];
    } catch (Throwable) {
        return null;
    }
}

/** A value as the Rust side serializes it. */
function plain(mixed $value): mixed
{
    return match (true) {
        $value === null, is_scalar($value) => $value,
        $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
        $value instanceof BackedEnum => $value->value,
        $value instanceof Illuminate\Contracts\Support\Htmlable => $value->toHtml(),
        $value instanceof Model => array_map(plain(...), model_values($value)),
        $value instanceof Illuminate\Support\Collection => array_map(plain(...), $value->all()),
        $value instanceof Illuminate\Contracts\Pagination\Paginator => array_map(plain(...), $value->items()),
        is_array($value) => array_map(plain(...), $value),
        $value instanceof Closure => null,
        default => array_map(plain(...), get_object_vars($value)),
    };
}

function model_values(Model $model): array
{
    $columns = array_keys($model->getAttributes());

    return [...array_combine($columns, array_map(fn ($name) => $model->getAttribute($name), $columns)), ...$model->getRelations()];
}
