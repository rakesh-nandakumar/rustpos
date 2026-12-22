<?php

namespace App\Models\Concerns;

use App\Models\User;
use App\Services\CurrentContext;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Auto-stamps created_by / updated_by / deleted_by on lifecycle events.
 *
 * Composes with SoftDeletes — the deleted_by stamp is written on soft delete
 * only. Hard deletes (force-delete) are not stamped because the row is gone.
 *
 * Designed to compose with a future `BelongsToTenant` trait without conflict.
 * Keep this trait minimal; structured audit-log writes happen in services,
 * not here, so we don't double-log on every save.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        // created_by/updated_by/deleted_by are tenant-user FKs (→ users). Resolve
        // from the web guard specifically: the default guard is `central` in the
        // landlord panel, whose ids must never be written here.
        static::creating(function ($model): void {
            if ($id = $model->auditActorId()) {
                $model->created_by ??= $id;
                $model->updated_by ??= $id;
            }
        });

        static::updating(function ($model): void {
            if ($id = $model->auditActorId()) {
                $model->updated_by = $id;
            }
        });

        static::deleting(function ($model): void {
            $id = $model->auditActorId();
            if (! $id) {
                return;
            }

            $usesSoftDeletes = method_exists($model, 'isForceDeleting');
            if ($usesSoftDeletes && ! $model->isForceDeleting()) {
                // Save the actor on the row before the soft-delete completes
                $model->deleted_by = $id;
                $model->saveQuietly();
            }
        });
    }

    private function auditActorId(): ?int
    {
        $actor = Auth::guard('web')->user();
        // Auditable may run before BelongsToTenant fills tenant_id on creation.
        $tenantId = $this->tenant_id ?? app(CurrentContext::class)->tenantId();

        return $actor && $tenantId && (int) $actor->tenant_id === (int) $tenantId ? $actor->id : null;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }
}
