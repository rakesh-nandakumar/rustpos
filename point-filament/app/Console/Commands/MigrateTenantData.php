<?php

namespace App\Console\Commands;

use App\Support\TenantDataMigrations;
use Illuminate\Console\Command;

/**
 * Run one tenant's data migrations (database/migrations/tenant_data/<tenant>),
 * which `php artisan migrate` leaves alone. See TenantDataMigrations.
 *
 *   php artisan migrate:tenant                  list the tenant folders and what is pending
 *   php artisan migrate:tenant crystal          run Crystal's pending migrations
 *   php artisan migrate:tenant 15 --status      by tenant id (or slug / name): ran / pending
 *   php artisan migrate:tenant crystal --pretend   show the SQL without running it
 *   php artisan migrate:tenant --all            every tenant folder, one after another
 *
 * Also exposed to landlord admins as GET /migrate/tenant/<tenant>.
 */
class MigrateTenantData extends Command
{
    protected $signature = 'migrate:tenant
        {tenant? : Tenant folder, or the tenant\'s id, slug or name}
        {--all : Run every tenant folder}
        {--status : Show which of the tenant\'s migrations have run}
        {--pretend : Dump the SQL queries that would be run}
        {--force : Run without asking in production}';

    protected $description = 'Run the data migrations of one tenant (database/migrations/tenant_data/<tenant>)';

    public function handle(): int
    {
        $tenant = $this->argument('tenant');

        if (! $this->option('all') && blank($tenant)) {
            $this->listFolders();

            return self::SUCCESS;
        }

        if ($this->option('all')) {
            $folders = TenantDataMigrations::folders();
        } else {
            $folder = TenantDataMigrations::resolve((string) $tenant);

            if ($folder === null) {
                $this->components->error("No tenant data folder matches \"{$tenant}\".");
                $this->listFolders();

                return self::FAILURE;
            }

            $folders = [$folder];
        }

        $status = self::SUCCESS;

        foreach ($folders as $folder) {
            $this->components->info("Tenant data: {$folder}");

            $arguments = [
                '--path' => TenantDataMigrations::path($folder),
                '--realpath' => true,
            ];

            $result = $this->option('status')
                ? $this->call('migrate:status', $arguments)
                : $this->call('migrate', $arguments + [
                    '--pretend' => (bool) $this->option('pretend'),
                    '--force' => (bool) $this->option('force'),
                ]);

            if ($result !== self::SUCCESS) {
                $status = self::FAILURE;
                break;
            }
        }

        return $status;
    }

    private function listFolders(): void
    {
        $rows = array_map(fn (string $folder): array => [
            $folder,
            count(TenantDataMigrations::migrations($folder)),
            count(TenantDataMigrations::pending($folder)),
        ], TenantDataMigrations::folders());

        $this->table(['Tenant folder', 'Migrations', 'Pending'], $rows);
        $this->line('Run one with: php artisan migrate:tenant <tenant folder | tenant id | slug | name>');
    }
}
