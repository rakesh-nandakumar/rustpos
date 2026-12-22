<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use Illuminate\Database\Eloquent\Model;

class CancelledCart extends Model
{
    use BelongsToTenant, BranchScoped;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'pos_session_id',
        'till_id',
        'user_id',
        'cart_items',
        'total_amount',
        'item_count',
    ];

    protected function casts(): array
    {
        return [
            'cart_items' => 'array',
            'total_amount' => 'decimal:2',
            'item_count' => 'integer',
        ];
    }
}
