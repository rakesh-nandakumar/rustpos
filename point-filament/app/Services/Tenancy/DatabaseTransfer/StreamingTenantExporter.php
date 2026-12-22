<?php

namespace App\Services\Tenancy\DatabaseTransfer;

use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDatabaseBackup;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Bounded-memory, consistent-snapshot export. No business-wide PHP row/ID arrays. */
final class StreamingTenantExporter
{
    public function __construct(private TenantDatabaseService $transfers) {}

    public function export(Tenant $tenant, CentralAdmin $admin, ?callable $progress = null, ?string $exportId = null): TenantDatabaseBackup
    {
        $uuid = $exportId ?? (string) Str::uuid();
        if (! Str::isUuid($uuid)) {
            throw new TransferException('Invalid export reference.');
        }
        $path = "business-databases/{$uuid}.sql";
        $disk = Storage::disk(config('tenant-database.disk'));
        $local = config('filesystems.disks.'.config('tenant-database.disk').'.driver') === 'local';
        $staging = "business-databases/.{$uuid}.partial";
        $file = null;
        $processed = 0;
        $total = 0;
        $bytes = 0;
        $notify = function (string $stage) use ($progress, &$processed, &$total, &$bytes): void {
            $progress && $progress(['stage' => $stage, 'processed_rows' => $processed, 'total_rows' => $total, 'bytes' => $bytes]);
        };
        try {
            $notify('Reading database schema');
            $schema = new TransferSchema;
            // An MVCC snapshot allows normal supermarket traffic throughout an export.
            // Do not use FOR UPDATE: locking reads would bypass the snapshot on MySQL.
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && DB::transactionLevel() === 0) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            return DB::transaction(function () use ($schema, $tenant, $admin, $uuid, $path, $disk, $local, $staging, &$file, $notify, &$processed, &$total, &$bytes) {
                $definitions = [...$schema->references, ...$schema->tables];
                $counts = [];
                $notify('Counting business records');
                $countQuery = null;
                foreach ($definitions as $table => $def) {
                    $query = $this->query($schema, $table, $tenant)->selectRaw('? as transfer_table, count(*) as aggregate', [$table]);
                    $countQuery = $countQuery ? $countQuery->unionAll($query) : $query;
                }
                foreach ($countQuery->get() as $count) {
                    $counts[$count->transfer_table] = (int) $count->aggregate;
                    $total += (int) $count->aggregate;
                    if ($total > config('tenant-database.max_rows')) {
                        throw new TransferException('The database exceeds the configured row limit.');
                    }
                }
                $archive = new SqlArchive;
                // SHA-256 always has the same length: reserve the manifest, then
                // overwrite it in place once the body hash is known. No body copy.
                $placeholder = $archive->header($schema, $counts, $tenant->name, str_repeat('0', 64));
                if ($local) {
                    $disk->makeDirectory('business-databases');
                    $file = @fopen($disk->path($staging), 'x+b');
                } else {
                    $file = tmpfile();
                }
                if (! is_resource($file)) {
                    throw new TransferException('Private temporary storage is unavailable for the export.');
                }
                if ($local && ! $disk->setVisibility($staging, 'private')) {
                    throw new TransferException('The temporary export could not be made private.');
                }
                $this->write($file, $placeholder);
                $bytes = strlen($placeholder);
                $hash = hash_init('sha256');
                $write = function (string $text) use (&$file, $hash, &$bytes): void {
                    $bytes += strlen($text);
                    if ($bytes > config('tenant-database.max_bytes')) {
                        throw new TransferException('The database exceeds the configured export size limit.');
                    }
                    $this->write($file, $text);
                    hash_update($hash, $text);
                };
                $write(SqlArchive::BODY_HEADER);
                foreach ($definitions as $table => $def) {
                    $notify('Exporting '.TransferSchema::externalName($table));
                    if ($counts[$table]) {
                        $this->validateRelationships($schema, $table, $tenant, $def);
                    }
                    $write($archive->tableDefinition($schema, $table));
                    $encode = $archive->rowEncoder($schema, $table);
                    $count = 0;
                    foreach ($this->chunks($schema, $table, $tenant, $def) as $rows) {
                        $rows = $this->transfers->prepareExportChunk($schema, $table, $rows, $tenant);
                        // One bounded write per chunk, not a syscall for every cell or row.
                        $buffer = '';
                        foreach ($rows as $row) {
                            $buffer .= $encode($row);
                        }
                        $write($buffer);
                        $count += count($rows);
                        $processed += count($rows);
                        $notify('Exporting '.TransferSchema::externalName($table));
                    }
                    if ($count !== $counts[$table]) {
                        throw new TransferException("Snapshot row count changed for {$table}. Retry the export.");
                    }
                }
                $notify('Finalizing SQL archive');
                $bodyHash = hash_final($hash);
                $header = $archive->header($schema, $counts, $tenant->name, $bodyHash);
                if (strlen($placeholder) !== strlen($header) || fseek($file, 0) !== 0) {
                    throw new TransferException('The SQL archive header could not be finalized. Retry the export.');
                }
                $this->write($file, $header);
                if (! fflush($file) || ! rewind($file) || fread($file, strlen($header)) !== $header) {
                    throw new TransferException('The SQL archive header failed verification.');
                }
                $notify($local ? 'Verifying saved backup' : 'Verifying SQL archive');
                $verifiedBody = hash_init('sha256');
                $fileHash = hash_init('sha256');
                hash_update($fileHash, $header);
                $checkpoint = microtime(true);
                while (! feof($file)) {
                    $chunk = fread($file, 1024 * 1024);
                    if ($chunk === false) {
                        throw new TransferException('The saved export could not be read for verification.');
                    }
                    hash_update($verifiedBody, $chunk);
                    hash_update($fileHash, $chunk);
                    if (microtime(true) - $checkpoint >= 1) {
                        $notify($local ? 'Verifying saved backup' : 'Verifying SQL archive');
                        $checkpoint = microtime(true);
                    }
                }
                if (! hash_equals($bodyHash, hash_final($verifiedBody)) || fstat($file)['size'] !== $bytes) {
                    throw new TransferException('The saved export failed its integrity check.');
                }
                $sha256 = hash_final($fileHash);
                $notify('Saving private backup');
                if ($local) {
                    // Atomic rename of the already-verified file; no multi-GB copy.
                    fclose($file);
                    $file = null;
                    $disk->getDriver()->move($staging, $path, ['visibility' => 'private']);
                } else {
                    rewind($file);
                    if (! $disk->put($path, $file, ['visibility' => 'private'])) {
                        throw new TransferException('The export could not be saved to private storage.');
                    }
                    $notify('Verifying saved backup');
                    $saved = $disk->readStream($path);
                    if (! is_resource($saved)) {
                        throw new TransferException('The saved export could not be read for verification.');
                    }
                    try {
                        $savedHash = hash_init('sha256');
                        $checkpoint = microtime(true);
                        while (! feof($saved)) {
                            $chunk = fread($saved, 1024 * 1024);
                            if ($chunk === false) {
                                throw new TransferException('The saved export could not be read for verification.');
                            }
                            hash_update($savedHash, $chunk);
                            if (microtime(true) - $checkpoint >= 1) {
                                $notify('Verifying saved backup');
                                $checkpoint = microtime(true);
                            }
                        }
                        if (! hash_equals($sha256, hash_final($savedHash))) {
                            throw new TransferException('The saved export failed its integrity check.');
                        }
                    } finally {
                        fclose($saved);
                    }
                }
                $notify('Recording verified backup');

                return TenantDatabaseBackup::create([
                    'uuid' => $uuid, 'tenant_id' => $tenant->id, 'tenant_name' => $tenant->name,
                    'tenant_slug' => $tenant->slug,
                    'central_admin_id' => $admin->id, 'reason' => 'export', 'path' => $path,
                    'bytes' => $bytes, 'sha256' => $sha256, 'summary' => $counts,
                ]);
            });
        } catch (Throwable $e) {
            if (is_resource($file)) {
                fclose($file);
                $file = null;
            }
            try {
                $disk->delete([$path, $staging]);
            } catch (Throwable $cleanupError) {
                report($cleanupError);
            }
            throw $e;
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    private function query(TransferSchema $schema, string $table, Tenant $tenant): Builder
    {
        return isset($schema->tables[$table]) ? $schema->owned($table, $tenant->id) : DB::table($table);
    }

    /** Check all ordinary FKs with one indexed anti-join query per populated table. */
    private function validateRelationships(TransferSchema $schema, string $table, Tenant $tenant, array $def): void
    {
        $checks = [];
        foreach ($def['fks'] as $column => $parent) {
            if ($parent === 'users' && $def['columns'][$column]['nullable'] && ($column === 'actor_id' || str_ends_with($column, '_by'))) {
                continue;
            }
            $checks[$column] = $parent;
        }
        if (! $checks) {
            return;
        }
        $invalid = function (Builder $query, string $column, string $parent) use ($schema, $tenant, $table): void {
            $parentQuery = $this->query($schema, $parent, $tenant)->from($parent.' as transfer_parent')
                ->selectRaw('1')->whereColumn('transfer_parent.id', "{$table}.{$column}");
            $query->whereNotNull("{$table}.{$column}")->whereNotExists($parentQuery);
        };
        $query = $this->query($schema, $table, $tenant);
        $query->where(function ($query) use ($checks, $invalid): void {
            foreach ($checks as $column => $parent) {
                $query->orWhere(fn ($query) => $invalid($query, $column, $parent));
            }
        });
        if ($query->exists()) {
            foreach ($checks as $column => $parent) {
                $query = $this->query($schema, $table, $tenant);
                $invalid($query, $column, $parent);
                if ($query->exists()) {
                    throw new TransferException("Missing or foreign business reference: {$table}.{$column} -> {$parent}.");
                }
            }
        }
    }

    private function chunks(TransferSchema $schema, string $table, Tenant $tenant, array $def): \Generator
    {
        $keys = isset($def['columns']['id']) ? ['id'] : [];
        if (! $keys) {
            foreach ($def['unique'] as $index) {
                $candidates = array_values(array_diff($index['columns'], ['tenant_id']));
                if ($candidates && ! array_filter($candidates, fn ($column) => $def['columns'][$column]['nullable'])) {
                    $keys = $candidates;
                    break;
                }
            }
        }
        $query = $this->query($schema, $table, $tenant)->select($schema->columns($table));
        foreach ($keys ?: $schema->columns($table) as $key) {
            $query->orderBy($key);
        }
        $size = max(1, min(5000, (int) config('tenant-database.chunk_rows', 1000)));
        $last = null;
        $offset = 0;
        do {
            $next = clone $query;
            if ($last && $keys) {
                $next->where(function ($query) use ($last, $keys): void {
                    foreach ($keys as $i => $key) {
                        $query->orWhere(function ($query) use ($last, $keys, $i, $key): void {
                            foreach (array_slice($keys, 0, $i) as $previous) {
                                $query->where($previous, $last[$previous]);
                            }
                            $query->where($key, '>', $last[$key]);
                        });
                    }
                });
            } elseif (! $keys) {
                $next->offset($offset);
            }
            $rows = $next->limit($size)->get()->map(fn ($row) => (array) $row)->all();
            if ($rows) {
                $last = $rows[array_key_last($rows)];
                $offset += count($rows);
                yield $rows;
            }
        } while (count($rows) === $size);
    }

    private function write($stream, string $text): void
    {
        $offset = 0;
        $length = strlen($text);
        while ($offset < $length) {
            $written = fwrite($stream, $offset ? substr($text, $offset) : $text);
            if ($written === false || $written === 0) {
                throw new TransferException('The export could not be written. Check private temporary storage space.');
            }
            $offset += $written;
        }
    }
}
