<?php

namespace App\Support\Cheque;

/**
 * A cheque's amount written out: "One Million Two Hundred Fifty Thousand and
 * Cents Fifty Only". Millions, not lakhs, to agree with the figures beside it
 * (1,250,000.50); "Rupees" is already printed on the leaf.
 *
 * Worked from the decimal string, never a float: the words and the figures on a
 * cheque must not be able to disagree by a cent. resources/js/cheque-writer.js
 * does the same for the live preview, and its tests hold the two together.
 */
final class AmountInWords
{
    private const UNITS = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];

    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    private const SCALES = [1_000_000_000 => 'Billion', 1_000_000 => 'Million', 1_000 => 'Thousand', 1 => ''];

    /** @param  string  $amount  a plain decimal with up to two places, e.g. "1250.50" */
    public static function make(string $amount): string
    {
        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $amount)) {
            throw new \InvalidArgumentException("Not a cheque amount: {$amount}");
        }

        [$rupees, $cents] = array_pad(explode('.', $amount), 2, '');
        $rupees = (int) $rupees;
        $cents = (int) str_pad($cents, 2, '0');

        $parts = [];
        if ($rupees > 0) {
            $parts[] = self::whole($rupees);
        }
        if ($cents > 0) {
            $parts[] = 'Cents '.self::belowThousand($cents);
        }

        return ($parts === [] ? 'Zero' : implode(' and ', $parts)).' Only';
    }

    private static function whole(int $number): string
    {
        $words = [];
        foreach (self::SCALES as $size => $name) {
            $count = intdiv($number, $size);
            $number %= $size;
            if ($count > 0) {
                $words[] = trim(self::belowThousand($count).' '.$name);
            }
        }

        return implode(' ', $words);
    }

    private static function belowThousand(int $number): string
    {
        $words = [];
        if ($number >= 100) {
            $words[] = self::UNITS[intdiv($number, 100)].' Hundred';
            $number %= 100;
        }
        if ($number >= 20) {
            $words[] = self::TENS[intdiv($number, 10)];
            $number %= 10;
        }
        if ($number > 0) {
            $words[] = self::UNITS[$number];
        }

        return implode(' ', $words);
    }
}
