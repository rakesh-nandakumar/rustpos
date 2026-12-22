<?php

namespace App\Services;

use App\Models\Sales\Till;
use App\Models\Scopes\BranchScope;
use App\Models\Settings\ApprovalPassword;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Approval passwords (Administration → Approval Passwords): each user's own
 * passwords, entered to approve a step someone may not take alone. Whoever's
 * password is entered is recorded as the approver.
 *
 * Each password has a category, which decides what it approves:
 *  - Administrator: anything that asks for a password.
 *  - any other category: only the places (purposes) listed for it.
 *
 * Places that ask for a password are purposes(). Adding one is adding it there,
 * to the categories that should approve it, and calling approverFor() where
 * the password is entered.
 *
 * Digits only, so a password can be keyed on a till's number pad. Kept as a
 * keyed hash of the workspace and the password (like discount authorization
 * codes), so it can be looked up to find whose it is. Codes must be unique
 * within a category, but may be reused in another category. Rotating APP_KEY
 * leaves every password unusable: set them again.
 */
class ApprovalPasswords
{
    public const MODULE = 'approval_passwords';

    public const MIN_LENGTH = 4;

    public const MAX_LENGTH = 4;

    // ── Categories ──────────────────────────────────────────────────────────

    public const ADMINISTRATOR = 'administrator';

    public const DISCOUNT = 'discount';

    public const PRICE_CHANGE = 'price_change';

    public const RETURN_APPROVAL = 'return';

    public const TILL_MANAGEMENT = 'till_management';

    // ── Places that ask for a password ──────────────────────────────────────

    /**
     * At the till: giving more than an item's Max. Cashier Discount, below the
     * Cashier Discount Limit (never below the Minimum Selling Price). A
     * discount authorization code does the same. See Pos\DiscountLimitCheck.
     */
    public const POS_DISCOUNT = 'pos_discount';

    /** At the till: changing a product line's unit price. */
    public const POS_PRICE_CHANGE = 'pos_price_change';

    /** At the till: approving a return. Administrator passwords also cover it. */
    public const POS_RETURN = 'pos_return';

    /**
     * At the till: giving the part of an exchange's return amount that the
     * replacement goods do not cover back in cash (Returns\PosExchange).
     */
    public const POS_EXCHANGE_CASH_BACK = 'pos_exchange_cash_back';

    /**
     * At the till: deleting a held sale for good. Only Administrator passwords
     * approve it (no other category lists it).
     */
    public const POS_HELD_SALE_DELETE = 'pos_held_sale_delete';

    /** Opening or closing a till session. */
    public const POS_TILL_MANAGEMENT = 'pos_till_management';

    /**
     * At the till: creating a new product from the POS screen. Quick product
     * creation requires Administrator approval.
     */
    public const POS_QUICK_PRODUCT = 'pos_quick_product';

    /** At the till: cash withdrawal from an assigned till. */
    public const POS_CASH_OUT = 'pos_cash_out';

    /** At the till: stock withdrawal from an assigned till. */
    public const POS_STOCK_WITHDRAWAL = 'pos_stock_withdrawal';

    /**
     * At the till: issuing a new voucher on the spot (it is applied to the
     * sale on screen at once). Requires Administrator approval.
     */
    public const POS_VOUCHER_ISSUE = 'pos_voucher_issue';

    /**
     * At the till: cashing a voucher out (e.g. a government school voucher
     * bought back less commission), paid from the drawer. Requires
     * Administrator approval.
     */
    public const POS_VOUCHER_ENCASH = 'pos_voucher_encash';

    /**
     * In GRN: editing cost price and selling price. Requires Administrator approval.
     */
    public const GRN_PRICE_EDIT = 'grn_price_edit';

    /** @return array<string, string> purpose => what it is */
    public static function purposes(): array
    {
        return [
            self::POS_DISCOUNT => 'Discounts beyond the cashier limit at the till',
            self::POS_PRICE_CHANGE => 'Changing a unit price at the till',
            self::POS_RETURN => 'Returns at the till',
            self::POS_EXCHANGE_CASH_BACK => 'Cash back on an exchange at the till',
            self::POS_TILL_MANAGEMENT => 'Opening or closing a till',
            self::POS_HELD_SALE_DELETE => 'Deleting a held sale at the till',
            self::POS_QUICK_PRODUCT => 'Quick product creation at the till',
            self::POS_CASH_OUT => 'Cash withdrawal at the till',
            self::POS_STOCK_WITHDRAWAL => 'Stock withdrawal at the till',
            self::POS_VOUCHER_ISSUE => 'Issuing a voucher at the till',
            self::POS_VOUCHER_ENCASH => 'Cashing out a voucher at the till',
            self::GRN_PRICE_EDIT => 'Editing cost price and selling price in GRN',
        ];
    }

