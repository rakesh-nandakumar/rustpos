<?php

namespace App\Jobs;

use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseExportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ExportTenantDatabase implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public string $exportId) {}

    public function handle(TenantDatabaseExportService $exports): void
    {
        $exports->run($this->exportId);
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantDatabaseExportService::class)->failed($this->exportId);
    }
}
