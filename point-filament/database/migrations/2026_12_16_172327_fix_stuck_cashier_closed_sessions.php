<?php

use App\Models\Lookups\Status;
use App\Models\Sales\PosSession;
use App\Services\CurrentContext;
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
        // Fix sessions that are stuck in "awaiting manager close" state
        // by copying cashier close values to final close fields
        DB::statement("
            UPDATE pos_sessions
            SET
                closed_at = cashier_closed_at,
                closed_by = cashier_closed_by,
                closing_balance = cashier_counted_balance,
                expected_balance = cashier_expected_balance,
                variance = cashier_counted_balance - cashier_expected_balance,
                close_note = cashier_close_note,
                status_id = (SELECT id FROM statuses WHERE context = 'pos_session' AND code = 'closed' LIMIT 1)
            WHERE cashier_closed_at IS NOT NULL
              AND closed_at IS NULL
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Reverse by clearing the close fields for sessions that were
        // cashier-closed but had their final close values set by this migration
        DB::statement("
            UPDATE pos_sessions
            SET
                closed_at = NULL,
                closed_by = NULL,
                closing_balance = NULL,
                expected_balance = NULL,
                variance = NULL,
                close_note = NULL,
                status_id = (SELECT id FROM statuses WHERE context = 'pos_session' AND code = 'open' LIMIT 1)
            WHERE cashier_closed_at IS NOT NULL
              AND closed_at = cashier_closed_at
              AND closed_by = cashier_closed_by
        ");
    }
};
