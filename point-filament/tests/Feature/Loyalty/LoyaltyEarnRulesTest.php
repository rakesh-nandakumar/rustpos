<?php

use App\Filament\Resources\LoyaltyProgramResource\Pages\CreateLoyaltyProgram;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Loyalty\LoyaltyEarnRule;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/Helpers.php';

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function loyaltyEarnRulesUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_loyalty.access', 'isms_loyalty.manage',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

test('specificity order: product rule overrides sub-category rule', function () {
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $customer = loyaltyTestCustomer();

    // Create main category rule (2x multiplier)
    $mainCategory = MainCategory::firstOrCreate(['sort_code' => 'CAT1'], ['name' => 'Category 1', 'is_active' => true]);
    LoyaltyEarnRule::create([
        'program_id' => $program->id,
        'name' => 'Main Category Rule',
        'scope_type' => LoyaltyEarnRule::SCOPE_MAIN_CATEGORY,
        'scope_id' => $mainCategory->id,
        'mode' => LoyaltyEarnRule::MODE_MULTIPLIER,
        'multiplier' => 2,
        'is_active' => true,
    ]);

    // Create sub-category rule (3x multiplier)
    $subCategory = SubCategory::create([
        'main_category_id' => $mainCategory->id,
        'name' => 'Sub Category 1',
        'is_active' => true,
    ]);
    LoyaltyEarnRule::create([
        'program_id' => $program->id,
        'name' => 'Sub Category Rule',
        'scope_type' => LoyaltyEarnRule::SCOPE_SUB_CATEGORY,
        'scope_id' => $subCategory->id,
        'mode' => LoyaltyEarnRule::MODE_MULTIPLIER,
        'multiplier' => 3,
        'is_active' => true,
    ]);

    // Create product rule (5x multiplier)
    $product = Product::create([
        'name' => 'Test Product',
        'sku' => 'SKU-'.uniqid(),
        'main_category_id' => $mainCategory->id,
        'sub_category_id' => $subCategory->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 1000,
        'vat_rate' => 15,
    ]);

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 1000,
        'batch_cost' => 500,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);
    $invoice->items()->first()->update(['product_id' => $product->id, 'sub_category_id' => $subCategory->id]);

    app(LoyaltyService::class)->earn($customer, $invoice);

    // Should use product rule (5x multiplier = 5000 points)
    $transaction = DB::table('loyalty_point_transactions')->where('invoice_id', $invoice->id)->first();
    expect((float) $transaction->points)->toBe(5000.0);
});

test('exclude zeroes only that line', function () {
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $customer = loyaltyTestCustomer();

    $mainCategory = MainCategory::firstOrCreate(['sort_code' => 'CAT1'], ['name' => 'Category 1', 'is_active' => true]);

    // Create exclude rule for main category
    LoyaltyEarnRule::create([
        'program_id' => $program->id,
        'name' => 'Exclude Category',
        'scope_type' => LoyaltyEarnRule::SCOPE_MAIN_CATEGORY,
        'scope_id' => $mainCategory->id,
        'mode' => LoyaltyEarnRule::MODE_EXCLUDE,
        'is_active' => true,
    ]);

    // Create product in excluded category
    $product1 = Product::create([
        'name' => 'Excluded Product',
        'sku' => 'SKU-'.uniqid(),
        'main_category_id' => $mainCategory->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 1000,
        'vat_rate' => 15,
    ]);

    // Create product in different category
    $mainCategory2 = MainCategory::firstOrCreate(['sort_code' => 'CAT2'], ['name' => 'Category 2', 'is_active' => true]);
    $product2 = Product::create([
        'name' => 'Normal Product',
        'sku' => 'SKU-'.uniqid(),
        'main_category_id' => $mainCategory2->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 1000,
        'vat_rate' => 15,
    ]);

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product1->id,
        'internal_batch_number' => 'BATCH-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 1000,
        'batch_cost' => 500,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product2->id,
        'internal_batch_number' => 'BATCH-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 1000,
        'batch_cost' => 500,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $invoice = Invoice::create([
        'invoice_number' => 'INV-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'subtotal' => 2000 / 1.15,
        'vat_total' => 2000 - (2000 / 1.15),
        'total' => 2000,
        'net_total' => 2000,
        'discount' => 0,
        'invoice_payable' => 2000,
        'paid_amount' => 2000,
        'balance' => 0,
        'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CREATED),
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::PAID),
        'channel' => 'pos',
    ]);

    InvoiceItem::create([
        'invoice_id' => $invoice->id,
        'product_id' => $product1->id,
        'unit_id' => UnitOfMeasure::first()->id,
        'quantity' => 1,
        'unit_price' => 1000,
        'vat_rate' => 15,
        'line_total' => 1000,
        'vat_amount' => 150,
        'gross_total' => 1150,
    ]);

    InvoiceItem::create([
        'invoice_id' => $invoice->id,
        'product_id' => $product2->id,
        'unit_id' => UnitOfMeasure::first()->id,
        'quantity' => 1,
        'unit_price' => 1000,
        'vat_rate' => 15,
        'line_total' => 1000,
        'vat_amount' => 150,
        'gross_total' => 1150,
    ]);

    app(LoyaltyService::class)->earn($customer, $invoice);

    // Only product2 should earn points (1000 points)
    $transaction = DB::table('loyalty_point_transactions')->where('invoice_id', $invoice->id)->first();
    expect((float) $transaction->points)->toBe(1000.0);
});

