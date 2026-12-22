<?php

use Symfony\Component\Yaml\Yaml;

final class ScenarioError extends RuntimeException {}

/** One case from parity/scenarios: the rows it needs, who acts, when, and what they call. */
final class Scenario
{
    private const FILE_KEYS = ['covers', 'given', 'change', 'clock', 'as', 'branch', 'session', 'console', 'http', 'cases'];

    private const CASE_KEYS = ['given', 'change', 'clock', 'as', 'branch', 'session', 'console', 'http', 'fails', 'steps', 'call', 'args', 'request', 'command', 'screen'];

    private const STEP_KINDS = ['call', 'request', 'command', 'screen'];

    /** 02:15 in Colombo is still the previous day in UTC, so a time zone mistake shows up in every date. */
    private const CLOCK = '2026-11-16T02:15:00+05:30';

    private function __construct(
        public readonly string $file,
        public readonly string $case,
        public readonly array $given,
        public readonly array $change,
        public readonly DateTimeImmutable $clock,
        public readonly array $context,
        public readonly array $steps,
        /** @var list<string> the exceptions this case is about */
        public readonly array $fails,
    ) {}

    /** @return list<self> */
    public static function all(string $directory, string $filter = ''): array
    {
        $scenarios = [];
        $files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)), '/\.yaml$/');
        foreach ($files as $path) {
            array_push($scenarios, ...self::load((string) $path, substr((string) $path, strlen($directory) + 1, -5)));
        }
        $scenarios = array_values(array_filter($scenarios, fn (self $scenario): bool => $filter === '' || str_contains("{$scenario->file} > {$scenario->case}", $filter)));
        usort($scenarios, fn (self $a, self $b): int => [$a->file, $a->case] <=> [$b->file, $b->case]);

        return $scenarios;
    }

    /** @return list<self> */
    public static function load(string $path, string $file): array
    {
        $shared = self::dates(Yaml::parseFile($path, Yaml::PARSE_DATETIME));
        self::allow($shared, self::FILE_KEYS, $file);
        $scenarios = [];

        foreach ($shared['cases'] ?? throw new ScenarioError("{$file}: needs `cases`") as $name => $case) {
            self::allow($case, self::CASE_KEYS, "{$file} > {$name}");
            $steps = $case['steps'] ?? [array_intersect_key($case, array_flip(['call', 'args', 'request', 'command', 'screen']))];
            foreach ($steps as $step) {
                if (count(array_intersect(array_keys($step), self::STEP_KINDS)) !== 1) {
                    throw new ScenarioError("{$file} > {$name}: each step needs exactly one of `".implode('`, `', self::STEP_KINDS).'`');
                }
            }
            $context = $case + $shared;
            $scenarios[] = new self(
                file: $file,
                case: (string) $name,
                given: ($shared['given'] ?? []) + ($case['given'] ?? []),
                change: array_replace_recursive($shared['change'] ?? [], $case['change'] ?? []),
                clock: new DateTimeImmutable($context['clock'] ?? self::CLOCK),
                context: ['as' => $context['as'] ?? 'owner', 'branch' => $context['branch'] ?? null, 'session' => $context['session'] ?? [], 'console' => $context['console'] ?? false, 'http' => $context['http'] ?? []],
                steps: $steps,
                fails: (array) ($case['fails'] ?? []),
            );
        }

        return $scenarios;
    }

    /** Keeps dates as they were written; the parser would turn them into timestamps. */
    private static function dates(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(self::dates(...), $value),
            $value instanceof DateTimeInterface => $value->format(match (true) {
                $value->getOffset() !== 0 => DATE_ATOM,
                $value->format('His') === '000000' => 'Y-m-d',
                default => 'Y-m-d H:i:s',
            }),
            default => $value,
        };
    }

    private static function allow(array $values, array $keys, string $where): void
    {
        if (($unknown = array_diff(array_keys($values), $keys)) !== []) {
            throw new ScenarioError("{$where}: unknown key `".implode('`, `', $unknown).'`');
        }
    }

    /** Replaces `@alias` with that row's id and `@alias.column` with one of its values. `@@` is a literal `@`. */
    public static function resolve(mixed $value, array $aliases): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => self::resolve($item, $aliases), $value);
        }
        if (! is_string($value) || ! str_starts_with($value, '@')) {
            return $value;
        }
        if (str_starts_with($value, '@@')) {
            return substr($value, 1);
        }
        [$alias, $column] = explode('.', substr($value, 1)) + [1 => 'id'];
        $row = $aliases[$alias] ?? throw new ScenarioError("Nothing is called `@{$alias}`");
        if (! array_key_exists($column, $row)) {
            throw new ScenarioError("`@{$alias}` has no `{$column}`");
        }

        return ctype_digit((string) $row[$column]) && strlen($row[$column]) < 16 ? (int) $row[$column] : $row[$column];
    }
}
