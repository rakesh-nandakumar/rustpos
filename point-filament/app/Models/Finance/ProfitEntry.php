<?php

namespace App\Models\Finance;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Lookups\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

abstract class ProfitEntry extends Model
{
    use BelongsToTenant, BranchScoped, SoftDeletes;

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', static::DATE_COLUMN => 'date:Y-m-d'];
    }

    public function setAttribute($key, $value)
    {
        // Store calendar dates consistently on MySQL and SQLite. Timestamp
        // serialization would exclude entries on a range's final day.
        if (in_array($key, [static::DATE_COLUMN, 'occurrence_date', 'next_occurrence_date'], true)) {
            $this->attributes[$key] = $value === null ? null : Carbon::parse($value)->toDateString();

            return $this;
        }

        return parent::setAttribute($key, $value);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    abstract public function category(): BelongsTo;
}
