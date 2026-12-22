<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Exceptions\CreditLimitExceededException;
use App\Filament\Central\Resources\TenantResource\Pages\ManageTenantEntitlements;
use App\Livewire\QuickCustomerCreate;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Customers\Customer;
use App\Models\Sales\Invoice;
use App\Services\CustomerCreditLimitService;
use App\Services\InvoiceService;
use App\Services\PosSettings;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Master Control → POS → "Allow credit sales": off by default for every
 * tenant, so the till takes every sale in full. On, a sale to a selected
 * customer may be completed with part or none of it paid — never a walk-in's —
 * within that customer's own "Allow credit purchases" (on by default) and
 * credit limit (0 = unlimited). Back-office invoices and sales orders keep
 * only the customer's own rules.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function pcsCustomer(array $attributes = []): Customer
{
    return Customer::create(array_merge([
        'business_name' => 'Credit Customer '.uniqid(),
        'phone' => '0770000000',
        'is_active' => true,
    ], $attributes));
}

function pcsAllowCreditSales(bool $enabled = true): void
{
    setTenantSettings(['pos_credit_sales_enabled' => $enabled]);
}

/**
 * Rings up 3 × 100 at the till, paying `$paid` in cash (nothing at all for 0).
 *
 * @return array<string, mixed>
 */
function pcsCheckout($test, ?Customer $customer, float $paid): array
{
    $branch = testBranch();
    $test->actingAs(spCashier($branch));
    spOpenShift($branch);
    $line = spLine(spStockedProduct($branch, price: 100), qty: 3, price: 100);

    return spPos()->completeCheckout(spPayload([$line], cash: $paid, extra: [
        'payments' => $paid > 0 ? [['method' => 'cash', 'amount' => $paid]] : [],
        'customer_id' => $customer?->id,
    ]));
}

it('keeps credit sales off for every tenant until Master Control switches them on', function (): void {
    expect(TenantSetting::POS_DEFAULTS['credit_sales_enabled'])->toBeFalse()
        ->and(app(PosSettings::class)->creditSalesEnabled())->toBeFalse();

    pcsAllowCreditSales();

    expect(app(PosSettings::class)->creditSalesEnabled())->toBeTrue();
});

it('never sells on credit in a walk-in-only business, whatever the switch says', function (): void {
    setTenantSettings(['pos_credit_sales_enabled' => true, 'pos_walkin_only' => true]);

    expect(app(PosSettings::class)->creditSalesEnabled())->toBeFalse();
});

it('lets every customer buy on credit by default once the business allows it', function (): void {
    expect((bool) pcsCustomer()->refresh()->allow_credit)->toBeTrue()
        ->and((float) pcsCustomer()->refresh()->credit_limit)->toBe(0.0);
});

it('refuses a part-paid till sale while credit sales are switched off', function (): void {
    $result = pcsCheckout($this, pcsCustomer(), paid: 100);

    expect($result['ok'])->toBeFalse()
        ->and(implode(' ', $result['errors']))->toContain('Credit sales are not allowed')
        ->and(Invoice::count())->toBe(0);
});

it('still completes a fully-paid till sale while credit sales are switched off', function (): void {
    $result = pcsCheckout($this, pcsCustomer(), paid: 300);

    expect($result['ok'] ?? true)->not->toBeFalse()
        ->and((float) Invoice::firstOrFail()->balance)->toBe(0.0);
});

it('completes a sale with nothing paid as a credit sale for a customer, once allowed', function (): void {
    pcsAllowCreditSales();

    $result = pcsCheckout($this, pcsCustomer(), paid: 0);

    $invoice = Invoice::firstOrFail();

    expect($result['ok'] ?? true)->not->toBeFalse()
        ->and((float) $invoice->net_total)->toBe(300.0)
        ->and((float) $invoice->balance)->toBe(300.0);
});

it('still refuses to leave a walk-in owing anything at the till', function (): void {
    pcsAllowCreditSales();

    $result = pcsCheckout($this, null, paid: 100);

    expect($result['ok'])->toBeFalse()
        ->and(implode(' ', $result['errors']))->toContain('walk-in')
        ->and(Invoice::count())->toBe(0);
});

it('refuses credit to a customer whose credit purchases are switched off', function (): void {
    pcsAllowCreditSales();

    $result = pcsCheckout($this, pcsCustomer(['allow_credit' => false]), paid: 100);

    expect($result['ok'])->toBeFalse()
        ->and(implode(' ', $result['errors']))->toContain('not approved for credit')
        ->and(Invoice::count())->toBe(0);
});