    /**
     * What each category's passwords approve. `purposes` null: everything.
     * Administrator passwords cannot approve `exclusive_purposes`.
     *
     * @return array<string, array{label: string, description: string, purposes: array<int, string>|null, exclusive_purposes?: array<int, string>}>
     */
    public static function categories(): array
    {
        return [
            self::ADMINISTRATOR => [
                'label' => 'Administrator',
                'description' => 'Approves anything that asks for a password, except exclusive categories.',
                'purposes' => null,
            ],
            self::DISCOUNT => [
                'label' => 'Discount approval',
                'description' => 'Approves giving more than an item\'s Max. Cashier Discount at the till, never below the Minimum Selling Price.',
                'purposes' => [self::POS_DISCOUNT],
            ],
            self::PRICE_CHANGE => [
                'label' => 'Price change approval',
                'description' => 'Approves changing a product unit price at the till.',
                'purposes' => [self::POS_PRICE_CHANGE],
            ],
            self::RETURN_APPROVAL => [
                'label' => 'Return approval',
                'description' => 'Approves taking returns at the till, and cash back on an exchange.',
                'purposes' => [self::POS_RETURN, self::POS_EXCHANGE_CASH_BACK],
            ],
            self::TILL_MANAGEMENT => [
                'label' => 'Till management',
                'description' => 'Approves opening or closing assigned tills, and cash or stock withdrawals. Administrator passwords cannot open or close tills.',
                'purposes' => [self::POS_TILL_MANAGEMENT, self::POS_CASH_OUT, self::POS_STOCK_WITHDRAWAL],
                'exclusive_purposes' => [self::POS_TILL_MANAGEMENT],
            ],
        ];
    }

    public static function categoryLabel(string $category): string
    {
        return self::categories()[$category]['label'] ?? $category;
    }

    public static function purposeLabel(string $purpose): string
    {
        return self::purposes()[$purpose] ?? $purpose;
    }

    /** Whether a category's passwords approve `$purpose`. */
    public static function covers(string $category, string $purpose): bool
    {
        $definition = self::categories()[$category] ?? null;

        if ($definition === null) {
            return false;
        }

        // Administrator cannot approve the listed exclusive purposes.
        if ($category === self::ADMINISTRATOR) {
            foreach (self::categories() as $catKey => $catDef) {
                if ($catKey !== self::ADMINISTRATOR && in_array($purpose, $catDef['exclusive_purposes'] ?? [], true)) {
                    return false;
                }
            }
        }

        return $definition['purposes'] === null || in_array($purpose, $definition['purposes'], true);
    }

    /** What a category approves, for a person to read. */
    public static function worksFor(string $category): string
    {
        $definition = self::categories()[$category] ?? null;

        if ($definition === null) {
            return '';
        }

        return $definition['purposes'] === null
            ? 'Everything'
            : implode(', ', array_map(fn (string $purpose): string => self::purposeLabel($purpose), $definition['purposes']));
    }

    /**
     * Whether this business uses approval passwords at all (Master Control →
     * POS → "Approval passwords"). Off, no password is asked for or accepted
     * anywhere, and the till and GRNs work as they always did.
     */
    public function enabled(): bool
    {
        return app(PosSettings::class)->approvalPasswordsEnabled();
    }

    /** @return Collection<int, Till> */
    public function availableActiveTills(): Collection
    {
        $query = Till::query()->where('is_active', true)->orderBy('name');
        app(CurrentContext::class)->restrictToAccessibleTills($query, 'tills.id');

        return $query->get(['tills.id', 'tills.identifier', 'tills.name']);
    }

    /** Whether anyone could approve `$purpose` with a password. */
    public function anyFor(string $purpose): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $categories = array_keys(array_filter(self::categories(), fn (array $c, string $key): bool => self::covers($key, $purpose), ARRAY_FILTER_USE_BOTH));

