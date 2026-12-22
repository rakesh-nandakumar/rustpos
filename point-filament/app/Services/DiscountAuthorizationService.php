<?php

namespace App\Services;

use App\Models\Promotions\DiscountAuthorization;
use App\Models\Promotions\DiscountAuthorizationUse;
use App\Models\Sales\Invoice;
use App\Models\Scopes\NullableBranchScope;
use App\Models\Settings\ApprovalPassword;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Issues, checks and spends discount authorization codes — the generated
 * passwords that let a till sell below the Cashier Discount Limit.
 *
 * A code says WHO may go further (a manager issued it) and for how many sales;
 * how far is never the code's to say: the Minimum Selling Price holds with or
 * without one (see Pos\DiscountLimitCheck).
 */
class DiscountAuthorizationService
{
    /** Digits only, so it can be read out over the phone and keyed on a till keypad. */
    private const CODE_LENGTH = 8;

    /** Wrong codes a cashier may enter before having to wait. */
    private const MAX_ATTEMPTS = 6;

    private const LOCKOUT_SECONDS = 300;

    public function __construct(private readonly CurrentContext $context) {}

    /**
     * @param  array{quantity?: int|string|null, max_uses?: int|string|null, expires_at?: mixed, branch_id?: int|string|null, user_id?: int|string|null, product_id?: int|string|null, reason?: string|null}  $data
     * @return Collection<int, DiscountAuthorization>
     */
    public function generate(array $data): Collection
    {
        abort_unless(Auth::user()?->hasPermissionTo(DiscountAuthorization::MODULE.'.create'), 403);

        $data = Validator::make($data, [
            'quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'branch_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', $this->context->tenantId())],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('tenant_id', $this->context->tenantId())],
            'reason' => ['nullable', 'string', 'max:200'],
        ], ['expires_at.after' => 'Choose a time in the future for the code to expire.'])->validate();

        $branchId = filled($data['branch_id'] ?? null) ? (int) $data['branch_id'] : null;

        // Whoever is limited to some branches cannot hand out a code that
        // works at every one of them.
        abort_unless(
            $branchId === null ? $this->context->accessibleBranchIds() === null : $this->context->canAccessBranch($branchId),
            403,
            'Choose a branch you have access to for this code.',
        );

        return DB::transaction(fn (): Collection => collect(range(1, (int) ($data['quantity'] ?? 1)))
            ->map(function () use ($data, $branchId): DiscountAuthorization {
                $code = $this->newCode();

                $authorization = DiscountAuthorization::create([
                    'code' => Crypt::encryptString($code),
                    'code_hash' => $this->hash($code),
                    'code_hint' => substr($code, -3),
                    'branch_id' => $branchId,
                    'user_id' => filled($data['user_id'] ?? null) ? (int) $data['user_id'] : null,
                    'product_id' => filled($data['product_id'] ?? null) ? (int) $data['product_id'] : null,
                    'max_uses' => (int) ($data['max_uses'] ?? 1),
                    'used_count' => 0,
                    'expires_at' => $data['expires_at'] ?? null,
                    'reason' => filled($data['reason'] ?? null) ? trim((string) $data['reason']) : null,
                ]);

                AuditLog::record('discount_code.generated', $authorization, $this->auditContext($authorization) + [
                    'reason' => $authorization->reason,
                    'expires_at' => $authorization->expires_at?->toDateTimeString(),
                ]);

                return $authorization;
            }));
    }

    /**
     * The code itself, for whoever may see it. Null when it cannot be read back
     * (the row came from another installation's database).
     */
    public function reveal(DiscountAuthorization $authorization): ?string
    {
        abort_unless(Auth::user()?->hasPermissionTo(DiscountAuthorization::MODULE.'.reveal'), 403);

        $code = $this->read($authorization);

        AuditLog::record('discount_code.revealed', $authorization, $this->auditContext($authorization));

        return $code === null ? null : $this->format($code);
    }

    /**
     * The codes just generated, to hand to the person who generated them.
     *
     * @param  Collection<int, DiscountAuthorization>  $authorizations
     * @return array<int, string>
     */
    public function issued(Collection $authorizations): array
    {
        return $authorizations
            ->filter(fn (DiscountAuthorization $authorization): bool => $authorization->wasRecentlyCreated)
            ->map(fn (DiscountAuthorization $authorization): ?string => $this->read($authorization))
            ->filter()
            ->map(fn (string $code): string => $this->format($code))
            ->values()
            ->all();
    }

    public function revoke(DiscountAuthorization $authorization, ?string $reason = null): void
    {
        abort_unless(Auth::user()?->hasPermissionTo(DiscountAuthorization::MODULE.'.revoke'), 403);

        if ($authorization->revoked_at !== null) {
            return;
        }

        $authorization->update(['revoked_at' => now(), 'revoked_by' => Auth::id()]);

        AuditLog::record('discount_code.revoked', $authorization, $this->auditContext($authorization) + ['reason' => $reason]);
    }

    /**
     * The code a cashier entered, if it may be used by them, here, now.
     *
     * Every wrong code counts: an eight-digit code is only as good as the
     * number of guesses allowed at it.
     *
     * @throws RuntimeException cashier-readable
     */
    public function verify(string $code, User $cashier, int $branchId, bool $lock = false): DiscountAuthorization
    {
        $key = 'discount-code:'.$this->context->tenantId().':'.$cashier->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw new RuntimeException('Too many wrong codes. Try again in '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' minute(s).');
        }

