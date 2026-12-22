<?php

namespace App\Models\Customers;

use App\Models\Concerns\BelongsToTenant;
use App\Support\ColumnWidth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerContact extends Model
{
    use BelongsToTenant;

    /** What the widening migration makes these columns hold. */
    public const PHONE_MAX = 40;

    public const NAME_MAX = 200;

    protected $fillable = ['customer_id', 'name', 'phone'];

    /**
     * What the phone column will take right now — not what it is meant to
     * take. See ColumnWidth: a form must never offer more than the database
     * accepts, or it crashes instead of saying no.
     */
    public static function phoneMaxLength(): int
    {
        return ColumnWidth::of('customer_contacts', 'phone', self::PHONE_MAX);
    }

    public static function nameMaxLength(): int
    {
        return ColumnWidth::of('customer_contacts', 'name', self::NAME_MAX);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
