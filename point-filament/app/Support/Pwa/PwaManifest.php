<?php

namespace App\Support\Pwa;

use App\Models\Central\Tenant;
use App\Providers\Filament\TenantPanelProvider;
use App\Services\CurrentContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * The web app manifest — what a phone or desktop reads to install this site as
 * an app — for whichever panel the current request belongs to.
 *
 * A tenant workspace is its own app: named after the shop (branding app name,
 * else invoice business name), coloured with its theme, iconed with its logo,
 * and scoped to "/<workspace>/" so two workspaces installed on one device stay
 * two separate apps. Master Control is a third, platform-branded app.
 *
 * Everything here is resolved per request off {@see CurrentContext}, which
 * IdentifyTenant has bound by the time a panel page or the manifest route
 * asks — the same lazy reading the panels' own brandName()/brandLogo() use.
 */
final class PwaManifest
{
    public function __construct(private readonly CurrentContext $context) {}

    public static function enabled(): bool
    {
        return (bool) config('pwa.enabled', true);
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return $this->tenant() !== null ? $this->tenantManifest() : $this->centralManifest();
    }

    /**
     * What the <head> of a panel page needs to point at this manifest and to
     * dress the browser / iOS chrome to match.
     *
     * @return array{manifest: string, theme_color: string, name: string, short_name: string, apple_icon: string}
     */
    public function head(): array
    {
        $tenant = $this->tenant();

        return [
            'manifest' => $tenant !== null && $this->pathMode()
                ? route('pwa.manifest')
                : route('filament.central.pwa.manifest'),
            'theme_color' => $this->themeColor(),
            'name' => $this->name(),
            'short_name' => $this->shortName(),
            'apple_icon' => $this->iconUrl('icon', 180),
        ];
    }

    /**
     * The cached PNG for one of this tenant's icons, rendered on first request
     * — or null when there is no tenant logo, no GD, or the logo cannot be
     * read, in which case the platform icon stands in.
     */
    public function tenantIconFile(string $variant, int $size): ?string
    {
        $logo = $this->tenantLogo();

        if ($logo === null || ! PwaIcons::canRender() || ! PwaIcons::isValid($variant, $size)) {
            return null;
        }

        $file = storage_path('app/pwa-icons/'.$this->logoHash($logo)."-{$variant}-{$size}.png");

        if (is_file($file)) {
            return $file;
        }

        $source = PwaIcons::fetch($logo);
        $png = $source !== null ? PwaIcons::render($source, $size, $variant, (string) config('pwa.background_color', '#ffffff')) : null;

        if ($png === null) {
            return null;
        }

        File::ensureDirectoryExists(dirname($file));

        // Write-then-rename: two devices installing at once never read half a file.
        $temp = $file.'.'.Str::random(8).'.tmp';
        File::put($temp, $png);
        File::move($temp, $file);

        return $file;
    }

