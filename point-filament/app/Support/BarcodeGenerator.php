<?php

namespace App\Support;

use Picqer\Barcode\BarcodeGenerator as PicqerGenerator;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Picqer\Barcode\BarcodeGeneratorSVG;
use Picqer\Barcode\Types\TypeCode128;
use Picqer\Barcode\Types\TypeEan13;
use RuntimeException;

/**
 * Thin wrapper around picqer/php-barcode-generator so the rest of the app
 * never imports the dependency directly.
 *
 * Product barcodes are CODE 128: it is the only symbology that accepts the
 * alphanumeric SKU-style values products are auto-assigned (a numeric-only
 * EAN/UPC would reject "JWL-GEN-001" outright).
 */
class BarcodeGenerator
{
    public const TYPE = PicqerGenerator::TYPE_CODE_128;

    /**
     * PNG bytes (for downloads / printing).
     */
    public function png(string $value, int $widthFactor = 6, int $height = 40): string
    {
        $this->assertEncodable($value);

        return (new BarcodeGeneratorPNG)->getBarcode($value, self::TYPE, $widthFactor, $height);
    }

    /**
     * Inline SVG markup (for <img> previews — crisp at any size).
     */
    public function svg(string $value, int $widthFactor = 6, int $height = 30): string
    {
        $this->assertEncodable($value);

        return (new BarcodeGeneratorSVG)->getBarcode($value, self::TYPE, $widthFactor, $height);
    }

    /**
     * SVG for a thermal label printer, every bar a whole number of dots wide.
     *
     * A printhead cannot print part of a dot. Stretch a barcode to a fixed
     * width and one bar rounds up where its twin rounds down, until a scanner
     * can no longer tell a thin bar from a thick one. So the width follows the
     * code here: the most dots per bar that still fit in `$maxWidth`. Only a
     * code too long for even one dot per bar is squeezed to fit.
     *
     * The drawing is always `$maxWidth` wide with the bars centred in it, so
     * every code starts from the same point on the label and the bars land on
     * the printer's dots rather than between them.
     *
     * A maker's 13-digit barcode is drawn as the EAN-13 it is, which takes a
     * quarter less room than CODE 128 and scans to the same digits.
     *
     * @param  float  $maxWidth  in mm
     * @param  float  $height  in mm
     */
    public function svgForPrinter(string $value, float $maxWidth, float $height, int $dotsPerMm): string
    {
        $this->assertEncodable($value);

        $barcode = (self::isEan13($value) ? new TypeEan13 : new TypeCode128)->getBarcode($value);

        $modules = $barcode->getWidth();
        $maxDots = (int) floor($maxWidth * $dotsPerMm);
        $barDots = intdiv($maxDots, $modules) ?: $maxDots / $modules;
        $left = intdiv($maxDots - (int) round($modules * $barDots), 2);

        // Browsers snap an SVG's box to whole CSS pixels and scale the drawing
        // to match, which would undo the sizing. So the box is whole pixels to
        // begin with, and the bars are placed inside it in printer dots.
        $pxPerMm = 96 / 25.4;
        $boxWidth = (int) ceil($maxWidth * $pxPerMm);
        $boxHeight = (int) round($height * $pxPerMm);

        $path = '';
        $x = $left;
        foreach ($barcode->getBars() as $bar) {
            $width = round($bar->getWidth() * $barDots, 3);
            if ($bar->isBar()) {
                $path .= "M{$x} 0h{$width}v1h-{$width}z";
            }
            $x = round($x + $width, 3);
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %.5F 1" preserveAspectRatio="none" shape-rendering="crispEdges"><path fill="#000" d="%s"/></svg>',
            $boxWidth,
            $boxHeight,
            $boxWidth / $pxPerMm * $dotsPerMm,
            $path,
        );
    }

    /**
     * A real EAN-13: 13 digits whose last is the right check digit. One that
     * starts with 0 is a UPC-A, which many scanners send without that 0, so it
     * stays CODE 128 to keep scanning as the code on file.
     */
    private static function isEan13(string $value): bool
    {
        if (preg_match('/^[1-9]\d{12}$/D', $value) !== 1) {
            return false;
        }

        $sum = 0;
        foreach (str_split(substr($value, 0, 12)) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10 === (int) $value[12];
    }

    /**
     * SVG for thermal receipts with taller height.
     */
    public static function svgForReceipt(string $value, int $widthFactor = 6, int $height = 80): string
    {
        if (blank($value)) {
            throw new RuntimeException('Cannot render a barcode for an empty value.');
        }

        return (new BarcodeGeneratorSVG)->getBarcode($value, self::TYPE, $widthFactor, $height);
    }

    /**
     * @return array{content-type: string, bytes: string}
     */
    public function render(string $value, string $format, ?int $widthFactor = null, ?int $height = null): array
    {
        if ($format === 'svg') {
            return [
                'content-type' => 'image/svg+xml',
                'bytes' => $this->svg($value, $widthFactor ?? 2, $height ?? 30),
            ];
        }

        return [
            'content-type' => 'image/png',
            'bytes' => $this->png($value, $widthFactor ?? 2, $height ?? 40),
        ];
    }

    private function assertEncodable(string $value): void
    {
        if (blank($value)) {
            throw new RuntimeException('Cannot render a barcode for an empty value.');
        }
    }
}
