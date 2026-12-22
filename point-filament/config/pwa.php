<?php

/*
|--------------------------------------------------------------------------
| Progressive Web App
|--------------------------------------------------------------------------
|
| Makes both panels installable as an app ("Add to Home Screen" / "Install
| app") and lets them be wrapped for the app stores. Every tenant workspace
| gets its own manifest — its own name, theme colour and icon, scoped to its
| own /<workspace>/ path — so a shop that installs its workspace sees its own
| brand on the home screen, not the platform's. See docs/pwa.md.
|
*/

return [

    // Master switch. Off removes the manifest link, the service worker
    // registration and the install button from every page (the routes stay
    // and keep answering, so already-installed apps are not broken mid-shift).
    'enabled' => (bool) env('PWA_ENABLED', true),

    // The splash screen / window background while the app starts.
    'background_color' => env('PWA_BACKGROUND_COLOR', '#ffffff'),

    // Used for Master Control, and for a tenant whose theme cannot be read.
    'theme_color' => env('PWA_THEME_COLOR', '#0f172a'),

    // Shown in install dialogs and app store listings generated from the manifest.
    'description' => env('PWA_DESCRIPTION', 'Point of sale, inventory, sales and purchasing for your business.'),

    /*
    |--------------------------------------------------------------------------
    | Android app (Trusted Web Activity)
    |--------------------------------------------------------------------------
    |
    | When the app is wrapped for Google Play (Bubblewrap or PWABuilder), Android
    | only hides the browser bar if this site vouches for the app through
    | /.well-known/assetlinks.json. List the package name(s) and the SHA-256
    | fingerprint(s) of the signing key(s) — the Play App Signing key AND your
    | upload key — comma-separated. Empty serves an empty list.
    |
    */

    'android' => [
        'package_names' => array_values(array_filter(array_map('trim', explode(',', (string) env('PWA_ANDROID_PACKAGE_NAMES', ''))))),
        'sha256_cert_fingerprints' => array_values(array_filter(array_map('trim', explode(',', (string) env('PWA_ANDROID_SHA256_FINGERPRINTS', ''))))),
    ],

];
