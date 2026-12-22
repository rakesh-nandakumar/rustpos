<?php

namespace App\Support\Pwa;

use GdImage;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Square app icons for the home screen, the app switcher and the splash
 * screen, drawn from any logo — wide wordmarks included — onto a solid tile.
 *
 * Two shapes, because the platforms crop differently:
 *
 *  - "icon"     (manifest purpose "any", and Apple's touch icon): the logo
 *               fills 80% of the tile. iOS paints a transparent icon black, so
 *               the tile is always opaque.
 *  - "maskable" (manifest purpose "maskable"): Android may cut the tile to a
 *               circle, squircle or teardrop; only the centre 80% circle is
 *               guaranteed to survive, so the logo sits within 60%.
 *
 * Rendering needs GD. Where the server has none, nothing here throws — the
 * callers fall back to the pre-built platform icons in public/images/pwa
 * (regenerate those with `php artisan pwa:icons`).
 */
final class PwaIcons
{
    /** @var list<int> */
    public const SIZES = [96, 180, 192, 512];

    /** @var list<string> */
    public const VARIANTS = ['icon', 'maskable'];

    /** Bump to re-render every cached tenant icon after a change to the drawing. */
    public const RENDER_VERSION = 1;

    /** A logo bigger than this is not a logo; refuse rather than exhaust memory. */
    private const MAX_SOURCE_BYTES = 8 * 1024 * 1024;

    public static function canRender(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatefromstring');
    }

    public static function isValid(string $variant, int $size): bool
    {
        return in_array($variant, self::VARIANTS, true) && in_array($size, self::SIZES, true);
    }

    /** The pre-built platform icon, relative to public/. */
    public static function platformPath(string $variant, int $size): string
    {
        return "images/pwa/{$variant}-{$size}.png";
    }

    /**
     * The PNG bytes of one square icon, or null when the source cannot be
     * decoded (an SVG, a corrupt upload) or GD is unavailable.
     *
     * @param  array{0: int, 1: int, 2: int, 3: int}|null  $crop  x, y, width, height of the region to use
     */
    public static function render(string $source, int $size, string $variant, string $background = '#ffffff', ?array $crop = null): ?string
    {
        if (! self::canRender() || $source === '') {
            return null;
        }

        $image = @imagecreatefromstring($source);

        if (! $image instanceof GdImage) {
            return null;
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        if ($crop !== null) {
            $cropped = imagecrop($image, ['x' => $crop[0], 'y' => $crop[1], 'width' => $crop[2], 'height' => $crop[3]]);

            if ($cropped instanceof GdImage) {
                $image = $cropped;
            }
        }

        [$x, $y, $width, $height] = self::contentBox($image);

        $canvas = imagecreatetruecolor($size, $size);
        imagealphablending($canvas, true);

        [$r, $g, $b] = self::rgb($background);
        imagefilledrectangle($canvas, 0, 0, $size - 1, $size - 1, imagecolorallocate($canvas, $r, $g, $b));

        $box = $size * ($variant === 'maskable' ? 0.60 : 0.80);
        $scale = min($box / $width, $box / $height);
        $drawWidth = max(1, (int) round($width * $scale));
        $drawHeight = max(1, (int) round($height * $scale));

        imagecopyresampled(
            $canvas,
            $image,
            intdiv($size - $drawWidth, 2),
            intdiv($size - $drawHeight, 2),
            $x,
            $y,
            $drawWidth,
            $drawHeight,
            $width,
            $height,
        );

        ob_start();
        imagepng($canvas, null, 9);

        return (string) ob_get_clean();
    }

    /**
     * The bytes behind a logo URL as the panels render it: an absolute URL on
     * the storage bucket, a root-relative path under public/, or a data: URI.
     * Null on anything unreachable or oversized — a missing tenant icon falls
     * back to the platform's, it never fails the request.
     */
    public static function fetch(string $url): ?string
    {
        try {
            if (str_starts_with($url, 'data:')) {
                $comma = strpos($url, ',');

                if ($comma === false) {
                    return null;
                }

                $meta = substr($url, 5, $comma - 5);
                $data = substr($url, $comma + 1);
                $bytes = str_contains($meta, ';base64') ? base64_decode($data, true) : rawurldecode($data);

                return is_string($bytes) && strlen($bytes) <= self::MAX_SOURCE_BYTES ? $bytes : null;
            }

            if (str_starts_with($url, '//')) {
                $url = 'https:'.$url;
            }

            if (str_starts_with($url, '/')) {
                return self::readPublicFile((string) parse_url($url, PHP_URL_PATH));
            }

            if (preg_match('#^https?://#i', $url) !== 1) {
                return null;
            }

            // The same host serving its own public/ file: read it off the disk
            // rather than making the server call itself over HTTP.
            if (parse_url($url, PHP_URL_HOST) === request()->getHost()) {
                $local = self::readPublicFile((string) parse_url($url, PHP_URL_PATH));

                if ($local !== null) {
                    return $local;
                }
            }

            $response = Http::timeout(5)->get($url);

            if (! $response->successful() || strlen($response->body()) > self::MAX_SOURCE_BYTES) {
                return null;
            }

            return $response->body();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** A #rgb / #rrggbb colour as [r, g, b]; white when unreadable. */
    public static function rgb(string $hex): array
    {
        $hex = ltrim(trim($hex), '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        if (preg_match('/^[0-9a-f]{6}$/i', $hex) !== 1) {
            return [255, 255, 255];
        }

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    private static function readPublicFile(string $path): ?string
    {
        $base = realpath(public_path());
        $file = realpath(public_path(ltrim(rawurldecode($path), '/')));

        if ($base === false || $file === false || ! str_starts_with($file, $base.DIRECTORY_SEPARATOR) || ! is_file($file)) {
            return null;
        }

        if (filesize($file) > self::MAX_SOURCE_BYTES) {
            return null;
        }

        $bytes = file_get_contents($file);

        return $bytes === false ? null : $bytes;
    }

    /**
     * The logo's bounding box once transparent and near-white margins are
     * trimmed, so a logo uploaded with generous padding still fills the tile.
     * Measured on a thumbnail (a 1600px upload is 2.5M pixels to walk in PHP)
     * and scaled back, with a pixel of slack so the edge is never clipped.
     *
     * @return array{0: int, 1: int, 2: int, 3: int} x, y, width, height
     */
    private static function contentBox(GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $full = [0, 0, $width, $height];

        $ratio = min(1, 200 / max($width, $height));
        $sampleWidth = max(1, (int) round($width * $ratio));
        $sampleHeight = max(1, (int) round($height * $ratio));

        $sample = imagecreatetruecolor($sampleWidth, $sampleHeight);
        imagealphablending($sample, false);
        imagesavealpha($sample, true);
        imagefill($sample, 0, 0, imagecolorallocatealpha($sample, 0, 0, 0, 127));
        imagecopyresampled($sample, $image, 0, 0, 0, 0, $sampleWidth, $sampleHeight, $width, $height);

        $minX = $sampleWidth;
        $minY = $sampleHeight;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $sampleHeight; $y++) {
            for ($x = 0; $x < $sampleWidth; $x++) {
                $color = imagecolorat($sample, $x, $y);
                $alpha = ($color >> 24) & 0x7F;
                $r = ($color >> 16) & 0xFF;
                $g = ($color >> 8) & 0xFF;
                $b = $color & 0xFF;

                if ($alpha > 100 || ($r > 240 && $g > 240 && $b > 240)) {
                    continue;
                }

                $minX = min($minX, $x);
                $minY = min($minY, $y);
                $maxX = max($maxX, $x);
                $maxY = max($maxY, $y);
            }
        }

        // Nothing but background (a white-on-transparent mark): use it whole.
        if ($maxX < 0) {
            return $full;
        }

        $x = max(0, (int) floor(($minX - 1) / $ratio));
        $y = max(0, (int) floor(($minY - 1) / $ratio));
        $right = min($width, (int) ceil(($maxX + 2) / $ratio));
        $bottom = min($height, (int) ceil(($maxY + 2) / $ratio));

        return [$x, $y, max(1, $right - $x), max(1, $bottom - $y)];
    }
}
