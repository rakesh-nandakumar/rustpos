<?php

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Lists everything in the PHP app that needs a Rust counterpart or a written reason. */
final class Inventory
{
    // Fixed so that the list never depends on a developer's `.env`.
    private const ENV = [
        'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'APP_URL' => 'http://localhost', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'TENANCY_ROUTING' => 'path', 'TENANCY_CENTRAL_PREFIX' => 'admin',
        'TENANCY_APP_DOMAIN' => 'localhost', 'PWA_ENABLED' => 'true', 'LOG_CHANNEL' => 'null',
    ];

    /** @return list<array{id: string, kind: string, path: string, name: string, lines: int}> */
    public static function items(): array
    {
        $items = [];

        foreach (run(['git', 'ls-files', '--', '.'], PHP_APP) as $path) {
            $path = trim($path, '"');
            $kind = self::kind($path);
            $items[] = ['id' => "file:{$path}", 'kind' => $kind, 'path' => $path, 'name' => self::basename($path), 'lines' => self::lines($path)];

            if ($kind === 'test') {
                array_push($items, ...self::testCases($path));
            } elseif ($kind === 'command' && ($command = self::commandName($path)) !== null) {
                $items[] = ['id' => "command:{$command}", 'kind' => 'command-name', 'path' => $path, 'name' => $command, 'lines' => 0];
            }
        }

        array_push($items, ...self::routes(), ...self::schedule(array_column(array_filter($items, fn (array $item): bool => $item['kind'] === 'command-name'), 'path', 'name')));
        usort($items, fn (array $a, array $b): int => [$a['kind'], $a['id']] <=> [$b['kind'], $b['id']]);

        return $items;
    }

    private static function kind(string $path): string
    {
        return match (true) {
            str_ends_with($path, '.blade.php') => 'view',
            str_starts_with($path, 'app/Console/Commands/') => 'command',
            str_starts_with($path, 'app/Filament/Exports/') => 'exporter',
            str_starts_with($path, 'app/Filament/') => 'filament',
            str_starts_with($path, 'app/Livewire/') => 'livewire',
            str_starts_with($path, 'app/Models/') => 'model',
            str_starts_with($path, 'app/Services/') => 'service',
            str_starts_with($path, 'app/Http/') => 'http',
            str_starts_with($path, 'app/') => 'class',
            str_starts_with($path, 'config/') => 'config',
            str_starts_with($path, 'routes/'), str_starts_with($path, 'bootstrap/') => 'bootstrap',
            str_starts_with($path, 'database/migrations/tenant_data/') => 'tenant-migration',
            str_starts_with($path, 'database/migrations/') => 'migration',
            str_starts_with($path, 'database/') => 'seeder',
            preg_match('#^tests/.*(Test\.php|\.test\.mjs)$#', $path) === 1 => 'test',
            str_starts_with($path, 'tests/') => 'test-support',
            str_starts_with($path, 'resources/'), str_starts_with($path, 'public/') => 'asset',
            str_starts_with($path, 'docs/') => 'doc',
            default => 'project',
        };
    }

    private static function basename(string $path): string
    {
        return preg_replace('/(\.blade)?\.[a-z0-9]+$/i', '', basename($path));
    }

    private static function lines(string $path): int
    {
        $code = file_get_contents(PHP_APP.'/'.$path);

        return str_contains(substr($code, 0, 8000), "\0") ? 0 : substr_count($code, "\n") + (int) ($code !== '' && ! str_ends_with($code, "\n"));
    }

    private static function commandName(string $path): ?string
    {
        $code = file_get_contents(PHP_APP.'/'.$path);

        return preg_match('/\$signature\s*=\s*[\'"]\s*([^\s\'"{]+)/', $code, $match) === 1 ? $match[1] : null;
    }

