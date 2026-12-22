<?php

/** One scratch copy of the shared schema. It can say exactly which rows a call changed, and put them back. */
final class Database
{
    private PDO $pdo;

    /** @var array<string, array{key: list<string>, columns: array<string, array{required: bool, type: string}>}> */
    private array $tables;

    /** @var array<string, array<string, array<string, ?string>>> */
    private array $base;

    /** @var array<string, string> */
    private array $nextIds;

    /** @var array<string, array<string, ?string>> lookup rows by code: `statuses:supplier/active`, `payment_methods:cash`, `roles:Cashier` */
    private array $lookups = [];

    public function __construct(public readonly string $name, private readonly string $template)
    {
        $this->pdo = self::connect($name);
        $this->tables = $this->describe();
        $this->base = $this->rows($template);
        $this->nextIds = $this->nextIds($template);
        // An earlier run may have been stopped halfway.
        $this->restore();
        foreach ($this->base as $table => $rows) {
            $column = match (true) {
                in_array($table, ['roles', 'permissions'], true) => 'name',
                isset($this->tables[$table]['columns']['code'], $this->tables[$table]['columns']['id']) => 'code',
                default => null,
            };
            foreach ($column === null ? [] : $rows as $row) {
                $this->lookups[$table.':'.(isset($row['context']) ? "{$row['context']}/" : '').$row[$column]] = $row;
            }
        }
    }

    public static function connect(string $database = ''): PDO
    {
        $url = parse_url(getenv('PARITY_DATABASE_URL') ?: 'mysql://pos:pos@127.0.0.1:3306');

        return new PDO("mysql:host={$url['host']};port=".($url['port'] ?? 3306).";dbname={$database};charset=utf8mb4", $url['user'], $url['pass'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_STRINGIFY_FETCHES => true,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION foreign_key_checks = 0, information_schema_stats_expiry = 0, sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO'",
        ]);
    }

    /** Creates `$name` from the given SQL files, unless it already holds exactly those files. */
    public static function build(string $name, array $files): void
    {
        $server = self::connect();
        $stamp = hash('xxh128', implode('', array_map(file_get_contents(...), $files)));
        $built = $server->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '{$name}' AND table_name = '_parity_{$stamp}'")->fetchColumn();

        if ($built === '1') {
            return;
        }

        $server->exec("DROP DATABASE IF EXISTS `{$name}`");
        $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo = self::connect($name);
        foreach ($files as $file) {
            self::load($pdo, file_get_contents($file));
        }
        $pdo->exec("CREATE TABLE `_parity_{$stamp}` (id INT)");
    }

    private static function load(PDO $pdo, string $sql): void
    {
        $result = $pdo->query($sql);
        while ($result->nextRowset()) {
            // Each step surfaces the error of one statement.
        }
    }