it('refuses a till sale that would take the customer past their credit limit', function (): void {
    pcsAllowCreditSales();

    $result = pcsCheckout($this, pcsCustomer(['credit_limit' => 150]), paid: 100);

    expect($result['ok'])->toBeFalse()
        ->and(implode(' ', $result['errors']))->toContain('credit limit')
        ->and(Invoice::count())->toBe(0);
});

it('allows a till sale that stays within the credit limit', function (): void {
    pcsAllowCreditSales();

    pcsCheckout($this, pcsCustomer(['credit_limit' => 200]), paid: 100);

    expect((float) Invoice::firstOrFail()->balance)->toBe(200.0);
});

it('leaves back-office invoices to the customer\'s own credit rules', function (): void {
    $branch = testBranch();
    $line = spLine(spStockedProduct($branch, price: 100), qty: 1, price: 100);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => pcsCustomer()->id],
        lines: [['product_id' => $line['product_id'], 'product_name' => $line['name'], 'quantity' => 1, 'unit_price' => 100]],
    );

    expect(app(PosSettings::class)->creditSalesEnabled())->toBeFalse()
        ->and((float) $invoice->balance)->toBe(100.0);
});

it('tells the terminal how much credit the selected customer has left', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $customer = pcsCustomer(['credit_limit' => 500]);

    expect(spPos()->customerContext($customer->id)['till_credit'])->toMatchArray([
        'enabled' => false, 'allowed' => false,
    ]);

    pcsAllowCreditSales();

    expect(spPos()->customerContext($customer->id)['till_credit'])->toBe([
        'enabled' => true, 'allowed' => true, 'limit' => 500.0, 'outstanding' => 0.0, 'available' => 500.0,
    ]);

    $unlimited = pcsCustomer();
    expect(spPos()->customerContext($unlimited->id)['till_credit'])->toMatchArray([
        'allowed' => true, 'limit' => null, 'available' => null,
    ]);

    expect(app(CustomerCreditLimitService::class)->tillCreditFor(pcsCustomer(['allow_credit' => false]))['allowed'])->toBeFalse();
});

it('refuses a payment correction that leaves a balance while credit sales are off', function (): void {
    pcsAllowCreditSales();
    pcsCheckout($this, pcsCustomer(), paid: 300);
    $invoice = Invoice::firstOrFail();

    pcsAllowCreditSales(false);

    expect(fn () => app(CustomerCreditLimitService::class)->assertWithinLimit($invoice->customer, 100, atTill: true))
        ->toThrow(CreditLimitExceededException::class, 'Credit sales are not allowed');
});

it('creates a quick customer with credit allowed and no limit by default', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->set('business_name', 'Quick Credit')
        ->set('phone', '0771234567')
        ->call('createCustomer')
        ->assertHasNoErrors();

    $customer = Customer::where('business_name', 'Quick Credit')->firstOrFail();

    expect((bool) $customer->allow_credit)->toBeTrue()
        ->and((float) $customer->credit_limit)->toBe(0.0);
});

it('creates a quick customer with a credit limit, or with credit switched off', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->set('business_name', 'Limited Credit')
        ->set('phone', '0771234567')
        ->set('credit_limit', '2500')
        ->call('createCustomer')
        ->assertHasNoErrors()
        ->assertSet('allow_credit', true)
        ->assertSet('credit_limit', '');

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->set('business_name', 'No Credit')
        ->set('phone', '0771234568')
        ->set('allow_credit', false)
        ->set('credit_limit', '2500')
        ->call('createCustomer')
        ->assertHasNoErrors();

    expect((float) Customer::where('business_name', 'Limited Credit')->value('credit_limit'))->toBe(2500.0)
        ->and((bool) Customer::where('business_name', 'No Credit')->value('allow_credit'))->toBeFalse()
        ->and((float) Customer::where('business_name', 'No Credit')->value('credit_limit'))->toBe(0.0);
});

it('rejects a negative quick-customer credit limit', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->set('business_name', 'Bad Limit')
        ->set('phone', '0771234567')
        ->set('credit_limit', '-5')
        ->call('createCustomer')
        ->assertHasErrors(['credit_limit']);
});

it('saves the credit sales switch from Master Control → Entitlements', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));

    $tenant = Tenant::create([
        'name' => 'Credit Corp',
        'slug' => 'credit-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->assertFormFieldExists('features.credit_sales')
        ->fillForm(['features' => ['credit_sales' => true]])
        ->call('saveFeatures')
        ->assertHasNoErrors();

    expect((bool) $tenant->refresh()->settingsRow->pos_credit_sales_enabled)->toBeTrue()
        ->and($tenant->settingsRow->posSection()['credit_sales_enabled'])->toBeTrue();
});
