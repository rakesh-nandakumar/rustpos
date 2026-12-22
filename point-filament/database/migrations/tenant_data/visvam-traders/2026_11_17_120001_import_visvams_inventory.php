<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Imported VISVAM's first data set (two stock reports). Those reports were
 * found faulty and removed from database/data/visvam-traders/; the catalogue is now
 * loaded by 2026_11_27_180001_reload_visvams_catalogue. Where this migration
 * already ran, its data is cleared by that one; anywhere else it does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Superseded: see 2026_11_27_180001_reload_visvams_catalogue.
    }

    public function down(): void
    {
        if (DB::table('visvams_imports')->whereIn('tenant_id', [13, 14])->where('import_key', 'visvams-opening-2026-11-17')->exists()) {
            throw new RuntimeException('VISVAM opening inventory cannot be automatically rolled back after posting. Its stock may have been sold.');
        }
    }
};
