<?php

namespace App\Services\Tenancy\DatabaseTransfer;

use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDatabaseBackup;
use App\Services\Tenancy\DataPurge\PurgeCaches;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class TenantDatabaseService
{
    public function export(Tenant $tenant, CentralAdmin $admin, ?callable $progress = null, ?string $exportId = null): TenantDatabaseBackup
    {
        return $this->withTenantLock($tenant, fn () => (new StreamingTenantExporter($this))->export($tenant, $admin, $progress, $exportId), maintenance: false, owner: $exportId);
    }

    public function inspect(string $sql): array
    {
        $schema = new TransferSchema;
        $archive = (new SqlArchive)->decode($schema, $sql);
        $this->validate($schema, $archive['rows']);

        return $archive['manifest'];
    }

    /** Full replacement, preserving the destination's identity and URL. */
    public function import(Tenant $tenant, string $sql, CentralAdmin $admin, bool $backupExisting = true): ?TenantDatabaseBackup
    {
        $schema = new TransferSchema;
        $archive = (new SqlArchive)->decode($schema, $sql);
        $this->validate($schema, $archive['rows']);

        return $this->withTenantLock($tenant, function () use ($schema, $archive, $tenant, $admin, $backupExisting) {
            // Persist the recovery point BEFORE the replacement transaction. Failed imports keep it too.
            $snapshot = [];
            $backup = DB::transaction(function () use ($schema, $tenant, $admin, $archive, &$snapshot, $backupExisting) {
                $snapshot = $this->capture($schema, $tenant);
                $this->validate($schema, $snapshot);

                return $backupExisting ? $this->saveBackup($schema, $snapshot, $tenant, $admin, 'before_import', $archive['manifest']['business'] ?? null) : null;
            });
            try {
                DB::transaction(function () use ($schema, $archive, $tenant, $snapshot, $backup) {
                    Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
                    $before = $this->capture($schema, $tenant);
                    if ($before !== $snapshot) {
                        throw new TransferException('The destination changed while its backup was being saved. Retry the import.');
                    }
                    // Refuse a race between saving the recovery point and taking write locks.
                    $maps = $this->validate($schema, $archive['rows']);
                    $this->wipe($schema, $tenant, $before);
                    $this->insert($schema, $archive['rows'], $maps, $tenant);
                    $backup?->update(['status' => 'import_completed']);
                });
            } catch (Throwable $e) {
                $backup?->update(['status' => 'import_failed']);
                report($e);
                throw new TransferException('Import failed and all database changes were rolled back. '.($backup ? 'The previous database is saved in Database Backups. ' : '').$this->safeReason($e), previous: $e);
            }
            $tenant->flushEntitlementCache();
            PurgeCaches::flush($tenant->id);

            return $backup;
        });
    }

    /**
     * The tenant's business rows (and the shared reference catalogs they point
     * at) on the default connection, in the same shape {@see replace()} takes.
     * Takes no row locks: run it inside a transaction for a consistent snapshot.
     */
    public function snapshot(TransferSchema $schema, Tenant $tenant): array
    {
        return $this->capture($schema, $tenant, lock: false);
    }

    /**
     * Replace ONLY this tenant's business rows on the default connection with
     * $rows (from {@see snapshot()}), in one transaction and without a recovery
     * backup. Every other tenant's rows and all platform data are left as they
     * are; the rows get new IDs, so they cannot collide with anyone else's.
     *
     * $wipeSchema describes the destination's full tables when $schema was
     * narrowed to the columns the source has.
     *
     * @return int business rows inserted
     */
    public function replace(TransferSchema $schema, Tenant $tenant, array $rows, ?TransferSchema $wipeSchema = null): int
    {
        $wipeSchema ??= $schema;
        $maps = $this->validate($schema, $rows);

        return DB::transaction(function () use ($schema, $wipeSchema, $tenant, $rows, $maps): int {
            $this->wipe($wipeSchema, $tenant, $this->existingIds($wipeSchema, $tenant), flushCaches: false);
            $this->insert($schema, $rows, $maps, $tenant);

            return array_sum(array_map(fn (string $table): int => count($rows[$table]), array_keys($schema->tables)));
        });
    }

    /** The IDs {@see wipe()} needs, locked, without reading (or decrypting) the rows themselves. */
    private function existingIds(TransferSchema $schema, Tenant $tenant): array
    {
        $ids = [];
        foreach ($schema->tables as $table => $def) {
            $ids[$table] = isset($def['columns']['id'])
                ? array_map(fn ($id): array => ['id' => $id], $schema->owned($table, $tenant->id)->lockForUpdate()->orderBy('id')->pluck('id')->all())
                : [];
        }

        return $ids;
    }

    public function download(TenantDatabaseBackup $backup): StreamedResponse
    {
        $disk = Storage::disk(config('tenant-database.disk'));
        if (! $disk->exists($backup->path)) {
            throw new TransferException('The backup file is missing.');
        }
        $stream = $disk->readStream($backup->path);
        if (! is_resource($stream)) {
            throw new TransferException('The backup could not be read.');
        }
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        fclose($stream);
        if (! hash_equals($backup->sha256, hash_final($hash))) {
            throw new TransferException('The backup failed its integrity check.');
        }

        return $disk->download($backup->path, Str::slug($backup->tenant_name).'-'.$backup->uuid.'.sql', ['Content-Type' => 'application/sql', 'Cache-Control' => 'private, no-store']);
    }

    public function withTenantLock(Tenant $tenant, callable $callback, bool $maintenance = true, ?string $owner = null): mixed
    {
        $lock = Cache::lock("tenant-data-operation:{$tenant->id}", 7200, $owner);
        if (! $lock->get()) {
            throw new TransferException('Another database operation is running for this tenant. Try again when it finishes.');
        }
        try {
            if ($maintenance) {
                Cache::put("tenant-database-maintenance:{$tenant->id}", true, 7200);
            }
            set_time_limit(0);
            ignore_user_abort(true);

            return $callback();
        } finally {
            try {
                if ($maintenance) {
                    Cache::forget("tenant-database-maintenance:{$tenant->id}");
                }
            } finally {
                $lock->release();
            }
        }
    }

    private function capture(TransferSchema $schema, Tenant $tenant, bool $lock = true): array
    {
        $rows = [];
        $total = 0;
        foreach ([...$schema->references, ...$schema->tables] as $table => $def) {
            $columns = array_flip($schema->columns($table));
            $query = isset($schema->tables[$table]) ? $schema->owned($table, $tenant->id) : DB::table($table);
            if ($lock && isset($schema->tables[$table])) {
                $query->lockForUpdate();
            }
            foreach (isset($def['columns']['id']) ? ['id'] : $schema->columns($table) as $column) {
                $query->orderBy($column);
            }
            $rows[$table] = [];
            foreach ($query->cursor() as $record) {
                if (++$total > config('tenant-database.max_rows')) {
                    throw new TransferException('The database exceeds the configured row limit.');
                }
                if ($total % 100 === 0) {
                    TransferCapacity::reserve((int) (memory_get_usage(true) / 2) + 16 * 1024 * 1024);
                }
                $row = array_intersect_key((array) $record, $columns);
                if ($table === 'users') {
                    foreach (['two_factor_secret', 'two_factor_recovery_codes'] as $column) {
                        if (($row[$column] ?? null) !== null) {
                            try {
                                $row[$column] = Crypt::decryptString($row[$column]);
                            } catch (DecryptException) {
                                throw new TransferException('Existing MFA data cannot be decrypted. Check this installation’s application key before transferring the database.');
                            }
                        }
                    }
                }
                $rows[$table][] = TransferFiles::rewrite($row);
            }
        }

        // Legacy attribution can refer to removed users or a different workspace.
        // Keep every business record, but do not export those users or their IDs.
        $userIds = array_fill_keys(array_column($rows['users'], 'id'), true);
        foreach ($schema->tables as $table => $def) {
            foreach ($def['fks'] as $column => $parent) {
                if ($parent !== 'users' || ! $def['columns'][$column]['nullable'] || ($column !== 'actor_id' && ! str_ends_with($column, '_by'))) {
                    continue;
                }
                foreach ($rows[$table] as $key => $row) {
                    if ($row[$column] !== null && ! isset($userIds[$row[$column]])) {
                        $rows[$table][$key][$column] = null;
                    }
                }
            }
        }

        return $rows;
    }

    private function saveBackup(TransferSchema $schema, array $rows, Tenant $tenant, CentralAdmin $admin, string $reason, ?string $source = null): TenantDatabaseBackup
    {
        $sql = (new SqlArchive)->encode($schema, $rows, $tenant->name);
        $uuid = (string) Str::uuid();
        $path = "business-databases/{$uuid}.sql";
        $disk = Storage::disk(config('tenant-database.disk'));
        try {
            if (! $disk->put($path, $sql, ['visibility' => 'private'])) {
                throw new TransferException('The recovery backup could not be saved. Nothing was imported.');
            }
        } catch (Throwable $e) {
            throw $e instanceof TransferException ? $e : new TransferException('The recovery backup could not be saved. Nothing was imported.', previous: $e);
        }
        try {
            $saved = $disk->readStream($path);
            $savedHash = hash_init('sha256');
            if (is_resource($saved)) {
                hash_update_stream($savedHash, $saved);
                fclose($saved);
            }
            if (! hash_equals(hash('sha256', $sql), hash_final($savedHash))) {
                throw new TransferException('The saved recovery backup failed verification. Nothing was imported.');
            }

            return TenantDatabaseBackup::create([
                'uuid' => $uuid, 'tenant_id' => $tenant->id, 'tenant_name' => $tenant->name,
                'tenant_slug' => $tenant->slug,
                'central_admin_id' => $admin->id, 'reason' => $reason, 'source_name' => $source,
                'path' => $path, 'bytes' => strlen($sql), 'sha256' => hash('sha256', $sql),
                'summary' => array_map('count', $rows),
            ]);
        } catch (Throwable $e) {
            try {
                $disk->delete($path);
            } catch (Throwable $cleanupError) {
                report($cleanupError);
            }
            throw $e instanceof TransferException ? $e : new TransferException('The recovery backup could not be verified or recorded. Nothing was imported.', previous: $e);
        }
    }

    /** Validate embedded links in bounded batches, without loading the primary-key graph. */
    public function prepareExportChunk(TransferSchema $schema, string $table, array $rows, Tenant $tenant): array
    {
        $def = $schema->tables[$table] ?? $schema->references[$table];
        $columns = $schema->columns($table);
        $embedded = $this->embeddedRules($table);
        $hasFiles = isset($def['columns']['custom_fields']) || array_intersect($columns, config('tenant-database.file_columns')) !== [];
        $integerKey = isset($def['columns']['id']) && $schema->integerKey($table);
        $hasEmbedded = static fn (array $row): bool => $embedded['json'] !== [] || $table === 'queued_sales'
            || ($table === 'loyalty_earn_rules' && ($row['scope_id'] ?? null) !== null)
            || ($embedded['morph'] && ($row[$embedded['morph']['type']] ?? null) && ($row[$embedded['morph']['id']] ?? null));
        $rules = [];
        foreach ($columns as $column) {
            $type = $def['columns'][$column]['type'];
            preg_match('/(?:var)?char\((\d+)\)/i', $type, $length);
            $rules[$column] = [
                'numeric' => (bool) preg_match('/int|decimal|numeric|real|double|float/i', $type),
                'length' => isset($length[1]) ? (int) $length[1] : null,
                'json' => str_starts_with($type, 'json'),
            ];
        }
        $needed = [];
        $actors = [];
        foreach ($def['fks'] as $column => $parent) {
            if ($parent === 'users' && $def['columns'][$column]['nullable'] && ($column === 'actor_id' || str_ends_with($column, '_by'))) {
                $actors[] = $column;
            }
        }
        foreach ($rows as $row) {
            foreach ($actors as $column) {
                if ($row[$column] !== null) {
                    $needed['users'][$row[$column]] = true;
                }
            }
            if ($hasEmbedded($row)) {
                $this->remapExtras($table, $row, function ($parent, $id) use (&$needed) {
                    $needed[$parent][$id] = true;

                    return $id;
                }, $tenant->id, $embedded);
            }
        }
        $found = [];
        foreach ($needed as $parent => $ids) {
            if (! isset($schema->tables[$parent]) && ! isset($schema->references[$parent])) {
                continue;
            }
            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                $query = isset($schema->tables[$parent]) ? $schema->owned($parent, $tenant->id) : DB::table($parent);
                foreach ($query->whereIn('id', $chunk)->pluck('id') as $id) {
                    $found[$parent][$id] = true;
                }
            }
        }
        foreach ($rows as &$row) {
            foreach ($actors as $column) {
                if ($row[$column] !== null && ! isset($found['users'][$row[$column]])) {
                    $row[$column] = null;
                }
            }
            if ($table === 'users') {
                foreach (['two_factor_secret', 'two_factor_recovery_codes'] as $column) {
                    if (($row[$column] ?? null) !== null) {
                        try {
                            $row[$column] = Crypt::decryptString($row[$column]);
                        } catch (DecryptException) {
                            throw new TransferException('Existing MFA data cannot be decrypted. Check this installation’s application key before transferring the database.');
                        }
                    }
                }
            }
            if ($hasFiles) {
                $row = TransferFiles::rewrite($row);
            }
            if ($hasEmbedded($row)) {
                $this->remapExtras($table, $row, fn ($parent, $id) => isset($found[$parent][$id]) ? $id : null, $tenant->id, $embedded);
            }
            foreach ($columns as $column) {
                $value = $row[$column];
                $meta = $def['columns'][$column];
                if ($value === null && ! $meta['nullable']) {
                    throw new TransferException("Required value missing: {$table}.{$column}.");
                }
                if ($value !== null && $rules[$column]['numeric'] && ! is_numeric($value)) {
                    throw new TransferException("Invalid numeric value: {$table}.{$column}.");
                }
                if ($value !== null && $rules[$column]['length'] !== null && mb_strlen((string) $value) > $rules[$column]['length']) {
                    throw new TransferException("Value too long: {$table}.{$column}.");
                }
                if ($value !== null && $rules[$column]['json']) {
                    json_decode((string) $value);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        throw new TransferException("Invalid JSON value: {$table}.{$column}.");
                    }
                }
            }
            if (isset($def['columns']['id'])) {
                $validKey = $integerKey ? ctype_digit((string) $row['id']) && (int) $row['id'] > 0 : Str::isUuid($row['id']);
                if (! $validKey) {
                    throw new TransferException("Invalid primary key in {$table}.");
                }
            }
        }
        unset($row);

        return $rows;
    }

    /** Validate the whole graph before changing any destination rows. Return shared-reference ID maps. */
    private function validate(TransferSchema $schema, array $rows): array
    {
        $ids = [];
        foreach ([...$schema->references, ...$schema->tables] as $table => $def) {
            $columns = $schema->columns($table);
            foreach ($rows[$table] as $row) {
                foreach ($columns as $column) {
                    $value = $row[$column];
                    $type = $def['columns'][$column]['type'];
                    if ($value === null && ! $def['columns'][$column]['nullable']) {
                        throw new TransferException("Required value missing: {$table}.{$column}.");
                    }
                    if ($value !== null && preg_match('/int|decimal|numeric|real|double|float/i', $type) && ! is_numeric($value)) {
                        throw new TransferException("Invalid numeric value: {$table}.{$column}.");
                    }
                    if ($value !== null && preg_match('/(?:var)?char\((\d+)\)/i', $type, $match) && mb_strlen((string) $value) > (int) $match[1]) {
                        throw new TransferException("Value too long: {$table}.{$column}.");
                    }
                    if ($value !== null && str_starts_with($type, 'json')) {
                        json_decode((string) $value);
                        if (json_last_error() !== JSON_ERROR_NONE) {
                            throw new TransferException("Invalid JSON value: {$table}.{$column}.");
                        }
                    }
                }
                TransferFiles::rewrite($row, 1);
                if (isset($def['columns']['id'])) {
                    $id = $row['id'];
                    $validKey = $schema->integerKey($table) ? ctype_digit((string) $id) && (int) $id > 0 : Str::isUuid($id);
                    if (! $validKey || isset($ids[$table][$id])) {
                        throw new TransferException("Invalid or duplicate primary key in {$table}.");
                    }
                    $ids[$table][$id] = true;
                }
                if (isset($def['owner_type']) && $row['notifiable_type'] !== (new $def['owner_type'])->getMorphClass()) {
                    throw new TransferException('Invalid notification ownership type.');
                }
            }
        }
        foreach ([...$schema->references, ...$schema->tables] as $table => $def) {
            foreach ($rows[$table] as $row) {
                foreach ($def['fks'] as $column => $parent) {
                    if ($row[$column] !== null && ! isset($ids[$parent][$row[$column]])) {
                        throw new TransferException("Missing or foreign business reference: {$table}.{$column} -> {$parent}.");
                    }
                }
                $this->remapExtras($table, $row, fn ($parent, $id) => isset($ids[$parent][$id]) ? $id : null, 1);
            }
        }
        $maps = [];
        $sourceIndex = [];
        $destinationIndex = [];
        // Compared on the schema's columns only: a destination that runs newer
        // code may carry extra columns the source rows do not have.
        $signature = function (array $row, string $table) use ($schema): string {
            $row = array_intersect_key($row, array_flip($schema->columns($table)));
            unset($row['id'], $row['tenant_id'], $row['created_at'], $row['updated_at']);
            ksort($row);

            return hash('sha256', json_encode(array_map(fn ($v) => $v === null ? null : (string) $v, $row), JSON_THROW_ON_ERROR));
        };
        foreach ($schema->references as $table => $def) {
            foreach ($rows[$table] as $row) {
                $sourceIndex[$table][$row['id']] = $row;
            }
            foreach (DB::table($table)->get() as $record) {
                $destinationIndex[$table][$signature((array) $record, $table)][] = $record->id;
            }
        }
        $resolving = [];
        $resolve = function (string $table, string|int $id) use (&$resolve, &$maps, $sourceIndex, $destinationIndex, $signature, $schema, &$resolving): int {
            if (isset($maps[$table][$id])) {
                return $maps[$table][$id];
            }
            if (isset($resolving[$table][$id])) {
                throw new TransferException("Cyclic shared reference data in {$table}.");
            }
            $resolving[$table][$id] = true;
            $source = $sourceIndex[$table][$id];
            foreach ($schema->references[$table]['fks'] as $column => $parent) {
                if ($source[$column] !== null) {
                    $source[$column] = $resolve($parent, $source[$column]);
                }
            }
            $matches = $destinationIndex[$table][$signature($source, $table)] ?? [];
            if (count($matches) !== 1) {
                throw new TransferException("Shared reference data differs ({$table}). Synchronize reference catalogs before importing.");
            }
            if (in_array($table, ['grn_statuses', 'return_grn_statuses'], true) && (string) $matches[0] !== (string) $id) {
                throw new TransferException("Fixed application status IDs differ in {$table}.");
            }

            unset($resolving[$table][$id]);

            return $maps[$table][$id] = (int) $matches[0];
        };
        foreach ($schema->references as $table => $def) {
            foreach ($rows[$table] as $row) {
                $resolve($table, $row['id']);
            }
        }

        return $maps;
    }

    private function wipe(TransferSchema $schema, Tenant $tenant, array $before, bool $flushCaches = true): void
    {
        // Block cascades/SET NULL from modifying another business, even if legacy data is corrupt.
        foreach ($schema->tables as $table => $def) {
            foreach ($def['fks'] as $column => $parent) {
                if (! isset($schema->tables[$parent])) {
                    continue;
                }
                $parentIds = array_column($before[$parent], 'id');
                $ownIds = array_column($before[$table], 'id');
                foreach (array_chunk($parentIds, 500) as $chunk) {
                    $query = DB::table($table)->whereIn($column, $chunk);
                    if (isset($def['owner_type'])) {
                        $query->where('notifiable_type', (new $def['owner_type'])->getMorphClass());
                    }
                    if ($def['scoped']) {
                        $query->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', '!=', $tenant->id));
                    } elseif (isset($def['columns']['id'])) {
                        $query->whereNotIn('id', $ownIds);
                    } else {
                        [$anchor, $parentTable] = $def['anchor'];
                        $query->whereNotIn($anchor, array_column($before[$parentTable], 'id'));
                    }
                    if ($query->exists()) {
                        throw new TransferException('Cross-business relationships exist in the destination. Repair these before importing.');
                    }
                }
            }
        }
        // Null optional links first to break cycles without disabling FK enforcement.
        foreach ($schema->tables as $table => $def) {
            $nulls = [];
            foreach ($def['fks'] as $column => $parent) {
                if (isset($schema->tables[$parent]) && $def['columns'][$column]['nullable'] && ($def['anchor'][0] ?? null) !== $column) {
                    $nulls[$column] = null;
                }
            }
            if ($nulls !== []) {
                $schema->owned($table, $tenant->id)->update($nulls);
            }
        }
        foreach (array_reverse($schema->order) as $table) {
            $schema->owned($table, $tenant->id)->delete();
        }
        foreach ($before['users'] ?? [] as $user) {
            // Off when the destination is another server's database: this app's
            // cache is not that server's cache, and the IDs are not this app's users.
            if ($flushCaches) {
                Cache::forget("user:{$user['id']}:permissions");
                Cache::forget("user:{$user['id']}:full_admin");
            }
            DB::table('sessions')->where('user_id', $user['id'])->delete();
        }
    }

    private function insert(TransferSchema $schema, array $rows, array $maps, Tenant $tenant): void
    {
        $pending = [];
        $uuidMap = [];
        $collisions = [];
        foreach ($schema->tables as $table => $def) {
            if (isset($def['columns']['uuid'])) {
                foreach (array_chunk(array_column($rows[$table], 'uuid'), 500) as $chunk) {
                    foreach (DB::table($table)->whereIn('uuid', $chunk)->pluck('uuid') as $uuid) {
                        $collisions[$uuid] = true;
                    }
                }
            }
        }
        foreach ($schema->order as $table) {
            $def = $schema->tables[$table];
            // Retry self references in parent-first order; fail closed on non-null cycles.
            $remaining = $rows[$table];
            while ($remaining !== []) {
                $progress = false;
                foreach ($remaining as $key => $original) {
                    $row = $original;
                    $row = TransferFiles::rewrite($row, $tenant->id);
                    $deferred = [];
                    foreach ($def['fks'] as $column => $parent) {
                        if ($row[$column] === null) {
                            continue;
                        }
                        if (isset($maps[$parent][$row[$column]])) {
                            $row[$column] = $maps[$parent][$row[$column]];
                        } elseif ($def['columns'][$column]['nullable']) {
                            $deferred[$column] = [$parent, $row[$column]];
                            $row[$column] = null;
                        } else {
                            continue 2;
                        }
                    }
                    unset($row['id']);
                    if ($def['scoped']) {
                        $row['tenant_id'] = $tenant->id;
                    }
                    if (isset($row['uuid'])) {
                        $row['uuid'] = $uuidMap[$row['uuid']] ??= isset($collisions[$row['uuid']]) ? (string) Str::ulid() : $row['uuid'];
                    }
                    // Physical device credentials must never operate in two workspaces.
                    if ($table === 'device_tokens') {
                        $row['token_hash'] = hash('sha256', Str::random(64));
                    }
                    if ($table === 'passkeys' && DB::table('passkeys')->where('credential_id', $row['credential_id'])->exists()) {
                        $row['credential_id'] = 'imported-'.Str::uuid();
                    }
                    if ($table === 'users') {
                        $row['remember_token'] = null;
                        foreach (['two_factor_secret', 'two_factor_recovery_codes'] as $column) {
                            if (($row[$column] ?? null) !== null) {
                                $row[$column] = Crypt::encryptString($row[$column]);
                            }
                        }
                    }
                    if (isset($def['columns']['id'])) {
                        if ($schema->integerKey($table)) {
                            $id = DB::table($table)->insertGetId($row);
                        } else {
                            $row['id'] = $id = (string) Str::uuid();
                            DB::table($table)->insert($row);
                        }
                        $maps[$table][$original['id']] = $id;
                        $pending[] = [$table, $id, $original, $deferred];
                    } else {
                        if ($deferred !== []) {
                            throw new TransferException("Unsupported deferred pivot reference in {$table}.");
                        }
                        DB::table($table)->insert($row);
                    }
                    unset($remaining[$key]);
                    $progress = true;
                }
                if (! $progress) {
                    throw new TransferException("Unresolvable required relationship cycle in {$table}.");
                }
            }
        }
        foreach ($pending as [$table, $id, $original, $deferred]) {
            $changes = [];
            foreach ($deferred as $column => [$parent, $oldId]) {
                $changes[$column] = $maps[$parent][$oldId] ?? throw new TransferException("Unresolved relationship in {$table}.");
            }
            $extra = $this->remapExtras($table, $original, fn ($parent, $oldId) => $maps[$parent][$oldId] ?? null, $tenant->id);
            if ($changes + $extra !== []) {
                DB::table($table)->where('id', $id)->update($changes + $extra);
            }
        }
        foreach ($schema->tables as $table => $def) {
            if ($schema->owned($table, $tenant->id)->count() !== count($rows[$table])) {
                throw new TransferException("Row count verification failed for {$table}.");
            }
        }
    }

    private function embeddedRules(string $table): array
    {
        return [
            'json' => config("tenant-database.json_ids.{$table}", []),
            'morph' => config("tenant-database.polymorphic.{$table}"),
            'loose_edges' => config('tenancy-purge.loose_edges', []),
        ];
    }

    private function remapExtras(string $table, array $row, callable $map, int $tenantId, ?array $rules = null): array
    {
        $rules ??= $this->embeddedRules($table);
        $changes = [];
        $requiredMap = function ($parent, $id) use ($map, $table) {
            if (! is_int($id) && ! is_string($id)) {
                throw new TransferException("Invalid embedded relationship in {$table}.");
            }

            return $map($parent, $id) ?? throw new TransferException("Missing embedded reference in {$table} to {$parent}.");
        };
        foreach ($rules['json'] as $column => $parent) {
            if (($row[$column] ?? null) !== null) {
                try {
                    $values = json_decode($row[$column], true, 64, JSON_THROW_ON_ERROR);
                    if (! is_array($values)) {
                        throw new TransferException("Invalid JSON relationship in {$table}.{$column}.");
                    }
                    $changes[$column] = json_encode(array_map(fn ($id) => $requiredMap($parent, $id), $values), JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new TransferException("Invalid JSON relationship in {$table}.{$column}.");
                }
            }
        }
        if ($table === 'queued_sales') {
            $idKeys = [
                'product_id' => 'products', 'bundle_id' => 'product_bundles', 'product_bundle_id' => 'product_bundles',
                'unit_id' => 'unit_of_measures', 'batch_id' => 'stock_batches', 'stock_batch_id' => 'stock_batches',
                'main_category_id' => 'main_categories', 'sub_category_id' => 'sub_categories',
                'customer_id' => 'customers', 'payment_method_id' => 'payment_methods', 'adjustment_id' => 'stock_adjustments',
                'invoice_id' => 'invoices', 'branch_id' => 'warehouses', 'till_id' => 'tills', 'pos_session_id' => 'pos_sessions',
            ];
            $arrays = ['serial_ids' => 'product_serials', 'credit_note_ids' => 'credit_notes', 'lot_by_line' => 'stock_batches'];
            $walk = function (array $value) use (&$walk, $idKeys, $arrays, $requiredMap): array {
                foreach ($value as $key => &$item) {
                    if (isset($idKeys[$key]) && $item !== null && $item !== '') {
                        $item = $requiredMap($idKeys[$key], $item);
                    } elseif (isset($arrays[$key]) && is_array($item)) {
                        $item = array_map(fn ($id) => $requiredMap($arrays[$key], $id), $item);
                    } elseif ($key === 'serials_by_line' && is_array($item)) {
                        $item = array_map(fn ($ids) => array_map(fn ($id) => $requiredMap('product_serials', $id), $ids), $item);
                    } elseif (is_array($item)) {
                        $item = $walk($item);
                    }
                }
                unset($item);

                return $value;
            };
            foreach (['payload', 'snapshot', 'resolution'] as $column) {
                if (($row[$column] ?? null) !== null) {
                    try {
                        $value = json_decode($row[$column], true, 128, JSON_THROW_ON_ERROR);
                        if (! is_array($value)) {
                            throw new TransferException("Invalid queued sale {$column}.");
                        }
                        $changes[$column] = json_encode($walk($value), JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        throw new TransferException("Invalid queued sale {$column} JSON.");
                    }
                }
            }
        }
        if ($table === 'loyalty_earn_rules' && ($row['scope_id'] ?? null) !== null) {
            $parent = match ($row['scope_type']) {
                'product' => 'products', 'sub_category' => 'sub_categories', 'main_category' => 'main_categories',
                default => throw new TransferException('Invalid loyalty rule scope.'),
            };
            $changes['scope_id'] = $requiredMap($parent, $row['scope_id']);

            return $changes;
        }
        $morph = $rules['morph'];
        if ($morph && ($row[$morph['type']] ?? null) && ($row[$morph['id']] ?? null)) {
            $class = Relation::getMorphedModel($row[$morph['type']]) ?? $row[$morph['type']];
            if ($class === Tenant::class) {
                $changes[$morph['id']] = $tenantId;
            } elseif (is_subclass_of($class, Model::class) && str_starts_with($class, 'App\\Models\\')) {
                // Audit/ledger subjects may already have been purged. Never retain an old
                // numeric ID that could resolve to another business after a transfer.
                $changes[$morph['id']] = $map((new $class)->getTable(), $row[$morph['id']]);
            } else {
                // Historical text references (e.g. "invoice") remain historical text.
                foreach ($rules['loose_edges'] as $edge) {
                    if ($edge['child'] === $table && isset($edge['targets'][$row[$morph['type']]])) {
                        $changes[$morph['id']] = $map($edge['targets'][$row[$morph['type']]], $row[$morph['id']]);
                    }
                }
                if (! array_key_exists($morph['id'], $changes)) {
                    $changes[$morph['id']] = null;
                }
            }
        }

        return $changes;
    }

    private function safeReason(Throwable $e): string
    {
        return $e instanceof TransferException ? $e->getMessage() : 'Check the server log for details.';
    }
}
