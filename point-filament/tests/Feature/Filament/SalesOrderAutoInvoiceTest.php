<?php

use App\Filament\Pages\SiteSettings;
use App\Models\BranchStock;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Sales\Invoice;
use App\Models\Sales\SalesOrder;
use App\Services\AppSettings;
use App\Services\SalesOrderService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 1.2: a tenant can choose to invoice sales orders the moment they are
 * created. When the toggle is on, create() converts inside the same write; a
 * converted order stays editable and its invoice is resynced from it — except
 * for the money, which was banked at conversion and cannot be changed by a
 * line edit.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('invoices a sales order immediately when the toggle is on', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    setTenantSettings(['sales_order_auto_invoice' => true]);

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 3]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 200]],
    );

    expect($order->isConverted())->toBeTrue();
    expect($order->invoice)->not->toBeNull();
    expect($order->status->code)->toBe(Status::SO_INVOICED);
    expect((float) $order->invoice->net_total)->toBe(300.0);
    expect((float) $order->invoice->paid_amount)->toBe(200.0);
    expect((float) $order->invoice->balance)->toBe(100.0);
    expect($order->invoice->paymentStatus->code)->toBe(Status::PARTIAL);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(17.0);
});

it('leaves a new order un-invoiced by default', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    expect(app(AppSettings::class)->salesOrderAutoInvoice())->toBeFalse();

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 3]],
    );

    expect($order->isConverted())->toBeFalse();
    expect($order->invoice)->toBeNull();
    expect($order->status->code)->toBe(Status::SO_CONFIRMED);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(20.0);
});

it('auto-invoices a sales order into negative stock when the master switch is on', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 2);
    $customer = soCustomer();

    setTenantSettings(['sales_order_auto_invoice' => true, 'pos_allow_negative_stock' => true]);

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 5]],
    );

    expect($order->isConverted())->toBeTrue()
        ->and((float) $order->invoice->items()->sum('quantity'))->toBe(5.0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(-3.0)
        ->and((float) StockBatch::where('product_id', $product->id)->value('available_quantity'))->toBe(-3.0);
});

it('keeps auto-invoiced sales orders from overselling when the master switch is off', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 2);
    $customer = soCustomer();
    setTenantSettings(['sales_order_auto_invoice' => true, 'pos_allow_negative_stock' => false]);

    $ordersBefore = SalesOrder::count();
    $invoicesBefore = Invoice::count();

    expect(fn () => app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 5]],
    ))->toThrow(\App\Exceptions\InsufficientStockException::class);

    expect(SalesOrder::count())->toBe($ordersBefore)
        ->and(Invoice::count())->toBe($invoicesBefore)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(2.0)
        ->and((float) StockBatch::where('product_id', $product->id)->value('available_quantity'))->toBe(2.0);
});

it('rolls the whole create back when the auto-invoice fails', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));

    setTenantSettings(['sales_order_auto_invoice' => true]);

    $ordersBefore = SalesOrder::count();
    $invoicesBefore = Invoice::count();

    // No customer — conversion is impossible, so nothing may be left behind.
    expect(fn () => app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['is_custom' => true, 'product_name' => 'Plaque', 'quantity' => 1, 'unit_price' => 500]],
    ))->toThrow(RuntimeException::class, 'needs a customer');

    expect(SalesOrder::count())->toBe($ordersBefore);
    expect(Invoice::count())->toBe($invoicesBefore);
});

it('keeps the invoice in step when an invoiced order is edited', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    setTenantSettings(['sales_order_auto_invoice' => true]);
    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 3]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 200]],
    );
    $invoiceId = $order->invoice->id;

    $order = app(SalesOrderService::class)->update($order->refresh(), [
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
    ], [
        ['product_id' => $product->id, 'quantity' => 5],
    ], [
        ['method' => PaymentMethod::CASH, 'amount' => 200],
    ]);

    $invoice = Invoice::find($invoiceId);
    expect($order->isConverted())->toBeTrue();
    expect($order->status->code)->toBe(Status::SO_INVOICED);
    expect($invoice->items()->count())->toBe(1);
    expect((float) $invoice->items()->first()->quantity)->toBe(5.0);
    expect((float) $invoice->net_total)->toBe(500.0);
    expect((float) $order->net_total)->toBe(500.0);
    expect((float) $invoice->paid_amount)->toBe(200.0);
    expect((float) $invoice->balance)->toBe(300.0);
    expect($invoice->paymentStatus->code)->toBe(Status::PARTIAL);
});

it('refuses to push an invoiced order below what was banked', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    setTenantSettings(['sales_order_auto_invoice' => true]);
    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 10]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 500]],
    );
    $invoiceId = $order->invoice->id;

    // The advance cap (advances may never exceed the order's value) refuses
    // the edit before the invoice is ever touched — and nothing is changed.
    expect(fn () => app(SalesOrderService::class)->update($order->refresh(), [
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
    ], [
        ['product_id' => $product->id, 'quantity' => 3],
    ], [
        ['method' => PaymentMethod::CASH, 'amount' => 500],
    ]))->toThrow(RuntimeException::class, 'exceed the order total');

    // The failed edit changed nothing — order and invoice still agree at 1000.
    $order->refresh();
    expect((float) $order->net_total)->toBe(1000.0);
    expect((float) Invoice::find($invoiceId)->net_total)->toBe(1000.0);
});

it('refuses to move an invoiced order to another branch or customer', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();
    $otherCustomer = soCustomer(phone: '0778888888');

    setTenantSettings(['sales_order_auto_invoice' => true]);
    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 3]],
    );

    expect(fn () => app(SalesOrderService::class)->update($order->refresh(), [
        'branch_id' => $branch->id,
        'customer_id' => $otherCustomer->id,
    ], [
        ['product_id' => $product->id, 'quantity' => 3],
    ]))->toThrow(RuntimeException::class, 'customer cannot be changed');

    $otherBranch = testBranch(['name' => 'Other Branch']);
    expect(fn () => app(SalesOrderService::class)->update($order->refresh(), [
        'branch_id' => $otherBranch->id,
        'customer_id' => $customer->id,
    ], [
        ['product_id' => $product->id, 'quantity' => 3],
    ]))->toThrow(RuntimeException::class, 'branch cannot be changed');
});

it('refuses to change the banked payments of an invoiced order', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    setTenantSettings(['sales_order_auto_invoice' => true]);
    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 10]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 200]],
    );

    expect(fn () => app(SalesOrderService::class)->update($order->refresh(), [
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
    ], [
        ['product_id' => $product->id, 'quantity' => 10],
    ], [
        ['method' => PaymentMethod::CASH, 'amount' => 300],
    ]))->toThrow(RuntimeException::class, 'cannot be changed or removed');
});

it('round-trips the auto-invoice toggle through Business Settings', function (): void {
    // Set by the business itself now, in Administration → Business Settings
    // (moved there from Master Control's Sales Orders tab).
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->fillForm(['settings' => ['sales_order' => ['auto_invoice' => true, 'deadline_warning_days' => 14]]])
        ->call('save')
        ->assertHasNoFormErrors();

    $section = currentTestTenant()->refresh()->settingsRow->salesOrderSection();

    expect($section['auto_invoice'])->toBeTrue()
        ->and($section['deadline_warning_days'])->toBe(14);

    Livewire::test(SiteSettings::class)
        ->assertFormSet(fn (array $state): bool => $state['settings']['sales_order']['auto_invoice'] === true);
});
