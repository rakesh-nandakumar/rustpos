<?php

require __DIR__.'/../boot-point-filament.php';

[, $root, $database, $private, $action] = array_pad($argv, 5, '');
$arguments = array_slice($argv, 5);
if (! str_starts_with($database, 'rustpos_transfer_')) {
    fwrite(STDERR, "refusing: the database must be a rustpos_transfer_ one\n");
    exit(64);
}

foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'mysql',
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => getenv('DB_PORT') ?: '3307',
    'DB_DATABASE' => $database,
    'DB_USERNAME' => 'root',
    'DB_PASSWORD' => '',
    'CACHE_STORE' => 'database',
    'QUEUE_CONNECTION' => 'sync',
    'SESSION_DRIVER' => 'array',
    'LOG_CHANNEL' => 'stderr',
] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$app = boot_point_filament($root);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['filesystems.disks.local.root' => $private, 'database.connections.mysql.database' => $database]);
Illuminate\Support\Facades\Storage::forgetDisk('local');
Illuminate\Support\Facades\DB::purge('mysql');
if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== $database) {
    fwrite(STDERR, "refusing: connected to another database\n");
    exit(64);
}

use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Services\Tenancy\DatabaseTransfer\SqlArchive;
use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseService;
use App\Services\Tenancy\DatabaseTransfer\TestServerMigrationService;
use App\Services\Tenancy\DatabaseTransfer\TransferSchema;

$service = app(TenantDatabaseService::class);
try {
    $result = match ($action) {
        'fingerprint' => ['fingerprint' => (new TransferSchema)->fingerprint()],
        'export' => (function () use ($service, $arguments, $private) {
            $backup = $service->export(Tenant::findOrFail((int) $arguments[0]), CentralAdmin::findOrFail(1));
            copy($private.'/'.$backup->path, $arguments[1]);

            return ['rows' => array_sum($backup->summary), 'bytes' => $backup->bytes];
        })(),
        'inspect' => $service->inspect((string) file_get_contents($arguments[0])),
        'import' => (function () use ($service, $arguments) {
            $backup = $service->import(Tenant::findOrFail((int) $arguments[0]), (string) file_get_contents($arguments[1]), CentralAdmin::findOrFail(1));

            return ['backup' => $backup?->status];
        })(),
        'visvams-refresh' => app(App\Services\VisvamsCatalogueRefresh::class)->run([(int) $arguments[0]]),
        'visvams-import' => app(App\Services\VisvamsInventoryImport::class)->run([(int) $arguments[0]]),
        'migrate' => (function () use ($arguments) {
            config(['database.connections.test_instance' => ['database' => $arguments[1]] + config('database.connections.mysql')]);

            return app(TestServerMigrationService::class)->migrate(Tenant::findOrFail((int) $arguments[0]));
        })(),
    };
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getPrevious()?->getMessage()."\n");
    exit(1);
}

echo "\n".json_encode($result)."\n";
