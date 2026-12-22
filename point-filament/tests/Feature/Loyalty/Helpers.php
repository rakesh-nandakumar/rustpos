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
use Illuminate\Support\Facades\DB;

function loyaltyTestCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'Loyal Customer '.uniqid(),
        'phone' => '0770000000',
        'is_active' => true,
    ]);
}

function loyaltyTestProgram(): LoyaltyProgram
{
    return LoyaltyProgram::create([
        'name' => 'Test Program',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'points_validity_days' => 365,
        'is_active' => true,
        'earn_trigger' => LoyaltyProgram::TRIGGER_PAID,
    ]);
}

function loyaltyTestInvoiceForCustomer(Customer $customer, Branch $branch, float $netTotal = 1000): Invoice
{
    $product = Product::create([
        'name' => 'Test Product',
        'sku' => 'SKU-'.uniqid(),
        'main_category_id' => MainCategory::firstOrCreate(
            ['sort_code' => 'GEN'],
            ['name' => 'General', 'is_active' => true],
        )->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => $netTotal,
        'vat_rate' => 15,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: 10,
        unitCost: $netTotal / 2,
    );

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $netTotal,
        'batch_cost' => $netTotal / 2,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $invoice = Invoice::create([
        'invoice_number' => 'INV-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'subtotal' => $netTotal / 1.15,
        'vat_total' => $netTotal - ($netTotal / 1.15),
        'total' => $netTotal,
        'net_total' => $netTotal,
        'discount' => 0,
        'invoice_payable' => $netTotal,
        'paid_amount' => 0,
        'balance' => $netTotal,
        'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CREATED),
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
        'channel' => 'pos',
    ]);

    // Create item with loyalty points
    $invoice->items()->first()->update([
        'loyalty_points' => round($netTotal * 1, 4),
    ]);

    return $invoice;
}
