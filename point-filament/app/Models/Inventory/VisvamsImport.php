<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A durable ledger reference, including across business backups and test clones. */
final class VisvamsImport extends Model
{
    use BelongsToTenant;

    protected $table = 'visvams_imports';

    protected function casts(): array
    {
        return ['source_fingerprints' => 'array', 'source_reports' => 'array',
            'counts' => 'array', 'completed_at' => 'datetime'];
    }
}
