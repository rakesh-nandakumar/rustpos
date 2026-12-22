<?php

namespace App\Support\Invoice;

/**
 * The barcode printed on an invoice or bill: Code 128 of the number's digits
 * (InvoiceCode::barcode()), drawn as an inline SVG sized for a scanner.
 *
 * The till draws the same barcode in the browser, for the bill it prints the
 * instant a sale completes (invoiceBarcode() in
 * filament/partials/pos-outbox-script.blade.php). The two must give the same
 * markup; tests/JavaScript/invoice-barcode.test.mjs compares them.
 *
 * What makes it scan:
 *  - Code set C for digits, two per symbol, so the bars can be wide: a
 *    10-digit number is 90 modules instead of 145 in set B. An odd digit
 *    count ends with a switch to set B for the last digit; anything that is
 *    not all digits is set B.
 *  - Every module 0.375 mm, exactly 3 dots of a 203 dpi thermal printer.
 *    The old barcodes squeezed 145 modules into 34 mm, under two dots a
 *    module, which a thermal head smears into bars a scanner cannot read.
 *    A 10-digit number's bars are still 33.75 mm wide, as compact as before.
 *  - 10 modules of white either side (the quiet zone), 8 mm tall, and
 *    crisp edges, so a bar is never drawn grey at its edge.
 */
final class InvoiceBarcode
{
    /** Millimetres per module. */
    public const MODULE_MM = 0.375;

    public const HEIGHT_MM = 8;

    /** White modules either side. */
    public const QUIET = 10;

    private const START_B = 104;

    private const START_C = 105;

    private const CODE_B = 100;

    private const STOP = 106;

    /** Bar and space widths of each Code 128 value, 0–106. */
    public const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /** The barcode of an invoice or bill number, or '' when it has none. */
    public static function svg(?string $number): string
    {
        $code = InvoiceCode::barcode($number);

        return $code === '' ? '' : self::draw($code);
    }

    /**
     * Code 128 values for $code: start, data, check, stop.
     *
     * @return list<int>
     */
    public static function values(string $code): array
    {
        if (preg_match('/^\d{2,}$/', $code)) {
            $values = [self::START_C];
            $even = strlen($code) - strlen($code) % 2;
            foreach (str_split(substr($code, 0, $even), 2) as $pair) {
                $values[] = (int) $pair;
            }
            if ($even < strlen($code)) {
                $values[] = self::CODE_B;
                $values[] = ord($code[$even]) - 32;
            }
        } else {
            $values = [self::START_B];
            foreach (str_split($code) as $char) {
                $ord = ord($char);
                $values[] = $ord >= 32 && $ord <= 126 ? $ord - 32 : 0;
            }
        }

        $sum = $values[0];
        foreach (array_slice($values, 1) as $i => $value) {
            $sum += ($i + 1) * $value;
        }
        $values[] = $sum % 103;
        $values[] = self::STOP;

        return $values;
    }

    private static function draw(string $code): string
    {
        $x = self::QUIET;
        $rects = '';
        foreach (self::values($code) as $value) {
            $bar = true;
            foreach (str_split(self::PATTERNS[$value]) as $width) {
                if ($bar) {
                    $rects .= '<rect x="'.$x.'" y="0" width="'.$width.'" height="1"/>';
                }
                $x += (int) $width;
                $bar = ! $bar;
            }
        }
        $modules = $x + self::QUIET;
        $mm = self::mm($modules * self::MODULE_MM);
        $label = htmlspecialchars($code, ENT_QUOTES);

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$modules.' 1" preserveAspectRatio="none"'
            .' shape-rendering="crispEdges" fill="#000" role="img" aria-label="'.$label.'"'
            .' style="display:inline-block;vertical-align:top;background:#fff;width:'.$mm.'mm;max-width:100%;height:'.self::HEIGHT_MM.'mm;">'
            .$rects.'</svg>';
    }

    private static function mm(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
