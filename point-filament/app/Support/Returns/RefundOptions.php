<?php

namespace App\Support\Returns;

use App\Models\Lookups\PaymentMethod;
use App\Models\Returns\RefundMethod;
use App\Services\PosSettings;

/**
 * How a return may be refunded — one rule, read by every surface that offers
 * the choice (the Returns resource, the POS return panel in both layouts) and
 * enforced again by ReturnService::create() on the way in.
 *
 * Money goes back the way the tenant takes money: every tender it accepts can
 * also return value, so a card sale can be refunded to the card and a transfer
 * by transfer. A credit note is the one refund that is not a tender at all —
 * it is value held on an account — so it needs an account to hold it:
 *
 *   - a named customer, because a credit note belongs to somebody; and
 *   - a tenant not running in walk-in-only mode, where there are no customer
 *     accounts to hold notes in the first place.
 *
 * A walk-in return is therefore cash (or whatever tender the shop can push
 * money back through) and nothing else — there is nobody to credit. The way
 * out of that is to give the sale a customer: see ReturnableSale, which lets a
 * walk-in invoice be named at return time.
 */
final class RefundOptions
{
    /**
     * Every refund this return may use, in the order a till would offer them:
     * cash first because it is the common one, then the tenant's other
     * tenders, then the credit note.
     *
     * @return array<int, array{code: string, name: string, is_credit_note: bool}>
     */
    public static function all(bool $hasCustomer): array
    {
        $options = PaymentMethod::query()
            ->where('is_active', true)
            ->whereNotIn('code', PaymentMethod::SYSTEM)
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [PaymentMethod::CASH])
            ->orderBy('sort_order')
            ->get(['code', 'name'])
            ->map(fn (PaymentMethod $method): array => [
                'code' => $method->code,
                'name' => $method->name,
                'is_credit_note' => false,
            ])
            ->all();

        if (self::creditNoteAllowed($hasCustomer)) {
            $options[] = [
                'code' => RefundMethod::CREDIT_NOTE,
                'name' => 'Credit Note',
                'is_credit_note' => true,
            ];
        }

        return $options;
    }

    /**
     * The same list as `code => name`, for a Filament select.
     *
     * @return array<string, string>
     */
    public static function selectOptions(bool $hasCustomer): array
    {
        return collect(self::all($hasCustomer))->pluck('name', 'code')->all();
    }

    public static function creditNoteAllowed(bool $hasCustomer): bool
    {
        return $hasCustomer && ! app(PosSettings::class)->walkinOnly();
    }

    public static function allows(string $code, bool $hasCustomer): bool
    {
        return collect(self::all($hasCustomer))->contains(fn (array $option): bool => $option['code'] === $code);
    }

    /**
     * Why this refund cannot be used, for the message the operator reads.
     */
    public static function refusal(string $code, bool $hasCustomer): ?string
    {
        if (self::allows($code, $hasCustomer)) {
            return null;
        }

        if ($code === RefundMethod::CREDIT_NOTE) {
            return $hasCustomer
                ? 'Credit notes are switched off for this business — refund a tender instead.'
                : 'A credit note has to belong to somebody. Add a customer to this sale, or refund cash.';
        }

        return 'That refund method is not one this business accepts.';
    }

    /**
     * The default a surface should open on: cash where it is accepted, else
     * the first refund there is.
     */
    public static function default(bool $hasCustomer): ?string
    {
        $options = self::all($hasCustomer);

        return collect($options)->firstWhere('code', PaymentMethod::CASH)['code']
            ?? ($options[0]['code'] ?? null);
    }
}
