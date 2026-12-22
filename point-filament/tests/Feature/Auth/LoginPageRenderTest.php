<?php

use App\Filament\Pages\Auth\Login;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Regression cover for the *rendered* login page.
 *
 * The rest of the login suite drives `authenticate()` directly, which never
 * exercises the page's `content()` schema — so a bug that left the form
 * invisible in a real browser passed every existing test.
 *
 * The original break: the Quick PIN Alpine scope was written inline into the
 * wrapper's `x-data` attribute, and Filament emits extra attributes with
 * `escape: false`. Laravel's ComponentAttributeBag::__toString() escapes `"`
 * as `\"` — JS escaping, not HTML — so the `"` in `meta[name="csrf-token"]`
 * terminated the attribute early. The browser handed Alpine a truncated
 * expression, Alpine fell back to an empty scope, and every `x-show` in the
 * wrapper (including `! pinPad` on the password form) hit a ReferenceError,
 * resolved to undefined, and got `display: none`.
 *
 * Two things are covered here, and the second matters more than the first:
 * that the specific truncation is gone, and that the password form no longer
 * depends on the PIN pad's scope resolving at all. Any Alpine failure in the
 * optional pad — a stripped script tag, a registration that lands after
 * `Alpine.start()`, a future refactor — used to lock every user out of a login
 * form that was sitting right there in the DOM. `$data.pinPad` reads the same
 * reactive scope but yields undefined instead of throwing when it is missing,
 * so the form fails open.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('renders the email and password fields', function (): void {
    $html = Livewire::test(Login::class)->assertOk()->html();

    expect($html)->toMatch('/wire:model[^=]*="data\.email"/')
        ->and($html)->toMatch('/wire:model[^=]*="data\.password"/')
        ->and($html)->toMatch('/<input\b(?=[^>]*wire:model[^=]*="data\.email")(?=[^>]*autocomplete="on")[^>]*>/s')
        ->and($html)->toMatch('/<input\b(?=[^>]*wire:model[^=]*="data\.password")(?=[^>]*autocomplete="current-password")[^>]*>/s');
});

it('drives the pin pad from a named Alpine component instead of an inline scope', function (): void {
    Livewire::test(Login::class)
        ->assertSeeHtml('x-data="quickPinLogin"')
        ->assertSeeHtml("Alpine.data('quickPinLogin'");
});

it('emits no x-data attribute that HTML parsing would truncate', function (): void {
    $html = Livewire::test(Login::class)->html();

    // `\"` inside an attribute value is the signature of the bug: valid JS
    // escaping, but in HTML the quote just closes the attribute.
    preg_match_all('/x-data="([^"]*)"/', $html, $matches);

    expect($matches[1])->not->toBeEmpty();

    foreach ($matches[1] as $expression) {
        expect($expression)->not->toContain('\\"');
    }
});

it('keeps the password form toggled by the pin pad, via a scope-safe reference', function (): void {
    // `$data.pinPad`, not `pinPad`: the toggle must still work, but a missing
    // scope has to leave the form visible rather than hide it.
    Livewire::test(Login::class)->assertSeeHtml('x-show="! $data.pinPad"');
});

it('never gates the password form on a bare Alpine reference', function (): void {
    $html = Livewire::test(Login::class)->html();

    // The `<form>` carrying the credential fields is the one element on this
    // page that must survive any Alpine breakage. A bare identifier in its
    // `x-show` throws a ReferenceError against an empty scope, which Alpine
    // resolves to undefined — i.e. hidden. Only `$data.`-prefixed reads and
    // literals are safe here.
    preg_match('/<form[^>]*\sx-show="([^"]*)"/', $html, $match);

    expect($match)->not->toBeEmpty('the password form should carry an x-show');
    expect($match[1])->not->toMatch('/(?<![$\w.])pinPad\b/');
});
