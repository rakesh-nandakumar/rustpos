<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master Control → POS → "Default terminal layout".
 *
 * Which of the POS terminal's two layouts every till of the tenant opens in:
 * 'touch' (the product-grid layout, as it has always been) or 'keyboard' (the
 * spreadsheet-style keyboard billing layout, for high-volume counters).
 * Defaults to 'touch', so no existing tenant's tills change until a landlord
 * decides they should.
 *
 * A cashier can still switch layouts on their own till; that choice is kept
 * on the device until the default is next changed. `pos_default_layout_set_at`
 * is when that last happened (TenantSetting stamps it whenever the layout
 * changes), and it is what a till compares its own choice against — so even
 * a change and a change back between two visits to a till still bring it to
 * the default (see the POS terminal's kbStartingMode()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->string('pos_default_layout', 16)->default('touch');
            $table->timestamp('pos_default_layout_set_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn(['pos_default_layout', 'pos_default_layout_set_at']);
        });
    }
};