test('inactive and expired rules are ignored', function () {
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $customer = loyaltyTestCustomer();

    $mainCategory = MainCategory::firstOrCreate(['sort_code' => 'CAT1'], ['name' => 'Category 1', 'is_active' => true]);

    // Create inactive rule
    LoyaltyEarnRule::create([
        'program_id' => $program->id,
        'name' => 'Inactive Rule',
        'scope_type' => LoyaltyEarnRule::SCOPE_MAIN_CATEGORY,
        'scope_id' => $mainCategory->id,
        'mode' => LoyaltyEarnRule::MODE_MULTIPLIER,
        'multiplier' => 10,
        'is_active' => false,
    ]);

    // Create expired rule
    LoyaltyEarnRule::create([
        'program_id' => $program->id,
        'name' => 'Expired Rule',
        'scope_type' => LoyaltyEarnRule::SCOPE_MAIN_CATEGORY,
        'scope_id' => $mainCategory->id,
        'mode' => LoyaltyEarnRule::MODE_MULTIPLIER,
        'multiplier' => 10,
        'is_active' => true,
        'starts_at' => now()->subDays(10)->toDateString(),
        'ends_at' => now()->subDays(5)->toDateString(),
    ]);

    $product = Product::create([
        'name' => 'Test Product',
        'sku' => 'SKU-'.uniqid(),
        'main_category_id' => $mainCategory->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 1000,
        'vat_rate' => 15,
    ]);

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 1000,
        'batch_cost' => 500,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);
    $invoice->items()->first()->update(['product_id' => $product->id]);

    app(LoyaltyService::class)->earn($customer, $invoice);

    // Should use base rate (1000 points), not the 10x rules
    $transaction = DB::table('loyalty_point_transactions')->where('invoice_id', $invoice->id)->first();
    expect((float) $transaction->points)->toBe(1000.0);
});

test('bundle lines ignore rules', function () {
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $customer = loyaltyTestCustomer();

    $mainCategory = MainCategory::firstOrCreate(['sort_code' => 'CAT1'], ['name' => 'Category 1', 'is_active' => true]);

    // Create multiplier rule
    LoyaltyEarnRule::create([
        'program_id' => $program->id,
        'name' => 'Category Rule',
        'scope_type' => LoyaltyEarnRule::SCOPE_MAIN_CATEGORY,
        'scope_id' => $mainCategory->id,
        'mode' => LoyaltyEarnRule::MODE_MULTIPLIER,
        'multiplier' => 5,
        'is_active' => true,
    ]);

    $product = Product::create([
        'name' => 'Test Product',
        'sku' => 'SKU-'.uniqid(),
        'main_category_id' => $mainCategory->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 1000,
        'vat_rate' => 15,
    ]);

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 1000,
        'batch_cost' => 500,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);
    $invoice->items()->first()->update(['product_id' => $product->id, 'product_bundle_id' => 999]);

    app(LoyaltyService::class)->earn($customer, $invoice);

    // Bundle component should earn 0 points
    $transaction = DB::table('loyalty_point_transactions')->where('invoice_id', $invoice->id)->first();
    expect((float) $transaction->points)->toBe(0.0);
});

