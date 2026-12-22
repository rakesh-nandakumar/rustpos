<?php

namespace App\Console\Commands;

use App\Services\VisvamsInventoryImport;
use Illuminate\Console\Command;
use RuntimeException;

class ImportVisvamsInventory extends Command
{
    protected $signature = 'visvams:import {--tenant=* : Only 13 (main) and 14 (test) are permitted; default is test first, then main}
        {--force : Reload even a tenant with sales, receipts or payments of its own; they are cleared too (a restorable backup is kept)}';

    protected $description = 'Replace the VISVAM tenants\' catalogue, suppliers and stock with the data set in database/data/visvam-traders (a tenant already loaded is skipped)';

    public function handle(VisvamsInventoryImport $importer): int
    {
        $values = $this->option('tenant');
        foreach ($values as $value) {
            if (! in_array((string) $value, ['13', '14'], true)) {
                $this->error('Only tenant 13 or 14 is permitted.');

                return self::FAILURE;
            }
        }
        try {
            $results = $importer->run($values === [] ? [14, 13] : array_map('intval', $values), (bool) $this->option('force'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        foreach ($results as $tenant => $result) {
            $this->line("Tenant {$tenant}: {$result}");

            if ($result === 'kept_trading_records') {
                $this->warn("Tenant {$tenant} has sales, receipts or payments of its own and was left untouched. Add --force to replace them too.");
            }
        }

        return array_intersect(['tenant_missing', 'not_visvams', 'kept_trading_records'], $results) !== [] ? self::FAILURE : self::SUCCESS;
    }
}
