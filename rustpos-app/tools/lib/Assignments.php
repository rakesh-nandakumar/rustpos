<?php

/**
 * The wave and tier a person or the plan gave to an item.
 *
 * `migration/assignments.csv` matches by exact ledger ID, by a glob over the PHP path, or by a bare name. A bare name
 * matches the file with that name and everything in a folder with that name. The most specific match wins.
 */
final class Assignments
{
    /** @var list<array<string, string>> */
    private array $rows;

    public function __construct()
    {
        $this->rows = Csv::read(MIGRATION.'/assignments.csv');
    }

    /** @return array{wave: string, tier: string} */
    public function for(array $item): array
    {
        $best = ['wave' => '', 'tier' => ''];
        $ranks = ['wave' => 0, 'tier' => 0];

        foreach ($this->rows as $row) {
            $rank = $this->rank($row['match'], $item);
            foreach (['wave', 'tier'] as $column) {
                if ($rank > $ranks[$column] && $row[$column] !== '') {
                    $ranks[$column] = $rank;
                    $best[$column] = $row[$column];
                }
            }
        }

        return $best;
    }

    private function rank(string $match, array $item): int
    {
        if ($match === $item['id'] || $match === $item['path']) {
            return 100000;
        }
        if (! str_contains($match, '/') && ! str_contains($match, ':')) {
            $name = pathinfo($item['path'], PATHINFO_FILENAME);
            $name = str_ends_with($name, '.blade') ? substr($name, 0, -6) : $name;

            return match (true) {
                $match === $name => 50000,
                str_contains("/{$item['path']}/", "/{$match}/") => 40000,
                default => 0,
            };
        }

        return fnmatch($match, $item['path']) || fnmatch($match, $item['id']) ? strlen(rtrim($match, '*')) : 0;
    }
}
