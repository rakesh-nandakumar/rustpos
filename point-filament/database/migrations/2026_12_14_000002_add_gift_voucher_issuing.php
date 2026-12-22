<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\Status;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gift vouchers are printed in bulk with no value ("Not issued"), sold at the
 * till for the amount the customer pays, and spent once ("Redeemed"). The
 * invoice line that sold one names it, so the sale can be traced and a void
 * can put the voucher back.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The foreign key only where it can be added in place: SQLite would
        // rebuild invoice_items for it, which the sales views over it forbid.
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->foreignId('voucher_id')->nullable()->after('is_unlisted');

            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $table->foreign('voucher_id')->references('id')->on('vouchers')->nullOnDelete();
            } else {
                $table->index('voucher_id');
            }
        });

        $context = app(CurrentContext::class);

        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function (): void {
                Status::query()->firstOrCreate(
                    ['context' => Status::CTX_VOUCHER, 'code' => Status::VOUCHER_NOT_ISSUED],
                    ['name' => 'Not issued', 'color' => 'gray', 'sort_order' => 5, 'is_active' => true],
                );
                Status::query()->firstOrCreate(
                    ['context' => Status::CTX_VOUCHER, 'code' => Status::VOUCHER_REDEEMED],
                    ['name' => 'Redeemed', 'color' => 'blue', 'sort_order' => 45, 'is_active' => true],
                );
            });
        }
    }

    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $table->dropForeign(['voucher_id']);
            } else {
                $table->dropIndex(['voucher_id']);
            }
            $table->dropColumn('voucher_id');
        });
    }
};
