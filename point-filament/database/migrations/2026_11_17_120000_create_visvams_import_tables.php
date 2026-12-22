<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visvams_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('import_key', 60);
            $table->json('source_fingerprints');
            $table->json('source_reports');
            $table->json('counts')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'import_key']);
        });
        Schema::create('visvams_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('import_id')->constrained('visvams_imports')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('source_file', 80);
            $table->unsignedInteger('source_row');
            $table->json('original_data');
            $table->json('review_flags');
            $table->boolean('needs_review')->index();
            $table->unique(['import_id', 'source_file', 'source_row'], 'visvams_source_row_unique');
            $table->index(['tenant_id', 'product_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('visvams_imports')->exists()) {
            throw new RuntimeException('VISVAM import audit history cannot be removed after inventory has been posted.');
        }
        Schema::dropIfExists('visvams_import_rows');
        Schema::dropIfExists('visvams_imports');
    }
};
