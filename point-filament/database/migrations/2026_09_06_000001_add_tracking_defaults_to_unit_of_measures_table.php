<?php

use App\Models\Lookups\UnitOfMeasure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns the unit of measure into a master that carries the tracking defaults
 * for products measured in it.
 *
 * These are PREFILL TEMPLATES ONLY. Nothing in the stock, pricing or GRN path
 * ever reads them -- `products.is_batch_tracked` / `is_serial_tracked` /
 * `is_expiry_tracked` remain the single source of truth, exactly as before.
 * All these columns do is save the operator from setting the same three
 * toggles on every product: pick a base unit on the product form and the
 * toggles prefill from here, then the operator overrides whichever they like
 * and the product's own values are what get saved.
 *
 * Backfill matches how the units are actually used: discrete units (EACH, BOX,
 * PAIR, SET) default to batch-tracked, because a shop that counts pieces wants
 * per-consignment cost and price. Divisible units (KG, LTR, ML, MTR) do not --
 * loose weight is a single pool. Serial and expiry default off everywhere;
 * both are opt-in per product, and expiry additionally requires batch
 * tracking, so defaulting it on would make a unit contradict itself.
 */
return new class extends Migration
{
    /** Discrete, countable units. @var array<int, string> */
    private const BATCH_TRACKED_BY_DEFAULT = [
        UnitOfMeasure::EACH,
        UnitOfMeasure::BOX,
        UnitOfMeasure::PAIR,
        UnitOfMeasure::SET,
    ];

    public function up(): void
    {
        Schema::table('unit_of_measures', function (Blueprint $table) {
            $table->boolean('default_is_batch_tracked')->default(false)->after('is_fractional');
            $table->boolean('default_is_serial_tracked')->default(false)->after('default_is_batch_tracked');
            $table->boolean('default_is_expiry_tracked')->default(false)->after('default_is_serial_tracked');
        });

        // Every tenant's copy of these units, hence code-based and unscoped.
        DB::table('unit_of_measures')
            ->whereIn('code', self::BATCH_TRACKED_BY_DEFAULT)
            ->update(['default_is_batch_tracked' => true]);
    }

    public function down(): void
    {
        Schema::table('unit_of_measures', function (Blueprint $table) {
            $table->dropColumn([
                'default_is_batch_tracked',
                'default_is_serial_tracked',
                'default_is_expiry_tracked',
            ]);
        });
    }
};