    private function describe(): array
    {
        $tables = [];
        $columns = $this->pdo->query(
            'SELECT c.table_name t, c.column_name c, c.is_nullable n, c.column_default d, c.column_key k, c.extra x, c.column_type y
             FROM information_schema.columns c JOIN information_schema.tables i USING (table_schema, table_name)
             WHERE c.table_schema = DATABASE() AND i.table_type = \'BASE TABLE\' ORDER BY c.table_name, c.ordinal_position',
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($columns as $column) {
            $table = &$tables[$column['t']];
            $table ??= ['key' => [], 'columns' => []];
            $table['columns'][$column['c']] = [
                'required' => $column['n'] === 'NO' && $column['d'] === null && ! str_contains($column['x'], 'auto_increment') && ! str_contains($column['x'], 'GENERATED'),
                'generated' => str_contains($column['x'], ' GENERATED'),
                'type' => $column['y'],
            ];
            if ($column['k'] === 'PRI') {
                $table['key'][] = $column['c'];
            }
            unset($table);
        }

        return array_filter($tables, fn (string $name): bool => ! str_starts_with($name, '_parity_') && $name !== 'migrations', ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, array<string, array<string, ?string>>> table => key => row */
    private function rows(string $database, ?array $only = null): array
    {
        $all = [];
        foreach ($only === null ? $this->tables : array_intersect_key($this->tables, $only) as $table => $meta) {
            $all[$table] = [];
            foreach ($this->pdo->query("SELECT * FROM `{$database}`.`{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = $meta['key'] === [] ? json_encode($row) : implode('/', array_map(fn (string $column): string => (string) $row[$column], $meta['key']));
                while (isset($all[$table][$key])) {
                    $key .= '+';
                }
                $all[$table][$key] = $row;
            }
            uksort($all[$table], strnatcmp(...));
        }

        return $all;
    }

    /**
     * Inserts the scenario's own rows and applies its changes to rows the shared shop already has.
     *
     * @return array<string, array<string, ?string>> alias => the row as stored
     */
    public function prepare(array $given, array $change, DateTimeImmutable $clock, array $aliases = []): array
    {
        $aliases += $this->lookups;
        foreach ($given as $alias => $entry) {
            $table = array_key_first($entry);
            $values = Scenario::resolve($entry[$table], $aliases) + $this->defaults($table, $alias, $clock);
            $this->requireColumns($table, $values, $alias);
            $columns = implode(', ', array_map(fn (string $column): string => "`{$column}`", array_keys($values)));
            $marks = implode(', ', array_fill(0, count($values), '?'));
            $this->pdo->prepare("INSERT INTO `{$table}` ({$columns}) VALUES ({$marks})")->execute($this->encode($values));
            $id = isset($this->tables[$table]['columns']['id']) ? ($values['id'] ?? $this->pdo->lastInsertId()) : null;
            $aliases[$alias] = $id === null ? array_map(strval(...), $values) : $this->find($table, (string) $id);
        }

        foreach ($change as $target => $values) {
            [$table, $id] = explode('#', Scenario::resolve($target, $aliases)) + [1 => ''];
            $this->requireColumns($table, $values);
            $id = str_starts_with($id, '@') ? Scenario::resolve($id, $aliases) : $id;
            $before = $this->find($table, $id);
            $values = Scenario::resolve($values, $aliases);
            $set = implode(', ', array_map(fn (string $column): string => "`{$column}` = ?", array_keys($values)));
            $this->pdo->prepare("UPDATE `{$table}` SET {$set} WHERE id = ?")->execute([...$this->encode($values), $before['id']]);
        }

        return array_diff_key($aliases, $this->lookups);
    }

    /** Adds a user who holds exactly these permissions, and returns their id. */
    public function userWho(array $permissions, DateTimeImmutable $clock): int
    {
        $rows = $this->prepare([
            'role' => ['roles' => ['name' => 'Scenario role', 'is_active' => 1]],
            'user' => ['users' => ['name' => 'Scenario User', 'email' => 'scenario@example.test', 'password' => 'x', 'is_all_branches' => 1]],
            'grant' => ['user_roles' => ['user_id' => '@user', 'role_id' => '@role']],
        ], [], $clock);
        foreach ($permissions as $permission) {
            $id = $this->lookups["permissions:{$permission}"]['id'] ?? throw new ScenarioError("There is no permission `{$permission}`");
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)')->execute([$rows['role']['id'], $id]);
        }

        return (int) $rows['user']['id'];
    }

    private function defaults(string $table, string $alias, DateTimeImmutable $clock): array
    {
        $columns = $this->tables[$table]['columns'] ?? throw new ScenarioError("{$alias}: there is no table `{$table}`");
        $now = $clock->format('Y-m-d H:i:s');

        $hash = md5("{$table}/{$alias}");
        $uuid = ($columns['uuid']['type'] ?? '') !== 'char(26)' ? preg_replace('/^(.{8})(.{4}).(.{3}).(.{3})(.{12})$/', '$1-$2-4$3-8$4-$5', $hash) : '01'.strtoupper(substr($hash, 0, 24));

        return array_intersect_key(['tenant_id' => 1, 'uuid' => $uuid, 'created_at' => $now, 'updated_at' => $now], $columns);
    }

    private function requireColumns(string $table, array $values, ?string $alias = null): void
    {
        $columns = $this->tables[$table]['columns'] ?? throw new ScenarioError("There is no table `{$table}`");
        if (($unknown = array_diff_key($values, $columns)) !== []) {
            throw new ScenarioError("`{$table}` has no column `".implode('`, `', array_keys($unknown)).'`');
        }
        if ($alias !== null && ($missing = array_diff_key(array_filter($columns, fn (array $column): bool => $column['required']), $values)) !== []) {
            throw new ScenarioError("{$alias}: `{$table}` needs a value for `".implode('`, `', array_keys($missing)).'`');
        }
    }

    private function encode(array $values): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_array($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            is_bool($value) => (int) $value,
            default => $value,
        }, array_values($values));
    }

    private function find(string $table, string $id): array
    {
        $query = $this->pdo->prepare("SELECT * FROM `{$table}` WHERE id = ?");
        $query->execute([$id]);

        return $query->fetch(PDO::FETCH_ASSOC) ?: throw new ScenarioError("`{$table}` has no row {$id}");
    }

    /** @return array<string, array<string, array<string, ?string>>> */
    public function snapshot(): array
    {
        return $this->rows($this->name);
    }

    /** @return array<string, array{added?: list<array>, changed?: array<string, array>, removed?: list<string>}> */
    public function diff(array $before, array $after): array
    {
        $diff = [];
        foreach ($after as $table => $rows) {
            if ($rows === $before[$table]) {
                continue;
            }
            $changes = [
                // A null in a new row says nothing that its absence does not.
                'added' => array_values(array_map(fn (array $row): array => array_filter($row, fn (?string $value): bool => $value !== null), array_diff_key($rows, $before[$table]))),
                'changed' => [],
                'removed' => array_map(strval(...), array_keys(array_diff_key($before[$table], $rows))),
            ];
            foreach (array_intersect_key($rows, $before[$table]) as $key => $row) {
                foreach ($row as $column => $value) {
                    if ($value !== $before[$table][$key][$column]) {
                        $changes['changed'][$key][$column] = [$before[$table][$key][$column], $value];
                    }
                }
            }
            $diff[$table] = array_filter($changes);
        }

        return array_filter($diff);
    }

    /** Puts every table back to the template, including its next automatic id, which a rolled-back insert uses up too. */
    public function restore(?array $rows = null): void
    {
        $rows ??= $this->rows($this->name);
        $nextIds = $this->nextIds($this->name);
        $dirty = array_filter(array_keys($this->tables), fn (string $table): bool => $rows[$table] !== $this->base[$table] || ($nextIds[$table] ?? null) !== ($this->nextIds[$table] ?? null));

        foreach ($dirty as $table) {
            $this->pdo->exec("TRUNCATE TABLE `{$table}`");
            if ($this->base[$table] !== []) {
                $columns = implode(', ', array_map(fn (string $column): string => "`{$column}`", array_keys(array_filter($this->tables[$table]['columns'], fn (array $column): bool => ! $column['generated']))));
                $this->pdo->exec("INSERT INTO `{$table}` ({$columns}) SELECT {$columns} FROM `{$this->template}`.`{$table}`");
            }
            if (isset($this->nextIds[$table])) {
                $this->pdo->exec("ALTER TABLE `{$table}` AUTO_INCREMENT = {$this->nextIds[$table]}");
            }
        }
        $dirty = array_flip($dirty);
        if ($dirty !== [] && ($this->rows($this->name, $dirty) !== array_intersect_key($this->base, $dirty) || $this->nextIds($this->name) !== $this->nextIds)) {
            throw new RuntimeException("`{$this->name}` could not be put back to its template");
        }
    }

    /** @return array<string, string> */
    private function nextIds(string $database): array
    {
        return $this->pdo->query("SELECT table_name t, auto_increment a FROM information_schema.tables WHERE table_schema = '{$database}' AND auto_increment IS NOT NULL ORDER BY table_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** The difference between two snapshots as SQL that recreates it. */
    public function dump(array $before, array $after): string
    {
        $sql = '';
        $quote = fn (?string $value): string => $value === null ? 'NULL' : $this->pdo->quote($value);
        foreach ($this->diff($before, $after) as $table => $changes) {
            foreach ($changes['added'] ?? [] as $row) {
                $sql .= "INSERT INTO `{$table}` (`".implode('`, `', array_keys($row)).'`) VALUES ('.implode(', ', array_map($quote, $row)).");\n";
            }
            foreach ($changes['changed'] ?? [] as $key => $columns) {
                $set = implode(', ', array_map(fn (string $column, array $values): string => "`{$column}` = {$quote($values[1])}", array_keys($columns), $columns));
                $where = implode(' AND ', array_map(fn (string $column, string $value): string => "`{$column}` = {$quote($value)}", $this->tables[$table]['key'], explode('/', (string) $key)));
                $sql .= "UPDATE `{$table}` SET {$set} WHERE {$where};\n";
            }
            foreach ($changes['removed'] ?? [] as $key) {
                $where = implode(' AND ', array_map(fn (string $column, string $value): string => "`{$column}` = {$quote($value)}", $this->tables[$table]['key'], explode('/', $key)));
                $sql .= "DELETE FROM `{$table}` WHERE {$where};\n";
            }
        }

        return $sql;
    }
}
