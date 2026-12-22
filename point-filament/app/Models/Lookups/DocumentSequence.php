<?php

namespace App\Models\Lookups;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class DocumentSequence extends Model
{
    use BelongsToTenant;

    protected $fillable = ['sequence_key', 'next_value'];

    protected function casts(): array
    {
        return [
            'next_value' => 'integer',
        ];
    }
}
