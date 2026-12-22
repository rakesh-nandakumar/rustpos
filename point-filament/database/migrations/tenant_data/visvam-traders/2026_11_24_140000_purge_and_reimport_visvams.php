<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Purged tenants 13 and 14 and re-imported VISVAM's first data set into one
 * Main Branch. That data set was found faulty and its files were removed; the
 * purge and reload are now done by 2026_11_27_180001_reload_visvams_catalogue
 * (through the Master Control data-purge engine). Where this migration already
 * ran, nothing changes; anywhere else it does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Superseded: see 2026_11_27_180001_reload_visvams_catalogue.
    }

    public function down(): void
    {
        //
    }
};
