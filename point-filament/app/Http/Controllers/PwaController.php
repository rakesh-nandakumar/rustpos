<?php

namespace App\Http\Controllers;

use App\Support\Pwa\PwaIcons;
use App\Support\Pwa\PwaManifest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The public endpoints that make the panels installable as an app.
 *
 * All three are reachable without signing in, deliberately: browsers fetch
 * the manifest and its icons without cookies, and Android's app verifier
 * fetches assetlinks.json from Google's servers. None of them reveals more
 * than a workspace's login page already shows (its name, colour and logo).
 */
class PwaController extends Controller
{
    public function manifest(PwaManifest $pwa): JsonResponse
    {
        return response()
            ->json($pwa->manifest(), 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            ->header('Content-Type', 'application/manifest+json')
            // Short: a renamed shop or new theme should reach installed apps
            // the next time the browser re-checks, not next month.
            ->header('Cache-Control', 'private, max-age=600');
    }

    /**
     * One of the workspace's own icons, drawn from its logo. Route parameters
     * are read by name: in path mode {workspace} comes first and would land in
     * a positional argument.
     */
    public function icon(Request $request, PwaManifest $pwa): BinaryFileResponse|RedirectResponse
    {
        $variant = (string) $request->route('variant');
        $size = (int) $request->route('size');

        abort_unless(PwaIcons::isValid($variant, $size), 404);

        $file = $pwa->tenantIconFile($variant, $size);

        if ($file === null) {
            return redirect()->to(asset(PwaIcons::platformPath($variant, $size)));
        }

        return response()->file($file, [
            'Content-Type' => 'image/png',
            // The manifest links each icon with ?v=<logo hash>, so a new logo is
            // a new URL and this can be cached hard.
            'Cache-Control' => 'public, max-age=2592000, immutable',
        ]);
    }

    /**
     * Digital Asset Links: lets the Android app built from this PWA (a Trusted
     * Web Activity) open this site full-screen, with no browser bar.
     */
    public function assetLinks(): JsonResponse
    {
        $packages = (array) config('pwa.android.package_names', []);
        $fingerprints = (array) config('pwa.android.sha256_cert_fingerprints', []);

        $statements = $fingerprints === [] ? [] : array_map(fn (string $package): array => [
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => $package,
                'sha256_cert_fingerprints' => array_values($fingerprints),
            ],
        ], $packages);

        return response()
            ->json($statements, 200, [], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
            ->header('Cache-Control', 'public, max-age=3600');
    }
}
