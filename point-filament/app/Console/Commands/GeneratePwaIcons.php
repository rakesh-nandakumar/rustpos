<?php

namespace App\Console\Commands;

use App\Support\Pwa\PwaIcons;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Builds the platform's own app icons into public/images/pwa — used by Master
 * Control, by every workspace without a logo, and wherever the server cannot
 * draw a tenant's icon (no GD). Commit the output: production never needs GD
 * for these.
 *
 * The default source is the "V" mark cut from the Vellix Point logo; the full
 * wordmark is unreadable at launcher sizes.
 *
 *   php artisan pwa:icons
 *   php artisan pwa:icons --source=path/to/square-mark.png --crop=
 *
 * Without GD enabled in php.ini: php -d extension=gd artisan pwa:icons
 */
class GeneratePwaIcons extends Command
{
    protected $signature = 'pwa:icons
        {--source=public/images/vellix-point-logo.png : Image to draw the icons from, relative to the project root}
        {--crop=0,0,240,325 : x,y,width,height of the region to use; pass an empty value to use the whole image}
        {--background= : Tile colour (defaults to pwa.background_color)}';

    protected $description = 'Generate the platform PWA icons in public/images/pwa';

    public function handle(): int
    {
        if (! PwaIcons::canRender()) {
            $this->components->error('The GD extension is required. Run: php -d extension=gd artisan pwa:icons');

            return self::FAILURE;
        }

        $source = base_path((string) $this->option('source'));

        if (! is_file($source)) {
            $this->components->error("Source image not found: {$source}");

            return self::FAILURE;
        }

        $crop = null;
        $cropOption = trim((string) $this->option('crop'));

        if ($cropOption !== '') {
            $parts = array_map('intval', explode(',', $cropOption));

            if (count($parts) !== 4) {
                $this->components->error('--crop takes four numbers: x,y,width,height');

                return self::FAILURE;
            }

            $crop = $parts;
        }

        $background = (string) ($this->option('background') ?: config('pwa.background_color', '#ffffff'));
        $bytes = (string) file_get_contents($source);

        File::ensureDirectoryExists(public_path('images/pwa'));

        foreach (PwaIcons::VARIANTS as $variant) {
            foreach (PwaIcons::SIZES as $size) {
                $png = PwaIcons::render($bytes, $size, $variant, $background, $crop);

                if ($png === null) {
                    $this->components->error("Could not decode {$source}.");

                    return self::FAILURE;
                }

                $target = public_path(PwaIcons::platformPath($variant, $size));
                File::put($target, $png);
                $this->components->task(PwaIcons::platformPath($variant, $size));
            }
        }

        // Browsers probe the site root for this one regardless of the <link>.
        File::copy(public_path(PwaIcons::platformPath('icon', 180)), public_path('apple-touch-icon.png'));
        $this->components->task('apple-touch-icon.png');

        // A tenant's rendered icons are cached on disk; drop them so a change
        // to the drawing (or this run's background) reaches them too.
        File::deleteDirectory(storage_path('app/pwa-icons'));

        $this->components->info('PWA icons generated.');

        return self::SUCCESS;
    }
}
