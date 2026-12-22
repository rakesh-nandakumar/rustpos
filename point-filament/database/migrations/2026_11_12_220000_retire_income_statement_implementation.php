<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ARCHIVE = 'income_statement_rollback_archive';

    // Children precede parents; never disable foreign-key enforcement.
    private const TABLES = [
        'production_material_allocations', 'production_runs', 'production_orders',
        'production_bom_items', 'production_boms',
        'finance_period_branches', 'finance_period_snapshots',
        'finance_documents', 'finance_journal_lines', 'finance_journal_entries', 'finance_accounts',
    ];

    private const COLUMNS = [
        'tenant_settings' => ['inventory_cost_tracking_mode'],
        'stock_batches' => ['cost_verified', 'cost_verified_value', 'cost_remaining_amount', 'cost_remaining_quantity'],
        'grn_items' => ['zero_cost_verified', 'unknown_cost_reason', 'cost_conversion_factor', 'cost_base_quantity', 'cost_base_unit_amount'],
        'invoice_items' => ['cost_base_quantity', 'cost_conversion_factor', 'cost_unit_amount', 'cost_total_amount', 'cost_known', 'cost_snapshot_signature', 'cost_source_grn_item_id'],
        'returns' => ['financial_request_key', 'financial_request_hash'],
        'return_items' => ['financial_net_amount', 'financial_vat_amount', 'financial_refund_amount', 'financial_cost_amount', 'financial_assumed_cost_amount', 'financial_base_quantity', 'financial_cost_unit_amount', 'financial_disposition'],
        'damages' => ['cost_verified'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::ARCHIVE)) {
            Schema::create(self::ARCHIVE, function (Blueprint $table): void {
                $table->id();
                // No FK: retiring evidence must not prevent ordinary operational deletes.
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->string('source_table', 64);
                $table->unsignedBigInteger('source_id');
                $table->longText('payload');
                $table->timestamp('archived_at');
                $table->unique(['source_table', 'source_id'], 'income_statement_archive_source_unique');
            });
        }

        // Complete and verify ALL copies before any destructive DDL. MySQL DDL
        // commits independently; each subsequent step must also tolerate a retry.
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table)) {
                $this->archive($table, ['*']);
            }
        }
        foreach (self::COLUMNS as $table => $columns) {
            $present = $this->presentColumns($table, $columns);
            if ($present !== []) {
                $this->archive($table, ['id', 'tenant_id', ...$present]);
            }
        }

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        foreach (self::COLUMNS as $table => $columns) {
            $present = $this->presentColumns($table, $columns);
            if ($present === []) {
                continue;
            }
            // A partially completed retry may have dropped this index already.
            if ($table === 'returns' && Schema::hasIndex($table, 'returns_tenant_financial_request_unique')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique('returns_tenant_financial_request_unique'));
            }
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($present));
        }

        // Keep widened decimal precision and nullable historical damage costs.
        // Narrowing or zero-filling them would change real operational data.
        // Production movement types remain as labels for recorded movements.
    }

    private function presentColumns(string $table, array $columns): array
    {
        return Schema::hasTable($table)
            ? array_values(array_intersect($columns, Schema::getColumnListing($table)))
            : [];
    }

    private function archive(string $table, array $columns): void
    {
        DB::table($table)->select($columns)->orderBy('id')->chunkById(250, function ($rows) use ($table): void {
            DB::transaction(function () use ($rows, $table): void {
                foreach ($rows as $row) {
                    $payload = (array) $row;
                    $key = ['source_table' => $table, 'source_id' => $row->id];
                    DB::table(self::ARCHIVE)->insertOrIgnore([
                        ...$key,
                        'tenant_id' => $row->tenant_id ?? null,
                        'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                        'archived_at' => now(),
                    ]);
                    $saved = DB::table(self::ARCHIVE)->where($key)->value('payload');
                    $copy = $saved === null ? [] : json_decode($saved, true, 512, JSON_THROW_ON_ERROR);
                    foreach ($payload as $column => $value) {
                        // On retry, already-removed columns remain in the archive.
                        if (! array_key_exists($column, $copy) || $copy[$column] !== $value) {
                            throw new RuntimeException("Income statement archive verification failed for {$table}:{$row->id}. No further schema removal was attempted.");
                        }
                    }
                }
            });
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This retirement preserves evidence in income_statement_rollback_archive. Restore a verified pre-retirement backup to re-enable the feature; automatic rollback would overwrite subsequent operational work.');
    }
};
