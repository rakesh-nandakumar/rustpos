<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('cancelled_carts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('pos_session_id')->nullable();
            $table->unsignedBigInteger('till_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->json('cart_items');
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->unsignedInteger('item_count')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cancelled_carts');
    }
};
