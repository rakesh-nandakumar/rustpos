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
use App\Models\Returns\ReturnDoc;
use App\Models\Returns\ReturnItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use App\Services\PosSettings;
use App\Services\ReturnService;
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

test('partial return claws back proportional points', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    app(LoyaltyService::class)->earn($customer, $invoice);

    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)->first();
    $beforePoints = (float) $balance->points_balance;

    // Create a return for half the quantity
    $return = ReturnDoc::create([
        'return_number' => 'RET-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_PENDING),
        'total' => 0,
        'refund_amount' => 0,
    ]);

    ReturnItem::create([
        'return_id' => $return->id,
        'invoice_id' => $invoice->id,
        'invoice_item_id' => $invoice->items()->first()->id,
        'product_id' => $invoice->items()->first()->product_id,
        'quantity' => 0.5, // Half the quantity
        'unit_price' => 1000,
        'grand_total' => 500,
    ]);

    $return->update([
        'refund_amount' => 500,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_CREDITED),
    ]);

    app(LoyaltyService::class)->clawbackForReturn($return->fresh('items'));

    $balance->refresh();
    $afterPoints = (float) $balance->points_balance;

    // Should have clawed back half the points (500 out of 1000)
    expect($afterPoints)->toBe($beforePoints - 500);
});

test('full return claws back all points', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    app(LoyaltyService::class)->earn($customer, $invoice);

    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)->first();
    $beforePoints = (float) $balance->points_balance;

    // Full return
    $return = ReturnDoc::create([
        'return_number' => 'RET-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_PENDING),
        'total' => 0,
        'refund_amount' => 0,
    ]);

    ReturnItem::create([
        'return_id' => $return->id,
        'invoice_id' => $invoice->id,
        'invoice_item_id' => $invoice->items()->first()->id,
        'product_id' => $invoice->items()->first()->product_id,
        'quantity' => 1,
        'unit_price' => 1000,
        'grand_total' => 1000,
    ]);

    $return->update([
        'refund_amount' => 1000,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_CREDITED),
    ]);

    app(LoyaltyService::class)->clawbackForReturn($return->fresh('items'));

    $balance->refresh();
    $afterPoints = (float) $balance->points_balance;

    // Should have clawed back all points
    expect($afterPoints)->toBe($beforePoints - 1000);
});

test('return delete restores clawback', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    app(LoyaltyService::class)->earn($customer, $invoice);

    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)->first();
    $beforePoints = (float) $balance->points_balance;

    // Create and process return
    $return = ReturnDoc::create([
        'return_number' => 'RET-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_PENDING),
        'total' => 0,
        'refund_amount' => 0,
    ]);

    ReturnItem::create([
        'return_id' => $return->id,
        'invoice_id' => $invoice->id,
        'invoice_item_id' => $invoice->items()->first()->id,
        'product_id' => $invoice->items()->first()->product_id,
        'quantity' => 1,
        'unit_price' => 1000,
        'grand_total' => 1000,
    ]);

    $return->update([
        'refund_amount' => 1000,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_CREDITED),
    ]);

    app(LoyaltyService::class)->clawbackForReturn($return->fresh('items'));

    $balance->refresh();
    $afterClawback = (float) $balance->points_balance;

    // Delete return
    app(ReturnService::class)->delete($return);

    $balance->refresh();
    $afterRestore = (float) $balance->points_balance;

    // Points should be restored
    expect($afterRestore)->toBe($beforePoints);
});

test('clawback can go negative after redemption', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    app(LoyaltyService::class)->earn($customer, $invoice);

    // Redeem all points
    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)->first();
    $points = (float) $balance->points_balance;
    app(LoyaltyService::class)->redeem($customer, $points, $invoice);

    // Now return which should claw back more than balance
    $return = ReturnDoc::create([
        'return_number' => 'RET-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_PENDING),
        'total' => 0,
        'refund_amount' => 0,
    ]);

    ReturnItem::create([
        'return_id' => $return->id,
        'invoice_id' => $invoice->id,
        'invoice_item_id' => $invoice->items()->first()->id,
        'product_id' => $invoice->items()->first()->product_id,
        'quantity' => 1,
        'unit_price' => 1000,
        'grand_total' => 1000,
    ]);

    $return->update([
        'refund_amount' => 1000,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_CREDITED),
    ]);

    app(LoyaltyService::class)->clawbackForReturn($return->fresh('items'));

    $balance->refresh();
    // Balance should now be negative
    expect((float) $balance->points_balance)->toBeLessThan(0);
});

test('negative balance blocks further redemption', function () {
    $customer = loyaltyTestCustomer();
    $branch = testBranch();
    $program = loyaltyTestProgram();
    $invoice = loyaltyTestInvoiceForCustomer($customer, $branch, 1000);

    app(LoyaltyService::class)->earn($customer, $invoice);

    // Redeem all points
    $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)->first();
    $points = (float) $balance->points_balance;
    app(LoyaltyService::class)->redeem($customer, $points, $invoice);

    // Return to make balance negative
    $return = ReturnDoc::create([
        'return_number' => 'RET-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_PENDING),
        'total' => 0,
        'refund_amount' => 0,
    ]);

    ReturnItem::create([
        'return_id' => $return->id,
        'invoice_id' => $invoice->id,
        'invoice_item_id' => $invoice->items()->first()->id,
        'product_id' => $invoice->items()->first()->product_id,
        'quantity' => 1,
        'unit_price' => 1000,
        'grand_total' => 1000,
    ]);

    $return->update([
        'refund_amount' => 1000,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_CREDITED),
    ]);

    app(LoyaltyService::class)->clawbackForReturn($return->fresh('items'));

    // Try to redeem again - should fail
    expect(fn () => app(LoyaltyService::class)->redeem($customer, 100, $invoice))
        ->throws(\RuntimeException::class, 'Insufficient loyalty points balance.');
});