test('header discount spreads proportionally', function () {
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $customer = loyaltyTestCustomer();

    $mainCategory = MainCategory::firstOrCreate(['sort_code' => 'CAT1'], ['name' => 'Category 1', 'is_active' => true]);

    // Create 2x multiplier rule
    LoyaltyEarnRule::create([
        'program_id' => $program->id,
        'name' => 'Category Rule',
        'scope_type' => LoyaltyEarnRule::SCOPE_MAIN_CATEGORY,
        'scope_id' => $mainCategory->id,
        'mode' => LoyaltyEarnRule::MODE_MULTIPLIER,
        'multiplier' => 2,
        'is_active' => true,
    ]);

    $product = Product::create([
        'name' => 'Test Product',
        'sku' => 'SKU-'.uniqid(),
        'main_category_id' => $mainCategory->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 1000,
        'vat_rate' => 15,
    ]);

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 1000,
        'batch_cost' => 500,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    // Create invoice with header discount
    $invoice = Invoice::create([
        'invoice_number' => 'INV-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'subtotal' => 2000 / 1.15,
        'vat_total' => 2000 - (2000 / 1.15),
        'total' => 2000,
        'net_total' => 1500, // 500 discount
        'discount' => 500,
        'invoice_payable' => 1500,
        'paid_amount' => 1500,
        'balance' => 0,
        'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CREATED),
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::PAID),
        'channel' => 'pos',
    ]);

    InvoiceItem::create([
        'invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'unit_id' => UnitOfMeasure::first()->id,
        'quantity' => 2,
        'unit_price' => 1000,
        'vat_rate' => 15,
        'line_total' => 2000,
        'vat_amount' => 300,
        'gross_total' => 2300,
    ]);

    app(LoyaltyService::class)->earn($customer, $invoice);

    // Should earn based on net_total (1500) with 2x multiplier = 3000 points
    $transaction = DB::table('loyalty_point_transactions')->where('invoice_id', $invoice->id)->first();
    expect((float) $transaction->points)->toBe(3000.0);
});

test('earnConfig returns correct shape', function () {
    $branch = testBranch();
    $program = loyaltyTestProgram();

    $mainCategory = MainCategory::firstOrCreate(['sort_code' => 'CAT1'], ['name' => 'Category 1', 'is_active' => true]);

    LoyaltyEarnRule::create([
        'program_id' => $program->id,
        'name' => 'Test Rule',
        'scope_type' => LoyaltyEarnRule::SCOPE_MAIN_CATEGORY,
        'scope_id' => $mainCategory->id,
        'mode' => LoyaltyEarnRule::MODE_MULTIPLIER,
        'multiplier' => 2,
        'is_active' => true,
    ]);

    $config = app(LoyaltyService::class)->earnConfig();

    expect($config)->not->toBeNull();
    expect($config)->toHaveKeys(['base_rate', 'min_purchase', 'trigger', 'rules']);
    expect($config['base_rate'])->toBe(1.0);
    expect($config['min_purchase'])->toBe(0.0);
    expect($config['trigger'])->toBe('paid');
    expect($config['rules'])->toBeArray();
    expect(count($config['rules']))->toBe(1);
});

test('repeater persists with program_id', function () {
    $branch = testBranch();
    $this->actingAs(loyaltyEarnRulesUser($branch));

    Livewire::test(CreateLoyaltyProgram::class)
        ->fillForm([
            'name' => 'Test Program',
            'base_earn_rate' => 1,
            'redemption_rate' => 100,
            'minimum_purchase_to_earn' => 0,
            'minimum_points_to_redeem' => 0,
            'is_active' => true,
            'earn_trigger' => 'paid',
            'earnRules' => [
                [
                    'name' => 'Test Rule',
                    'scope_type' => 'main_category',
                    'scope_id' => MainCategory::first()->id,
                    'mode' => 'multiplier',
                    'multiplier' => 2,
                    'is_active' => true,
                ],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $program = LoyaltyProgram::firstOrFail();
    expect($program->earnRules()->count())->toBe(1);
    expect($program->earnRules()->first()->program_id)->toBe($program->id);
});
