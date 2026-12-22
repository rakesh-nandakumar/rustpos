<?php

namespace App\Services\Platform;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PDO;
use Pdo\Mysql;
use PDOException;
use PDOStatement;
use Throwable;

/** Replaces the peer database with a copy of this one (tables, rows and views). */
class PlatformCopy
{
    /**
     * Runtime state, copied as empty tables: live's sign-ins must not be valid on
     * the other instance, and its pending jobs must not run a second time there.
     */
    public const STRUCTURE_ONLY = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches'];

    private const LAST_RUN = 'platform-copy:last';

    private const LOCK = 'platform-copy';

    private const BATCH_ROWS = 500;

    private const BATCH_BYTES = 1048576;

    private const MAX_PLACEHOLDERS = 60000;

    public function __construct(private readonly PlatformLink $link) {}

    /** @return array{status: string, at: string, tables?: int, views?: int, rows?: int}|null */
    public function lastRun(): ?array
    {
        return Cache::get(self::LAST_RUN);
    }

    /** @return array{tables: int, views: int, rows: int} */
    public function run(int $adminId): array
    {
        // A proxy may give up on a long request; the copy itself must still finish.
        ignore_user_abort(true);
        @set_time_limit(0);

        $peer = $this->link->peer();
        $source = $this->link->source();
        $this->assertDistinct($source, $peer);

        // A server-side lock: released by MySQL even if PHP is killed mid-copy.
        if ((int) $peer->scalar('select get_lock(?, 0)', [self::LOCK]) !== 1) {
            throw new PlatformLinkException('A copy to the test instance is already running.');
        }

        $started = false;
        $this->remember('running');
        Log::info('Platform copy started.', ['central_admin_id' => $adminId]);

        try {
            $this->assertWritable($peer);
            $result = $this->copy($source->getPdo(), $peer->getPdo(), (string) $source->getDatabaseName(), $started);
            $this->remember('completed', $result);
            Log::info('Platform copy completed.', ['central_admin_id' => $adminId] + $result);

            return $result;
        } catch (Throwable $e) {
            $this->remember('failed');
            // Driver messages can name accounts, hosts and row data: log codes only.
            Log::error('Platform copy failed.', [
                'central_admin_id' => $adminId,
                'type' => $e::class,
                'driver_code' => $e instanceof PDOException ? ($e->errorInfo[1] ?? null) : null,
                'at' => basename($e->getFile()).':'.$e->getLine(),
            ]);
            if ($e instanceof PlatformLinkException) {
                throw $e;
            }
            throw new PlatformLinkException($started
                ? 'The copy stopped part-way, so the test instance is incomplete. Run it again. This database was not changed.'
                : 'The copy could not start. Nothing was changed.');
        } finally {
            try {
                $peer->scalar('select release_lock(?)', [self::LOCK]);
            } catch (Throwable) {
                // The server drops the lock with the connection.
            }
            $peer->disconnect();
            $source->disconnect();
        }
    }

