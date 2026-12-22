<?php

namespace App\Support;

/**
 * The client-made id of a till sale: a ULID the terminal mints when the
 * cashier completes the sale, and which becomes the invoice's own uuid.
 *
 * It is the idempotency key for everything that can post a sale twice — a
 * double click, a retry after a timeout, two tabs flushing one outbox — and it
 * is what lets the server answer "I already have that one".
 *
 * Canonical form is upper-case Crockford base32, the same shape
 * `(string) Str::ulid()` gives the invoices the server mints itself, so a
 * client id and a server id compare and index the same way.
 */
final class SaleId
{
    private const PATTERN = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    /** The canonical id, or null when the value is not a valid ULID. */
    public static function normalise(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $id = strtoupper(trim($id));

        return preg_match(self::PATTERN, $id) === 1 ? $id : null;
    }
}
