<?php

namespace App\Http\Controllers;

use App\Services\AuditLog;
use App\Support\TenantDataMigrations;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;

/**
 * Browser-triggered equivalents of the deploy-time artisan commands, for
 * hosts without shell access. Both endpoints are idempotent, restricted to
 * an authenticated landlord admin (`auth:central` + the `central` guard
 * middleware — see routes/web.php) and answer with the raw command output
 * as plain text so the result can be read straight off the page.
 */
class MaintenanceController extends Controller
{
    /**
     * Run pending database migrations (`php artisan migrate --force`).
     */
    public function migrate(): Response
    {
        // begin tr
        Artisan::call('migrate', ['--force' => true]);
        $output = Artisan::output();

        AuditLog::record('maintenance.migrated', description: 'ran database migrations from /migrate');

        return $this->plainText("php artisan migrate --force\n\n".$output);
    }

    /**
     * Sync the sidebar menu from MenuDefinition and re-derive permissions
     * (`php artisan menu:sync`).
     */
    public function syncMenu(): Response
    {
        Artisan::call('menu:sync');
        $output = Artisan::output();

        AuditLog::record('maintenance.menu_synced', description: 'synced the sidebar menu and permissions from /migrate/menu');

        return $this->plainText("php artisan menu:sync\n\n".$output);
    }

    /**
     * Repair drifted or missing document-number counters
     * (`php artisan documents:resync-sequences`). Safe to run repeatedly —
     * it only ever advances a counter forward to the highest number already
     * on file, never lowers one.
     */
    public function resyncDocuments(): Response
    {
        Artisan::call('documents:resync-sequences');
        $output = Artisan::output();

        AuditLog::record('maintenance.documents_resynced', description: 'resynced document number sequences from /migrate/documents-resync');

        return $this->plainText("php artisan documents:resync-sequences\n\n".$output);
    }

    /**
     * List the tenant data folders and how many of each one's migrations are
     * still pending (`php artisan migrate:tenant`).
     */
    public function tenantMigrations(): Response
    {
        Artisan::call('migrate:tenant');

        return $this->plainText("php artisan migrate:tenant\n\n".Artisan::output());
    }

    /**
     * Run one tenant's data migrations (`php artisan migrate:tenant <tenant>
     * --force`); `?status=1` only reports, `?pretend=1` shows the SQL. `all`
     * runs every tenant folder.
     */
    public function migrateTenant(Request $request, string $tenant): Response
    {
        $all = strtolower($tenant) === 'all';
        $folder = $all ? 'all' : TenantDataMigrations::resolve($tenant);

        if ($folder === null) {
            Artisan::call('migrate:tenant');

            return $this->plainText("No tenant data folder matches \"{$tenant}\".\n\n".Artisan::output(), 404);
        }

        $options = array_filter([
            '--status' => $request->boolean('status'),
            '--pretend' => $request->boolean('pretend'),
        ]);

        $exitCode = Artisan::call('migrate:tenant', ($all ? ['--all' => true] : ['tenant' => $folder]) + $options + ['--force' => true]);
        $output = Artisan::output();

        if (! $request->boolean('status') && ! $request->boolean('pretend')) {
            AuditLog::record('maintenance.tenant_migrated', description: "ran tenant data migrations for {$folder} from /migrate/tenant", context: ['tenant_folder' => $folder, 'exit_code' => $exitCode]);
        }

        $command = 'php artisan migrate:tenant '.($all ? '--all' : $folder).implode('', array_map(fn ($o) => ' '.$o, array_keys($options))).' --force';

        return $this->plainText($command."\n\n".$output, $exitCode === 0 ? 200 : 500);
    }

    private function plainText(string $body, int $status = 200): Response
    {
        return response($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
