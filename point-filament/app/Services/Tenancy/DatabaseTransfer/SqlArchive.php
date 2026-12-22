<?php

namespace App\Services\Tenancy\DatabaseTransfer;

/** A deliberately small SQL grammar. Uploaded SQL is NEVER sent to the database. */
final class SqlArchive
{
    public const BODY_HEADER = "-- Business database. Strings are UTF-8 hex literals for lossless SQL portability.\n";

    public function tableDefinition(TransferSchema $schema, string $table): string
    {
        return $this->create(TransferSchema::externalName($table), $schema->columns($table), $schema->tables[$table] ?? $schema->references[$table])."\n";
    }

    /** Compile types and the INSERT prefix once, rather than regex-matching every cell. */
    public function rowEncoder(TransferSchema $schema, string $table): \Closure
    {
        $columns = $schema->columns($table);
        $def = $schema->tables[$table] ?? $schema->references[$table];
        $types = [];
        foreach ($columns as $column) {
            $type = $def['columns'][$column]['type'];
            $types[$column] = preg_match('/int|decimal|numeric|real|double|float/i', $type) ? 'number' : (preg_match('/blob|binary/i', $type) ? 'binary' : 'text');
        }
        $prefix = 'INSERT INTO `'.TransferSchema::externalName($table).'` (`'.implode('`, `', $columns).'`) VALUES (';

        return static function (array $row) use ($types, $prefix): string {
            $values = [];
            foreach ($types as $column => $type) {
                $value = $row[$column];
                $values[] = $value === null ? 'NULL' : ($type === 'number' && is_numeric($value) ? (string) $value : ($type === 'binary' ? "X'".bin2hex((string) $value)."'" : "CAST(X'".bin2hex((string) $value)."' AS CHAR)"));
            }

            return $prefix.implode(', ', $values).");\n";
        };
    }

    public function header(TransferSchema $schema, array $counts, string $business, string $hash): string
    {
        return '-- BUSINESS-DATABASE '.base64_encode(json_encode([
            'format' => 'business-database', 'version' => 1, 'business' => $business,
            'created_at' => now()->toIso8601String(), 'schema' => $schema->fingerprint(),
            'counts' => $counts, 'sha256' => $hash,
        ], JSON_THROW_ON_ERROR))."\n";
    }

    public function encode(TransferSchema $schema, array $rows, string $business): string
    {
        $body = self::BODY_HEADER;
        foreach ([...$schema->references, ...$schema->tables] as $table => $def) {
            $columns = $schema->columns($table);
            $name = TransferSchema::externalName($table);
            $body .= $this->create($name, $columns, $def)."\n";
            $encode = $this->rowEncoder($schema, $table);
            foreach ($rows[$table] as $row) {
                $body .= $encode($row);
                if (strlen($body) > config('tenant-database.max_bytes')) {
                    throw new TransferException('The database exceeds the configured export size limit.');
                }
            }
        }
        $sql = $this->header($schema, array_map('count', $rows), $business, hash('sha256', $body)).$body;
        if (strlen($sql) > config('tenant-database.max_bytes')) {
            throw new TransferException('The database exceeds the configured export size limit.');
        }

        return $sql;
    }

