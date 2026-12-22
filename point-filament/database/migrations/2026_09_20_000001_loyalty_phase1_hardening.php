<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\LoyaltyTransactionType;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Add earn_trigger to loyalty_programs
        Schema::table('loyalty_programs', function (Blueprint $table) {
            if (! Schema::hasColumn('loyalty_programs', 'earn_trigger')) {
                $table->string('earn_trigger', 20)->default('paid')->after('points_validity_days');
            }
        });

        // Add reference fields to loyalty_point_transactions
        Schema::table('loyalty_point_transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('loyalty_point_transactions', 'reference_type')) {
                $table->string('reference_type', 150)->nullable()->after('invoice_id');
                $table->unsignedBigInteger('reference_id')->nullable()->after('reference_type');
                $table->index(['reference_type', 'reference_id']);
            }
            if (! Schema::hasColumn('loyalty_point_transactions', 'customer_id')) {
                // The index already exists, just ensure it's there
                $table->index(['customer_id', 'expires_at']);
            } else {
                // Add expires_at to the existing customer_id index or create a composite
                $table->index(['customer_id', 'expires_at']);
            }
        });

        // Add loyalty_points to invoice_items
        Schema::table('invoice_items', function (Blueprint $table) {
            if (! Schema::hasColumn('invoice_items', 'loyalty_points')) {
                $table->decimal('loyalty_points', 12, 4)->nullable()->after('deal_discount_amount');
            }
        });

        // Backfill clawback lookup type per tenant
        $this->backfillClawbackLookup();
    }

    public function down(): void
    {
        Schema::table('loyalty_programs', function (Blueprint $table) {
            if (Schema::hasColumn('loyalty_programs', 'earn_trigger')) {
                $table->dropColumn('earn_trigger');
            }
        });

        Schema::table('loyalty_point_transactions', function (Blueprint $table) {
            if (Schema::hasColumn('loyalty_point_transactions', 'reference_type')) {
                $table->dropIndex(['reference_type', 'reference_id']);
                $table->dropColumn('reference_type', 'reference_id');
            }
            if (Schema::hasIndex('loyalty_point_transactions', 'loyalty_point_transactions_customer_id_expires_at_index')) {
                $table->dropIndex('loyalty_point_transactions_customer_id_expires_at_index');
            }
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            if (Schema::hasColumn('invoice_items', 'loyalty_points')) {
                $table->dropColumn('loyalty_points');
            }
        });

        // Remove clawback lookup (optional - we just remove the rows, not the constant)
        DB::table('loyalty_transaction_types')->where('code', 'clawback')->delete();
    }

    private function backfillClawbackLookup(): void
    {
        $context = app(CurrentContext::class);

        if ($context->hasTenant()) {
            $this->seedClawbackForCurrentTenant();
        } else {
            Tenant::all()->each(function (Tenant $tenant) use ($context) {
                $context->runForTenant($tenant, fn () => $this->seedClawbackForCurrentTenant());
            });
        }
    }

    private function seedClawbackForCurrentTenant(): void
    {
        LoyaltyTransactionType::query()->firstOrCreate(
            ['code' => 'clawback'],
            [
                'name' => 'Clawback (return)',
                'sort_order' => 45,
            ]
        );
    }
};
