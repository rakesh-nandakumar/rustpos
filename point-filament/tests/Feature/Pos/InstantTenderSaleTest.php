<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Exceptions\CheckoutRejected;
use App\Exceptions\CreditLimitExceededException;
use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\Customers\Customer;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\Status;
use App\Models\Lookups\VoucherType;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Returns\CreditNote;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Vouchers\Voucher;
use App\Services\CustomerCreditService;
use App\Services\Pos\QueuedSaleDiagnoser;
use App\Services\Pos\QueuedSaleResolver;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

/**
 * Every till sale completes on the spot now — including the ones paid partly
 * with what only the server can vouch for: vouchers, loyalty points, credit
 * notes, and a balance left on the customer's account. The server re-checks
 * them when the sale arrives a moment later. These pin both halves: an honest
 * sale posts exactly as the receipt says, and a clash in between (the voucher
 * used at another till, the points spent elsewhere) is parked for a manager,
 * who can post it at what the customer actually paid.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // A business that sells on credit (Master Control → POS), so a customer's
    // sale may leave a balance on their account.
    setTenantSettings(['pos_credit_sales_enabled' => true]);
});

function itCustomer(array $attributes = []): Customer
{
    return Customer::create(array_merge([
        'business_name' => 'Customer '.uniqid(),
        'phone' => '0770000000',
        'is_active' => true,
    ], $attributes));
}

function itVoucher(string $code, float $percent): Voucher
{
    return Voucher::create([
        'code' => $code,
        'name' => "Save {$percent}%",
        'voucher_type_id' => (VoucherType::where('is_balance_based', false)->first() ?? VoucherType::first())->id,
        'discount_type_id' => DiscountType::where('code', DiscountType::PERCENTAGE)->firstOrFail()->id,
        'discount_value' => $percent,
        'minimum_purchase' => 0,
        'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);
}

/** A sale as the terminal sends it: expected total and balance as on the receipt. */
function itSend($test, PosSession $session, array $lines, float $total, array $payload, array $snapshot = []): QueuedSale
{
    return spSend($test, $session, $lines, $total, [
        'payload' => array_merge(['items' => $lines], $payload),
        'snapshot' => array_merge(['lines' => []], $snapshot),
    ]);
}

function itResolve(QueuedSale $sale, array $choices): Invoice
{
    $manager = spManager(Branch::findOrFail($sale->branch_id));

    return app(QueuedSaleResolver::class)->resolve($sale->refresh(), $manager, array_merge(['note' => 'Customer paid what the receipt says.'], $choices));
}

it('posts an instant voucher sale at the price on the receipt', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $line = spLine(spStockedProduct($branch, price: 100), qty: 2, price: 100);
    itVoucher('SAVE10', 10);

    $sale = itSend($this, $session, [$line], 180, [
        'payments' => [['method' => 'cash', 'amount' => 180]],
        'voucher_codes' => ['SAVE10'],
        'expected_balance' => 0,
    ], ['voucher_discount' => 20]);

    $invoice = Invoice::firstOrFail();

    expect($sale->status)->toBe(QueuedSale::POSTED)
        ->and((float) $invoice->net_total)->toBe(180.0)
        ->and((float) $invoice->balance)->toBe(0.0)
        ->and(Voucher::where('code', 'SAVE10')->value('used_count'))->toBe(1);
});

it('parks a voucher sale whose voucher stopped being valid, and the manager posts it at the receipt price', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $line = spLine(spStockedProduct($branch, price: 100), qty: 2, price: 100);
    $voucher = itVoucher('SAVE10', 10);

    // Rung up and paid with the voucher; switched off before the sale synced.
    $voucher->update(['is_active' => false]);

    $sale = itSend($this, $session, [$line], 180, [
        'payments' => [['method' => 'cash', 'amount' => 180]],
        'voucher_codes' => ['SAVE10'],
        'expected_balance' => 0,
    ], ['voucher_discount' => 20]);

    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($sale->reason_code)->toBe(CheckoutRejected::VOUCHER)
        ->and(Invoice::count())->toBe(0);

    $codes = collect(app(QueuedSaleDiagnoser::class)->diagnose($sale)['sale_issues'])->pluck('code');
    expect($codes)->toContain('voucher_invalid');

    $invoice = itResolve($sale, ['drop_vouchers' => true]);

    expect((float) $invoice->net_total)->toBe(180.0)
        ->and((float) $invoice->balance)->toBe(0.0)
        ->and($sale->refresh()->status)->toBe(QueuedSale::RESOLVED)
        ->and(Voucher::where('code', 'SAVE10')->value('used_count'))->toBe(0);
});

it('posts a customer sale with a balance left on account, as the receipt says', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $line = spLine(spStockedProduct($branch, price: 100), qty: 3, price: 100);
    $customer = itCustomer(['allow_credit' => true, 'credit_limit' => 0]);

    $sale = itSend($this, $session, [$line], 300, [
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'customer_id' => $customer->id,
        'expected_balance' => 200,
    ]);

    expect($sale->status)->toBe(QueuedSale::POSTED)
        ->and((float) Invoice::firstOrFail()->balance)->toBe(200.0);
});

it('parks a sale that would break the credit limit, and the manager can approve it', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $line = spLine(spStockedProduct($branch, price: 100), qty: 3, price: 100);
    $customer = itCustomer(['allow_credit' => true, 'credit_limit' => 100]);

    $sale = itSend($this, $session, [$line], 300, [
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'customer_id' => $customer->id,
        'expected_balance' => 200,
    ]);

    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($sale->reason_code)->toBe(CheckoutRejected::CREDIT_LIMIT)
        ->and(collect(app(QueuedSaleDiagnoser::class)->diagnose($sale)['sale_issues'])->pluck('code'))->toContain('credit_limit');

    // Not approved: still refused, nothing booked.
    expect(fn () => itResolve($sale, []))->toThrow(CreditLimitExceededException::class);
    expect(Invoice::count())->toBe(0);

    $invoice = itResolve($sale->refresh(), ['allow_over_credit_limit' => true]);

    expect((float) $invoice->balance)->toBe(200.0);
});

