<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('inventory_snapshots', function (Blueprint $table) {
            $table->foreignId('tenant_id')->nullable()->after('id')->index();
        });

        // Populate tenant_id from products
        DB::table('inventory_snapshots')->update([
            'tenant_id' => DB::raw('(SELECT products.tenant_id FROM products WHERE products.id = inventory_snapshots.product_id)'),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_snapshots', function (Blueprint $table) {
            $table->dropColumn('tenant_id');
        });
    }
};
