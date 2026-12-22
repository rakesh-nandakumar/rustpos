<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Loyalty\LoyaltyTier;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use App\Services\PosSettings;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
});

test('earn points only once even if called twice', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    $first = app(LoyaltyService::class)->earn($customer, $invoice);
    $second = app(LoyaltyService::class)->earn($customer, $invoice);

    expect($first)->not->toBeNull();
    expect($second)->toBeNull();

    // Check that only one transaction was created
    $transactions = DB::table('loyalty_point_transactions')
        ->where('invoice_id', $invoice->id)
        ->where('is_reversed', false)
        ->count();

    expect($transactions)->toBe(1);
});

test('legacy invoices earn no points', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);
    $invoice->update(['is_legacy' => true]);

    $result = app(LoyaltyService::class)->earn($customer, $invoice);

    expect($result)->toBeNull();
});

test('per-line points sum to ledger total', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    // Add multiple items
    $invoice->items()->first()->update(['line_total' => 400, 'vat_amount' => 60]);
    InvoiceItem::create([
        'invoice_id' => $invoice->id,
        'product_id' => $invoice->items()->first()->product_id,
        'unit_id' => UnitOfMeasure::first()->id,
        'quantity' => 1,
        'unit_price' => 540,
        'vat_rate' => 15,
        'line_total' => 540,
        'vat_amount' => 81,
        'gross_total' => 621,
    ]);

    $result = app(LoyaltyService::class)->earn($customer, $invoice);

    expect($result)->not->toBeNull();

    // Check per-line points
    $perLinePoints = InvoiceItem::where('invoice_id', $invoice->id)
        ->whereNotNull('loyalty_points')
        ->sum('loyalty_points');

    $ledgerPoints = DB::table('loyalty_point_transactions')
        ->where('invoice_id', $invoice->id)
        ->where('is_reversed', false)
        ->sum('points');

    expect(round((float) $perLinePoints, 2))->toBe(round((float) $ledgerPoints, 2));
});

test('trigger paid: unpaid credit sale earns nothing', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    $result = app(LoyaltyService::class)->earn($customer, $invoice);

    expect($result)->toBeNull();
});

test('trigger paid: settled credit sale earns points', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    // Mark as paid
    $invoice->update([
        'paid_amount' => 1000,
        'balance' => 0,
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::PAID),
    ]);

    $result = app(LoyaltyService::class)->earn($customer, $invoice);

    expect($result)->not()->toBeNull();
});

test('trigger paid: rejecting payment reverses earn', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    // Mark as paid and earn
    $invoice->update([
        'paid_amount' => 1000,
        'balance' => 0,
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::PAID),
    ]);

    $firstEarn = app(LoyaltyService::class)->earn($customer, $invoice);
    expect($firstEarn)->not->toBeNull();

    // Reverse payment
    $invoice->update([
        'paid_amount' => 0,
        'balance' => 1000,
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
    ]);

    app(LoyaltyService::class)->onPaymentStatusChanged($invoice, Status::PAID, Status::UNPAID);

    // Check earn was reversed
    $reversedCount = DB::table('loyalty_point_transactions')
        ->where('invoice_id', $invoice->id)
        ->where('is_reversed', true)
        ->count();

    expect($reversedCount)->toBe(1);
});

test('zero-balance sale earns at creation under trigger invoiced', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $program->update(['earn_trigger' => LoyaltyProgram::TRIGGER_INVOICED]);

    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);
    $invoice->update([
        'paid_amount' => 1000,
        'balance' => 0,
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::PAID),
    ]);

    $result = app(LoyaltyService::class)->earn($customer, $invoice);

    expect($result)->not()->BeNull();
});

test('below minimum purchase earns nothing', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $program->update(['minimum_purchase_to_earn' => 5000]);

    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    $result = app(LoyaltyService::class)->earn($customer, $invoice);

    expect($result)->toBeNull();
});
