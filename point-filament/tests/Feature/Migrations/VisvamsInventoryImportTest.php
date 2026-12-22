<?php

use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDataPurge;
use App\Models\Inventory\VisvamsImport;
use App\Models\Lookups\Status;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use App\Services\SupplierPricing;
use App\Services\Tenancy\DataPurge\PurgeBackup;
use App\Services\VisvamsInventoryImport;
use Database\Seeders\LookupSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// The purge writes its backup to the local disk.
beforeEach(fn () => Storage::fake('local'));

function visvamsTenant(int $id): Tenant
{
    $tenant = Tenant::forceCreate(['id' => $id, 'name' => $id === 13 ? 'VISVAM TRADERS' : 'VISVAM Test',
        'slug' => 'visvams-'.$id, 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($tenant, fn () => (new LookupSeeder)->run());

    return $tenant;
}

/**
 * What the faulty first import left behind: a product filed under the old
 * legacy category, its supplier and price, a lot, and the old import records.
 *
 * @return array{product: int, supplier: int, customer: int}
 */
function visvamsOldData(Tenant $tenant): array
{
    return app(CurrentContext::class)->runForTenant($tenant, function () use ($tenant): array {
        $now = now();
        $supplier = Supplier::create(['name' => 'Old faulty supplier', 'notes' => 'VISVAM legacy report supplier label',
            'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
        $category = DB::table('main_categories')->insertGetId(['tenant_id' => $tenant->id, 'name' => 'VISVAM Legacy Catalogue',
            'sort_code' => 'VISVAM', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $product = Product::create(['name' => 'Old faulty product', 'sku' => 'OLD-1', 'barcode' => '4796001322437', 'main_category_id' => $category]);
        DB::table('product_suppliers')->insert(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'supplier_id' => $supplier->id,
            'sale_price' => 10, 'max_discount' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $branch = testBranch(['name' => VisvamsInventoryImport::MAIN_BRANCH]);
        DB::table('stock_batches')->insert(['tenant_id' => $tenant->id, 'uuid' => (string) Str::ulid(), 'branch_id' => $branch->id,
            'product_id' => $product->id, 'internal_batch_number' => 'VISVAM-T'.$tenant->id.'-B1-P1', 'received_quantity' => 5,
            'available_quantity' => 5, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $run = DB::table('visvams_imports')->insertGetId(['tenant_id' => $tenant->id, 'import_key' => 'visvams-opening-2026-11-17',
            'source_fingerprints' => '{}', 'source_reports' => '{}', 'completed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('visvams_import_rows')->insert(['tenant_id' => $tenant->id, 'import_id' => $run, 'product_id' => $product->id,
            'supplier_id' => $supplier->id, 'source_file' => 'Zero_Stock_Report.json', 'source_row' => 1,
            'original_data' => '{}', 'review_flags' => '[]', 'needs_review' => false]);
        $customer = DB::table('customers')->insertGetId(['tenant_id' => $tenant->id, 'uuid' => (string) Str::ulid(),
            'business_name' => 'Walk-in regular', 'phone' => '0770000000', 'created_at' => $now, 'updated_at' => $now]);

        return ['product' => $product->id, 'supplier' => $supplier->id, 'customer' => $customer];
    });
}

it('skips absent destination tenants without writing anywhere else', function (): void {
    $ambient = currentTestTenant()->id;
    $tenantCount = Tenant::query()->count();
    (require database_path('migrations/tenant_data/visvam-traders/2026_11_27_180001_reload_visvams_catalogue.php'))->up();

    expect(app(VisvamsInventoryImport::class)->run())->toBe([14 => 'tenant_missing', 13 => 'tenant_missing'])
        ->and(DB::table('visvams_imports')->count())->toBe(0)
        ->and(DB::table('products')->count())->toBe(0)
        ->and(DB::table('suppliers')->count())->toBe(0)
        ->and(Tenant::query()->count())->toBe($tenantCount)
        ->and(app(CurrentContext::class)->tenantId())->toBe($ambient);
});

it('rejects unintended tenant ids and invalid CLI arguments before writing', function (): void {
    expect(fn () => app(VisvamsInventoryImport::class)->run([currentTestTenant()->id]))->toThrow(RuntimeException::class);
    $this->artisan('visvams:import', ['--tenant' => ['13oops']])->assertFailed();
    $this->artisan('visvams:review', ['tenant' => '1'])->assertFailed();
    $this->artisan('visvams:review', ['tenant' => '13', '--limit' => '-1'])->assertFailed();
    expect(DB::table('visvams_imports')->count())->toBe(0);
});

it('leaves the tenant exactly as it was when the new data cannot be loaded', function (): void {
    $tenant = visvamsTenant(13);
    $old = visvamsOldData($tenant);

    // A product the purge keeps (the system Packaging category) already has a VISVAM item code.
    app(CurrentContext::class)->runForTenant($tenant, function () use ($tenant): void {
        $now = now();
        $packaging = DB::table('main_categories')->insertGetId(['tenant_id' => $tenant->id, 'name' => 'Packaging & Add-ons',
            'sort_code' => 'PKG', 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        Product::create(['name' => 'Carrier bag', 'sku' => 'CT 324', 'main_category_id' => $packaging]);
    });

    expect(fn () => app(VisvamsInventoryImport::class)->run([13]))->toThrow(RuntimeException::class, 'already has a product with a VISVAM item code')
        ->and(DB::table('products')->where('id', $old['product'])->exists())->toBeTrue()
        ->and(DB::table('suppliers')->where('id', $old['supplier'])->exists())->toBeTrue()
        ->and(DB::table('stock_batches')->where('tenant_id', 13)->count())->toBe(1)
        ->and(DB::table('visvams_imports')->where('tenant_id', 13)->value('import_key'))->toBe('visvams-opening-2026-11-17')
        ->and(DB::table('products')->where('tenant_id', 13)->count())->toBe(2)
        ->and(TenantDataPurge::query()->where('tenant_id', 13)->count())->toBe(0)
        ->and(glob(PurgeBackup::absolutePath(config('tenancy-purge.backup_directory').'/13').'/*') ?: [])->toBe([]);
});

it('replaces the VISVAM tenants\' data with the supplier master and products, one supplier each', function (): void {
    $ambient = currentTestTenant()->id;
    $tenants = [13 => visvamsTenant(13), 14 => visvamsTenant(14)];
    $old = [13 => visvamsOldData($tenants[13]), 14 => visvamsOldData($tenants[14])];

    // The deployment migration itself, against the real tenant ids.
    (require database_path('migrations/tenant_data/visvam-traders/2026_11_27_180001_reload_visvams_catalogue.php'))->up();
    expect(app(CurrentContext::class)->tenantId())->toBe($ambient)
        ->and(DB::table('products')->where('tenant_id', $ambient)->count())->toBe(0);

    foreach ($tenants as $id => $tenant) {
        $run = DB::table('visvams_imports')->where('tenant_id', $id)->sole();
        $counts = json_decode($run->counts, true, 512, JSON_THROW_ON_ERROR);
        expect($run->import_key)->toBe(VisvamsInventoryImport::KEY)
            ->and($run->completed_at)->not->toBeNull()
            ->and($counts)->toMatchArray(['products' => 43917, 'product_suppliers' => 43917, 'source_rows' => 43917,
                'suppliers' => 547, 'opening_lots' => 11992, 'opening_movements' => 11992,
                'main_categories' => 55, 'sub_categories' => 1267, 'opening_quantity' => 140694.75]);

        // ── The old data is gone, with a backup that Master Control can restore.
        expect(DB::table('products')->where('id', $old[$id]['product'])->exists())->toBeFalse()
            ->and(DB::table('suppliers')->where('id', $old[$id]['supplier'])->exists())->toBeFalse()
            ->and(DB::table('main_categories')->where('tenant_id', $id)->where('name', 'VISVAM Legacy Catalogue')->exists())->toBeFalse()
            ->and(DB::table('customers')->where('id', $old[$id]['customer'])->exists())->toBeTrue()
            ->and(DB::table('products')->where('tenant_id', $id)->count())->toBe(43917);
        $purge = TenantDataPurge::query()->where('tenant_id', $id)->sole();
        expect($purge->central_admin_id)->toBeNull()
            ->and($purge->note)->toContain(VisvamsInventoryImport::KEY)
            ->and(PurgeBackup::exists($purge->backup_path))->toBeTrue()
            ->and($counts['purge'])->toBe($purge->uuid);

        // ── Suppliers: the master's code and fields, credit days as Payment Terms.
        $supplier = DB::table('suppliers')->where('tenant_id', $id)->where('code', 'SUP0007')->sole();
        expect($supplier)->toMatchObject(['name' => 'WIJETHUNGA ENTERPRISES', 'category' => 'ASSORTED', 'city' => 'KULIYAPITIYA',
            'phone' => '0767512557 /5656411', 'fax' => null])
            ->and(DB::table('payment_terms')->where('id', $supplier->payment_terms_id)->first())->toMatchObject(['net_days' => 50, 'name' => 'Net 50 Days'])
            ->and(DB::table('supplier_contacts')->where('supplier_id', $supplier->id)->pluck('name')->all())->toBe(['MR.NADUN SHANAKA'])
            ->and(DB::table('suppliers')->where('tenant_id', $id)->where('code', 'SUP0058')->value('payment_terms_id'))
            ->toBe(DB::table('payment_terms')->where('tenant_id', $id)->where('code', 'net60')->value('id'));
        $placeholder = DB::table('suppliers')->where('tenant_id', $id)->where('code', 'SUP0004')->sole();
        expect($placeholder->city)->toBeNull()
            ->and(DB::table('supplier_contacts')->where('supplier_id', $placeholder->id)->exists())->toBeFalse()
            ->and(DB::table('suppliers')->where('tenant_id', $id)->where('outstanding_balance', '!=', 0)->exists())->toBeFalse();

        // ── Every product has exactly its one supplier, with cost, price and discount.
        expect(DB::table('product_suppliers')->where('tenant_id', $id)->select('product_id')->groupBy('product_id')->havingRaw('COUNT(*) > 1')->get())->toHaveCount(0);
        $product = DB::table('products')->where('tenant_id', $id)->where('sku', '4791111155159')->sole();
        $price = DB::table('product_suppliers')->where('product_id', $product->id)->sole();
        $department = DB::table('departments')->where('id', $product->department_id)->value('name');
        expect($product->barcode)->toBe('4791111155159')
            ->and($department)->toBe('Default Department')
            ->and(DB::table('main_categories')->where('id', $product->main_category_id)->value('name'))->toBe('Default Main Category (Default Department)')
            ->and(DB::table('sub_categories')->where('id', $product->sub_category_id)->value('name'))->toBe('After Shave')
            ->and(DB::table('suppliers')->where('id', $price->supplier_id)->value('name'))->toBe('Crown Agency (hemas)')
            ->and((float) $price->supplier_price)->toBe(671.74)
            ->and((float) $price->sale_price)->toBe(790.0)
            ->and((float) $price->max_discount)->toBe(0.0)
            ->and($price->max_discount_type)->toBe('fixed');

        // ── Each product is bought from its one supplier, the one its prices are with.
        $biggest = DB::table('suppliers')->where('tenant_id', $id)->where('code', 'SUP0483')->value('id');
        expect($counts['product_supplier'])->toBe(43917)
            ->and((int) $product->supplier_id)->toBe((int) $price->supplier_id)
            ->and(DB::table('products')->where('tenant_id', $id)->whereNull('supplier_id')->exists())->toBeFalse()
            ->and(DB::table('products')->where('supplier_id', $biggest)->count())->toBe(3294)
            ->and(DB::table('product_suppliers as ps')->join('products as p', 'p.id', '=', 'ps.product_id')
                ->where('ps.tenant_id', $id)->whereColumn('ps.supplier_id', '!=', 'p.supplier_id')->exists())->toBeFalse();

        // ── Opening stock on the Main Branch: lot, branch total and Bin Card agree.
        $branch = DB::table('warehouses')->where('tenant_id', $id)->where('name', VisvamsInventoryImport::MAIN_BRANCH)->whereNull('deleted_at')->value('id');
        expect(round((float) DB::table('branch_stock')->where('tenant_id', $id)->where('branch_id', $branch)->sum('quantity'), 2))->toBe(140694.75)
            ->and(DB::table('branch_stock')->where('tenant_id', $id)->where('quantity', '<=', 0)->exists())->toBeFalse()
            ->and(DB::table('stock_batches')->where('tenant_id', $id)->min('internal_batch_number'))->toBe('BATCH-000001')
            ->and(DB::table('stock_batches')->where('tenant_id', $id)->whereNotNull('grn_id')->exists())->toBeFalse();
        $drift = DB::table('branch_stock as s')
            ->join('stock_batches as b', fn ($j) => $j->on('b.product_id', '=', 's.product_id')->on('b.branch_id', '=', 's.branch_id'))
            ->join('stock_movements as m', 'm.stock_batch_id', '=', 'b.id')
            ->where('s.tenant_id', $id)
            ->where(fn ($q) => $q->whereColumn('s.quantity', '!=', 'b.available_quantity')->orWhereColumn('s.quantity', '!=', 'm.quantity_after'))
            ->count();
        expect($drift)->toBe(0);

        $discounted = DB::table('product_suppliers')->where('tenant_id', $id)->where('max_discount', '>', 0)
            ->whereIn('product_id', DB::table('stock_batches')->select('product_id')->where('tenant_id', $id))->first();
        $lot = DB::table('stock_batches')->where('product_id', $discounted->product_id)->sole();
        expect((float) $lot->sale_price)->toBe((float) $discounted->sale_price)
            ->and((float) $lot->discount_limit_price)->toBe(SupplierPricing::cashierLimit($discounted->sale_price, $discounted->max_discount))
            ->and((float) $lot->batch_cost)->toBe((float) $discounted->supplier_price);

        // The quantity typed as a barcode is held back, and its source kept for review.
        $dettol = DB::table('products')->where('tenant_id', $id)->where('sku', '4792037313258')->value('id');
        $audit = DB::table('visvams_import_rows')->where('product_id', $dettol)->sole();
        expect(DB::table('branch_stock')->where('product_id', $dettol)->exists())->toBeFalse()
            ->and(json_decode($audit->review_flags, true))->toContain('quantity_outlier_held')
            ->and((float) json_decode($audit->original_data, true)['available_qty'])->toBe(4172037313214.0);

        // Fractional legacy quantities get a unit that allows fractions.
        $metre = DB::table('products')->where('tenant_id', $id)->where('sku', 'TCT60')->value('base_unit_id');
        expect(DB::table('unit_of_measures')->where('id', $metre)->value('code'))->toBe('MTR');
    }

    // Reloading again is a no-op; a new supplier continues the master's codes.
    expect(app(VisvamsInventoryImport::class)->run())->toBe([14 => 'already_imported', 13 => 'already_imported'])
        ->and(DB::table('products')->whereIn('tenant_id', [13, 14])->count())->toBe(87834);
    $code = app(CurrentContext::class)->runForTenant($tenants[13], fn () => Supplier::create(['name' => 'New supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)])->code);
    expect($code)->toBe('SUP0548');

    $this->artisan('visvams:review', ['tenant' => '13', '--limit' => '1'])->expectsOutputToContain('"tenant_id":13')->assertSuccessful();
    expect(fn () => (require database_path('migrations/tenant_data/visvam-traders/2026_11_27_180001_reload_visvams_catalogue.php'))->down())->toThrow(RuntimeException::class);
    expect(DB::table('stock_movements')->whereIn('tenant_id', [13, 14])->where('reference_type', VisvamsImport::class)->count())->toBe(23984);
});

it('never clears a workspace that is not VISVAM\'s by name, whatever its id', function (): void {
    $tenant = Tenant::forceCreate(['id' => 13, 'name' => 'Corner Grocery', 'slug' => 'corner-13', 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($tenant, fn () => (new LookupSeeder)->run());
    $old = visvamsOldData($tenant);

    expect(app(VisvamsInventoryImport::class)->run([13]))->toBe([13 => 'not_visvams'])
        ->and(DB::table('products')->where('id', $old['product'])->exists())->toBeTrue()
        ->and(DB::table('suppliers')->where('id', $old['supplier'])->exists())->toBeTrue()
        ->and(DB::table('customers')->where('id', $old['customer'])->exists())->toBeTrue()
        ->and(DB::table('visvams_imports')->where('tenant_id', 13)->where('import_key', VisvamsInventoryImport::KEY)->exists())->toBeFalse()
        ->and(TenantDataPurge::query()->where('tenant_id', 13)->count())->toBe(0);

    $this->artisan('visvams:import', ['--tenant' => ['13']])->expectsOutputToContain('Tenant 13: not_visvams')->assertFailed();
});

it('never clears a VISVAM workspace that has sales, receipts or payments of its own unless forced', function (): void {
    $tenant = visvamsTenant(13);
    $old = visvamsOldData($tenant);
    // A receipt made on this server: the workspace has been trading here.
    $branchId = DB::table('warehouses')->where('tenant_id', $tenant->id)->value('id');
    DB::table('grns')->insert(['tenant_id' => $tenant->id, 'branch_id' => $branchId, 'grn_number' => 'DOC-00001',
        'grn_status_id' => \App\Models\Lookups\GrnStatus::DRAFT, 'created_at' => now(), 'updated_at' => now()]);

    // What the deployment's migration does: never forced.
    (require database_path('migrations/tenant_data/visvam-traders/2026_11_27_180001_reload_visvams_catalogue.php'))->up();

    expect(app(VisvamsInventoryImport::class)->tradingRecords($tenant->id))->toBe(['grns'])
        ->and(app(VisvamsInventoryImport::class)->run([13]))->toBe([13 => 'kept_trading_records'])
        ->and(DB::table('products')->where('id', $old['product'])->exists())->toBeTrue()
        ->and(DB::table('suppliers')->where('id', $old['supplier'])->exists())->toBeTrue()
        ->and(DB::table('grns')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(DB::table('visvams_imports')->where('tenant_id', 13)->where('import_key', VisvamsInventoryImport::KEY)->exists())->toBeFalse()
        ->and(TenantDataPurge::query()->where('tenant_id', 13)->count())->toBe(0);

    $this->artisan('visvams:import', ['--tenant' => ['13']])
        ->expectsOutputToContain('Tenant 13: kept_trading_records')
        ->expectsOutputToContain('Add --force')
        ->assertFailed();
});

it('reruns the whole load over a VISVAM workspace already loaded and trading, clearing its records too', function (): void {
    $tenant = visvamsTenant(13);
    $old = visvamsOldData($tenant);
    // Loaded before under the previous key, and trading since.
    DB::table('visvams_imports')->where('tenant_id', 13)->update(['import_key' => 'visvams-catalogue-2026-11-27']);
    $branchId = DB::table('warehouses')->where('tenant_id', $tenant->id)->value('id');
    DB::table('grns')->insert(['tenant_id' => $tenant->id, 'branch_id' => $branchId, 'grn_number' => 'DOC-00001',
        'grn_status_id' => \App\Models\Lookups\GrnStatus::DRAFT, 'created_at' => now(), 'updated_at' => now()]);

    $migration = require database_path('migrations/tenant_data/visvam-traders/2026_12_08_120000_rerun_visvams_catalogue.php');
    $migration->up();

    $run = DB::table('visvams_imports')->where('tenant_id', 13)->sole();
    expect($run->import_key)->toBe(VisvamsInventoryImport::KEY)
        ->and($run->completed_at)->not->toBeNull()
        ->and(DB::table('grns')->where('tenant_id', 13)->count())->toBe(0)
        ->and(DB::table('products')->where('id', $old['product'])->exists())->toBeFalse()
        ->and(DB::table('suppliers')->where('id', $old['supplier'])->exists())->toBeFalse()
        ->and(DB::table('customers')->where('id', $old['customer'])->exists())->toBeTrue()
        ->and(DB::table('products')->where('tenant_id', 13)->count())->toBe(43917)
        ->and(DB::table('suppliers')->where('tenant_id', 13)->count())->toBe(547)
        ->and(TenantDataPurge::query()->where('tenant_id', 13)->count())->toBe(1);

    // Run again, it changes nothing; the rerun cannot be rolled back automatically.
    $migration->up();
    expect(TenantDataPurge::query()->where('tenant_id', 13)->count())->toBe(1)
        ->and(fn () => $migration->down())->toThrow(RuntimeException::class);
});
