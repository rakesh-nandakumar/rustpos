<?php

use App\Filament\Pages\Reports\ExpensesReport;
use App\Filament\Pages\Reports\ProfitLossReport;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\OpeningStockService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\Menu\MenuDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function incomeStatementRetirementMigration(): object
{
    return require database_path('migrations/2026_11_12_220000_retire_income_statement_implementation.php');
}

function restoreRetiredSchemaForTest(): void
{
    foreach ([
        '2026_10_31_000002_add_profit_cost_evidence.php',
        '2026_11_11_090000_create_financial_ledger_tables.php',
        '2026_11_11_090100_create_financial_period_snapshots.php',
        '2026_11_11_091000_create_production_costing.php',
        '2026_11_11_100000_add_return_financial_evidence.php',
        '2026_11_11_101000_add_damage_cost_verification.php',
        '2026_11_11_102000_add_batch_remaining_cost_evidence.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
}

it('returns not found for retired financial periods without querying the retired table', function (): void {
    expect(Schema::hasTable('finance_period_snapshots'))->toBeFalse()
        ->and(app('router')->has('filament.app.resources.financial-periods.index'))->toBeFalse();

    $this->actingAs(fullAdmin())
        ->get(tenantUrl('app/financial-periods'))
        ->assertNotFound();
});

it('migrates a fresh database to the previous report surfaces and keeps unrelated schema', function (): void {
    expect(Schema::hasTable('finance_accounts'))->toBeFalse()
        ->and(Schema::hasTable('production_runs'))->toBeFalse()
        ->and(Schema::hasColumn('invoice_items', 'cost_known'))->toBeFalse()
        ->and(Schema::hasColumn('returns', 'financial_request_key'))->toBeFalse()
        ->and(Schema::hasTable('invoice_settlements'))->toBeTrue()
        ->and(Schema::hasColumn('transactions', 'pos_session_id'))->toBeTrue()
        ->and(array_column(Schema::getViews(), 'name'))->toContain('daily_sales_summary', 'sales_item_summary_view')
        ->and((new ExpensesReport)->canExport())->toBeFalse()
        ->and((new ProfitLossReport)->canExport())->toBeFalse();

    $modules = collect(MenuDefinition::tree())->pluck('children')->flatten(1)->pluck('module_key');
    expect($modules)->toContain('reports_cashier_wise_sales', 'reports_payment_method')
        ->not->toContain('financial_documents', 'manufacturing');
});

it('archives populated financial production and cost evidence without changing operational rows', function (): void {
    restoreRetiredSchemaForTest();
    (new LookupSeeder)->run();
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    setTenantSettings([]);
    DB::table('tenant_settings')->where('tenant_id', currentTestTenant()->id)->update(['inventory_cost_tracking_mode' => 'required']);
    $product = Product::create([
        'name' => 'Retirement fixture', 'sku' => 'RETIRE-1',
        'main_category_id' => MainCategory::create(['name' => 'Retirement', 'sort_code' => 'RET'])->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);
    $grn = app(OpeningStockService::class)->create($product, [
        'branch_id' => $branch->id,
        'items' => [['quantity' => 10, 'unit_cost' => 12.34, 'sale_price' => 25]],
    ], $user->id);
    $invoice = app(InvoiceService::class)->create(
        ['channel' => 'sales_order', 'branch_id' => $branch->id],
        [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 25]],
        [['method' => 'cash', 'amount' => 25]],
    );
    $item = $invoice->items()->sole();
    $batch = StockBatch::sole();
    DB::table('stock_batches')->where('id', $batch->id)->update([
        'batch_cost' => '12.345678', 'cost_verified' => true, 'cost_verified_value' => '12.345678',
        'cost_remaining_amount' => '111.11', 'cost_remaining_quantity' => '9.0000',
    ]);
    DB::table('invoice_items')->where('id', $item->id)->update([
        'cost_known' => true, 'cost_unit_amount' => '12.345678', 'cost_total_amount' => '12.35',
        'cost_base_quantity' => 1, 'cost_conversion_factor' => 1,
        'cost_snapshot_signature' => str_repeat('a', 64), 'cost_source_grn_item_id' => $grn->items()->sole()->id,
    ]);
    DB::table('grn_items')->where('grn_id', $grn->id)->update([
        'cost_base_quantity' => 10, 'cost_conversion_factor' => 1, 'cost_base_unit_amount' => '12.345678',
        'unknown_cost_reason' => 'Original evidence retained',
    ]);
    $tenant = currentTestTenant()->id;
    $returnId = DB::table('returns')->insertGetId([
        'tenant_id' => $tenant, 'branch_id' => $branch->id, 'return_number' => 'RTN-RETIRE',
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_CREDITED),
        'total' => 25, 'financial_request_key' => 'original-retry-key', 'financial_request_hash' => str_repeat('b', 64),
    ]);
    DB::table('return_items')->insert([
        'tenant_id' => $tenant, 'return_id' => $returnId, 'invoice_id' => $invoice->id,
        'invoice_item_id' => $item->id, 'product_id' => $product->id,
        'quantity' => 1, 'unit_price' => 25, 'line_total' => 25, 'grand_total' => 25,
        'financial_net_amount' => 25, 'financial_vat_amount' => 0, 'financial_refund_amount' => 25,
        'financial_cost_amount' => '12.35', 'financial_base_quantity' => 1,
        'financial_cost_unit_amount' => '12.345678', 'financial_disposition' => 'saleable_received',
    ]);
    DB::table('damages')->insert([
        'tenant_id' => $tenant, 'branch_id' => $branch->id, 'damage_number' => 'DMG-RETIRE',
        'product_id' => $product->id, 'quantity_damaged' => 1,
        'unit_cost' => null, 'total_damage_cost' => null, 'cost_verified' => false,
    ]);

    $account = DB::table('finance_accounts')->insertGetId([
        'tenant_id' => $tenant, 'code' => 'TEST', 'name' => 'Recorded account',
        'type' => 'asset', 'normal_balance' => 'debit', 'classification' => 'inventory',
    ]);
    $entry = DB::table('finance_journal_entries')->insertGetId([
        'tenant_id' => $tenant, 'branch_id' => $branch->id, 'accounting_date' => '2026-11-11',
        'source_type' => 'invoice', 'source_id' => (string) $invoice->id,
        'idempotency_key' => 'recorded-posting', 'posted_at' => now(),
    ]);
    DB::table('finance_journal_lines')->insert([
        'tenant_id' => $tenant, 'journal_entry_id' => $entry, 'branch_id' => $branch->id,
        'account_id' => $account, 'debit' => 25, 'credit' => 0,
    ]);
    DB::table('finance_documents')->insert([
        'tenant_id' => $tenant, 'branch_id' => $branch->id, 'account_id' => $account,
        'offset_account_id' => $account, 'recognition_date' => '2026-11-11', 'amount' => 25,
        'description' => 'Recorded document', 'journal_entry_id' => $entry,
        'attachment_path' => 'finance/retained-attachment.pdf',
    ]);
    $snapshot = DB::table('finance_period_snapshots')->insertGetId([
        'tenant_id' => $tenant, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30',
        'period' => 'month', 'scope_signature' => str_repeat('c', 64), 'filters' => '{}',
        'snapshot' => '{"net_profit":"25.00"}', 'source_signature' => str_repeat('d', 64), 'closed_at' => now(),
    ]);
    DB::table('finance_period_branches')->insert(['tenant_id' => $tenant, 'snapshot_id' => $snapshot, 'branch_id' => $branch->id]);
    $bom = DB::table('production_boms')->insertGetId(['tenant_id' => $tenant, 'product_id' => $product->id, 'name' => 'Recorded BOM']);
    DB::table('production_bom_items')->insert(['tenant_id' => $tenant, 'production_bom_id' => $bom, 'product_id' => $product->id, 'quantity_per_unit' => 1]);
    $order = DB::table('production_orders')->insertGetId([
        'tenant_id' => $tenant, 'branch_id' => $branch->id, 'product_id' => $product->id,
        'production_bom_id' => $bom, 'planned_quantity' => 1,
    ]);
    $run = DB::table('production_runs')->insertGetId([
        'tenant_id' => $tenant, 'branch_id' => $branch->id, 'production_order_id' => $order,
        'finished_product_id' => $product->id, 'output_batch_id' => $batch->id, 'completed_quantity' => 1,
    ]);
    DB::table('production_material_allocations')->insert([
        'tenant_id' => $tenant, 'production_run_id' => $run, 'product_id' => $product->id,
        'stock_batch_id' => $batch->id, 'quantity' => 1, 'extended_cost' => null,
    ]);

    $evidenceTables = ['finance_accounts', 'finance_journal_entries', 'finance_journal_lines', 'finance_documents',
        'finance_period_snapshots', 'finance_period_branches', 'production_boms', 'production_bom_items',
        'production_orders', 'production_runs', 'production_material_allocations'];
    $originals = [];
    foreach ([...$evidenceTables, 'tenant_settings', 'stock_batches', 'grn_items', 'invoice_items', 'returns', 'return_items', 'damages',
        'invoices', 'transactions', 'transaction_claims', 'invoice_settlements', 'branch_stock', 'stock_movements', 'movement_types'] as $table) {
        $originals[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    incomeStatementRetirementMigration()->up();
    foreach ($originals as $table => $rows) {
        if (in_array($table, $evidenceTables, true)) {
            expect(Schema::hasTable($table))->toBeFalse();
        }
        foreach ($rows as $row) {
            $saved = DB::table('income_statement_rollback_archive')->where('source_table', $table)->where('source_id', $row['id'])->value('payload');
            if ($saved !== null) {
                foreach (json_decode($saved, true, 512, JSON_THROW_ON_ERROR) as $column => $value) {
                    expect($value)->toBe($row[$column]);
                }
            }
        }
        if (Schema::hasTable($table)) {
            $columns = array_flip(Schema::getColumnListing($table));
            expect(DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())
                ->toBe(array_map(fn ($row) => array_intersect_key($row, $columns), $rows));
        }
    }
    $archiveCount = DB::table('income_statement_rollback_archive')->count();
    $archivedTables = [...$evidenceTables, 'tenant_settings', 'stock_batches', 'grn_items', 'invoice_items', 'returns', 'return_items', 'damages'];
    expect($archiveCount)->toBe(array_sum(array_map(fn ($table) => count($originals[$table]), $archivedTables)));
    incomeStatementRetirementMigration()->up();
    expect(DB::table('income_statement_rollback_archive')->count())->toBe($archiveCount);
});

it('fails before removing schema if an existing archive no longer matches the source', function (): void {
    restoreRetiredSchemaForTest();
    setTenantSettings([]);
    DB::table('tenant_settings')->where('tenant_id', currentTestTenant()->id)->update(['inventory_cost_tracking_mode' => 'required']);
    $setting = DB::table('tenant_settings')->where('tenant_id', currentTestTenant()->id)->sole();
    DB::table('income_statement_rollback_archive')->insert([
        'tenant_id' => $setting->tenant_id, 'source_table' => 'tenant_settings', 'source_id' => $setting->id,
        'payload' => json_encode(['id' => $setting->id, 'tenant_id' => $setting->tenant_id, 'inventory_cost_tracking_mode' => 'disabled']),
        'archived_at' => now(),
    ]);

    expect(fn () => incomeStatementRetirementMigration()->up())->toThrow(RuntimeException::class, 'archive verification failed');
    expect(Schema::hasTable('finance_accounts'))->toBeTrue()
        ->and(Schema::hasColumn('invoice_items', 'cost_known'))->toBeTrue()
        ->and(DB::table('tenant_settings')->where('id', $setting->id)->value('inventory_cost_tracking_mode'))->toBe('required');
});

it('refuses an automatic rollback that could overwrite later operational work', function (): void {
    expect(fn () => incomeStatementRetirementMigration()->down())->toThrow(RuntimeException::class, 'verified pre-retirement backup');
    expect(Schema::hasTable('income_statement_rollback_archive'))->toBeTrue();
});

it('resumes partially removed schema without losing fields already preserved in the archive', function (): void {
    restoreRetiredSchemaForTest();
    (new LookupSeeder)->run();
    $id = DB::table('returns')->insertGetId([
        'tenant_id' => currentTestTenant()->id, 'return_number' => 'RTN-PARTIAL-RETIRE',
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_CREDITED), 'total' => '42.50',
        'financial_request_key' => 'retained-request', 'financial_request_hash' => str_repeat('f', 64),
    ]);
    $payload = ['id' => $id, 'tenant_id' => currentTestTenant()->id,
        'financial_request_key' => 'retained-request', 'financial_request_hash' => str_repeat('f', 64)];
    DB::table('income_statement_rollback_archive')->insert([
        'tenant_id' => currentTestTenant()->id, 'source_table' => 'returns', 'source_id' => $id,
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'archived_at' => now(),
    ]);
    Schema::drop('finance_documents');
    Schema::table('returns', fn ($table) => $table->dropColumn('financial_request_hash'));

    incomeStatementRetirementMigration()->up();

    expect(Schema::hasColumn('returns', 'financial_request_key'))->toBeFalse()
        ->and((float) DB::table('returns')->where('id', $id)->value('total'))->toBe(42.5)
        ->and(json_decode(DB::table('income_statement_rollback_archive')->where('source_table', 'returns')->where('source_id', $id)->value('payload'), true, 512, JSON_THROW_ON_ERROR))->toBe($payload);
});