it('posts a credit-note sale, and parks one whose note was spent elsewhere; the manager leaves the rest on account', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100);
    $customer = itCustomer(['allow_credit' => true, 'credit_limit' => 0]);

    app(CustomerCreditService::class)->credit(customer: $customer, amount: 600, reference: $customer, note: 'test float');
    $note = CreditNote::create([
        'cn_number' => 'CN-IT-1', 'customer_id' => $customer->id, 'amount' => 300, 'issued_at' => now(),
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
    ]);

    // Honest: Rs. 500 = Rs. 200 cash + Rs. 300 note, nothing owing.
    $ok = itSend($this, $session, [spLine($product, qty: 5, price: 100)], 500, [
        'payments' => [['method' => 'cash', 'amount' => 200]],
        'customer_id' => $customer->id,
        'credit_note_ids' => [$note->id],
        'expected_balance' => 0,
    ], ['credit_notes_amount' => 300]);

    expect($ok->status)->toBe(QueuedSale::POSTED)
        ->and((float) Invoice::firstOrFail()->balance)->toBe(0.0)
        ->and($note->refresh()->remainingAmount())->toBe(0.0);

    // The same note again — already spent. The receipt said nothing owing, so
    // the server will not quietly book Rs. 300 owing instead.
    $clash = itSend($this, $session, [spLine($product, qty: 3, price: 100)], 300, [
        'payments' => [],
        'customer_id' => $customer->id,
        'credit_note_ids' => [$note->id],
        'expected_balance' => 0,
    ], ['credit_notes_amount' => 300]);

    expect($clash->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($clash->reason_code)->toBe(CheckoutRejected::CREDIT)
        ->and(Invoice::count())->toBe(1)
        ->and(collect(app(QueuedSaleDiagnoser::class)->diagnose($clash)['sale_issues'])->pluck('code'))->toContain('credit_short');

    $invoice = itResolve($clash, ['leave_balance_on_account' => true]);

    expect((float) $invoice->net_total)->toBe(300.0)
        ->and((float) $invoice->balance)->toBe(300.0);
});

it('parks a points sale whose points were spent elsewhere, and the manager posts it at the receipt price', function (): void {
    currentTestTenant()->settingsRow()->updateOrCreate([], ['pos' => ['loyalty_enabled' => true]]);
    $program = LoyaltyProgram::create([
        'name' => 'Rewards', 'base_earn_rate' => 0, 'redemption_rate' => 1, 'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0, 'is_active' => true, 'earn_trigger' => LoyaltyProgram::TRIGGER_INVOICED,
    ]);

    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $line = spLine(spStockedProduct($branch, price: 100), qty: 2, price: 100);
    $customer = itCustomer();
    $balance = CustomerLoyaltyBalance::create(['uuid' => (string) Str::uuid(), 'customer_id' => $customer->id, 'program_id' => $program->id, 'points_balance' => 100, 'lifetime_points' => 100]);

    $payload = [
        'payments' => [['method' => 'cash', 'amount' => 150]],
        'customer_id' => $customer->id,
        'redeem_points' => 50,
        'expected_balance' => 0,
    ];

    // Honest: 50 points = Rs. 50 off a Rs. 200 sale.
    $ok = itSend($this, $session, [$line], 150, $payload, ['loyalty_discount' => 50, 'loyalty_points' => 50]);
    expect($ok->status)->toBe(QueuedSale::POSTED)
        ->and((float) $balance->refresh()->points_balance)->toBe(50.0);

    // Spent at another till before this one synced.
    $balance->update(['points_balance' => 10]);

    $clash = itSend($this, $session, [spLine(Invoice::first()->items()->first()->product, qty: 2, price: 100)], 150, $payload, ['loyalty_discount' => 50, 'loyalty_points' => 50]);

    expect($clash->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($clash->reason_code)->toBe(CheckoutRejected::LOYALTY)
        ->and(collect(app(QueuedSaleDiagnoser::class)->diagnose($clash)['sale_issues'])->pluck('code'))->toContain('points_short');

    $invoice = itResolve($clash, ['drop_points' => true]);

    expect((float) $invoice->net_total)->toBe(150.0)
        ->and((float) $invoice->balance)->toBe(0.0)
        ->and((float) $balance->refresh()->points_balance)->toBe(10.0);
});

it('still requires a walk-in sale to be paid in full', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $line = spLine(spStockedProduct($branch, price: 100), qty: 3, price: 100);

    $sale = itSend($this, $session, [$line], 300, [
        'payments' => [['method' => 'cash', 'amount' => 100]],
        'expected_balance' => 200,
    ]);

    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and(Invoice::count())->toBe(0);
});

it('tells the till the highest receipt number the server holds for it', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $line = spLine(spStockedProduct($branch, price: 100), qty: 1, price: 100);
    $month = now()->format('ym');

    foreach ([7, 41, 12] as $n) {
        spSend($this, $session, [$line], 100, ['reference' => "T{$session->till_id}{$month}".str_pad((string) $n, 5, '0', STR_PAD_LEFT)]);
    }

    $numbers = (fn () => $this->receiptNumbersFor($session->till_id))->call(new Pos);

    expect($numbers)->toBe(["T{$session->till_id}{$month}" => 41]);
});
