<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * How many characters a column will actually accept.
 *
 * A form that promises more than its column holds does not fail politely: it
 * validates, submits, and dies at the database with SQLSTATE[22001] in front
 * of whoever was typing. That is what "Data too long for column 'phone'" was —
 * a form offering 30 characters to a varchar(20).
 *
 * Keeping the two in step by hand is what went wrong in the first place, so
 * the form asks the column instead. It matters most where the schema and the
 * code can be out of step by design: this deployment updates code on push and
 * runs migrations separately, so there are windows where the running code is
 * newer than the table it writes to. Inside one, a field capped at what the
 * column takes TODAY still refuses politely; a field capped at what the
 * migration will make it take tomorrow crashes.
 *
 * Where no limit can be read — SQLite, which does not enforce varchar lengths
 * at all and is what the tests run on — the answer is what the application
 * intends. Nothing is enforcing a smaller one.
 */
final class ColumnWidth
{
    /** @var array<string, int> */
    private static array $widths = [];

    /**
     * @param  int  $intended  what the application means the column to hold,
     *                         used when the database does not say
     */
    public static function of(string $table, string $column, int $intended): int
    {
        $key = $table.'.'.$column;

        if (isset(self::$widths[$key])) {
            return self::$widths[$key];
        }

        return self::$widths[$key] = self::read($table, $column) ?? $intended;
    }

    /**
     * Forget what was read — for tests that change a column mid-run.
     */
    public static function flush(): void
    {
        self::$widths = [];
    }

    private static function read(string $table, string $column): ?int
    {
        try {
            foreach (Schema::getColumns($table) as $found) {
                if (($found['name'] ?? null) !== $column) {
                    continue;
                }

                // "varchar(20)" on MySQL; a bare "varchar" on SQLite, which
                // enforces nothing and so answers nothing.
                return preg_match('/\((\d+)\)/', (string) ($found['type'] ?? ''), $matches)
                    ? (int) $matches[1]
                    : null;
            }
        } catch (Throwable) {
            // No schema to read (a connection that cannot introspect, a table
            // that is not there yet during install): the application's own
            // intent is the best answer available.
        }

        return null;
    }
}
