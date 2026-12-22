<?php

namespace App\Models\Promotions;

use App\Models\Catalog\Product;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Lookups\DiscountType;
use App\Support\Deals\DealCoverage;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * An item-level promotional engine: while a deal is active, every sale of
 * its target products gets an automatic per-line discount (percentage or
 * fixed amount), independent of any cashier-applied discount.
 *
 * This is a new feature of the Filament app (the source Inertia app has no
 * deal engine) — see docs/migration-plan.md Decisions Log entry for the
 * design decisions and the authoritative evaluation point in
 * InvoiceService::create().
 */
class Deal extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    public const STATUS_RUNNING = 'Running';

    public const STATUS_SCHEDULED = 'Scheduled';

    public const STATUS_ENDED = 'Ended';

    public const STATUS_PAUSED = 'Paused';

    protected $fillable = [
        'uuid', 'name', 'description', 'is_active',
        'starts_at', 'ends_at', 'discount_type_id', 'discount_value', 'applies_to_all',
        'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'discount_value' => 'decimal:2',
            'applies_to_all' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $deal): void {
            if (! $deal->uuid) {
                $deal->uuid = (string) Str::ulid();
            }
        });

        // An end date is the deal's last day, all of it. A date alone arrives
        // as the midnight that day begins with.
        static::saving(function (self $deal): void {
            if ($deal->ends_at?->format('H:i:s') === '00:00:00') {
                $deal->ends_at = $deal->ends_at->copy()->endOfDay();
            }
        });
    }

    public function discountType(): BelongsTo
    {
        return $this->belongsTo(DiscountType::class, 'discount_type_id');
    }

    /** The groups of products it covers: a supplier's, a category's. */
    public function groups(): HasMany
    {
        return $this->hasMany(DealGroup::class);
    }

    /** Products picked one by one. */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'deal_products')->withPivotValue('is_exempt', false)->withTimestamps();
    }

    /** Products left out of the deal, though they are in what it covers. */
    public function exemptProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'deal_products')->withPivotValue('is_exempt', true)->withTimestamps();
    }

    public function coverage(): DealCoverage
    {
        return DealCoverage::of($this);
    }

    /**
     * The single gate every consumer uses — the POS product payload, the
     * checkout estimate and the authoritative InvoiceService repricing all
     * ask "is this deal live right now?" through this one method:
     * switched on AND inside its validity window (inclusive on both ends).
     */
    public function isCurrentlyActive(): bool
    {
        if (! $this->is_active) {
            return false;
        }
        $now = now();
        if ($this->starts_at && $now->lt($this->starts_at)) {
            return false;
        }

        return ! ($this->ends_at && $now->gt($this->ends_at));
    }

    public function scheduleStatus(): string
    {
        return match (true) {
            ! $this->is_active => self::STATUS_PAUSED,
            $this->ends_at !== null && now()->gt($this->ends_at) => self::STATUS_ENDED,
            $this->starts_at !== null && now()->lt($this->starts_at) => self::STATUS_SCHEDULED,
            default => self::STATUS_RUNNING,
        };
    }

    /** "10% off", "Rs. 20.00 off each" */
    public function discountLabel(string $currency): string
    {
        return $this->discountType?->code === DiscountType::PERCENTAGE
            ? rtrim(rtrim(number_format((float) $this->discount_value, 2), '0'), '.').'% off'
            : $currency.' '.number_format((float) $this->discount_value, 2).' off each';
    }

    /** When this deal runs. Without a start date it started when it was created. */
    public function scheduleText(): string
    {
        return self::describeSchedule($this->starts_at ?? $this->created_at, $this->ends_at);
    }

    /** When a deal with these dates runs, in words. Either date may be left out. */
    public static function describeSchedule(?CarbonInterface $startsAt, ?CarbonInterface $endsAt): string
    {
        $from = match (true) {
            $startsAt === null || $startsAt->isToday() => 'Starts today',
            $startsAt->isPast() => 'Started on '.$startsAt->format('j M Y'),
            default => 'Starts on '.$startsAt->format('j M Y'),
        };

        if ($endsAt === null) {
            return $from.' and has no end date: it runs until it is turned off.';
        }

        $lastDay = $endsAt->isToday() ? 'today' : $endsAt->format('j M Y');

        return $endsAt->copy()->endOfDay()->isPast()
            ? $from.' and ended after '.$lastDay.'.'
            : $from.' and runs until the end of '.$lastDay.'.';
    }
}
