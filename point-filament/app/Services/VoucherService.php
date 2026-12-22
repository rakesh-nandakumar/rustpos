<?php

namespace App\Services;

use App\Models\Lookups\DiscountType;
use App\Models\Lookups\Status;
use App\Models\Lookups\VoucherType;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Scopes\NullableBranchScope;
use App\Models\Vouchers\Voucher;
use App\Models\Vouchers\VoucherEncashment;
use App\Models\Vouchers\VoucherRedemption;
use App\Support\TillCash;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * All voucher validation, discount calculation, and redemption bookkeeping
 * goes through this service. Never inline voucher logic in a controller.
 */
class VoucherService
{
    /**
     * Resolve a voucher code and validate it's usable right now. Throws with
     * a specific, operator-facing message for each rejection reason.
     */
    public function validate(string $code, ?int $customerId, ?int $branchId, float $cartTotal): Voucher
    {
        if (! app(PosSettings::class)->vouchersEnabled()) {
            throw new RuntimeException('Vouchers are disabled for this workspace.');
        }

        $voucher = Voucher::with('type', 'status')->where('code', $code)->first();

        if (! $voucher) {
            throw new RuntimeException("Voucher code '{$code}' was not found.");
        }
        if (! $voucher->isActive()) {
            // A manually deactivated voucher must not read as "Active" just
            // because its lifecycle status is the active one.
            if (! $voucher->is_active) {
                throw new RuntimeException("Voucher '{$code}' is inactive.");
            }

            throw new RuntimeException(match ($voucher->status?->code) {
                Status::VOUCHER_NOT_ISSUED => "Gift voucher '{$code}' has not been issued yet. Sell it at the till first.",
                Status::VOUCHER_REDEEMED => "Gift voucher '{$code}' has already been redeemed and cannot be used again.",
                default => "Voucher '{$code}' is {$voucher->status?->name}.",
            });
        }
        if ($voucher->valid_from && now()->lt($voucher->valid_from)) {
            throw new RuntimeException("Voucher '{$code}' is not valid yet.");
        }
        if ($voucher->valid_until && now()->gt($voucher->valid_until)) {
            throw new RuntimeException("Voucher '{$code}' has expired.");
        }
        if ($voucher->usage_limit !== null && $voucher->used_count >= $voucher->usage_limit) {
            throw new RuntimeException("Voucher '{$code}' has reached its usage limit.");
        }
        if ($voucher->isBalanceBased() && (float) $voucher->remaining_balance <= 0) {
            throw new RuntimeException("Voucher '{$code}' has no remaining balance.");
        }
        if ($voucher->customer_id !== null && $voucher->customer_id !== $customerId) {
            throw new RuntimeException("Voucher '{$code}' is not valid for this customer.");
        }
        if ($voucher->branch_id !== null && $voucher->branch_id !== $branchId) {
            throw new RuntimeException("Voucher '{$code}' is not valid at this branch.");
        }
        if ($cartTotal < (float) $voucher->minimum_purchase) {
            throw new RuntimeException("Voucher '{$code}' requires a minimum purchase of {$voucher->minimum_purchase}.");
        }

        return $voucher;
    }

    /** Amount this voucher would discount off the given eligible amount. */
    public function computeDiscount(Voucher $voucher, float $eligibleAmount): float
    {
        if ($voucher->isBalanceBased()) {
            return min((float) $voucher->remaining_balance, $eligibleAmount);
        }

        $amount = $voucher->discountType?->code === DiscountType::PERCENTAGE
            ? $eligibleAmount * ((float) $voucher->discount_value / 100)
            : (float) $voucher->discount_value;

        if ($voucher->maximum_discount !== null) {
            $amount = min($amount, (float) $voucher->maximum_discount);
        }

        return round(min($amount, $eligibleAmount), 2);
    }

