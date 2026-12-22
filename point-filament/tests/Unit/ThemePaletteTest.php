<?php

use App\Support\Theme\ThemePalette;
use App\Support\Theme\ThemePresets;
use Filament\Support\Colors\Color;
use Filament\Support\View\Components\ColorMaps\ButtonComponentColorMap;

/**
 * Contrast guarantees for the 30-preset theme engine.
 *
 * These tests deliberately drive Filament's OWN resolver
 * (ButtonComponentColorMap, configured exactly as ButtonComponent::getColorMap()
 * configures it) over each preset's registered ramp, rather than reimplementing
 * the contrast walk here. The framework picks button label colours in PHP at
 * render time, so the only assertion worth making is the one the framework will
 * actually act on — a reimplementation could agree with itself while the real
 * shell renders white-on-pale.
 *
 * This is the regression net for the bug where the theme engine was dormant:
 * ->colors() was evaluated before IdentifyTenant bound a tenant, so every
 * tenant got the default palette and no preset was ever exercised end to end.
 */

/** Filament's own candidate set, from ButtonComponent::getColorMap(). */
function buttonColorMap(array $palette): array
{
    return ButtonComponentColorMap::make($palette)
        ->minContrastRatio(Color::WCAG_AA_TEXT)
        ->lightBackground(bg: 600, hover: 500)
        ->lightBackground(bg: 400, hover: 300, alternateHover: 500)
        ->darkBackground(bg: 600, hover: 500, alternateHover: 700)
        ->get();
}

/** Shade 0 is Filament's sentinel for plain white. */
function shadeColor(array $palette, int $shade): string
{
    return $shade === 0 ? 'oklch(1 0 0)' : $palette[$shade];
}

dataset('presets', fn () => collect(ThemePresets::keys())
    ->mapWithKeys(fn (string $key): array => [$key => [$key]])
    ->all());

it('renders every preset button label at WCAG AA in both modes', function (string $key) {
    $palette = ThemePalette::filamentPrimary(ThemePresets::spec($key));
    $map = buttonColorMap($palette);

    foreach ([['bg', 'text'], ['dark:bg', 'dark:text']] as [$bgSlot, $textSlot]) {
        $ratio = Color::calculateContrastRatio(
            $palette[$map[$bgSlot]],
            shadeColor($palette, $map[$textSlot]),
        );

        expect($ratio)->toBeGreaterThanOrEqual(
            Color::WCAG_AA_TEXT,
            "{$key}: {$bgSlot} {$map[$bgSlot]} vs {$textSlot} {$map[$textSlot]}",
        );
    }
})->with('presets');

/**
 * The Master Control live preview paints its primary button from --primary,
 * which sits at the 600 stop's lightness, so a tenant button that renders on a
 * lighter stop looks paler than the preview the landlord picked it from.
 *
 * Filament only moves off 600 when the (bg 600, hover 500) candidate is
 * rejected, which happens when shade 500 earns a dark label. That is why the
 * deeper 950 travel is applied to PALE presets only
 * ({@see ThemePalette::RAMP_SHADES_PALE_950}): deepening every preset's 950 also
 * gives mid-tone 500 stops a dark label, and 16 of the 30 presets would drop to
 * the paler (bg 400, hover 300) fallback.
 *
 * Lavender Haze is listed as a known, pre-existing exception rather than being
 * silently tolerated — its 500 stop (L 0.625) takes a dark label on its own
 * merits, at the uniform 0.75 travel too, so it is not a regression from the
 * pale-preset fix.
 */
it('renders on the 600 stop unless the preset is genuinely pale', function (string $key) {
    $palette = ThemePalette::filamentPrimary(ThemePresets::spec($key));

    $carriesWhite = Color::calculateContrastRatio($palette[600], 'oklch(1 0 0)') >= Color::WCAG_AA_TEXT;

    if (! $carriesWhite) {
        // Amber Glow, Mint Fresh, Sky Breeze, Cyan Electric: too pale for a
        // white label, so a lighter background with a dark label is correct.
        expect(buttonColorMap($palette)['text'])->not->toBe(0);

        return;
    }

    if ($key === 'lavender-haze') {
        expect(buttonColorMap($palette)['bg'])->toBe(400);

        return;
    }

    expect(buttonColorMap($palette)['bg'])->toBe(600);
})->with('presets');

it('generates a monotonic ramp, darkest at 950', function (string $key) {
    $palette = ThemePalette::filamentPrimary(ThemePresets::spec($key));

    // Same parse Filament's own Color::convertToRgb() uses on these values.
    $lightness = array_map(function (string $color): float {
        $parsed = sscanf($color, 'oklch(%f %f %f)');

        expect($parsed[0] ?? null)->toBeFloat("unparseable ramp stop: {$color}");

        return (float) $parsed[0];
    }, $palette);

    $descending = $lightness;
    rsort($descending);

    expect(array_values($lightness))->toBe($descending, "{$key}: ramp doubles back");
})->with('presets');

it('keeps light-mode body text and dark-mode surfaces legible', function (string $key) {
    $gray = ThemePalette::filamentGray(ThemePresets::spec($key));

    // gray-950 is body text over the gray-50 page in light mode, and the page
    // itself in dark mode — one ramp serving both roles is all Filament allows.
    expect(Color::calculateContrastRatio($gray[50], $gray[950]))
        ->toBeGreaterThanOrEqual(Color::WCAG_AA_TEXT, "{$key}: light body text");

    expect(Color::calculateContrastRatio($gray[950], $gray[50]))
        ->toBeGreaterThanOrEqual(7.0, "{$key}: dark body text");
})->with('presets');

it('gives visually distinct brand colours to the neutral presets', function () {
    $stops = collect(['graphite-mono', 'warm-stone', 'charcoal-ink'])
        ->map(fn (string $key): string => ThemePalette::filamentPrimary(ThemePresets::spec($key))[600]);

    expect($stops->unique())->toHaveCount(3);
});
