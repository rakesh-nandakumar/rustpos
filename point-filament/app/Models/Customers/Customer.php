<?php

namespace App\Models\Customers;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Geo\City;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\People\SalesRep;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\Invoice;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Support\ColumnWidth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Customer extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    /**
     * What the widening migration makes the phone column hold — two local
     * numbers with a separator between them, which is how a shop writes down
     * a customer who gave them two.
     */
    public const PHONE_MAX = 40;

    protected $fillable = [
        'uuid', 'business_name', 'phone', 'nic', 'email',
        'street_line1', 'street_line2', 'city_id', 'legacy_city',
        'assigned_rep_id', 'assigned_user_id', 'is_active',
        'allow_credit', 'credit_limit',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'allow_credit' => 'boolean',
            'credit_limit' => 'decimal:2',
        ];
    }

    /**
     * What the phone column will take right now — not what it is meant to.
     *
     * Every form that writes a phone number asks this rather than carrying a
     * number of its own: a form offering more than the column holds does not
     * fail politely, it dies at the database in front of whoever was typing
     * (SQLSTATE[22001]). See App\Support\ColumnWidth for why the answer is
     * read from the schema rather than written down twice.
     */
    public static function phoneMaxLength(): int
    {
        return ColumnWidth::of('customers', 'phone', self::PHONE_MAX);
    }

    protected static function booted(): void
    {
        static::creating(function (self $c): void {
            if (! $c->uuid) {
                $c->uuid = (string) Str::ulid();
            }
        });
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(CustomerContact::class);
    }

    public function deliveryAddresses(): HasMany
    {
        return $this->hasMany(DeliveryAddress::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function rep(): BelongsTo
    {
        return $this->belongsTo(SalesRep::class, 'assigned_rep_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function creditBalance(): HasOne
    {
        return $this->hasOne(CustomerCreditBalance::class);
    }

    public function creditLedger(): HasMany
    {
        return $this->hasMany(CustomerCreditLedger::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(ReturnDoc::class);
    }

    public function loyaltyBalance(): HasOne
    {
        return $this->hasOne(CustomerLoyaltyBalance::class);
    }
}