    /** @return list<array{id: string, kind: string, path: string, name: string, lines: int}> */
    private static function testCases(string $path): array
    {
        $code = file_get_contents(PHP_APP.'/'.$path);
        $cases = str_ends_with($path, '.mjs') ? self::nodeTests($code) : self::pestTests($code);
        $seen = $items = [];

        foreach ($cases as [$name, $lines, $tier]) {
            $name = preg_replace('/\s+/', ' ', trim($name));
            $count = $seen[$name] = ($seen[$name] ?? 0) + 1;
            $items[] = ['id' => "test:{$path}::{$name}".($count > 1 ? " #{$count}" : ''), 'kind' => 'test-case', 'path' => $path, 'name' => $name, 'lines' => $lines, 'tier' => $tier];
        }

        return $items;
    }

    /** @return list<array{string, int, string}> */
    private static function nodeTests(string $code): array
    {
        preg_match_all('/^\s*(?:test|it)\(\s*([\'"`])(.*?)(?<!\\\\)\1/m', $code, $matches);

        return array_map(fn (string $name): array => [$name, 0, 'SONNET'], $matches[2]);
    }

    /** @return list<array{string, int, string}> */
    private static function pestTests(string $code): array
    {
        $tree = (new ParserFactory)->createForHostVersion()->parse($code, new Collecting) ?? [];
        $cases = [];

        foreach ((new NodeFinder)->findInstanceOf($tree, Node\Expr\FuncCall::class) as $call) {
            if (! $call->name instanceof Node\Name || ! in_array($call->name->toString(), ['it', 'test'], true) || ! isset($call->args[1])) {
                continue;
            }
            $name = $call->args[0]->value;
            $cases[] = [
                $name instanceof Node\Scalar\String_ ? $name->value : "(dynamic name on line {$call->getStartLine()})",
                $call->getEndLine() - $call->getStartLine() + 1,
                self::testTier($code, $call),
            ];
        }

        foreach ((new NodeFinder)->findInstanceOf($tree, Node\Stmt\ClassMethod::class) as $method) {
            if (str_starts_with($method->name->toString(), 'test')) {
                $cases[] = [$method->name->toString(), $method->getEndLine() - $method->getStartLine() + 1, self::testTier($code, $method)];
            }
        }

        return $cases;
    }

    private static function testTier(string $code, Node $test): string
    {
        $body = substr($code, $test->getStartFilePos(), $test->getEndFilePos() - $test->getStartFilePos() + 1);
        $drivesScreen = preg_match('/\bLivewire::|\blivewire\(/', $body) === 1;

        return match (true) {
            Risk::mentions($body) => 'OPUS',
            $drivesScreen || $test->getEndLine() - $test->getStartLine() >= 60 => 'SONNET',
            default => 'HAIKU',
        };
    }

    /** @return list<array{id: string, kind: string, path: string, name: string, lines: int}> */
    private static function routes(): array
    {
        $routes = json_decode(implode('', run(['php', 'artisan', 'route:list', '--json'], PHP_APP, self::ENV)), true, flags: JSON_THROW_ON_ERROR);
        $items = [];

        foreach ($routes as $route) {
            // Livewire puts a hash of APP_KEY in its URLs.
            $uri = preg_replace('/livewire-[0-9a-f]{8}/', 'livewire-{hash}', $route['uri']);
            $class = strtok($route['action'], '@');
            $path = str_starts_with($class, 'App\\') ? 'app/'.strtr(substr($class, 4), '\\', '/').'.php' : ($class === 'Closure' ? 'routes/web.php' : $class);
            $items[] = ['id' => "route:{$route['method']} /".ltrim($uri, '/'), 'kind' => 'route', 'path' => $path, 'name' => (string) $route['name'], 'lines' => 0];
        }

        return $items;
    }

    /** @return list<array{id: string, kind: string, path: string, name: string, lines: int}> */
    private static function schedule(array $commands): array
    {
        $events = json_decode(implode('', run(['php', 'artisan', 'schedule:list', '--json'], PHP_APP, self::ENV)), true, flags: JSON_THROW_ON_ERROR);

        return array_map(function (array $event) use ($commands): array {
            $command = preg_replace('/^.*artisan["\']?\s+/', '', $event['command']);
            $name = strtok($command, ' ');

            return ['id' => "schedule:{$command} @ {$event['expression']}", 'kind' => 'schedule', 'path' => $commands[$name] ?? 'routes/console.php', 'name' => $name, 'lines' => 0];
        }, $events);
    }
}
