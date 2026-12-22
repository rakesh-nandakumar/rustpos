<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The server's copy of a sale the terminal rang up and sent later.
        //
        // The row is written and committed BEFORE any attempt to turn it into
        // an invoice, so once the terminal has heard "received" the sale can
        // no longer be lost — whatever happens while posting it. A sale the
        // server cannot post (another till sold the last unit, a price moved,
        // a serial was sold) stays here as `needs_review` until a manager
        // resolves or voids it; nothing is ever dropped.
        Schema::create('queued_sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            // The client-made sale id: the idempotency key. It becomes the
            // invoice's own uuid when the sale posts.
            $table->ulid('uuid')->unique();
            // What the customer's provisional receipt says (OFF-…).
            $table->string('reference', 40)->nullable()->index();

            $table->foreignId('branch_id')->nullable()->constrained('warehouses')->cascadeOnUpdate()->nullOnDelete();
            $table->foreignId('till_id')->nullable()->constrained('tills')->cascadeOnUpdate()->nullOnDelete();
            $table->foreignId('pos_session_id')->nullable()->constrained('pos_sessions')->cascadeOnUpdate()->nullOnDelete();
            // The cashier who rang it up. The sale posts as them, whoever
            // (scheduler, manager) ends up posting it.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('sold_at');
            $table->timestamp('received_at');

            // The checkout payload exactly as the terminal sent it.
            $table->json('payload');
            // The receipt lines the customer was handed (names, prices, totals),
            // so a manager sees what was promised even if the catalogue moved.
            $table->json('snapshot')->nullable();
            $table->decimal('expected_total', 14, 2)->nullable();

            // received → posted | needs_review → resolved | voided
            $table->string('status', 20)->default('received');
            $table->string('reason_code', 30)->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('attempts')->default(0);

            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->cascadeOnUpdate()->nullOnDelete();

            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->json('resolution')->nullable();
            $table->string('void_reason', 500)->nullable();

            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['pos_session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queued_sales');
    }
};
