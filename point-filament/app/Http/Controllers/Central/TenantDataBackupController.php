<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDataPurge;
use App\Services\Tenancy\DataPurge\DataPurgeAudit;
use App\Services\Tenancy\DataPurge\PurgeBackup;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Hands a central admin the backup file of one data purge (Master Control →
 * tenant → Data → History). A plain route rather than a Livewire download so a
 * large backup streams from disk instead of travelling base64-encoded through
 * a component response. Every download is written to the tenant's audit trail
 * — the file holds customer personal data.
 */
class TenantDataBackupController extends Controller
{
    public function download(Tenant $tenant, TenantDataPurge $purge): BinaryFileResponse
    {
        abort_unless($purge->tenant_id === $tenant->id, 404);
        abort_unless($purge->backup_path !== null && PurgeBackup::exists($purge->backup_path), 404, 'This backup is no longer available.');

        /** @var CentralAdmin $admin */
        $admin = Auth::guard('central')->user();

        DataPurgeAudit::record(
            $tenant,
            $admin,
            'tenant.data_backup_downloaded',
            sprintf('Central admin %s downloaded the backup of purge %s.', $admin->email, $purge->uuid),
            ['purge' => $purge->uuid],
        );

        return response()->download(
            PurgeBackup::absolutePath($purge->backup_path),
            "purge-{$tenant->slug}-{$purge->uuid}.ndjson.gz",
        );
    }
}
