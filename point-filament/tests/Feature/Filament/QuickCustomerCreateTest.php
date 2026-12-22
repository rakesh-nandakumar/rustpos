<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\SalesOrderResource\Pages\CreateSalesOrder;
use App\Livewire\QuickCustomerCreate;
use App\Models\Customers\Customer;
use App\Models\Customers\CustomerContact;
use App\Support\ColumnWidth;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('opens and creates a customer through the isolated POS component', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->set('business_name', 'Fast POS Customer')
        ->set('phone', '0771234567')
        ->call('createCustomer')
        ->assertHasNoErrors()
        ->assertDispatched('pos-customer-created');

    expect(Customer::where('business_name', 'Fast POS Customer')->first())
        ->not->toBeNull()
        ->phone->toBe('0771234567');
});

it('opens and creates a customer from the sales order terminal', function (): void {
    $this->actingAs(userWithPermissions('isms_sales_orders.create'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'sales-order'])
        ->set('business_name', 'Fast Order Customer')
        ->set('phone', '0779876543')
        ->call('createCustomer')
        ->assertHasNoErrors()
        ->assertDispatched('sales-order-customer-created');

    expect(Customer::where('business_name', 'Fast Order Customer')->exists())->toBeTrue();
});

it('allows quick customer creation with only a phone number', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos-checkout'])
        ->set('phone', '0771234567')
        ->call('createCustomer')
        ->assertHasNoErrors()
        ->assertDispatched('pos-customer-created');

    expect(Customer::where('phone', '0771234567')->sole()->business_name)
        ->toBe('Customer 0771234567');
});

it('still requires a customer name in the main POS quick-add form', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->set('phone', '0771234567')
        ->call('createCustomer')
        ->assertHasErrors(['business_name']);

    expect(Customer::where('phone', '0771234567')->exists())->toBeFalse();
});

it('still requires a phone number for quick customer creation', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos-checkout'])
        ->set('business_name', 'Customer without phone')
        ->call('createCustomer')
        ->assertHasErrors(['phone']);

    expect(Customer::where('business_name', 'Customer without phone')->exists())->toBeFalse();
});

it('requires permission to use the quick customer form', function (): void {
    $this->actingAs(userWithPermissions());

    foreach (['pos', 'pos-checkout', 'sales-order', 'return'] as $context) {
        Livewire::test(QuickCustomerCreate::class, ['context' => $context])
            ->assertForbidden();
    }
});

it('creates a customer from Returns without requiring POS access', function (): void {
    $this->actingAs(userWithPermissions('isms_returns.create'));
    Livewire::test(QuickCustomerCreate::class, ['context' => 'return'])
        ->set('business_name', 'Return Customer')->set('phone', '0771234567')
        ->call('createCustomer')->assertHasNoErrors()->assertDispatched('return-customer-created');
});

it('mounts the isolated customer form on both terminal pages', function (): void {
    $branch = testBranch();
    (new LookupSeeder)->run();
    $user = userWithPermissions('pos.access', 'isms_sales_orders.access', 'isms_sales_orders.create');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    foreach ([Pos::class, CreateSalesOrder::class] as $page) {
        Livewire::test($page)
            ->assertSee('quick-customer-create', escape: false)
            ->assertSee('open-quick-customer', escape: false);
    }
});

it('offers quick customer creation in the POS checkout customer section', function (): void {
    $branch = testBranch();
    (new LookupSeeder)->run();
    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    Livewire::test(Pos::class)
        ->assertSee('aria-label="Add customer from checkout"', escape: false)
        ->assertSee('x-on:click="$dispatch(\'open-quick-customer-checkout\')"', escape: false)
        ->assertSee("x-on:click.outside=\"if (! \$event.target.closest('[data-pos-checkout-customer-modal]')) checkoutOpen = false\"", escape: false);
});

it('marks the checkout quick-customer modal so it does not count as an outside click', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos-checkout'])
        ->assertSee('data-pos-checkout-customer-modal', escape: false);
});

it('renders an instantly opened browser modal without a Livewire open action', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->assertSee('x-on:open-quick-customer.window', escape: false)
        ->assertSee('wire:submit="createCustomer"', escape: false);
});

// ── A customer with two phone numbers ────────────────────────────────────
//
// Reported from a live till: a shop typed both of a customer's numbers into
// the one box — "077 2108246/ 076 9933120", 24 characters — and the sale
// stopped on an Internal Server Error. The forms allowed 30 characters while
// customers.phone was varchar(20), so anything between the two validated and
// then died at the database with SQLSTATE[22001].
//
// None of this showed up here because the tests run on SQLite, which does not
// enforce varchar lengths at all. So what these cover is the half that is
// testable: the number saves whole, and no form ever offers more room than
// the column it writes to.

it('keeps a customer with two phone numbers in one box', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->set('business_name', 'Mrs Thamil Selvi')
        ->set('phone', '077 2108246/ 076 9933120')
        ->call('createCustomer')
        ->assertHasNoErrors()
        ->assertDispatched('pos-customer-created');

    expect(Customer::where('business_name', 'Mrs Thamil Selvi')->first())
        ->not->toBeNull()
        // Whole, not truncated at twenty.
        ->phone->toBe('077 2108246/ 076 9933120');
});

it('refuses a phone number longer than the column, rather than letting the database refuse it', function (): void {
    $this->actingAs(userWithPermissions('pos.access'));

    Livewire::test(QuickCustomerCreate::class, ['context' => 'pos'])
        ->set('business_name', 'Too Many Numbers')
        ->set('phone', str_repeat('7', Customer::phoneMaxLength() + 1))
        ->call('createCustomer')
        ->assertHasErrors(['phone']);

    expect(Customer::where('business_name', 'Too Many Numbers')->exists())->toBeFalse();
});

it('offers exactly the room the phone column has, wherever a phone is typed', function (): void {
    // The forms ask the column rather than carrying a number of their own, so
    // the two can never drift apart again — which is the bug, not the width.
    expect(Customer::phoneMaxLength())->toBe(ColumnWidth::of('customers', 'phone', Customer::PHONE_MAX))
        ->and(CustomerContact::phoneMaxLength())->toBe(ColumnWidth::of('customer_contacts', 'phone', CustomerContact::PHONE_MAX))
        // Two local numbers and a separator have to fit in what the schema is
        // migrated to; on a database that cannot say (SQLite), that intent is
        // the answer.
        ->and(Customer::PHONE_MAX)->toBeGreaterThanOrEqual(strlen('077 2108246/ 076 9933120'));
});

it('reads a column width from the database, and falls back to intent when there is none to read', function (): void {
    ColumnWidth::flush();

    // SQLite reports "varchar" with no length because it enforces none, so
    // the application's own intent stands. A MySQL column answers with its
    // real width, which is what keeps a form inside a not-yet-widened table.
    expect(ColumnWidth::of('customers', 'phone', 40))->toBe(40)
        // Nothing to read at all is still an answer, never an exception.
        ->and(ColumnWidth::of('customers', 'no_such_column', 12))->toBe(12)
        ->and(ColumnWidth::of('no_such_table', 'phone', 7))->toBe(7);
});
