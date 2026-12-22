<?php

use App\Support\Deployment\RetiredFiles;
use Illuminate\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->deployRoot = sys_get_temp_dir().'/vellix-retired-files-'.bin2hex(random_bytes(8));
    mkdir($this->deployRoot, 0777, true);
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->deployRoot);
});

it('removes retired code and discovery caches from an overlay deployment and can retry', function (): void {
    $preserved = [
        '.env',
        'app/Filament/Pages/Reports/GrossProfitReport.php',
        'resources/views/filament/pages/reports/gross-profit.blade.php',
        'storage/app/private/finance/recorded-attachment.pdf',
    ];
    $caches = ['bootstrap/cache/filament/panels/app.php', 'bootstrap/cache/filament/panels/central.php'];
    foreach ([...RetiredFiles::FILES, ...$caches, ...$preserved] as $path) {
        $target = $this->deployRoot.'/'.$path;
        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        file_put_contents($target, 'original content');
    }

    RetiredFiles::remove($this->deployRoot);
    RetiredFiles::remove($this->deployRoot);

    foreach ([...RetiredFiles::FILES, ...$caches] as $path) {
        expect(file_exists($this->deployRoot.'/'.$path))->toBeFalse();
    }
    foreach ($preserved as $path) {
        expect(file_get_contents($this->deployRoot.'/'.$path))->toBe('original content');
    }
});

it('does not delete any files present in the current source tree', function (): void {
    foreach (RetiredFiles::FILES as $path) {
        expect(file_exists(dirname(__DIR__, 2).'/'.$path))->toBeFalse($path.' has been reintroduced; remove it from the retirement list.');
    }
});

it('stops deployment when a retired path cannot be removed as a file', function (): void {
    $target = $this->deployRoot.'/app/Filament/Resources/FinancialPeriodResource.php';
    mkdir($target, 0777, true);

    expect(fn () => RetiredFiles::remove($this->deployRoot))
        ->toThrow(RuntimeException::class, 'Could not remove retired file: '.$target);
});
