<?php

final class Csv
{
    /** @return list<array<string, string>> */
    public static function read(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $file = fopen($path, 'r');
        $header = fgetcsv($file, escape: '');
        $rows = [];

        while (($values = fgetcsv($file, escape: '')) !== false) {
            if ($values === [null]) {
                continue;
            }
            if (count($values) !== count($header)) {
                fwrite(STDERR, "{$path}: a row has ".count($values).' values for '.count($header).' columns: '.implode(',', $values)."\n");
                exit(2);
            }
            $rows[] = array_combine($header, $values);
        }

        return $rows;
    }

    /** @param list<array<string, string|int>> $rows */
    public static function encode(array $header, array $rows): string
    {
        $file = fopen('php://memory', 'w+');
        fputcsv($file, $header, escape: '');
        foreach ($rows as $row) {
            fputcsv($file, array_map(fn (string $column): string => (string) ($row[$column] ?? ''), $header), escape: '');
        }
        rewind($file);

        return stream_get_contents($file);
    }
}