    /**
     * Apply a voucher to an invoice: decrement balance/usage, write the
     * redemption record, auto-exhaust when spent/limit reached.
     */
    public function apply(Voucher $voucher, Invoice $invoice, float $amount): VoucherRedemption
    {
        return DB::transaction(function () use ($voucher, $invoice, $amount) {
            $balanceBefore = $voucher->remaining_balance;
            $balanceAfter = null;
            $exhausted = false;

            if ($voucher->isBalanceBased()) {
                $balanceAfter = round((float) $voucher->remaining_balance - $amount, 2);
                $exhausted = $balanceAfter <= 0.001;
                $voucher->update(['remaining_balance' => max(0, $balanceAfter), 'used_count' => $voucher->used_count + 1]);
            } else {
                $newUsedCount = $voucher->used_count + 1;
                $exhausted = $voucher->usage_limit !== null && $newUsedCount >= $voucher->usage_limit;
                $voucher->update(['used_count' => $newUsedCount]);
            }

            // A gift voucher is spent once: whatever of it the bill did not
            // use is not kept for another bill.
            if ($voucher->type?->isGift()) {
                $voucher->update(['status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_REDEEMED)]);
            } elseif ($exhausted) {
                $voucher->update(['status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_EXHAUSTED)]);
            }

            $redemption = VoucherRedemption::create([
                'voucher_id' => $voucher->id,
                'invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id,
                'redeemed_amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'redeemed_by' => Auth::id(),
                'redeemed_at' => now(),
            ]);

            AuditLog::record('voucher.redeemed', $voucher, [
                'code' => $voucher->code,
                'invoice' => $invoice->invoice_number,
                'amount' => (string) $amount,
            ]);

            return $redemption;
        });
    }

    /** Reverse a redemption: restore balance/count, un-exhaust if applicable. */
    public function reverse(VoucherRedemption $redemption, string $reason): void
    {
        if ($redemption->is_reversed) {
            return;
        }

        DB::transaction(function () use ($redemption, $reason) {
            $voucher = $redemption->voucher;

            if ($voucher->isBalanceBased()) {
                $voucher->update(['remaining_balance' => (float) $voucher->remaining_balance + (float) $redemption->redeemed_amount]);
            }
            $voucher->update(['used_count' => max(0, $voucher->used_count - 1)]);

            if (in_array($voucher->status?->code, [Status::VOUCHER_EXHAUSTED, Status::VOUCHER_REDEEMED], true)) {
                $voucher->update(['status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE)]);
            }

            $redemption->update([
                'is_reversed' => true,
                'reversed_at' => now(),
                'reversed_by' => Auth::id(),
                'reverse_reason' => $reason,
            ]);

            AuditLog::record('voucher.redemption_reversed', $voucher, ['reason' => $reason]);
        });
    }

    /**
     * Create a voucher. The code is the one given in $attributes (an operator
     * typed it, or it is printed on the voucher), or a random, collision-checked
     * one when none is given.
     *
     * @param  array<string,mixed>  $attributes
     */
    public function generate(array $attributes): Voucher
    {
        if (blank($attributes['code'] ?? null)) {
            unset($attributes['code']);
        }

        do {
            $code = 'V-'.Str::upper(Str::random(8));
        } while ($this->codeExists($code));

        $voucher = Voucher::create($attributes + [
            'code' => $code,
            'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
        ]);

        AuditLog::record('voucher.generated', $voucher, ['code' => $voucher->code]);

        return $voucher;
    }

    // ── Codes ───────────────────────────────────────────────────────────

    /** Most vouchers one bulk run may create. */
    public const BULK_LIMIT = 10000;

    /** The characters a voucher code may use. */
    public const CODE_PATTERN = '/^[A-Za-z0-9\-_\/]+$/';

    /** A code as it is stored and looked up: trimmed, upper case; null when blank. */
    public static function normaliseCode(?string $code): ?string
    {
        $code = Str::upper(trim((string) $code));

        return $code === '' ? null : $code;
    }

    /**
     * Whether a voucher of this business already uses the code — in any
     * branch, and deleted ones included, since codes are unique per business.
     */
    public function codeExists(string $code, ?int $ignoreId = null): bool
    {
        return Voucher::withoutGlobalScope(NullableBranchScope::class)->withTrashed()
            ->where('code', $code)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();
    }

    /**
     * The codes of a run: the prefix and each number from $from to $to,
     * zero-padded to $digits (none: as written). SV + 6000..6002 gives
     * SV6000, SV6001, SV6002; with 6 digits SV006000…
     *
     * @return list<string>
     */
    public static function rangeCodes(string $prefix, int $from, int $to, ?int $digits = null): array
    {
        $prefix = self::normaliseCode($prefix) ?? '';
        $codes = [];

        for ($number = $from; $number <= $to; $number++) {
            $codes[] = $prefix.($digits ? str_pad((string) $number, $digits, '0', STR_PAD_LEFT) : (string) $number);
        }

        return $codes;
    }

    /**
     * Creates one voucher for every code of a run, all alike: a printed book
     * of vouchers numbered SV6000 to SV8000 is saved in one go. All or nothing
     * — if any code of the run is already used, nothing is created.
     *
     * @param  array<string, mixed>  $attributes  what every voucher of the run carries
     *                                            (type, value, validity, branch, active…)
     * @return array{count: int, first: string, last: string, batch: string}
     */
    public function bulkCreate(array $attributes, string $prefix, int $from, int $to, ?int $digits = null, ?string $batchReference = null): array
    {
        $prefix = self::normaliseCode($prefix) ?? '';

        if ($prefix !== '' && ! preg_match(self::CODE_PATTERN, $prefix)) {
            throw new RuntimeException('The prefix may only use letters, numbers, -, _ and /.');
        }
        if ($from < 0 || $to < $from) {
            throw new RuntimeException('The last number must not be lower than the first.');
        }
        if ($to - $from + 1 > self::BULK_LIMIT) {
            throw new RuntimeException('At most '.number_format(self::BULK_LIMIT).' vouchers can be created at a time. Split the range.');
        }

        $codes = self::rangeCodes($prefix, $from, $to, $digits);

        if (max(array_map('strlen', $codes)) > 50) {
            throw new RuntimeException('Voucher codes can be at most 50 characters long.');
        }

        $taken = [];
        foreach (array_chunk($codes, 500) as $chunk) {
            array_push($taken, ...Voucher::withoutGlobalScope(NullableBranchScope::class)->withTrashed()
                ->whereIn('code', $chunk)->pluck('code')->all());
        }

        if ($taken !== []) {
            sort($taken);

            throw new RuntimeException(count($taken) === 1
                ? "The code {$taken[0]} is already used by another voucher. Nothing was created."
                : number_format(count($taken)).' of these codes are already used ('.implode(', ', array_slice($taken, 0, 5)).(count($taken) > 5 ? ', …' : '').'). Nothing was created.');
        }

        $first = $codes[0];
        $last = $codes[array_key_last($codes)];
        $batch = Str::limit(trim((string) $batchReference) ?: ($first === $last ? $first : "{$first}-{$last}"), 60, '');

        $now = now();
        $actorId = Auth::guard('web')->id();
        $isBalance = filled($attributes['initial_balance'] ?? null);
        // Gift vouchers are printed Not issued: nothing about them is required
        // here. Whatever value, discount or dates the run is given are only
        // its defaults - the till shows them, to confirm or change, when each
        // one is sold (giftTerms(), issueGift()), and until then none can be
        // spent. Every gift voucher is spent once.
        $isGift = (bool) VoucherType::query()->whereKey($attributes['voucher_type_id'])->first()?->isGift();
        if ($isGift) {
            $attributes = array_merge($attributes, [
                'initial_balance' => (float) ($attributes['initial_balance'] ?? 0) > 0 ? $attributes['initial_balance'] : null,
                'discount_value' => $attributes['discount_value'] ?? 0,
                'usage_limit' => 1,
                'is_partial_redemption' => false,
            ]);
            $isBalance = false;
        }
        $shared = [
            'tenant_id' => app(CurrentContext::class)->tenantId(),
            'name' => (string) $attributes['name'],
            'voucher_type_id' => $attributes['voucher_type_id'],
            'discount_type_id' => $attributes['discount_type_id'] ?? null,
            'discount_value' => $attributes['discount_value'] ?? 0,
            'initial_balance' => $isBalance || $isGift ? ($attributes['initial_balance'] ?? null) : null,
            'remaining_balance' => $isBalance ? $attributes['initial_balance'] : null,
            'minimum_purchase' => $attributes['minimum_purchase'] ?? 0,
            'maximum_discount' => $attributes['maximum_discount'] ?? null,
            'usage_limit' => $attributes['usage_limit'] ?? null,
            'used_count' => 0,
            'is_partial_redemption' => (bool) ($attributes['is_partial_redemption'] ?? false),
            'is_stackable' => (bool) ($attributes['is_stackable'] ?? false),
            'is_active' => (bool) ($attributes['is_active'] ?? true),
            'branch_id' => $attributes['branch_id'] ?? null,
            'valid_from' => $attributes['valid_from'] ?? null,
            'valid_until' => $attributes['valid_until'] ?? null,
            'status_id' => Status::idOf(Status::CTX_VOUCHER, $isGift ? Status::VOUCHER_NOT_ISSUED : Status::VOUCHER_ACTIVE),
            'notes' => $attributes['notes'] ?? null,
            'batch_reference' => $batch,
            'created_by' => $actorId,
            'updated_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        // Inserted in plain batches: a run is thousands of rows, and one model
        // save (and audit entry) each would take minutes. One audit entry
        // records the run instead.
        DB::transaction(function () use ($codes, $shared): void {
            foreach (array_chunk($codes, 200) as $chunk) {
                DB::table('vouchers')->insert(array_map(
                    fn (string $code): array => $shared + ['uuid' => (string) Str::ulid(), 'code' => $code],
                    $chunk,
                ));
            }
        });

        AuditLog::record('voucher.bulk_created', null, [
            'batch' => $batch,
            'count' => count($codes),
            'first' => $first,
            'last' => $last,
            'type' => $shared['name'],
            'active' => $shared['is_active'],
            'not_issued' => $isGift,
        ]);

        return ['count' => count($codes), 'first' => $first, 'last' => $last, 'batch' => $batch, 'not_issued' => $isGift];
    }

    /**
     * The vouchers this user can see whose code is the prefix followed by a
     * number from $from to $to, however the number was padded (SV600 and
     * SV0600 both count as 600).
     *
     * @return Collection<int, Voucher>
     */
    public function inRange(string $prefix, int $from, int $to): Collection
    {
        $prefix = self::normaliseCode($prefix) ?? '';

        return Voucher::query()
            ->when($prefix !== '', fn ($q) => $q->where('code', 'like', addcslashes($prefix, '%_\\').'%'))
            ->get()
            ->filter(function (Voucher $voucher) use ($prefix, $from, $to): bool {
                $code = Str::upper($voucher->code);

                if ($prefix !== '' && ! str_starts_with($code, $prefix)) {
                    return false;
                }

                $number = substr($code, strlen($prefix));

                return $number !== '' && ctype_digit($number) && (int) $number >= $from && (int) $number <= $to;
            })
            ->values();
    }

    /**
     * Switches every voucher given on or off (the manual kill switch), e.g.
     * a printed book activated as it is sold. Returns how many changed.
     *
     * @param  Collection<int, Voucher>  $vouchers
     */
    public function bulkSetActive(Collection $vouchers, bool $active, ?string $description = null): int
    {
        $ids = $vouchers->filter(fn (Voucher $voucher): bool => $voucher->is_active !== $active)->map(fn (Voucher $voucher) => $voucher->getKey())->values()->all();

        if ($ids === []) {
            return 0;
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            Voucher::query()->whereKey($chunk)->update(['is_active' => $active, 'updated_by' => Auth::guard('web')->id()]);
        }

        AuditLog::record($active ? 'voucher.bulk_activated' : 'voucher.bulk_deactivated', null, [
            'count' => count($ids),
            'codes' => $this->describeCodes($vouchers),
            'selection' => $description,
        ]);

        return count($ids);
    }

    /**
     * Voids every voucher given that is not void already. Returns how many changed.
     *
     * @param  Collection<int, Voucher>  $vouchers
     */
    public function bulkVoid(Collection $vouchers, string $reason, ?string $description = null): int
    {
        $voidId = Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_VOID);
        $ids = $vouchers->filter(fn (Voucher $voucher): bool => (int) $voucher->status_id !== (int) $voidId)->map(fn (Voucher $voucher) => $voucher->getKey())->values()->all();

        if ($ids === []) {
            return 0;
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            Voucher::query()->whereKey($chunk)->update(['status_id' => $voidId, 'updated_by' => Auth::guard('web')->id()]);
        }

        AuditLog::record('voucher.bulk_voided', null, [
            'count' => count($ids),
            'codes' => $this->describeCodes($vouchers),
            'selection' => $description,
            'reason' => $reason,
        ]);

        return count($ids);
    }

    /** "SV6000 … SV8000 (2001)" for an audit entry. */
    private function describeCodes(Collection $vouchers): string
    {
        $codes = $vouchers->pluck('code')->sort(SORT_NATURAL)->values();

        return $codes->count() <= 3
            ? $codes->implode(', ')
            : $codes->first().' … '.$codes->last().' ('.$codes->count().')';
    }

    // ── Gift vouchers: sold at the till ─────────────────────────────────

    /**
     * The gift voucher with this code, if it can be sold at a till of
     * $branchId now: a gift voucher, switched on, not issued yet, and good at
     * this branch. Throws with an operator-facing reason when it cannot.
     * Locked for the sale that issues it ($lock).
     */
    public function giftForIssue(string $code, ?int $branchId, bool $lock = false): Voucher
    {
        if (! app(PosSettings::class)->vouchersEnabled()) {
            throw new RuntimeException('Vouchers are disabled for this workspace.');
        }

        $code = self::normaliseCode($code) ?? '';
        $voucher = Voucher::withoutGlobalScope(NullableBranchScope::class)
            ->with('type', 'status')
            ->where('code', $code)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();

        if (! $voucher) {
            throw new RuntimeException("Voucher '{$code}' was not found.");
        }
        if (! $voucher->type?->isGift()) {
            throw new RuntimeException("Voucher '{$code}' is a {$voucher->type?->name}, not a gift voucher.");
        }
        if ($voucher->status?->code !== Status::VOUCHER_NOT_ISSUED) {
            throw new RuntimeException($voucher->status?->code === Status::VOUCHER_REDEEMED
                ? "Gift voucher '{$code}' has already been redeemed."
                : "Gift voucher '{$code}' has already been issued.");
        }
        if (! $voucher->is_active) {
            throw new RuntimeException("Gift voucher '{$code}' is switched off.");
        }
        if ($voucher->branch_id !== null && $branchId !== null && (int) $voucher->branch_id !== $branchId) {
            throw new RuntimeException("Gift voucher '{$code}' belongs to another branch.");
        }

        return $voucher;
    }

    /**
     * What a Not issued gift voucher will be issued with unless the cashier
     * changes it: the values its print run was given, else its type's. The
     * till shows these to confirm before the voucher goes on the bill.
     *
     * @return array{balance_based: bool, value: ?float, discount_type: ?string, maximum_discount: ?float, minimum_purchase: ?float, valid_until: ?string}
     */
    public function giftTerms(Voucher $voucher): array
    {
        $voucher->loadMissing('type.discountType', 'discountType');
        $type = $voucher->type;
        $balance = (bool) $type?->is_balance_based;
        $positive = fn (mixed $value): ?float => (float) $value > 0 ? round((float) $value, 2) : null;

        $value = $balance
            ? ($positive($voucher->initial_balance) ?? $positive($type?->default_value))
            : ($positive($voucher->discount_value) ?? $positive($type?->default_value));

        $validUntil = $voucher->valid_until?->toDateString()
            ?? ($type?->validity_days ? now()->addDays($type->validity_days)->toDateString() : null);

        return [
            'balance_based' => $balance,
            'value' => $value,
            'discount_type' => $balance ? null : ($voucher->discountType?->code ?? $type?->discountType?->code ?? DiscountType::FIXED),
            'maximum_discount' => $balance ? null : ($positive($voucher->maximum_discount) ?? $positive($type?->maximum_discount)),
            'minimum_purchase' => $positive($voucher->minimum_purchase) ?? $positive($type?->minimum_purchase),
            'valid_until' => $validUntil,
        ];
    }

    /**
     * Checks the terms a gift voucher is about to be issued with ($price is
     * what the customer pays for it). Missing terms fall back to giftTerms().
     *
     * @param  array<string, mixed>|null  $terms
     * @return array<string, mixed> giftTerms() shape, settled
     */
    public function settleGiftTerms(Voucher $voucher, float $price, ?array $terms): array
    {
        $defaults = $this->giftTerms($voucher);
        $terms ??= [];
        $pick = fn (string $key): mixed => array_key_exists($key, $terms) ? $terms[$key] : $defaults[$key];
        $amount = fn (mixed $value): ?float => $value === null || $value === '' ? null : round((float) $value, 2);
        $code = $voucher->code;

        $settled = [
            'balance_based' => $defaults['balance_based'],
            // A balance voucher is worth what was paid for it.
            'value' => $defaults['balance_based'] ? round($price, 2) : $amount($pick('value')),
            'discount_type' => $defaults['balance_based'] ? null : (string) ($pick('discount_type') ?? DiscountType::FIXED),
            'maximum_discount' => $defaults['balance_based'] ? null : $amount($pick('maximum_discount')),
            'minimum_purchase' => $amount($pick('minimum_purchase')),
            'valid_until' => filled($pick('valid_until')) ? (string) $pick('valid_until') : null,
        ];

        if (! $settled['balance_based']) {
            if (! in_array($settled['discount_type'], [DiscountType::FIXED, DiscountType::PERCENTAGE], true)) {
                throw new RuntimeException("Choose whether gift voucher {$code} takes an amount or a percentage off.");
            }
            if (! ($settled['value'] > 0) || $settled['value'] > 99999999.99) {
                throw new RuntimeException("Enter the discount gift voucher {$code} gives.");
            }
            if ($settled['discount_type'] === DiscountType::PERCENTAGE && $settled['value'] > 100) {
                throw new RuntimeException("Gift voucher {$code} cannot take more than 100% off.");
            }
        }
        foreach (['minimum_purchase' => 'minimum purchase', 'maximum_discount' => 'maximum discount'] as $key => $label) {
            if ($settled[$key] !== null && ($settled[$key] < 0 || $settled[$key] > 99999999.99)) {
                throw new RuntimeException("The {$label} of gift voucher {$code} is not a valid amount.");
            }
        }
        if ($settled['valid_until'] !== null) {
            try {
                $until = Carbon::createFromFormat('!Y-m-d', $settled['valid_until']);
            } catch (Throwable) {
                $until = false;
            }
            if (! $until || $until->format('Y-m-d') !== $settled['valid_until']) {
                throw new RuntimeException("The expiry date of gift voucher {$code} is not a date.");
            }
            if ($until->lt(today())) {
                throw new RuntimeException("Gift voucher {$code} would expire before today. Change its expiry date.");
            }
        }

        return $settled;
    }

    /**
     * Issues a gift voucher sold on $invoice for $price, on the terms the
     * cashier confirmed (settleGiftTerms()): from now on it can be spent,
     * once, from today until its expiry date.
     *
     * @param  array<string, mixed>|null  $terms
     */
    public function issueGift(Voucher $voucher, float $price, Invoice $invoice, ?array $terms = null): Voucher
    {
        $terms = $this->settleGiftTerms($voucher, $price, $terms);
        $balance = $terms['balance_based'];

        $voucher->update([
            'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
            'initial_balance' => $balance ? $terms['value'] : null,
            'remaining_balance' => $balance ? $terms['value'] : null,
            'discount_type_id' => $balance ? null : DiscountType::idOf($terms['discount_type']),
            'discount_value' => $balance ? 0 : $terms['value'],
            'maximum_discount' => $terms['maximum_discount'],
            'minimum_purchase' => $terms['minimum_purchase'] ?? 0,
            'usage_limit' => 1,
            'used_count' => 0,
            'is_partial_redemption' => false,
            'valid_from' => now()->startOfDay(),
            'valid_until' => $terms['valid_until'] !== null ? Carbon::parse($terms['valid_until'])->endOfDay() : null,
            'issued_by_invoice_id' => $invoice->id,
            'updated_by' => Auth::id(),
        ]);

        AuditLog::record('voucher.issued', $voucher, [
            'code' => $voucher->code,
            'price' => (string) round($price, 2),
            'value' => (string) $terms['value'],
            'discount_type' => $terms['discount_type'],
            'valid_until' => $terms['valid_until'],
            'invoice' => $invoice->invoice_number,
        ]);

        return $voucher;
    }

    /**
     * $invoice is being voided: the gift vouchers it sold go back to Not
     * issued, to be sold again. One that has been spent cannot be taken back,
     * so neither can the sale.
     */
    public function unissueGiftsOf(Invoice $invoice): void
    {
        $vouchers = Voucher::withoutGlobalScope(NullableBranchScope::class)
            ->with('type')
            ->where('issued_by_invoice_id', $invoice->id)
            ->lockForUpdate()
            ->get()
            ->filter(fn (Voucher $voucher): bool => (bool) $voucher->type?->isGift());

        foreach ($vouchers as $voucher) {
            if ($voucher->used_count > 0 || $voucher->redemptions()->where('is_reversed', false)->exists()) {
                throw new RuntimeException("Gift voucher {$voucher->code}, sold on this bill, has already been spent, so the bill cannot be voided.");
            }
        }

        foreach ($vouchers as $voucher) {
            // What it was issued with stays on it, as the defaults the till
            // offers when it is sold again (giftTerms()).
            $voucher->update([
                'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_NOT_ISSUED),
                'remaining_balance' => null,
                'used_count' => 0,
                'valid_from' => null,
                'issued_by_invoice_id' => null,
                'updated_by' => Auth::id(),
            ]);

            AuditLog::record('voucher.unissued', $voucher, ['code' => $voucher->code, 'invoice' => $invoice->invoice_number]);
        }
    }

    // ── Cashing a voucher out ───────────────────────────────────────────

    /**
     * Whether this voucher can be cashed out at a till of $branchId right
     * now. Throws with an operator-facing reason when it cannot.
     */
    public function assertEncashable(Voucher $voucher, ?int $branchId): void
    {
        $voucher->loadMissing('type', 'status');
        $code = $voucher->code;

        if (! $voucher->type?->canEncash()) {
            throw new RuntimeException("Voucher '{$code}' is a {$voucher->type?->name} — that type cannot be cashed out. (Voucher Types → \"Can be cashed out\")");
        }
        if (! $voucher->is_active) {
            throw new RuntimeException("Voucher '{$code}' is inactive.");
        }
        if ($voucher->status?->code !== Status::VOUCHER_ACTIVE) {
            throw new RuntimeException("Voucher '{$code}' is {$voucher->status?->name}.");
        }
        if ($voucher->valid_from && now()->lt($voucher->valid_from)) {
            throw new RuntimeException("Voucher '{$code}' is not valid yet.");
        }
        if ($voucher->valid_until && now()->gt($voucher->valid_until)) {
            throw new RuntimeException("Voucher '{$code}' has expired.");
        }
        if ($voucher->usage_limit !== null && $voucher->used_count >= $voucher->usage_limit) {
            throw new RuntimeException("Voucher '{$code}' has already been used.");
        }
        if ((float) $voucher->remaining_balance <= 0) {
            throw new RuntimeException("Voucher '{$code}' has no value left to cash out.");
        }
        if ($voucher->branch_id !== null && $branchId !== null && (int) $voucher->branch_id !== $branchId) {
            throw new RuntimeException("Voucher '{$code}' is not valid at this branch.");
        }
    }

    /**
     * What cashing this voucher out pays: its remaining value, less the
     * commission its type keeps.
     *
     * @return array{face_value: float, commission: float, payout: float, commission_type: ?string, commission_rate: float, commission_label: string}
     */
    public function encashQuote(Voucher $voucher): array
    {
        $type = $voucher->type;
        $face = round((float) $voucher->remaining_balance, 2);
        $commission = $type?->encashmentCommission($face) ?? 0.0;

        return [
            'face_value' => $face,
            'commission' => $commission,
            'payout' => round($face - $commission, 2),
            'commission_type' => $type?->encashment_commission_type,
            'commission_rate' => (float) ($type?->encashment_commission_value ?? 0),
            'commission_label' => $type?->describeCommission() ?? 'No commission',
        ];
    }

    /**
     * Cashes a voucher out at a till: the holder is paid its remaining value
     * less commission from the drawer of $session. The voucher is spent, the
     * cash leaves the drawer as a `voucher` cash movement (so the till
     * reconciles), and a VoucherEncashment records face value, commission and
     * payout for the claim to the issuer and the reports.
     */
    public function encash(Voucher $voucher, PosSession $session, ?string $holderName = null, ?string $note = null, ?int $approvedBy = null): VoucherEncashment
    {
        if (! $session->isOpen()) {
            throw new RuntimeException('Open the till before cashing out a voucher.');
        }

        return DB::transaction(function () use ($voucher, $session, $holderName, $note, $approvedBy): VoucherEncashment {
            $session = app(PosSessionService::class)->lockCashierOpen((int) $session->id);
            // Locked, and checked again under the lock: two tills must not
            // both pay out the same voucher.
            $voucher = Voucher::withoutGlobalScope(NullableBranchScope::class)
                ->with('type', 'status')
                ->lockForUpdate()
                ->findOrFail($voucher->getKey());

            $this->assertEncashable($voucher, (int) $session->branch_id);

            $quote = $this->encashQuote($voucher);

            $available = app(CashMovementService::class)->expectedBalance($session);
            if ($quote['payout'] > $available + 0.001) {
                throw new RuntimeException(TillCash::visibleTo()
                    ? 'The till holds '.number_format($available, 2).', not enough to pay out '.number_format($quote['payout'], 2).'.'
                    : 'There is not enough cash in the till to pay this voucher out.');
            }

            $movement = $quote['payout'] > 0
                ? CashMovement::create([
                    'pos_session_id' => $session->id,
                    'type' => CashMovement::OUT,
                    'source' => CashMovement::SOURCE_VOUCHER,
                    'amount' => $quote['payout'],
                    'note' => "Voucher {$voucher->code} cashed out",
                    'created_by' => Auth::id(),
                    'created_at' => now(),
                ])
                : null;

            $voucher->update([
                'remaining_balance' => 0,
                'used_count' => $voucher->used_count + 1,
                'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_EXHAUSTED),
            ]);

            $encashment = VoucherEncashment::create([
                'voucher_id' => $voucher->id,
                'pos_session_id' => $session->id,
                'cash_movement_id' => $movement?->id,
                'branch_id' => $session->branch_id,
                'face_value' => $quote['face_value'],
                'commission_type' => $quote['commission_rate'] > 0 ? $quote['commission_type'] : null,
                'commission_rate' => $quote['commission_rate'],
                'commission_amount' => $quote['commission'],
                'payout_amount' => $quote['payout'],
                'holder_name' => filled($holderName) ? Str::limit(trim($holderName), 150, '') : null,
                'note' => filled($note) ? Str::limit(trim($note), 500, '') : null,
                'encashed_by' => Auth::id(),
                'approved_by' => $approvedBy,
                'encashed_at' => now(),
            ]);

            AuditLog::record('voucher.encashed', $voucher, [
                'code' => $voucher->code,
                'face_value' => (string) $quote['face_value'],
                'commission' => (string) $quote['commission'],
                'payout' => (string) $quote['payout'],
                'till_session_id' => $session->id,
                'holder' => $encashment->holder_name,
            ]);

            return $encashment;
        });
    }

    /** Bulk-flag past-valid_until vouchers as expired. Mirrors BatchService::flagExpiredBatches(). */
    public function expireDue(): int
    {
        $expiredId = Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_EXPIRED);
        $activeId = Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE);

        if (! $expiredId || ! $activeId) {
            return 0;
        }

        return Voucher::query()
            ->where('status_id', $activeId)
            ->whereNotNull('valid_until')
            ->where('valid_until', '<', now())
            ->update(['status_id' => $expiredId]);
    }
}
