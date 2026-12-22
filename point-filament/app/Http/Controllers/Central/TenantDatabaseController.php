<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\TenantDatabaseBackup;
use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseService;
use App\Services\Tenancy\DatabaseTransfer\TransferException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TenantDatabaseController extends Controller
{
    public function download(TenantDatabaseBackup $backup, TenantDatabaseService $service): StreamedResponse
    {
        try {
            return $service->download($backup);
        } catch (TransferException $e) {
            abort(409, $e->getMessage());
        }
    }
}
