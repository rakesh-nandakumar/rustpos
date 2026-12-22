<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\VoucherType;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Printed voucher books, and vouchers people bring in for cash.
 *
 *  - `vouchers.batch_reference`: vouchers created together over a run of
 *    printed codes (e.g. SV6000 to SV8000) carry the run they came from, so
 *    the whole run can be found, activated or voided again in one go.
 *  - `voucher_types.is_encashable` + commission: a type whose vouchers the
 *    shop buys back for cash, keeping a commission. School vouchers issued by
 *    the government work this way: the shop pays the holder the face value
 *    less its commission, then claims the full face value from the issuer.
 *  - `voucher_encashments`: one row per voucher cashed out at a till, with
 *    the face value, the commission kept and the cash paid from the drawer
 *    (also written as a `voucher` cash movement on the till's session, so
 *    the drawer reconciles).
 *
 * Existing workspaces get a "School Voucher" type (balance, can be cashed
 * out, no commission until the business sets one); LookupSeeder carries the
 * same row for new ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The cash paid for a voucher leaves the drawer as its own kind of
        // cash movement, so the Z-report can show it apart from a manual
        // Cash Out (CashMovement::SOURCE_VOUCHER).
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->enum('source', ['sale', 'refund', 'manual', 'voucher'])->default('manual')->change();
        });

        Schema::table('voucher_types', function (Blueprint $table) {
            $table->boolean('is_encashable')->default(false)->after('is_stackable');
            // 'percentage' or 'fixed' (DiscountType codes); null = no commission.
            $table->string('encashment_commission_type', 20)->nullable()->after('is_encashable');
            $table->decimal('encashment_commission_value', 12, 2)->default(0)->after('encashment_commission_type');
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('batch_reference', 60)->nullable()->after('notes');
            $table->index(['tenant_id', 'batch_reference']);
        });

        Schema::create('voucher_encashments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->ulid('uuid')->unique();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('pos_session_id')->nullable()->constrained('pos_sessions')->nullOnDelete();
            $table->foreignId('cash_movement_id')->nullable()->constrained('cash_movements')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('warehouses')->nullOnDelete();
            // The value the voucher held when it was cashed out: what the
            // business claims back from whoever issued it.
            $table->decimal('face_value', 12, 2);
            $table->string('commission_type', 20)->nullable();
            $table->decimal('commission_rate', 12, 2)->default(0);
            $table->decimal('commission_amount', 12, 2)->default(0);
            // Cash handed over from the drawer: face value less commission.
            $table->decimal('payout_amount', 12, 2);
            $table->string('holder_name', 150)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('encashed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('encashed_at');
            $table->timestamps();

            $table->index(['tenant_id', 'encashed_at']);
        });

        $context = app(CurrentContext::class);

        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function (): void {
                VoucherType::query()->firstOrCreate(['code' => VoucherType::SCHOOL], VoucherType::schoolVoucherDefaults());
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_encashments');

        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'batch_reference']);
            $table->dropColumn('batch_reference');
        });

        Schema::table('voucher_types', function (Blueprint $table) {
            $table->dropColumn(['is_encashable', 'encashment_commission_type', 'encashment_commission_value']);
        });

        // A voucher payout is cash out of the drawer either way.
        DB::table('cash_movements')->where('source', 'voucher')->update(['source' => 'manual']);

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->enum('source', ['sale', 'refund', 'manual'])->default('manual')->change();
        });
    }
};
