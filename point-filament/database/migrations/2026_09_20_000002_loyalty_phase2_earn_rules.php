<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\LoyaltyTransactionType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 2: Product/category earn rules for loyalty points.
     * Allows multipliers and exclusions at product > sub-category > main-category level.
     */
    public function up(): void
    {
        Schema::create('loyalty_earn_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->ulid('uuid')->unique();
            $table->unsignedBigInteger('program_id');
            $table->string('name', 100);
            $table->string('scope_type', 20); // product, sub_category, main_category
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->string('mode', 10); // multiplier, exclude
            $table->decimal('multiplier', 8, 4)->default(1);
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('program_id')->references('id')->on('loyalty_programs')->onDelete('cascade');
            $table->index(['program_id', 'scope_type', 'scope_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_earn_rules');
    }
};
