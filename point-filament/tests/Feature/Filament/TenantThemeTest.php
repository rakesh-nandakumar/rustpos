<?php

use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Services\CurrentContext;
use App\Support\Theme\ThemePalette;
use App\Support\Theme\ThemePresets;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Support\Facades\Cache;

/**
 * The tenant panel actually WEARS the saved preset.
 *
 * Regression net for the original bug, and it deliberately asserts against a
 * rendered response rather than against the palette maths. The theme engine was
 * correct in isolation the whole time — it was simply never reached, because
 * Panel::boot() evaluates ->colors() EAGERLY and is driven by the SetUpPanel
 * middleware, which Filament places ahead of this panel's own IdentifyTenant.
 * CurrentContext::tenant() was therefore null at registration time and every
 * tenant silently got the default palette. A unit test over ThemePalette would
 * have passed happily throughout.
 *
 * Two details make these tests able to fail on that bug, and both are easy to
 * lose in a refactor:
 *
 *  - The tenant is FORGOTTEN before the request. tests/Pest.php binds one in a
 *    global beforeEach, which would let even the eager version read the right
 *    tenant and pass. Only the middleware may bind it here, so the ordering is
 *    genuinely exercised.
 *  - One preset per test. ColorManager is a *scoped* binding whose getColors()
 *    memoises into $cachedColors; several requests inside one test method would
 *    all read the first resolution. (Production is unaffected: scoped bindings
 *    are rebuilt per request, and flushed per request under Octane.)
 */
function renderTenantLoginWithPreset(string $preset): string
{
    $tenant = currentTestTenant();

    $tenant->settingsRow()->updateOrCreate([], TenantSetting::flatten([
        'theme' => ['preset' => $preset],
    ]));

    // EditTenant flushes this key on save; the panel reads through it.
    Cache::forget(Tenant::settingsCacheKey($tenant->id));

    // Resolved before forgetting, since tenantUrl() reads CurrentContext.
    $url = tenantUrl('/app/login');

    // Let IdentifyTenant be the only thing that binds the tenant.
    app(CurrentContext::class)->forgetTenant();

    return test()->get($url)->assertOk()->getContent();
}

it('serves the saved preset, not the default palette', function (string $preset) {
    $html = renderTenantLoginWithPreset($preset);

    $expected = ThemePalette::filamentPrimary(ThemePresets::spec($preset))[600];
    $default = ThemePalette::filamentPrimary(ThemePresets::spec(ThemePresets::DEFAULT_KEY))[600];

    // The 600 stop is the brand anchor: if the preset reached the browser at
    // all, this literal is among the emitted custom properties.
    expect($html)->toContain($expected)
        ->and($expected)->not->toBe($default);

    // The precise shape of the original failure — every tenant served the
    // default regardless of what was saved.
    expect($html)->not->toContain($default);
})->with(['amber-glow', 'charcoal-ink', 'forest-pine']);

it('registers the saved preset with Filament, so components resolve it', function () {
    renderTenantLoginWithPreset('forest-pine');

    // FilamentColor is what every button, badge and link resolves through, so a
    // preset that never lands here can never reach a component.
    expect(FilamentColor::getColor('primary')[600])
        ->toBe(ThemePalette::filamentPrimary(ThemePresets::spec('forest-pine'))[600]);
});

it('emits both colour modes and the sidebar treatment', function () {
    $html = renderTenantLoginWithPreset('charcoal-ink');

    // The shell toggles .dark on <html>, so a preset defining only :root would
    // leave dark mode unstyled.
    expect($html)->toContain(':root{')
        ->and($html)->toContain('.dark{')
        // Filament paints the sidebar from a fixed literal rather than a ramp
        // stop, so the preset's treatment survives only via these overrides.
        ->and($html)->toContain('.fi-sidebar');
});

it('falls back to the default preset when the saved key is stale', function () {
    $html = renderTenantLoginWithPreset('a-preset-that-no-longer-exists');

    expect($html)->toContain(
        ThemePalette::filamentPrimary(ThemePresets::spec(ThemePresets::DEFAULT_KEY))[600],
    );
});
