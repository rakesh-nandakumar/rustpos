<?php

/** The data that one view reads, with the PHP that made each value. */
final class Needs
{
    /** @var array<string,array{php: string, line: int, call: bool}> */
    private array $all = [];

    /** A name for the value of `$php`: another expression with the same name gets a number. */
    public function add(string $path, string $php, int $line, bool $call): string
    {
        $php = trim(preg_replace('/\s+/', ' ', $php));
        $name = $path;
        for ($n = 2; $call && isset($this->all[$name]) && $this->all[$name]['php'] !== $php; $n++) {
            $name = $path.'_'.$n;
        }
        if (! isset($this->all[$name]) || ($call && ! $this->all[$name]['call'])) {
            $this->all[$name] = compact('php', 'line', 'call');
        }

        return $name;
    }

    /** Without the parents of what's listed: `doc.number` says that there's a `doc`. */
    public function rows(): array
    {
        $names = array_keys($this->all);
        $leaves = array_filter($this->all, function (array $need, string $name) use ($names) {
            return $need['call'] || array_filter($names, fn ($other) => str_starts_with($other, $name.'.') || str_starts_with($other, $name.'[')) === [];
        }, ARRAY_FILTER_USE_BOTH);
        uksort($leaves, fn ($a, $b) => [$leaves[$a]['line'], $a] <=> [$leaves[$b]['line'], $b]);

        return $leaves;
    }
}
