<?php

use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Customers\Customer;
use App\Models\Inventory\Grn;
use App\Models\Lookups\GrnStatus;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use App\Services\DocumentNumberService;
use App\Services\Tenancy\TenantProvisioner;
use Database\Seeders\GeographySeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function diamondMigration(string $file): object
{
    return require database_path("migrations/tenant_data/diamond/{$file}.php");
}

function leoLankaStock(): object
{
    return diamondMigration('2026_12_17_180000_add_leo_lanka_stock_to_diamond_main_branch');
}

function leoLankaInvoices(): object
{
    return diamondMigration('2026_12_17_180001_import_leo_lanka_customers_and_invoices');
}

/** Tenant 16 as it is live: the catalogue, a Main Branch and a Guruthalawa Branch. */
function provisionDiamond(): Tenant
{
    app(MenuSeeder::class)->run();
    app(PermissionsAndRolesSeeder::class)->run();
    app(GeographySeeder::class)->run();
    DB::table('tenants')->insert([
        'id' => 16, 'name' => 'Diamond V Auto Lanka (PVT) LTD', 'slug' => 'diamond', 'status' => Tenant::STATUS_ACTIVE,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $tenant = Tenant::query()->findOrFail(16);
    app(TenantProvisioner::class)->provision($tenant, ['name' => 'Owner', 'email' => 'diamond@example.test']);
    app(CurrentContext::class)->runForTenant($tenant, fn () => Branch::create(['name' => 'Guruthalawa Branch', 'is_active' => true]));
    diamondMigration('2026_12_06_100000_import_diamond_v_auto_lanka_catalogue')->up();

    return $tenant;
}

function diamondBranchId(string $name): int
{
    return (int) DB::table('warehouses')->where('tenant_id', 16)->where('name', $name)->value('id');
}

it('skips an absent tenant and refuses another business', function (): void {
    leoLankaStock()->up();
    leoLankaInvoices()->up();
    expect(DB::table('invoices')->count())->toBe(0)->and(DB::table('grns')->count())->toBe(0);

    provisionDiamond()->update(['name' => 'Someone else', 'slug' => 'someone-else']);
    expect(fn () => leoLankaStock()->up())->toThrow(RuntimeException::class, 'was not imported')
        ->and(fn () => leoLankaInvoices()->up())->toThrow(RuntimeException::class, 'were not imported');
});

it('receives the old stock into the Main Branch only, once', function (): void {
    provisionDiamond();
    leoLankaStock()->up();
    leoLankaStock()->up();

    $main = diamondBranchId('Main Branch');
    $stock = DB::table('branch_stock')->where('tenant_id', 16)->where('quantity', '<>', 0);
    $grns = DB::table('grns')->where('tenant_id', 16);
    $lot = DB::table('stock_batches as b')->join('products as p', 'p.id', '=', 'b.product_id')
        ->where('b.tenant_id', 16)->where('p.sku', 'PRIMA-BAJAJ-013')->first(['b.branch_id', 'b.available_quantity', 'b.sale_price', 'b.batch_cost']);

    expect($stock->count())->toBe(218)
        ->and((float) (clone $stock)->sum('quantity'))->toBe(10544.0)
        ->and((clone $stock)->where('branch_id', '<>', $main)->count())->toBe(0)
        ->and((float) DB::table('stock_batches')->where('tenant_id', 16)->selectRaw('SUM(available_quantity * sale_price) v')->value('v'))->toBe(15007305.0)
        ->and($grns->count())->toBe(1)
        ->and((int) $grns->value('grn_status_id'))->toBe(GrnStatus::CONFIRMED)
        ->and($grns->value('supplier_id'))->toBeNull()
        ->and((int) $lot->branch_id)->toBe($main)
        ->and((float) $lot->available_quantity)->toBe(112.0)
        ->and((float) $lot->batch_cost)->toBe(4000.0)
        ->and((float) $lot->sale_price)->toBe(5000.0);
});

it('receives each product at its cost from the cost sheet, and at zero where the sheet has none', function (): void {
    provisionDiamond();
    leoLankaStock()->up();

    $lots = fn () => DB::table('stock_batches')->where('tenant_id', 16);
    $lot = fn (string $sku) => DB::table('stock_batches as b')->join('products as p', 'p.id', '=', 'b.product_id')
        ->where('b.tenant_id', 16)->where('p.sku', $sku)->first(['b.batch_cost', 'b.sale_price', 'b.available_quantity']);

    // 206 of the 218 products are on the sheet: 10,504 units, Rs. 11,484,048 at cost.
    expect($lots()->where('batch_cost', '>', 0)->count())->toBe(206)
        ->and($lots()->where('batch_cost', 0)->count())->toBe(12)
        ->and(round((float) $lots()->selectRaw('SUM(available_quantity * batch_cost) v')->value('v'), 2))->toBe(11484048.0)
        // What goes on the shelf at what price is unchanged by the costs.
        ->and((float) $lots()->selectRaw('SUM(available_quantity * sale_price) v')->value('v'))->toBe(15007305.0)
        // A fraction of a rupee survives, and so does a cost over the selling price (Rs. 2,180 against Rs. 1,650).
        ->and((float) $lot('PRIMA-APEBO-013')->batch_cost)->toBe(1638.4)
        ->and((float) $lot('GNJ-ARM-001')->batch_cost)->toBe(2180.0)
        ->and((float) $lot('GNJ-ARM-001')->sale_price)->toBe(1650.0)
        // Not on the sheet.
        ->and((float) $lot('PRIMA-BAJAJ-031')->batch_cost)->toBe(0.0)
        ->and((float) $lot('PRIMA-BAJAJ-031')->sale_price)->toBe(1200.0);

    // The same costs on the books of the receipt, with nobody owed anything.
    $movements = DB::table('stock_movements')->where('tenant_id', 16);
    $grn = DB::table('grns')->where('tenant_id', 16)->first();
    expect(round((float) $movements->selectRaw('SUM(quantity_change * unit_cost) v')->value('v'), 2))->toBe(11484048.0)
        ->and(round((float) $grn->total_cost, 2))->toBe(11484048.0)
        ->and($grn->supplier_id)->toBeNull()
        ->and(DB::table('supplier_ledgers')->where('tenant_id', 16)->count())->toBe(0)
        ->and(DB::table('supplier_payments')->where('tenant_id', 16)->count())->toBe(0);
});

it('stops rather than lose the costs where the workspace has purchase costs switched off', function (): void {
    $tenant = provisionDiamond();
    $tenant->settingsRow()->updateOrCreate([], ['cost_tracking_mode' => 'disabled']);

    expect(fn () => leoLankaStock()->up())->toThrow(RuntimeException::class, 'cost tracking switched off')
        ->and(DB::table('grns')->where('tenant_id', 16)->count())->toBe(0);
});

it('imports nothing where calculated costs refuse a selling price below the cost', function (): void {
    $tenant = provisionDiamond();
    $tenant->settingsRow()->updateOrCreate([], ['inventory_cost_price_mode' => 'calculated']);

    // Eight products cost more than the old system sells them for.
    expect(fn () => leoLankaStock()->up())->toThrow(ValidationException::class, 'below the minimum selling price')
        ->and(DB::table('grns')->where('tenant_id', 16)->count())->toBe(0)
        ->and(DB::table('stock_batches')->where('tenant_id', 16)->count())->toBe(0);
});

it('does not add the stock on top of stock already in the Main Branch', function (): void {
    provisionDiamond();
    DB::table('branch_stock')->insert([
        'tenant_id' => 16, 'branch_id' => diamondBranchId('Main Branch'), 'quantity' => 5,
        'product_id' => DB::table('products')->where('tenant_id', 16)->where('sku', 'PRIMA-BAJAJ-013')->value('id'),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => leoLankaStock()->up())->toThrow(RuntimeException::class, 'PRIMA-BAJAJ-013')
        ->and(DB::table('grns')->where('tenant_id', 16)->count())->toBe(0);
});

it('brings the customers and every invoice over as legacy invoices, with the old balances', function (): void {
    $tenant = provisionDiamond();
    app(CurrentContext::class)->runForTenant($tenant, fn () => Customer::create(['business_name' => 'ishan  motors', 'phone' => '070 286 9013']));
    leoLankaInvoices()->up();
    leoLankaInvoices()->up();

    $main = diamondBranchId('Main Branch');
    $invoices = fn () => DB::table('invoices')->where('tenant_id', 16);

    // 75, one of them already here.
    expect(DB::table('customers')->where('tenant_id', 16)->count())->toBe(75)
        ->and(DB::table('customers')->where('tenant_id', 16)->where('phone', '0789900555')->count())->toBe(2)
        ->and(DB::table('customers')->where('tenant_id', 16)->whereNotNull('legacy_city')->count())->toBe(0)
        ->and($invoices()->count())->toBe(158)
        ->and($invoices()->where('is_legacy', true)->where('channel', 'legacy')->where('branch_id', $main)->count())->toBe(158)
        ->and($invoices()->whereNull('customer_id')->count())->toBe(25)
        ->and(round((float) $invoices()->sum('net_total'), 2))->toBe(30707940.73)
        ->and(round((float) $invoices()->sum('paid_amount'), 2))->toBe(15067621.80)
        ->and(round((float) $invoices()->sum('balance'), 2))->toBe(15640318.93)
        ->and(DB::table('invoice_items')->where('tenant_id', 16)->count())->toBe(888)
        ->and(DB::table('invoice_items')->where('tenant_id', 16)->whereNull('product_id')->count())->toBe(0)
        ->and(DB::table('invoice_settlements')->where('tenant_id', 16)->whereNotNull('pos_session_id')->count())->toBe(0)
        // Nothing left the shelves.
        ->and(DB::table('stock_movements')->where('tenant_id', 16)->count())->toBe(0);

    app(CurrentContext::class)->runForTenant($tenant, function (): void {
        $get = fn (string $number): Invoice => Invoice::withoutGlobalScopes()->where('tenant_id', 16)->where('invoice_number', $number)->firstOrFail();

        // Discount and credit note stay one discount; the rest is still owed.
        $mixed = $get('INV-2026-000074');
        expect((float) $mixed->subtotal)->toBe(318500.0)->and((float) $mixed->discount)->toBe(308750.0)
            ->and((float) $mixed->balance)->toBe(9750.0)->and($mixed->note)->toContain('CN-202600024');

        // An uncleared cheque is named, not counted as paid.
        $cheque = $get('INV-2026-000026');
        expect((float) $cheque->balance)->toBe(500500.0)->and($cheque->note)->toContain('Cheque 549646')
            ->and($cheque->customer->business_name)->toBe('SM AUTO TRADING & DISTRIBUTIONS');

        // Cleared by a credit note: paid, not zero.
        expect((float) $get('OB-000143')->net_total)->toBe(174450.0)->and((float) $get('OB-000143')->balance)->toBe(0.0)
            // The export's 2026-12-05 11:27:50 (UTC-shifted) was 11:57 in Sri Lanka.
            ->and($get('INV-2026-000131')->created_at->format('Y-m-d H:i:s'))->toBe('2026-12-05 11:57:50')
            // Opening balances carry a date and no time.
            ->and($get('OB-000141')->created_at->format('Y-m-d H:i:s'))->toBe('2026-10-01 00:00:00');

        // The old numbers do not push the workspace's own numbering along.
        expect(app(DocumentNumberService::class)->highestIssued('invoice'))->toBe(0);
    });

    expect(Auth::guard('web')->user())->toBeNull();
});

it('imports nothing when an old number is already used for another amount', function (): void {
    provisionDiamond();
    leoLankaInvoices()->up();
    DB::table('invoices')->where('tenant_id', 16)->where('invoice_number', 'INV-2026-000131')->update(['net_total' => 1]);

    expect(fn () => leoLankaInvoices()->up())->toThrow(RuntimeException::class, 'INV-2026-000131');
});