    /** @return array{tables: int, views: int, rows: int} */
    private function copy(PDO $from, PDO $to, string $schema, bool &$started): array
    {
        $from->setAttribute(PHP_VERSION_ID >= 80500 ? Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

        // One snapshot across every table, read without locking live writes.
        $from->exec('set session net_write_timeout = 3600, session wait_timeout = 28800');
        $from->exec('set session transaction isolation level repeatable read');
        $from->exec('start transaction with consistent snapshot, read only');

        $tables = $views = [];
        foreach ($this->fetch($from, 'show full tables') as [$name, $type]) {
            if ($type === 'VIEW') {
                $views[] = $name;
            } elseif ($type === 'BASE TABLE') {
                $tables[] = $name;
            }
        }
        if ($tables === []) {
            throw new PlatformLinkException('This database has no tables to copy. Nothing was changed.');
        }

        // Read every definition before the first destructive statement.
        $tableSql = $viewSql = [];
        foreach ($tables as $table) {
            $tableSql[$table] = $this->fetch($from, 'show create table '.$this->quote($table))[0][1];
        }
        foreach ($views as $view) {
            $sql = $this->fetch($from, 'show create view '.$this->quote($view))[0][1];
            $sql = preg_replace('/\sDEFINER=(`[^`]*`|\S+?)@(`[^`]*`|\S+)/', '', $sql, 1);
            $viewSql[$view] = str_replace($this->quote($schema).'.', '', $sql);
        }

        $to->exec("set session sql_mode = 'NO_AUTO_VALUE_ON_ZERO', session wait_timeout = 28800");
        $to->exec('set session foreign_key_checks = 0, session unique_checks = 0');

        $started = true;
        foreach ($this->fetch($to, 'show full tables') as [$name, $type]) {
            $to->exec('drop '.($type === 'VIEW' ? 'view' : 'table').' if exists '.$this->quote($name));
        }
        foreach ($tableSql as $sql) {
            $to->exec($sql);
        }

        $rows = 0;
        foreach ($tables as $table) {
            if (! in_array($table, self::STRUCTURE_ONLY, true)) {
                $rows += $this->copyRows($from, $to, $table);
            }
        }

        $this->createViews($to, $viewSql);
        $from->exec('commit');

        return ['tables' => count($tables), 'views' => count($views), 'rows' => $rows];
    }

    private function copyRows(PDO $from, PDO $to, string $table): int
    {
        $columns = [];
        foreach ($this->fetch($from, 'show columns from '.$this->quote($table)) as $column) {
            // Generated columns are recomputed by the peer and reject explicit values.
            if (! preg_match('/\b(VIRTUAL|STORED|PERSISTENT)\b/i', (string) $column[5])) {
                $columns[] = $this->quote($column[0]);
            }
        }

        $flush = $this->inserter($to, $table, $columns, $batchRows = max(1, min(self::BATCH_ROWS, intdiv(self::MAX_PLACEHOLDERS, count($columns)))));
        $select = $from->prepare('select '.implode(', ', $columns).' from '.$this->quote($table));
        $select->execute();

        $batch = [];
        $bytes = $total = 0;
        $to->beginTransaction();
        try {
            while (($row = $select->fetch(PDO::FETCH_NUM)) !== false) {
                $batch[] = $row;
                $total++;
                foreach ($row as $value) {
                    $bytes += is_string($value) ? strlen($value) : 8;
                }
                if (count($batch) >= $batchRows || $bytes >= self::BATCH_BYTES) {
                    $flush($batch);
                    $batch = [];
                    $bytes = 0;
                }
            }
            if ($batch !== []) {
                $flush($batch);
            }
            $to->commit();
        } catch (Throwable $e) {
            if ($to->inTransaction()) {
                $to->rollBack();
            }
            throw $e;
        } finally {
            $select->closeCursor();
        }

        return $total;
    }

    /**
     * @param  list<string>  $columns
     * @return Closure(list<array<int, mixed>>): void
     */
    private function inserter(PDO $to, string $table, array $columns, int $batchRows): Closure
    {
        $tuple = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        $prepare = fn (int $count): PDOStatement => $to->prepare(
            'insert into '.$this->quote($table).' ('.implode(', ', $columns).') values '.implode(', ', array_fill(0, $count, $tuple)),
        );
        $full = null;

        return function (array $batch) use (&$full, $prepare, $batchRows): void {
            $statement = count($batch) === $batchRows ? ($full ??= $prepare($batchRows)) : $prepare(count($batch));
            $position = 1;
            foreach ($batch as $row) {
                foreach ($row as $value) {
                    $statement->bindValue($position++, $value, match (true) {
                        $value === null => PDO::PARAM_NULL,
                        is_int($value) => PDO::PARAM_INT,
                        default => PDO::PARAM_STR,
                    });
                }
            }
            $statement->execute();
        };
    }

    /**
     * A view may read another view, so retry until a pass makes no progress.
     *
     * @param  array<string, string>  $definitions
     */
    private function createViews(PDO $to, array $definitions): void
    {
        while ($definitions !== []) {
            $error = null;
            $before = count($definitions);
            foreach ($definitions as $name => $sql) {
                try {
                    $to->exec($sql);
                    unset($definitions[$name]);
                } catch (PDOException $e) {
                    $error = $e;
                }
            }
            if ($error !== null && count($definitions) === $before) {
                throw $error;
            }
        }
    }

    /** Ask both servers which schema they are really on, not what config claims. */
    private function assertDistinct(Connection $source, Connection $peer): void
    {
        $here = strtolower((string) $source->scalar('select database()'));
        $there = strtolower((string) $peer->scalar('select database()'));

        if ($here === '' || $there === '' || $here === $there) {
            throw new PlatformLinkException('The live and test databases are the same. Nothing was changed.');
        }
    }

    /** Prove the account can create, write and drop before anything is removed. */
    private function assertWritable(Connection $peer): void
    {
        try {
            $peer->statement('drop table if exists `__platform_probe`');
            $peer->statement('create table `__platform_probe` (`id` int not null)');
            $peer->statement('insert into `__platform_probe` values (1)');
            $peer->statement('drop table `__platform_probe`');
        } catch (Throwable) {
            throw new PlatformLinkException('The test instance database does not allow changes by this account. Nothing was copied.');
        }
    }

    /** @param  array<string, int>  $result */
    private function remember(string $status, array $result = []): void
    {
        Cache::forever(self::LAST_RUN, ['status' => $status, 'at' => now()->toIso8601String()] + $result);
    }

    /** @return list<array<int, mixed>> */
    private function fetch(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        $rows = $statement->fetchAll(PDO::FETCH_NUM);
        $statement->closeCursor();

        return $rows;
    }

    private function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}
