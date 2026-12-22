<?php

use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDataPurge;
use App\Models\Lookups\Status;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use App\Services\Tenancy\DataPurge\PurgeBackup;
use App\Services\VisvamsCatalogueRefresh;
use App\Services\VisvamsInventoryImport;
use App\Support\Visvams\ItemsSource;
use Database\Seeders\LookupSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// The purge writes its backup to the local disk.
beforeEach(fn () => Storage::fake('local'));

const VISVAM_REFRESH_MIGRATION = 'migrations/tenant_data/visvam-traders/2026_12_15_120000_refresh_visvams_catalogue_and_stock.php';

function refreshTenant(int $id): Tenant
{
    $tenant = Tenant::forceCreate(['id' => $id, 'name' => $id === 13 ? 'VISVAM TRADERS' : 'VISVAM Test',
        'slug' => 'visvams-'.$id, 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($tenant, fn () => (new LookupSeeder)->run());

    return $tenant;
}

/**
 * The workspace as it is now: CT 023 filed under Threads, a product the sheet
 * no longer has, stock, a sale of CT 023, a GRN, an expense, a supplier that
 * is owed money (with its ledger), a customer with store credit (with its
 * ledger), and an unlisted item code linked to CT 023.
 *
 * @return array<string, int>
 */
function refreshExistingData(Tenant $tenant): array
{
    return app(CurrentContext::class)->runForTenant($tenant, function () use ($tenant): array {
        $now = now();
        $department = DB::table('departments')->insertGetId(['tenant_id' => $tenant->id, 'name' => 'General', 'sort_code' => 'GENER',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $main = DB::table('main_categories')->insertGetId(['tenant_id' => $tenant->id, 'department_id' => $department, 'name' => 'Threads',
            'sort_code' => 'THREA', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $sub = DB::table('sub_categories')->insertGetId(['tenant_id' => $tenant->id, 'main_category_id' => $main, 'department_id' => $department,
            'name' => 'Cotton', 'sort_code' => 'COTTO', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $supplier = Supplier::create(['code' => 'SUP0483', 'name' => 'Local Purchase (renamed here)', 'outstanding_balance' => 1500,
            'opening_balance' => 1000, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
        DB::table('supplier_ledgers')->insert(['tenant_id' => $tenant->id, 'uuid' => (string) Str::ulid(), 'supplier_id' => $supplier->id,
            'ledger_entry_type_id' => DB::table('ledger_entry_types')->value('id'), 'amount' => 1500, 'balance_after' => 1500, 'created_at' => $now]);

        $threads = Product::create(['name' => 'COTTON TREADS OLD NAME', 'sku' => 'CT 023', 'barcode' => 'CT 023',
            'department_id' => $department, 'main_category_id' => $main, 'sub_category_id' => $sub]);
        $gone = Product::create(['name' => 'Not on the new sheet', 'sku' => 'GONE-1', 'department_id' => $department, 'main_category_id' => $main]);

        $branch = testBranch(['name' => VisvamsInventoryImport::MAIN_BRANCH]);
        foreach ([$threads, $gone] as $i => $product) {
            DB::table('stock_batches')->insert(['tenant_id' => $tenant->id, 'uuid' => (string) Str::ulid(), 'branch_id' => $branch->id,
                'product_id' => $product->id, 'internal_batch_number' => 'BATCH-00000'.($i + 1), 'received_quantity' => 7,
                'available_quantity' => 7, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('branch_stock')->insert(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id,
                'quantity' => 7, 'created_at' => $now, 'updated_at' => $now]);
        }

        $invoice = DB::table('invoices')->insertGetId([
            'tenant_id' => $tenant->id, 'uuid' => (string) Str::ulid(), 'invoice_number' => 'INV-REFRESH-1',
            'channel' => 'sales', 'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CREATED),
            'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
            'subtotal' => 50, 'total' => 50, 'net_total' => 50, 'invoice_payable' => 50, 'balance' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $line = DB::table('invoice_items')->insertGetId([
            'tenant_id' => $tenant->id, 'invoice_id' => $invoice, 'product_id' => $threads->id, 'product_name' => 'COTTON TREADS OLD NAME',
            'quantity' => 1, 'unit_price' => 50, 'line_total' => 50, 'gross_total' => 50, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $unlisted = DB::table('unlisted_item_codes')->insertGetId(['tenant_id' => $tenant->id, 'code' => '*1', 'name' => 'Threads',
            'main_category_id' => $main, 'product_id' => $threads->id, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $customer = DB::table('customers')->insertGetId(['tenant_id' => $tenant->id, 'uuid' => (string) Str::ulid(),
            'business_name' => 'Walk-in regular', 'phone' => '0770000000', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('customer_credit_balances')->insert(['tenant_id' => $tenant->id, 'customer_id' => $customer, 'balance' => 250, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('customer_credit_ledger')->insert(['tenant_id' => $tenant->id, 'customer_id' => $customer, 'type' => 'credit_in',
            'amount' => 250, 'balance_after' => 250, 'created_at' => $now]);

        $grn = DB::table('grns')->insertGetId(['tenant_id' => $tenant->id, 'grn_number' => 'GRN-OLD-1', 'branch_id' => $branch->id,
            'grn_status_id' => DB::table('grn_statuses')->value('id'),
            'created_at' => $now, 'updated_at' => $now]);
        $expenseCategory = DB::table('expense_categories')->insertGetId(['tenant_id' => $tenant->id, 'name' => 'Rent',
            'classification' => 'operating', 'created_at' => $now, 'updated_at' => $now]);
        $expense = DB::table('expenses')->insertGetId(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'category_id' => $expenseCategory,
            'amount' => 5000, 'expense_date' => $now->toDateString(), 'payment_status' => 'paid', 'created_at' => $now, 'updated_at' => $now]);

        // A till left mid-shift: the refresh closes it, then clears it.
        $till = DB::table('tills')->insertGetId(['tenant_id' => $tenant->id, 'identifier' => 'TILL-VISVAM-1', 'name' => 'Front Till',
            'branch_id' => $branch->id, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $shift = DB::table('pos_sessions')->insertGetId(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'till_id' => $till,
            'status_id' => Status::idOf(Status::CTX_POS_SESSION, Status::SESSION_OPEN), 'opening_balance' => 1000,
            'opened_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

        return compact('department', 'main', 'sub', 'invoice', 'line', 'unlisted', 'customer', 'grn', 'expense', 'expenseCategory', 'till', 'shift') + [
            'supplier' => $supplier->id, 'threads' => $threads->id, 'gone' => $gone->id, 'branch' => $branch->id,
        ];
    });
}

it('reads the refreshed item sheet with its flags', function (): void {
    $source = ItemsSource::load();
    $flags = array_count_values(array_merge(...array_column($source->products, 'flags')));

    expect($source->products)->toHaveCount(44130)
        ->and(count(array_unique(array_map(fn ($p) => mb_strtoupper($p['sku']), $source->products))))->toBe(44130)
        ->and(count(array_filter($source->products, fn ($p) => $p['opening_quantity'] > 0)))->toBe(12265)
        ->and(round(array_sum(array_column($source->products, 'opening_quantity')), 2))->toBe(149018.25)
        ->and($flags)->toMatchArray(['item_code_duplicate' => 1, 'name_missing' => 1, 'supplier_low_confidence' => 5,
            'supplier_matched_manually' => 2, 'negative_quantity_not_posted' => 3605, 'fractional_quantity' => 38, 'no_cost' => 907,
            'percentage_discount' => 239, 'quantity_unreadable' => 1, 'supplier_not_in_master' => 18])
        ->and(array_diff(array_keys($flags), array_keys(ItemsSource::FLAGS)))->toBe([]);
});

it('leaves absent and foreign tenants alone', function (): void {
    (require database_path(VISVAM_REFRESH_MIGRATION))->up();

    expect(app(VisvamsCatalogueRefresh::class)->run())->toBe([14 => 'tenant_missing', 13 => 'tenant_missing'])
        ->and(DB::table('visvams_imports')->count())->toBe(0)
        ->and(fn () => app(VisvamsCatalogueRefresh::class)->run([currentTestTenant()->id]))->toThrow(RuntimeException::class);

    Tenant::forceCreate(['id' => 14, 'name' => 'Someone else', 'slug' => 'someone-14', 'status' => Tenant::STATUS_ACTIVE]);
    expect(app(VisvamsCatalogueRefresh::class)->run([14]))->toBe([14 => 'not_visvams']);
});

it('starts the workspace afresh: new catalogue and stock, no transactions', function (): void {
    $ambient = currentTestTenant()->id;
    $tenant = refreshTenant(13);
    $old = refreshExistingData($tenant);

    // Ledger entries of this workspace that name another workspace's supplier
    // and customer: cleared too, while those records and what they owe stay.
    $foreignSupplier = Supplier::create(['code' => 'SUP-ELSE', 'name' => 'Another workspace supplier', 'outstanding_balance' => 70,
        'status_id' => DB::table('suppliers')->where('id', $old['supplier'])->value('status_id')]);
    $foreignCustomer = DB::table('customers')->insertGetId(['tenant_id' => $ambient, 'uuid' => (string) Str::ulid(),
        'business_name' => 'Another workspace customer', 'phone' => '0771111111', 'created_at' => now(), 'updated_at' => now()]);
    $ledgerType = DB::table('ledger_entry_types')->value('id');
    foreach ([13, $ambient] as $owner) {
        DB::table('supplier_ledgers')->insert(['tenant_id' => $owner, 'uuid' => (string) Str::ulid(), 'supplier_id' => $foreignSupplier->id,
            'ledger_entry_type_id' => $ledgerType, 'amount' => 70, 'balance_after' => 70, 'created_at' => now()]);
        DB::table('customer_credit_ledger')->insert(['tenant_id' => $owner, 'customer_id' => $foreignCustomer, 'type' => 'credit_in',
            'amount' => 30, 'balance_after' => 30, 'created_at' => now()]);
    }

    // The workspace was paused while its rows were deleted, so no till could
    // add to them meanwhile, and is open again afterwards.
    $pausedWhileDeleting = [];
    DB::listen(function ($query) use (&$pausedWhileDeleting, $tenant): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'delete from')) {
            $pausedWhileDeleting[] = Cache::has("tenant-database-maintenance:{$tenant->id}");
        }
    });

    (require database_path(VISVAM_REFRESH_MIGRATION))->up();
    expect(app(CurrentContext::class)->tenantId())->toBe($ambient)
        ->and($pausedWhileDeleting)->not->toBeEmpty()->not->toContain(false)
        ->and(Cache::has("tenant-database-maintenance:{$tenant->id}"))->toBeFalse();

    $run = DB::table('visvams_imports')->where('tenant_id', 13)->where('import_key', VisvamsCatalogueRefresh::KEY)->sole();
    $counts = json_decode($run->counts, true, 512, JSON_THROW_ON_ERROR);
    expect($run->completed_at)->not->toBeNull()
        ->and($counts)->toMatchArray(['products' => 44130, 'product_suppliers' => 44130, 'product_supplier' => 44130,
            'source_rows' => 44130, 'opening_lots' => 12265, 'opening_movements' => 12265, 'other_stock' => 0, 'transactions_left' => 0,
            'opening_quantity' => 149018.25, 'categories_carried_over' => 1, 'unlisted_codes_relinked' => '1 of 1'])
        ->and($counts['review_flags']['category_not_carried_over'])->toBe(44129);

    // ── The old products and stock are gone, with a restorable backup.
    $purge = TenantDataPurge::query()->where('tenant_id', 13)->sole();
    expect(DB::table('products')->whereIn('id', [$old['threads'], $old['gone']])->exists())->toBeFalse()
        ->and(DB::table('products')->where('tenant_id', 13)->count())->toBe(44130)
        ->and(DB::table('stock_batches')->where('tenant_id', 13)->count())->toBe(12265)
        ->and(DB::table('stock_batches')->whereIn('product_id', [$old['threads'], $old['gone']])->exists())->toBeFalse()
        ->and(DB::table('branch_stock')->whereIn('product_id', [$old['threads'], $old['gone']])->exists())->toBeFalse()
        ->and(PurgeBackup::exists($purge->backup_path))->toBeTrue()
        ->and($counts['purge'])->toBe($purge->uuid);

    // ── Every transaction is gone, and nothing is owed any more.
    expect(DB::table('invoices')->where('id', $old['invoice'])->exists())->toBeFalse()
        ->and(DB::table('invoice_items')->where('id', $old['line'])->exists())->toBeFalse()
        ->and(DB::table('grns')->where('id', $old['grn'])->exists())->toBeFalse()
        ->and(DB::table('expenses')->where('id', $old['expense'])->exists())->toBeFalse()
        ->and(DB::table('pos_sessions')->where('id', $old['shift'])->exists())->toBeFalse()
        ->and(DB::table('tills')->where('id', $old['till'])->exists())->toBeTrue()
        ->and($counts['open_shifts_closed'])->toBe(1)
        ->and(DB::table('supplier_ledgers')->where('supplier_id', $old['supplier'])->exists())->toBeFalse()
        ->and(DB::table('suppliers')->where('id', $old['supplier'])->value('outstanding_balance'))->toEqual(0)
        ->and(DB::table('suppliers')->where('id', $old['supplier'])->value('opening_balance'))->toEqual(0)
        ->and(DB::table('customer_credit_ledger')->where('customer_id', $old['customer'])->exists())->toBeFalse()
        ->and(DB::table('customer_credit_balances')->where('customer_id', $old['customer'])->value('balance'))->toEqual(0)
        ->and($counts['balances_reset'])->toBe(['supplier_ledger_entries' => 2, 'supplier_balances' => 1,
            'customer_credit_ledger_entries' => 2, 'customer_credit_balances' => 1])
        ->and(DB::table('supplier_ledgers')->where('supplier_id', $foreignSupplier->id)->pluck('tenant_id')->all())->toEqual([$ambient])
        ->and(DB::table('customer_credit_ledger')->where('customer_id', $foreignCustomer)->pluck('tenant_id')->all())->toEqual([$ambient])
        ->and(DB::table('suppliers')->where('id', $foreignSupplier->id)->value('outstanding_balance'))->toEqual(70);

    // The old balances are saved beside the purge backup.
    $saved = json_decode(gzdecode(Storage::disk('local')->get($counts['balances_backup'])), true, 512, JSON_THROW_ON_ERROR);
    expect($saved['supplier_balances'][0])->toMatchArray(['id' => $old['supplier'], 'outstanding_balance' => 1500, 'opening_balance' => 1000])
        ->and($saved['supplier_ledgers'])->toHaveCount(2)
        ->and($saved['customer_credit_ledger'])->toHaveCount(2);

    // ── The records themselves are kept.
    expect(DB::table('customers')->where('id', $old['customer'])->exists())->toBeTrue()
        ->and(DB::table('warehouses')->where('id', $old['branch'])->exists())->toBeTrue()
        ->and(DB::table('expense_categories')->where('id', $old['expenseCategory'])->exists())->toBeTrue()
        ->and(DB::table('suppliers')->where('id', $old['supplier'])->value('name'))->toBe('Local Purchase (renamed here)')
        ->and(DB::table('sub_categories')->where('id', $old['sub'])->exists())->toBeTrue();

    // ── CT 023 keeps its category, its supplier and the unlisted code's link.
    $threads = DB::table('products')->where('tenant_id', 13)->where('sku', 'CT 023')->sole();
    expect([(int) $threads->department_id, (int) $threads->main_category_id, (int) $threads->sub_category_id])
        ->toBe([$old['department'], $old['main'], $old['sub']])
        ->and($threads->name)->toBe('COTTON TREADS 040')
        ->and((int) $threads->supplier_id)->toBe($old['supplier'])
        ->and((int) DB::table('unlisted_item_codes')->where('id', $old['unlisted'])->value('product_id'))->toBe((int) $threads->id);

    // ── New codes go under General → To Categorise → New Items; missing suppliers come back from the master.
    $unsorted = DB::table('main_categories')->where('tenant_id', 13)->where('name', 'To Categorise')->sole();
    expect((int) $unsorted->department_id)->toBe($old['department'])
        ->and(DB::table('products')->where('tenant_id', 13)->where('main_category_id', $unsorted->id)->count())->toBe(44129)
        ->and(DB::table('suppliers')->where('tenant_id', 13)->where('code', 'SUP0007')->value('name'))->toBe('WIJETHUNGA ENTERPRISES')
        ->and(DB::table('suppliers')->where('tenant_id', 13)->where('code', 'SUP0483')->count())->toBe(1)
        ->and(DB::table('suppliers')->where('tenant_id', 13)->where('code', 'SUP0548')->value('name'))->toBe('NABISHA PICTURE');

    // ── Stock: a lot, the branch total and a Bin Card line per positive quantity.
    $item = DB::table('products')->where('tenant_id', 13)->where('sku', 'CT 324-2')->sole();
    expect($item->barcode)->toBeNull();
    $stocked = collect(ItemsSource::load()->products)->first(fn ($p) => $p['opening_quantity'] > 0);
    $product = DB::table('products')->where('tenant_id', 13)->where('sku', $stocked['sku'])->sole();
    expect((float) DB::table('branch_stock')->where('product_id', $product->id)->value('quantity'))->toBe($stocked['opening_quantity'])
        ->and(DB::table('stock_movements')->where('product_id', $product->id)->count())->toBe(1);

    // ── "15%" in the sheet is a percentage Max. Cashier Discount.
    $dayBook = DB::table('products')->where('tenant_id', 13)->where('sku', '4144')->sole();
    expect($dayBook->max_discount_type)->toBe('percentage')
        ->and((float) $dayBook->max_discount)->toBe(15.0)
        ->and(DB::table('product_suppliers')->where('product_id', $dayBook->id)->value('max_discount_type'))->toBe('percentage');

    // ── Run again: nothing changes.
    expect(app(VisvamsCatalogueRefresh::class)->run([13]))->toBe([13 => 'already_imported'])
        ->and(TenantDataPurge::query()->where('tenant_id', 13)->count())->toBe(1);
});
