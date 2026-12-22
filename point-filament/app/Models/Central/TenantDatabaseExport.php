<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;

class TenantDatabaseExport extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['cancel_requested' => 'boolean', 'started_at' => 'datetime', 'heartbeat_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['completed', 'cancelled', 'failed'], true);
    }
}