        return ApprovalPassword::query()
            ->whereIn('category', $categories)
            ->whereHas('user', fn ($query) => $query->whereNull('deleted_at')->where('status', User::STATUS_ACTIVE))
            ->exists();
    }

    /**
     * Whether `$user` (the signed-in user by default) is asked for a password
     * before `$purpose` (one of purposes()).
     *
     * Only where the business uses approval passwords (enabled()), and never
     * for whoever manages them: they are the approvers.
     */
    public function asks(string $purpose, ?User $user = null): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $user ??= Auth::user();

        return ! ($user instanceof User && self::managesPasswords($user));
    }

    /** Whether `$user` holds any of the approval passwords permissions (and so approves, rather than asks). */
    public static function managesPasswords(User $user): bool
    {
        foreach (['access', 'create', 'edit', 'delete'] as $action) {
            if ($user->hasPermissionTo(self::MODULE.'.'.$action)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whose password `$input` is, when it may approve `$purpose`. Null when it
     * is nobody's (or its holder is no longer an active user), and always while
     * the business does not use approval passwords (enabled()).
     *
     * @throws RuntimeException cashier-readable, when it is someone's password but not for this
     */
    public function approverFor(string $purpose, string $input, ?int $tillId = null): ?ApprovalPassword
    {
        $digits = self::normalise($input);

        if (strlen($digits) !== self::MAX_LENGTH || ! $this->enabled()) {
            return null;
        }

        if ($tillId !== null && ! $this->availableActiveTills()->contains('id', $tillId)) {
            throw new RuntimeException('That till is not active or available to this user.');
        }

        $matches = ApprovalPassword::query()
            ->with('user')
            ->where('password_hash', $this->hash($digits))
            ->get()
            ->filter(fn (ApprovalPassword $password): bool => $password->user !== null
                && ! $password->user->trashed()
                && $password->user->isActive());

        // A category-specific password wins over an Administrator password
        // with the same digits, so the audit log identifies the narrower code
        // the approver intended to use for this action.
        $password = $matches
            ->filter(fn (ApprovalPassword $candidate): bool => self::covers($candidate->category, $purpose))
            ->filter(fn (ApprovalPassword $candidate): bool => $tillId === null
                || $candidate->tills()->where('tills.id', $tillId)->exists())
            ->sortBy(fn (ApprovalPassword $candidate): int => $candidate->category === self::ADMINISTRATOR ? 1 : 0)
            ->first();

        if ($password !== null) {
            return $password;
        }

        $unassigned = $matches
            ->first(fn (ApprovalPassword $candidate): bool => self::covers($candidate->category, $purpose));

        if ($unassigned !== null && $tillId !== null) {
            throw new RuntimeException('That password is not assigned to this till.');
        }

        $wrongCategory = $matches
            ->sortBy(fn (ApprovalPassword $candidate): int => $candidate->category === self::ADMINISTRATOR ? 0 : 1)
            ->first();

        if ($wrongCategory !== null) {
            throw new RuntimeException('That password cannot approve this. It is a '.$wrongCategory->categoryLabel().' password.');
        }

        return null;
    }

    /**
     * @param  array{user_id?: mixed, category?: mixed, password?: mixed, till_ids?: mixed}  $data
     *
     * @throws ValidationException
     */
    public function create(array $data): ApprovalPassword
    {
        $this->authorize('create');

        $category = (string) ($data['category'] ?? '');
        $user = User::query()->whereKey((int) ($data['user_id'] ?? 0))->first();

        if ($user === null || ! $user->isActive()) {
            throw ValidationException::withMessages(['user_id' => 'Choose an active user.']);
        }

        if (! isset(self::categories()[$category])) {
            throw ValidationException::withMessages(['category' => 'Choose a category.']);
        }

        if (ApprovalPassword::query()->where('user_id', $user->id)->where('category', $category)->exists()) {
            throw ValidationException::withMessages([
                'category' => $user->name.' already has a '.self::categoryLabel($category).' password. Change that one instead.',
            ]);
        }

        $tillIds = array_key_exists('till_ids', $data)
            ? $this->validatedActiveTillIds($data['till_ids'])
            : $this->availableActiveTills()->modelKeys();

        $password = DB::transaction(function () use ($category, $data, $tillIds, $user): ApprovalPassword {
            $password = ApprovalPassword::create([
                'user_id' => $user->id,
                'category' => $category,
                'password_hash' => $this->uniqueHash((string) ($data['password'] ?? ''), $category),
                'set_by' => Auth::id(),
            ]);

            $password->tills()->syncWithPivotValues($tillIds, ['tenant_id' => app(CurrentContext::class)->tenantId()]);

            return $password;
        });

        AuditLog::record('approval_password.created', $password, $this->auditContext($password));

        return $password;
    }

    /** @param array<int, mixed> $tillIds */
    public function setTills(ApprovalPassword $password, array $tillIds): void
    {
        $this->authorize('edit');
        $tillIds = $this->validatedActiveTillIds($tillIds);
        $visibleTillIds = $this->availableActiveTills()->modelKeys();
        $hiddenTillIds = $password->tills()
            ->withoutGlobalScope(BranchScope::class)
            ->whereNotIn('tills.id', $visibleTillIds)
            ->pluck('tills.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $tillIds = array_values(array_unique([...$tillIds, ...$hiddenTillIds]));

        DB::transaction(fn () => $password->tills()->syncWithPivotValues(
            $tillIds,
            ['tenant_id' => app(CurrentContext::class)->tenantId()],
        ));

        AuditLog::record('approval_password.tills_changed', $password, $this->auditContext($password) + [
            'tills' => $password->tills()->pluck('tills.name')->all(),
        ]);
    }

    /** @throws ValidationException */
    public function changePassword(ApprovalPassword $password, string $new): void
    {
        $this->authorize('edit');

        $password->update([
            'password_hash' => $this->uniqueHash($new, $password->category, $password->id),
            'set_by' => Auth::id(),
        ]);

        AuditLog::record('approval_password.changed', $password, $this->auditContext($password));
    }

    public function remove(ApprovalPassword $password): void
    {
        $this->authorize('delete');

        $context = $this->auditContext($password);
        $password->delete();

        AuditLog::record('approval_password.removed', $password, $context);
    }

    /** Records that a password approved something just now. */
    public function markUsed(ApprovalPassword $password): void
    {
        $password->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    /** @return array<string, mixed> */
    public function auditContext(ApprovalPassword $password): array
    {
        return [
            'holder' => $password->user?->name,
            'holder_id' => $password->user_id,
            'category' => $password->categoryLabel(),
        ];
    }

    public static function normalise(string $input): string
    {
        return (string) preg_replace('/\D/', '', $input);
    }

    /** @throws ValidationException */
    private function uniqueHash(string $password, string $category, ?int $ignoreId = null): string
    {
        $password = trim($password);

        if (! preg_match('/^\d{'.self::MIN_LENGTH.','.self::MAX_LENGTH.'}$/', $password)) {
            $length = self::MIN_LENGTH === self::MAX_LENGTH
                ? self::MAX_LENGTH.' digits'
                : self::MIN_LENGTH.' to '.self::MAX_LENGTH.' digits';

            throw ValidationException::withMessages([
                'password' => 'The password must be '.$length.', so it can be keyed on the till.',
            ]);
        }

        $hash = $this->hash($password);

        // A code identifies one person within its category. The same digits
        // may identify a different category for that person or someone else.
        if (ApprovalPassword::query()
            ->where('category', $category)
            ->where('password_hash', $hash)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            throw ValidationException::withMessages(['password' => 'That password cannot be used. Choose another.']);
        }

        return $hash;
    }

    /**
     * Keyed with the application key: a copy of the database alone must not be
     * enough to try every password against it.
     */
    private function hash(string $digits): string
    {
        return hash_hmac('sha256', 'approval|'.app(CurrentContext::class)->tenantId().'|'.$digits, (string) config('app.key'));
    }

    /** @return array<int, int> */
    private function validatedActiveTillIds(mixed $tillIds): array
    {
        if (! is_array($tillIds)) {
            throw ValidationException::withMessages(['till_ids' => 'Choose active tills.']);
        }

        $ids = [];
        foreach ($tillIds as $tillId) {
            if (! is_int($tillId) && (! is_string($tillId) || ! ctype_digit($tillId))) {
                throw ValidationException::withMessages(['till_ids' => 'Choose active tills.']);
            }

            $ids[] = (int) $tillId;
        }

        $ids = array_values(array_unique($ids));
        $availableIds = $this->availableActiveTills()->modelKeys();

        if (array_diff($ids, $availableIds) !== []) {
            throw ValidationException::withMessages(['till_ids' => 'Choose only active tills available to you.']);
        }

        return $ids;
    }

    private function authorize(string $action): void
    {
        abort_unless(Auth::user()?->hasPermissionTo(self::MODULE.'.'.$action), 403);
    }
}
