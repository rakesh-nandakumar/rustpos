<?php

namespace App\Services\Tenancy\DatabaseTransfer;

use App\Jobs\ExportTenantDatabase;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDatabaseBackup;
use App\Models\Central\TenantDatabaseExport;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class TenantDatabaseExportService
{
    public function start(Tenant $tenant, CentralAdmin $admin): TenantDatabaseExport
    {
        $lock = Cache::lock("tenant-export-request:{$tenant->id}", 10);
        if (! $lock->get()) {
            throw new TransferException('An export is already being requested. Try again in a moment.');
        }
        try {
            $existing = TenantDatabaseExport::query()->useWritePdo()->where('tenant_id', $tenant->id)->whereIn('status', ['queued', 'running', 'cancelling'])->first();
            if ($existing) {
                return $existing;
            }
            $operation = TenantDatabaseExport::create([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'central_admin_id' => $admin->id,
            ]);
            try {
                ExportTenantDatabase::dispatch($operation->id)
                    ->onConnection(config('tenant-database.queue_connection'))
                    ->onQueue(config('tenant-database.queue'));
            } catch (Throwable $e) {
                $operation->update(['status' => 'failed', 'error' => 'The export could not be queued. Check the export queue configuration.', 'finished_at' => now()]);
                report($e);
                throw new TransferException('The export could not be queued. Check the export queue configuration.', previous: $e);
            }

            return $operation->refresh();
        } finally {
            $lock->release();
        }
    }

    public function cancel(TenantDatabaseExport $operation): void
    {
        DB::transaction(function () use ($operation): void {
            $current = TenantDatabaseExport::whereKey($operation->id)->lockForUpdate()->firstOrFail();
            if ($current->isFinished()) {
                return;
            }
            $queued = $current->status === 'queued';
            $current->update([
                'cancel_requested' => true,
                'status' => $queued ? 'cancelled' : 'cancelling',
                'stage' => $queued ? 'Export cancelled' : 'Stopping export and removing partial files',
                'finished_at' => $queued ? now() : null,
            ]);
        });
    }

    public function run(string $id): void
    {
        $progress = $this->progressConnection();
        $operations = fn () => $progress->table('tenant_database_exports')->useWritePdo()->where('id', $id);
        if (! $operations()->where('status', 'queued')->where('cancel_requested', false)->update([
            'status' => 'running', 'stage' => 'Preparing export', 'started_at' => now(), 'heartbeat_at' => now(), 'updated_at' => now(),
        ])) {
            return; // Cancelled, completed, or already claimed by another worker.
        }
        try {
            $operation = $operations()->first();
            $tenant = Tenant::query()->useWritePdo()->findOrFail($operation->tenant_id);
            $admin = CentralAdmin::query()->useWritePdo()->where('is_active', true)->findOrFail($operation->central_admin_id);
            $backup = app(TenantDatabaseService::class)->export($tenant, $admin, function (array $state) use ($operations): void {
                if ($operations()->value('cancel_requested')) {
                    throw new ExportCancelled;
                }
                $operations()->where('status', 'running')->update($state + ['heartbeat_at' => now(), 'updated_at' => now()]);
            }, $id);
            // Serialize the final cancel/complete race. A cancelled operation publishes no file.
            $progress->transaction(function () use ($operations, $backup): void {
                $current = $operations()->lockForUpdate()->first();
                if ($current->cancel_requested) {
                    Storage::disk(config('tenant-database.disk'))->delete($backup->path);
                    $backup->delete();
                    $operations()->update(['status' => 'cancelled', 'stage' => 'Export cancelled', 'finished_at' => now(), 'updated_at' => now()]);
                } else {
                    $operations()->update([
                        'status' => 'completed', 'stage' => 'Backup ready to download', 'backup_id' => $backup->id,
                        'finished_at' => now(), 'heartbeat_at' => now(), 'updated_at' => now(),
                    ]);
                }
            });
        } catch (ExportCancelled) {
            $operations()->update(['status' => 'cancelled', 'stage' => 'Export cancelled', 'finished_at' => now(), 'updated_at' => now()]);
        } catch (Throwable $e) {
            report($e);
            $operations()->update([
                'status' => 'failed', 'stage' => 'Export failed', 'finished_at' => now(), 'updated_at' => now(),
                'error' => $e instanceof TransferException ? $e->getMessage() : 'The export failed. Check the server log for details, then retry.',
            ]);
        }
    }

    public function failed(string $id): void
    {
        $connection = $this->progressConnection();
        $tenantId = $connection->table('tenant_database_exports')->useWritePdo()->where('id', $id)->value('tenant_id');
        $updated = $connection->table('tenant_database_exports')->where('id', $id)
            ->whereIn('status', ['queued', 'running', 'cancelling'])->update([
                'status' => 'failed', 'stage' => 'Export worker stopped', 'finished_at' => now(), 'updated_at' => now(),
                'error' => 'The export worker stopped or reached its time limit. Retry the export; no incomplete file is available for download.',
            ]);
        if ($updated) {
            try {
                Storage::disk(config('tenant-database.disk'))->delete(["business-databases/{$id}.sql", "business-databases/.{$id}.partial"]);
                TenantDatabaseBackup::where('uuid', $id)->delete();
            } finally {
                Cache::restoreLock("tenant-data-operation:{$tenantId}", $id)->release();
            }
        }
    }

    /** Progress/cancellation must commit outside the long-running source snapshot. */
    private function progressConnection(): Connection
    {
        $default = DB::connection();
        if (($default->getDriverName() === 'sqlite' && $default->getDatabaseName() === ':memory:') || (app()->runningUnitTests() && $default->transactionLevel() > 0)) {
            return $default; // Test fixtures live in an uncommitted outer transaction.
        }
        $name = 'tenant-database-progress';
        if (config("database.connections.{$name}") !== $default->getConfig()) {
            config(["database.connections.{$name}" => $default->getConfig()]);
            DB::purge($name);
        }

        return DB::connection($name);
    }
}