    public function decode(TransferSchema $schema, string $sql): array
    {
        if (strlen($sql) > config('tenant-database.max_bytes')) {
            throw new TransferException('The uploaded database exceeds the size limit.');
        }
        TransferCapacity::reserve(strlen($sql) * 5);
        [$header, $body] = array_pad(explode("\n", $sql, 2), 2, '');
        try {
            if (! str_starts_with($header, '-- BUSINESS-DATABASE ')) {
                throw new \RuntimeException;
            }
            $manifest = json_decode(base64_decode(substr($header, 21), true) ?: '', true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new TransferException('Invalid database format. Upload an unchanged SQL export from Master Control.');
        }
        if (($manifest['format'] ?? null) !== 'business-database' || ($manifest['version'] ?? null) !== 1) {
            throw new TransferException('Unsupported database export version.');
        }
        if (! is_string($manifest['business'] ?? null) || mb_strlen($manifest['business']) > 255 || ! is_array($manifest['counts'] ?? null)) {
            throw new TransferException('Invalid business metadata in the database archive.');
        }
        if (! is_string($manifest['created_at'] ?? null) || strlen($manifest['created_at']) > 64 || array_diff(array_keys($manifest['counts']), array_keys([...$schema->references, ...$schema->tables])) !== []) {
            throw new TransferException('Invalid export metadata.');
        }
        if (($manifest['schema'] ?? null) !== $schema->fingerprint()) {
            throw new TransferException('Database schemas differ. Update both installations to the same schema before transferring data.');
        }
        if (! is_string($manifest['sha256'] ?? null) || ! hash_equals($manifest['sha256'], hash('sha256', $body))) {
            throw new TransferException('The SQL file is incomplete or modified (checksum mismatch).');
        }
        $lines = explode("\n", $body);
        $position = 0;
        if (($lines[$position++] ?? null) !== '-- Business database. Strings are UTF-8 hex literals for lossless SQL portability.') {
            throw new TransferException('Invalid SQL archive header.');
        }
        $rows = [];
        $total = 0;
        foreach ([...$schema->references, ...$schema->tables] as $table => $def) {
            $columns = $schema->columns($table);
            $name = TransferSchema::externalName($table);
            if (($lines[$position++] ?? null) !== $this->create($name, $columns, $def)) {
                throw new TransferException("Missing or invalid table definition: {$name}.");
            }
            $rows[$table] = [];
            $count = $manifest['counts'][$table] ?? null;
            if (! is_int($count) || $count < 0 || ($total += $count) > config('tenant-database.max_rows')) {
                throw new TransferException('Invalid or excessive row count in database archive.');
            }
            $prefix = 'INSERT INTO `'.$name.'` (`'.implode('`, `', $columns).'`) VALUES (';
            for ($i = 0; $i < $count; $i++) {
                $line = $lines[$position++] ?? '';
                if (! str_starts_with($line, $prefix) || ! str_ends_with($line, ');')) {
                    throw new TransferException("Invalid data statement in {$name}.");
                }
                $tokens = explode(', ', substr($line, strlen($prefix), -2));
                if (count($tokens) !== count($columns)) {
                    throw new TransferException("Incorrect column count in {$name}.");
                }
                $values = [];
                foreach ($tokens as $token) {
                    if ($token === 'NULL') {
                        $values[] = null;
                    } elseif (preg_match('/^-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?$/D', $token)) {
                        $values[] = $token;
                    } elseif (preg_match("/^X'([a-f0-9]*)'$/D", $token, $match) && strlen($match[1]) % 2 === 0) {
                        $values[] = hex2bin($match[1]);
                    } elseif (preg_match("/^CAST\\(X'([a-f0-9]*)' AS CHAR\\)$/D", $token, $match) && strlen($match[1]) % 2 === 0) {
                        $values[] = hex2bin($match[1]);
                    } else {
                        throw new TransferException("Unsafe or invalid SQL value in {$name}.");
                    }
                }
                $rows[$table][] = array_combine($columns, $values);
                if ($i % 100 === 0) {
                    TransferCapacity::reserve(16 * 1024 * 1024);
                }
            }
        }
        if ($position !== count($lines) - 1 || $lines[$position] !== '') {
            throw new TransferException('Unexpected SQL statements or trailing content.');
        }

        return ['manifest' => $manifest, 'rows' => $rows];
    }

    private function create(string $name, array $columns, array $def): string
    {
        $parts = array_map(fn ($column) => "`{$column}` ".$def['columns'][$column]['type'].($def['columns'][$column]['nullable'] ? '' : ' NOT NULL'), $columns);
        foreach ($def['unique'] as $index) {
            $parts[] = ($index['primary'] ? 'PRIMARY KEY' : 'UNIQUE').' (`'.implode('`, `', $index['columns']).'`)';
        }

        return 'CREATE TABLE `'.$name.'` ('.implode(', ', $parts).');';
    }
}
