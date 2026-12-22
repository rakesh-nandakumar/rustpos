<?php

use App\Support\BarcodeGenerator;

it('renders a CODE 128 PNG for an alphanumeric value', function (): void {
    $png = app(BarcodeGenerator::class)->png('JWL-GEN-001');

    // PNG magic bytes.
    expect($png)->toStartWith("\x89PNG\r\n\x1a\n");
});

it('renders SVG markup for an alphanumeric value', function (): void {
    $svg = app(BarcodeGenerator::class)->svg('JWL-GEN-001');

    expect($svg)->toContain('<svg');
    expect($svg)->toContain('<desc>JWL-GEN-001</desc>');
});

it('exposes content-type aware render output', function (): void {
    $generator = app(BarcodeGenerator::class);

    expect($generator->render('JWL-GEN-001', 'svg'))->toMatchArray([
        'content-type' => 'image/svg+xml',
    ]);
    expect($generator->render('JWL-GEN-001', 'png'))->toMatchArray([
        'content-type' => 'image/png',
    ]);
});

it('rejects an empty value', function (): void {
    app(BarcodeGenerator::class)->png('');
})->throws(RuntimeException::class, 'Cannot render a barcode for an empty value.');

/** Each bar of a printer SVG as [left, width], in printer dots. */
function printerBars(string $svg): array
{
    preg_match_all('/M([\d.]+) 0h([\d.]+)/', $svg, $matches, PREG_SET_ORDER);

    return array_map(fn (array $bar): array => [(float) $bar[1], (float) $bar[2]], $matches);
}

it('prints every bar as whole printer dots, centred in the space given', function (string $code, int $dots, int $modules): void {
    $bars = printerBars(app(BarcodeGenerator::class)->svgForPrinter($code, 28, 4, 8));

    foreach ($bars as [$left, $width]) {
        expect(fmod($left, 1))->toBe(0.0)
            ->and(fmod($width, $dots))->toBe(0.0);
    }

    [$lastLeft, $lastWidth] = end($bars);
    $left = $bars[0][0];

    expect($lastLeft + $lastWidth - $left)->toBe((float) $modules * $dots)
        ->and($left)->toBe((float) intdiv(28 * 8 - $modules * $dots, 2));
})->with([
    'a short code' => ['VB1', 3, 68],
    'a series code' => ['STA250', 2, 101],
    'a maker\'s barcode, as EAN-13' => ['4791234567891', 2, 95],
    'a wrong check digit stays CODE 128' => ['4791234567890', 1, 123],
    'a leading zero stays CODE 128' => ['0043917002385', 1, 123],
]);

it('squeezes a code too long for whole dots instead of cutting it off', function (): void {
    $bars = printerBars(app(BarcodeGenerator::class)->svgForPrinter(str_repeat('LONGCODE-', 4), 28, 4, 8));
    [$left, $width] = end($bars);

    expect($bars[0][0])->toBe(0.0)
        ->and($left + $width)->toEqualWithDelta(28 * 8, 1);
});

it('sizes the printer SVG in whole CSS pixels, so no browser rescales it', function (): void {
    expect(app(BarcodeGenerator::class)->svgForPrinter('STA250', 28, 4, 8))
        ->toContain('width="106" height="15"')
        ->toContain('fill="#000"');
});
