<?php

namespace App\Support\Invoice;

/**
 * What an invoice's printed barcode carries, and how a scanned code is read
 * back into the numbers a sale is known by.
 *
 * A sale has two numbers, both a letter and digits:
 *
 *   Invoice number  I + yy + mm + 6-digit counter       I2611000123   (invoices.invoice_number)
 *   Bill number     T + till id + yy + mm + 5 digits    T3261100041   (invoices.offline_reference,
 *                                                                      the till's own, printed the
 *                                                                      instant the sale completed)
 *
 * The letters stay in the numbers and on the paper, but the barcode carries
 * the digits only: a letter in a Code 128 barcode switches code sets and
 * makes it far harder to scan. So a scan arrives as digits, and which number
 * it was is worked out from its length:
 *
 *   10 digits   an invoice number (yymm + 6) — or the bill of a till 1–9
 *               (till + yymm + 5), tried second;
 *   11 or more  a bill number (a till id of two or more digits + yymm + 5),
 *               then an invoice number.
 *
 * Whichever exists is the sale. A code typed with its letter (or any other
 * legacy number) is matched exactly as it is, first.
 */
final class InvoiceCode
{
    private const LETTERED = '/^[TI](\d+)$/i';

    /** The digits an invoice or bill number's barcode carries: the number without its T or I. */
    public static function barcode(?string $number): string
    {
        $number = trim((string) $number);

        return preg_match(self::LETTERED, $number, $m) ? $m[1] : $number;
    }

    /**
     * The numbers a scanned or typed code may be, most likely first, each as
     * [column, value] with column 'invoice_number' or 'offline_reference'.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function candidates(?string $code): array
    {
        $code = trim((string) $code);
        if ($code === '') {
            return [];
        }

        $tries = [['invoice_number', $code], ['offline_reference', $code]];

        if (ctype_digit($code)) {
            $invoice = ['invoice_number', 'I'.$code];
            $bill = ['offline_reference', 'T'.$code];
            array_push($tries, ...(strlen($code) <= 10 ? [$invoice, $bill] : [$bill, $invoice]));
        } elseif (preg_match(self::LETTERED, $code, $m)) {
            // Typed with a lower-case letter, or a T number on an invoice slip.
            $tries[] = ['invoice_number', 'I'.$m[1]];
            $tries[] = ['offline_reference', 'T'.$m[1]];
        }

        return array_values(array_unique($tries, SORT_REGULAR));
    }

    /** Every value a code may be in one of the two columns, for a whereIn. */
    public static function valuesFor(?string $code, string $column): array
    {
        return array_values(array_unique(array_map(
            fn (array $try): string => $try[1],
            array_filter(self::candidates($code), fn (array $try): bool => $try[0] === $column),
        )));
    }
}
