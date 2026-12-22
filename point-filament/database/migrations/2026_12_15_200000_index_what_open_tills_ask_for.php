<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An open till asks every few seconds which products, lots, stock and customers
 * were written since it last asked (App\Services\Pos\TerminalChanges). These let
 * the answer "nothing" be read off an index instead of the whole table.
 */
return new class extends Migration
{
    private const INDEXES = [
        'products' => ['tenant_id', 'updated_at'],
        'product_suppliers' => ['tenant_id', 'updated_at'],
        'product_serials' => ['tenant_id', 'updated_at'],
        'customers' => ['tenant_id', 'updated_at'],
        'branch_stock' => ['branch_id', 'updated_at'],
        'stock_batches' => ['branch_id', 'updated_at'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $columns) {
            if (! Schema::hasIndex($table, "idx_{$table}_written")) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, "idx_{$table}_written"));
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $table) {
            if (Schema::hasIndex($table, "idx_{$table}_written")) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex("idx_{$table}_written"));
            }
        }
    }
};
