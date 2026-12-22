<?php

/** Sends scenarios to one app and pairs each answer with the rows it changed. */
final class Runner
{
    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $log;

    public function __construct(private readonly Database $database, array $command, private readonly string $work, private readonly array $world, private readonly bool $coverage)
    {
        @mkdir($work, 0777, true);
        $this->log = "{$work}/log";
        $this->process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->log, 'w']], $this->pipes, APP, ['PARITY_WORK' => $work] + getenv());
    }

    /** @return array{answer: array, coverage: array<string, array<int, int>>} */
    public function run(Scenario $scenario): array
    {
        [$answer, $before, $after] = $this->attempt($scenario);
        $this->expectOnlyDeclaredErrors($scenario, $answer['steps']);
        $coverage = $answer['coverage'] ?? [];
        unset($answer['coverage']);
        $this->database->restore($after);

        $answer['database'] = $this->database->diff($before, $after);
        foreach (['locks', 'jobs', 'mail', 'http', 'files', 'database'] as $part) {
            if ($answer[$part] === []) {
                unset($answer[$part]);
            }
        }

        return ['answer' => self::mask($answer), 'coverage' => $coverage];
    }

    /** A scenario that fails by accident would otherwise record its own mistake as the right answer. */
    private function expectOnlyDeclaredErrors(Scenario $scenario, array $steps): void
    {
        $errors = array_column($steps, 'error');
        $undeclared = array_filter($errors, fn (array $error): bool => ! in_array($error['type'], $scenario->fails, true));
        $missing = array_diff($scenario->fails, array_column($errors, 'type'));
        if ($undeclared === [] && $missing === []) {
            return;
        }
        $this->database->restore();
        throw new ScenarioError($missing !== []
            ? 'Expected '.implode(', ', $missing).', but it did not happen'
            : implode("\n  ", array_map(fn (array $error): string => "{$error['type']}: ".substr($error['message'], 0, 300)." (if that is the point, add `fails: {$error['type']}`)", $undeclared)));
    }

    /** @return array{array, array, array} the answer, and the rows before and after */
    public function attempt(Scenario $scenario): array
    {
        try {
            $aliases = $this->database->prepare($scenario->given, $scenario->change, $scenario->clock, $this->world);
            $context = $scenario->context;
            $user = match (true) {
                $context['console'], $context['as'] === 'guest' => null,
                is_array($context['as']) => $this->database->userWho($context['as'], $scenario->clock),
                default => Scenario::resolve("@{$context['as']}", $aliases),
            };
            $before = $this->database->snapshot();
            $request = [
                'reply' => "{$this->work}/reply.json",
                'database' => $this->database->name,
                'clock' => $scenario->clock->format(DATE_ATOM),
                'coverage' => $this->coverage,
                'context' => ['tenant' => 1, 'user' => $user] + Scenario::resolve(array_diff_key($context, ['as' => 1]), $aliases),
                'steps' => Scenario::resolve($scenario->steps, $aliases),
            ];
            $answer = $this->ask($request);
        } catch (Throwable $error) {
            $this->database->restore();
            throw $error;
        }

        if (isset($answer['broken'])) {
            $this->database->restore();
            throw new ScenarioError($answer['broken']);
        }

        return [$answer, $before, $this->database->snapshot()];
    }

    private function ask(array $request): array
    {
        @unlink($request['reply']);
        fwrite($this->pipes[0], json_encode($request, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n");
        if (fgets($this->pipes[1]) === false) {
            throw new RuntimeException("The app stopped:\n".$this->tail());
        }
        if (! is_file($request['reply'])) {
            throw new ScenarioError("The app crashed:\n".$this->tail());
        }

        return json_decode(file_get_contents($request['reply']), true, flags: JSON_THROW_ON_ERROR);
    }

    private function tail(): string
    {
        return implode("\n", array_slice(explode("\n", trim(file_get_contents($this->log))), -8));
    }

    /** Hides the only values both apps must salt or time for themselves. */
    private static function mask(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(self::mask(...), $value),
            is_string($value) => preg_replace('/\$2[aby]\$\d\d\$[.\/A-Za-z0-9]{53}/', '<bcrypt>', $value),
            default => $value,
        };
    }

    public function close(): void
    {
        fclose($this->pipes[0]);
        proc_close($this->process);
    }
}
