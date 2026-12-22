<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A sale can be rung up at the till and reach the server later (the
        // terminal keeps it on the device while the connection is down). The
        // customer was handed a provisional receipt carrying OFF-… instead of
        // an invoice number, so that reference is kept on the invoice — it is
        // how a returning customer's receipt is found — and so is the moment
        // the sale really happened, since created_at is when it was posted.
        // Both stay null for a sale posted as it was rung up.
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('offline_reference', 40)->nullable()->after('physical_reference')->index();
            $table->timestamp('offline_sold_at')->nullable()->after('offline_reference');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex(['offline_reference']);
            $table->dropColumn(['offline_reference', 'offline_sold_at']);
        });
    }
};