    /** @return array<string, mixed> */
    private function tenantManifest(): array
    {
        $tenant = $this->tenant();
        $base = $this->pathMode() ? '/'.$tenant->slug : '';
        $start = url($base.'/app');

        return $this->baseManifest() + [
            'id' => $base.'/app',
            'name' => $this->name(),
            'short_name' => $this->shortName(),
            'start_url' => $start,
            // The workspace root, not /app/: invoice, GRN and till-report
            // print pages live beside the panel at /<workspace>/..., and must
            // open inside the app rather than bounce out to a browser tab.
            'scope' => url($base).'/',
            'icons' => $this->icons(),
            'shortcuts' => [
                [
                    'name' => 'POS Terminal',
                    'short_name' => 'POS',
                    'description' => 'Open the till and ring up a sale',
                    'url' => $start.'/pos',
                    'icons' => [['src' => $this->iconUrl('icon', 96), 'sizes' => '96x96', 'type' => 'image/png']],
                ],
                [
                    'name' => 'Dashboard',
                    'url' => $start,
                    'icons' => [['src' => $this->iconUrl('icon', 96), 'sizes' => '96x96', 'type' => 'image/png']],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function centralManifest(): array
    {
        $prefix = $this->pathMode() ? '/'.trim((string) config('tenancy.central_prefix'), '/') : '';
        $start = url($prefix === '' ? '/' : $prefix);

        return $this->baseManifest() + [
            'id' => $prefix === '' ? '/' : $prefix,
            'name' => $this->name(),
            'short_name' => $this->shortName(),
            'start_url' => $start,
            // "/admin", not "/admin/": Laravel answers the panel without the
            // trailing slash, and a start_url outside its own scope makes the
            // browser discard the scope entirely.
            'scope' => $prefix === '' ? url('/').'/' : $start,
            'icons' => $this->icons(),
        ];
    }

    /** @return array<string, mixed> */
    private function baseManifest(): array
    {
        return [
            'description' => (string) config('pwa.description'),
            'lang' => str_replace('_', '-', (string) app()->getLocale()),
            'dir' => 'ltr',
            'display' => 'standalone',
            'display_override' => ['standalone', 'minimal-ui'],
            'orientation' => 'any',
            'background_color' => (string) config('pwa.background_color', '#ffffff'),
            'theme_color' => $this->themeColor(),
            'categories' => ['business', 'productivity', 'finance'],
            'prefer_related_applications' => false,
            // Re-opening the app focuses the running window instead of
            // starting a second till next to the first.
            'launch_handler' => ['client_mode' => ['navigate-existing', 'auto']],
        ];
    }

    /** @return list<array<string, string>> */
    private function icons(): array
    {
        $icons = [];

        foreach (PwaIcons::VARIANTS as $variant) {
            foreach ([192, 512] as $size) {
                $icons[] = [
                    'src' => $this->iconUrl($variant, $size),
                    'sizes' => "{$size}x{$size}",
                    'type' => 'image/png',
                    'purpose' => $variant === 'maskable' ? 'maskable' : 'any',
                ];
            }
        }

        return $icons;
    }

    /**
     * A tenant with a logo gets its own icon (rendered on demand, versioned by
     * the logo so a new upload replaces the installed icon); everyone else
     * gets the pre-built platform icon.
     */
    private function iconUrl(string $variant, int $size): string
    {
        $logo = $this->tenantLogo();

        if ($logo !== null && PwaIcons::canRender()) {
            return route('pwa.icon', ['variant' => $variant, 'size' => $size, 'v' => $this->logoHash($logo)]);
        }

        return asset(PwaIcons::platformPath($variant, $size));
    }

    private function name(): string
    {
        if ($this->tenant() !== null) {
            return $this->safely(fn (): string => TenantPanelProvider::brandName(), (string) config('app.name'));
        }

        return trim(config('app.name').' Master Control');
    }

    /** Home-screen label: launchers truncate past ~12 characters. */
    private function shortName(): string
    {
        if ($this->tenant() === null) {
            return 'Master Control';
        }

        $name = $this->name();

        return mb_strlen($name) <= 12 ? $name : Str::before($name, ' ');
    }

    /**
     * The theme's brand colour (primary 600 — the shade the panel's buttons
     * are painted with) as hex, since manifest and <meta theme-color> readers
     * do not all understand the oklch() the theme engine emits.
     */
    private function themeColor(): string
    {
        $fallback = (string) config('pwa.theme_color', '#0f172a');

        if ($this->tenant() === null) {
            return $fallback;
        }

        return $this->safely(function () use ($fallback): string {
            $primary = TenantPanelProvider::currentTheme()->filamentColors()['primary'][600] ?? null;

            return is_string($primary) ? (self::cssColorToHex($primary) ?? $fallback) : $fallback;
        }, $fallback);
    }

    private function tenantLogo(): ?string
    {
        if ($this->tenant() === null) {
            return null;
        }

        $logo = $this->safely(fn (): ?string => TenantPanelProvider::brandLogo(), null);

        // GD reads raster images only; an SVG mark keeps the platform icon.
        if ($logo === null || preg_match('#\.svgz?($|\?)#i', $logo) === 1 || str_starts_with($logo, 'data:image/svg')) {
            return null;
        }

        return $logo;
    }

    /** Stable across signed/expiring query strings; changes when the logo does. */
    private function logoHash(string $logo): string
    {
        $key = str_starts_with($logo, 'data:') ? $logo : (string) strtok($logo, '?');

        return substr(md5($key.'|'.config('pwa.background_color').'|'.PwaIcons::RENDER_VERSION), 0, 12);
    }

    private function tenant(): ?Tenant
    {
        return $this->context->tenant();
    }

    private function pathMode(): bool
    {
        return config('tenancy.routing') === 'path';
    }

    /**
     * Branding is read from cache, settings and the storage bucket; a hiccup
     * in any of them must cost the tenant their custom name or colour on the
     * install prompt, not the page.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @param  T  $fallback
     * @return T
     */
    private function safely(callable $read, mixed $fallback): mixed
    {
        try {
            return $read() ?? $fallback;
        } catch (Throwable $e) {
            report($e);

            return $fallback;
        }
    }

    /** "#rrggbb" for a hex or oklch() CSS colour; null for anything else. */
    public static function cssColorToHex(string $color): ?string
    {
        $color = trim($color);

        if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $color) === 1) {
            return strtolower($color);
        }

        if (preg_match('/^oklch\(\s*([\d.]+)(%?)\s+([\d.]+)\s+([\d.]+)(?:deg)?\s*(?:\/\s*[\d.%]+\s*)?\)$/i', $color, $m) !== 1) {
            return null;
        }

        $l = (float) $m[1] / ($m[2] === '%' ? 100 : 1);
        $c = (float) $m[3];
        $h = deg2rad((float) $m[4]);

        // OKLCH -> OKLab -> linear sRGB (Björn Ottosson's matrices) -> sRGB.
        $a = $c * cos($h);
        $b = $c * sin($h);

        $lc = ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $mc = ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $sc = ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        $linear = [
            4.0767416621 * $lc - 3.3077115913 * $mc + 0.2309699292 * $sc,
            -1.2684380046 * $lc + 2.6097574011 * $mc - 0.3413193965 * $sc,
            -0.0041960863 * $lc - 0.7034186147 * $mc + 1.7076147010 * $sc,
        ];

        $hex = '#';

        foreach ($linear as $channel) {
            $channel = max(0.0, min(1.0, $channel));
            $srgb = $channel <= 0.0031308 ? 12.92 * $channel : 1.055 * ($channel ** (1 / 2.4)) - 0.055;
            $hex .= str_pad(dechex((int) round(max(0.0, min(1.0, $srgb)) * 255)), 2, '0', STR_PAD_LEFT);
        }

        return $hex;
    }
}
