<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the supplier barcode feature (SB- codes per product per supplier).
 * Its create migration (2026_11_27_120000) has been deleted; this drops the
 * table and its document-number counter wherever that migration already ran.
 * A no-op on a fresh database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('product_supplier_barcodes');

        if (Schema::hasTable('document_sequences')) {
            DB::table('document_sequences')->where('sequence_key', 'supplier_barcode')->delete();
        }
    }

    public function down(): void
    {
        // The feature is gone; nothing to restore.
    }
};