        $digits = $this->normalise($code);
        $authorization = strlen($digits) !== self::CODE_LENGTH ? null : DiscountAuthorization::query()
            ->withoutGlobalScope(NullableBranchScope::class)
            ->where('code_hash', $this->hash($digits))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        $problem = match (true) {
            $authorization === null => app(ApprovalPasswords::class)->anyFor(ApprovalPasswords::POS_DISCOUNT)
                ? 'That is not an approval password or a valid authorization code.'
                : 'That discount authorization code is not valid.',
            $authorization->status() === DiscountAuthorization::REVOKED => 'That discount authorization code has been cancelled.',
            $authorization->status() === DiscountAuthorization::USED => 'That discount authorization code has already been used.',
            $authorization->status() === DiscountAuthorization::EXPIRED => 'That discount authorization code has expired.',
            $authorization->branch_id !== null && (int) $authorization->branch_id !== $branchId => 'That discount authorization code is for another branch.',
            $authorization->user_id !== null && (int) $authorization->user_id !== (int) $cashier->id => 'That discount authorization code is for another cashier.',
            default => null,
        };

        if ($problem !== null) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);
            AuditLog::record('discount_code.rejected', $authorization, [
                'problem' => $problem,
                'code_hint' => $authorization?->code_hint,
            ], $cashier->id);

            throw new RuntimeException($problem);
        }

        // A right code does not wipe the wrong ones: checking it spends nothing,
        // so one good code could otherwise buy endless guesses at the rest.
        return $authorization;
    }

    /**
     * Whose approval password (Administration → Approval Passwords) a cashier
     * entered instead of a code, when it may approve a discount; null when it
     * is nobody's. A cashier locked out for wrong codes is locked out of this
     * too; a wrong entry is counted when it is then tried as a code
     * ({@see verify()}).
     *
     * @throws RuntimeException cashier-readable
     */
    public function approverFor(string $code, User $cashier): ?ApprovalPassword
    {
        $key = 'discount-code:'.$this->context->tenantId().':'.$cashier->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw new RuntimeException('Too many wrong codes. Try again in '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' minute(s).');
        }

        return app(ApprovalPasswords::class)->approverFor(ApprovalPasswords::POS_DISCOUNT, $code);
    }

    /**
     * Spends one use on a sale. Call with the row locked (verify(lock: true)),
     * in the transaction that creates the invoice.
     *
     * @param  array<int, array<string, mixed>>  $details  what it allowed, as shown to a person
     * @param  bool  $carriedOver  the sale replaces one this code already paid for
     *                             (Exchange / Fix), so no further use is spent
     */
    public function spend(DiscountAuthorization $authorization, Invoice $invoice, User $cashier, float $belowLimitTotal, array $details, bool $carriedOver = false): DiscountAuthorizationUse
    {
        $authorization->update([
            'used_count' => $authorization->used_count + ($carriedOver ? 0 : 1),
            'last_used_at' => now(),
        ]);

        $use = DiscountAuthorizationUse::create([
            'discount_authorization_id' => $authorization->id,
            'invoice_id' => $invoice->id,
            'branch_id' => $invoice->branch_id,
            'used_by' => $cashier->id,
            'used_at' => now(),
            'below_limit_total' => round($belowLimitTotal, 2),
            'details' => $details,
        ]);

        AuditLog::record('discount_code.used', $authorization, $this->auditContext($authorization) + [
            'invoice' => $invoice->invoice_number,
            'below_limit_total' => round($belowLimitTotal, 2),
            'details' => $details,
            'carried_over' => $carriedOver,
        ], $cashier->id);

        return $use;
    }

    /** How a code is shown: "1234 5678". */
    public function format(string $code): string
    {
        return trim(chunk_split($code, 4, ' '));
    }

    private function read(DiscountAuthorization $authorization): ?string
    {
        try {
            return Crypt::decryptString((string) $authorization->getRawOriginal('code'));
        } catch (DecryptException) {
            return null;
        }
    }

    private function normalise(string $code): string
    {
        return (string) preg_replace('/\D/', '', $code);
    }

    /**
     * Keyed with the application key: a copy of the database alone must not be
     * enough to try all the codes there can be against it.
     */
    private function hash(string $code): string
    {
        return hash_hmac('sha256', $this->context->tenantId().'|'.$code, (string) config('app.key'));
    }

    private function newCode(): string
    {
        do {
            // Never a leading zero: a till keypad reads what is typed as a number.
            $code = (string) random_int(10 ** (self::CODE_LENGTH - 1), 10 ** self::CODE_LENGTH - 1);
        } while (DiscountAuthorization::query()
            ->withoutGlobalScope(NullableBranchScope::class)
            ->where('code_hash', $this->hash($code))
            ->exists());

        return $code;
    }

    /** @return array<string, mixed> */
    private function auditContext(DiscountAuthorization $authorization): array
    {
        return [
            'code_hint' => $authorization->code_hint,
            'branch' => $authorization->branch?->name,
            'cashier' => $authorization->cashier?->name,
            'product' => $authorization->product?->name,
            'uses' => $authorization->used_count.' of '.$authorization->max_uses,
        ];
    }
}
