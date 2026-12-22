<?php

namespace App\Models\Lookups;

use App\Models\Catalog\Product;
use App\Models\Catalog\ProductUnit;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class UnitOfMeasure extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    public const EACH = 'EACH';

    public const BOX = 'BOX';

    public const PAIR = 'PAIR';

    public const SET = 'SET';

    public const KG = 'KG';

    public const LTR = 'LTR';

    public const ML = 'ML';

    public const MTR = 'MTR';

    /**
     * The product tracking toggles this unit prefills. Prefill only -- see
     * {@see trackingDefaults()}.
     *
     * @var array<int, string>
     */
    public const TRACKING_FLAGS = [
        'is_batch_tracked',
        'is_serial_tracked',
        'is_expiry_tracked',
    ];

    protected $fillable = [
        'uuid', 'code', 'name', 'is_fractional', 'sort_order', 'is_active',
        'default_is_batch_tracked', 'default_is_serial_tracked', 'default_is_expiry_tracked',
    ];

    protected function casts(): array
    {
        return [
            'is_fractional' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'default_is_batch_tracked' => 'boolean',
            'default_is_serial_tracked' => 'boolean',
            'default_is_expiry_tracked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $unit): void {
            if (! $unit->uuid) {
                $unit->uuid = (string) Str::ulid();
            }
        });

        // Expiry tracking is meaningless without batch tracking -- the product
        // form hides the toggle when batch is off, and GrnService only demands
        // an expiry date when both are set. Keep the template from describing
        // a combination a product could never actually be saved in. Serial
        // tracking follows the same rule: a serial is a fact about one item
        // inside a lot, so a template cannot default it on without also
        // defaulting batch tracking on.
        static::saving(function (self $unit): void {
            if (! $unit->default_is_batch_tracked) {
                $unit->default_is_expiry_tracked = false;
                $unit->default_is_serial_tracked = false;
            }
        });
    }

    /**
     * The tracking toggles a product measured in this unit starts with.
     *
     * A TEMPLATE, nothing more. No stock, pricing, GRN or POS code reads it --
     * they all read the product's own columns. This exists so the operator
     * does not set the same three toggles by hand on every product, and it is
     * freely overridden on the product form; whatever is saved on the product
     * wins, even where it contradicts the unit.
     *
     * @return array<string, bool>
     */
    public function trackingDefaults(): array
    {
        $batch = (bool) $this->default_is_batch_tracked;

        return [
            'is_batch_tracked' => $batch,
            // Serial tracking is a fact about one item inside a lot, so it
            // can never be true without batch tracking — same rule expiry
            // tracking follows below.
            'is_serial_tracked' => $batch && $this->default_is_serial_tracked,
            'is_expiry_tracked' => $batch && $this->default_is_expiry_tracked,
        ];
    }

    /**
     * Same, by id, for form prefill. Null when the unit is unknown, so the
     * caller can leave the current values alone.
     *
     * @return array<string, bool>|null
     */
    public static function trackingDefaultsFor(int|string|null $id): ?array
    {
        if (blank($id)) {
            return null;
        }

        return static::query()->find($id)?->trackingDefaults();
    }

    /**
     * The active units in the shape the POS and Sales Order terminals render
     * in their unlisted-item builder. An unlisted line has no product to
     * inherit a base unit from, so the operator picks one here; `is_fractional`
     * travels with it so the panel can decide whether a quantity of 2.5 is
     * meaningful (2.5 kg) or nonsense (2.5 boxes).
     *
     * @return array<int, array{id: int, code: string, name: string, is_fractional: bool}>
     */
    public static function terminalOptions(): array
    {
        return static::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_fractional'])
            ->map(fn (self $unit): array => [
                'id' => (int) $unit->id,
                'code' => (string) $unit->code,
                'name' => (string) $unit->name,
                'is_fractional' => (bool) $unit->is_fractional,
            ])
            ->values()
            ->all();
    }

    /** Products whose base unit this is. */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'base_unit_id');
    }

    /** Alternate selling units (a box of 12) measured in this unit. */
    public function productUnits(): HasMany
    {
        return $this->hasMany(ProductUnit::class, 'unit_id');
    }

    public static function findByCode(string $code): ?self
    {
        return static::query()->where('code', $code)->first();
    }

    public static function idOf(string $code): ?int
    {
        return static::findByCode($code)?->id;
    }
}
