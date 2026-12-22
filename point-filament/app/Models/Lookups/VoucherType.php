<?php

namespace App\Models\Lookups;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\NullableBranchScope;
use App\Models\Vouchers\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A kind of voucher the business issues (Promotions & Loyalty → Voucher Types).
 *
 * `is_balance_based` drives behaviour: balance-based types (gift, refund,
 * compensation) carry a spendable wallet; rate-based types (discount,
 * promotional) are a percentage or fixed amount off. The other columns are
 * the defaults a new voucher of this type starts from — the voucher keeps its
 * own copy, so editing a type never changes vouchers already issued.
 */
class VoucherType extends Model
{
    use BelongsToTenant;

    public const MODULE = 'isms_voucher_types';

    public const GIFT = 'gift';

    public const DISCOUNT = 'discount';

    public const PROMOTIONAL = 'promotional';

    public const REFUND = 'refund';

    public const COMPENSATION = 'compensation';

    /** Government school vouchers: a balance the holder may also cash out, less commission. */
    public const SCHOOL = 'school';

    protected $fillable = [
        'code', 'name', 'description', 'is_balance_based', 'discount_type_id', 'default_value',
        'minimum_purchase', 'maximum_discount', 'usage_limit', 'validity_days',
        'is_partial_redemption', 'is_stackable', 'is_active', 'sort_order',
        'is_encashable', 'encashment_commission_type', 'encashment_commission_value',
    ];

    protected function casts(): array
    {
        return [
            'is_balance_based' => 'boolean',
            'default_value' => 'decimal:2',
            'minimum_purchase' => 'decimal:2',
            'maximum_discount' => 'decimal:2',
            'usage_limit' => 'integer',
            'validity_days' => 'integer',
            'is_partial_redemption' => 'boolean',
            'is_stackable' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'is_encashable' => 'boolean',
            'encashment_commission_value' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $type): void {
            if (blank($type->code)) {
                $type->code = static::uniqueCodeFor((string) $type->name);
            }
        });
    }

    public function discountType(): BelongsTo
    {
        return $this->belongsTo(DiscountType::class, 'discount_type_id');
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'voucher_type_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Vouchers (voided or deleted ones included) still point at it. */
    public function isInUse(): bool
    {
        return Voucher::withoutGlobalScope(NullableBranchScope::class)->withTrashed()->where('voucher_type_id', $this->id)->exists();
    }

    /**
     * A gift voucher: printed in bulk with no value, sold at the till for the
     * amount the customer pays (that sale is its invoice), and spent once.
     */
    public function isGift(): bool
    {
        return $this->code === self::GIFT;
    }

    public function isPercentage(): bool
    {
        return ! $this->is_balance_based && $this->discountType?->code === DiscountType::PERCENTAGE;
    }

    /** The voucher fields this type fills in, as a voucher form or the till expects them. */
    public function defaults(): array
    {
        return [
            'discount_type_id' => $this->is_balance_based ? null : $this->discount_type_id,
            'discount_value' => $this->is_balance_based ? 0 : (float) $this->default_value,
            'initial_balance' => $this->is_balance_based ? (float) $this->default_value : null,
            'minimum_purchase' => (float) $this->minimum_purchase,
            'maximum_discount' => $this->maximum_discount !== null ? (float) $this->maximum_discount : null,
            'usage_limit' => $this->usage_limit,
            'valid_until' => $this->validity_days ? now()->addDays($this->validity_days)->toDateString() : null,
            'is_partial_redemption' => $this->is_partial_redemption,
            'is_stackable' => $this->is_stackable,
        ];
    }

    /** Active types whose vouchers can be cashed out at the till. */
    public function scopeEncashable(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_balance_based', true)->where('is_encashable', true);
    }

    /** Whether a voucher of this type may be cashed out (only a balance can be). */
    public function canEncash(): bool
    {
        return $this->is_balance_based && $this->is_encashable;
    }

    /**
     * The commission the business keeps when it cashes out a voucher of this
     * type worth $faceValue: a percentage of it, or a fixed amount, never
     * more than the voucher is worth.
     */
    public function encashmentCommission(float $faceValue): float
    {
        $rate = (float) $this->encashment_commission_value;

        if ($rate <= 0 || $faceValue <= 0) {
            return 0.0;
        }

        $commission = $this->encashment_commission_type === DiscountType::PERCENTAGE
            ? $faceValue * min($rate, 100) / 100
            : $rate;

        return round(min($commission, $faceValue), 2);
    }

    /** "10% commission", "Rs. 100.00 commission" or "No commission". */
    public function describeCommission(?string $currencySymbol = null): string
    {
        $rate = (float) $this->encashment_commission_value;

        if ($rate <= 0) {
            return 'No commission';
        }

        return $this->encashment_commission_type === DiscountType::PERCENTAGE
            ? rtrim(rtrim(number_format($rate, 2), '0'), '.').'% commission'
            : trim(($currencySymbol ?? '').' '.number_format($rate, 2)).' commission';
    }

    /**
     * The starter "School Voucher" type: a value issued by the government
     * that a customer spends, or cashes out at the till for the value less
     * the business's commission (none until the business sets one).
     *
     * @return array<string, mixed>
     */
    public static function schoolVoucherDefaults(): array
    {
        return [
            'name' => 'School Voucher',
            'description' => 'Issued by the government. Enter the code printed on the voucher. It can be spent, or cashed out at the till less a commission.',
            'is_balance_based' => true,
            'usage_limit' => 1,
            'is_partial_redemption' => false,
            'is_stackable' => true,
            'is_encashable' => true,
            'encashment_commission_type' => DiscountType::PERCENTAGE,
            'encashment_commission_value' => 0,
            'sort_order' => 60,
        ];
    }

    public static function uniqueCodeFor(string $name): string
    {
        $base = Str::of($name)->slug('_')->limit(16, '')->value() ?: 'type';
        $code = $base;

        for ($i = 2; static::query()->where('code', $code)->exists(); $i++) {
            $code = $base.'_'.$i;
        }

        return $code;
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
