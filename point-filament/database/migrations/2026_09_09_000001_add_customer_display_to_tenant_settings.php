<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master Control switches for the POS customer-facing second display (the
 * outward screen on a dual-screen till, as in any supermarket lane).
 *
 * Both default OFF: a shop with a single-screen till must not suddenly grow a
 * "second display" control it has no monitor for. Same "hidden control,
 * enforced server-side" rule as the loyalty/voucher switches above it — while
 * `pos_customer_display_enabled` is off the POS renders no launcher and the
 * display route itself 404s, and while `pos_customer_display_numpad_enabled`
 * is off the display renders no keypad and the terminal ignores any lookup a
 * stale display window sends it.
 *
 * `pos_customer_display_media_url` is the attract-loop video played while the
 * lane is idle. Empty means "use the built-in animated welcome", so the screen
 * is never blank just because nobody uploaded a clip.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->boolean('pos_customer_display_enabled')->default(false);
            $table->boolean('pos_customer_display_numpad_enabled')->default(false);
            $table->string('pos_customer_display_media_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn([
                'pos_customer_display_enabled',
                'pos_customer_display_numpad_enabled',
                'pos_customer_display_media_url',
            ]);
        });
    }
};
