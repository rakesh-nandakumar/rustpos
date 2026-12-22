<?php

use App\Filament\Pages\Hris\EmployeeInvoices;
use App\Filament\Pages\Reports\InvoiceOperationsAuditReport;
use App\Filament\Pages\Reports\InvoicesReport;
use App\Filament\Pages\Reports\ItemDiscountWiseSalesReport;
use App\Filament\Pages\Reports\PaymentMethodReport;
use App\Filament\Pages\Reports\PaymentsReport;
use App\Filament\Pages\Reports\ReturnsReport;
use App\Filament\Pages\Reports\UnlistedItemSalesReport;
use App\Filament\Resources\CreditNoteResource\Pages\ListCreditNotes;
use App\Filament\Resources\EmployeeResource\Pages\ViewEmployee;
use App\Filament\Resources\EmployeeResource\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\ReturnResource\Pages\ListReturns;
use App\Filament\Resources\TAInvoiceResource\Pages\ListTAInvoices;
use App\Filament\Resources\TransactionResource\Pages\ListTransactions;
use App\Filament\Support\TillFilter;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\People\Employee;
use App\Models\People\InvoiceEmployee;
use App\Models\Returns\CreditNote;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\HeldSale;
use App\Models\Sales\Invoice;
use App\Models\Sales\Transaction;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function tillSales(): array
{
    $branch = testBranch();
    $user = fullAdmin();
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    test()->actingAs($user);

    $employee = Employee::create(['employee_id' => 'EMP-T1', 'first_name' => 'Nimal', 'last_name' => 'Perera']);
    $now = now();
    $row = fn (string $table, array $data): int => DB::table($table)->insertGetId(
        $data + ['tenant_id' => currentTestTenant()->id, 'created_at' => $now, 'updated_at' => $now],
    );
    $cash = PaymentMethod::query()->value('id');

    $tills = [];
    foreach ([1, 2] as $n) {
        $till = $row('tills', ['identifier' => "TILL-{$n}", 'name' => "Till {$n}", 'branch_id' => $branch->id, 'is_active' => true]);
        $session = $row('pos_sessions', ['branch_id' => $branch->id, 'till_id' => $till,
            'status_id' => Status::idOf(Status::CTX_POS_SESSION, Status::SESSION_CLOSED), 'opening_balance' => 0, 'opened_at' => $now]);
        $invoice = fn (string $number, bool $ta): int => $row('invoices', [
            'uuid' => (string) Str::ulid(), 'invoice_number' => $number, 'branch_id' => $branch->id, 'channel' => 'till',
            'till_id' => $till, 'pos_session_id' => $session, 'is_ta_invoice' => $ta, 'created_by' => $user->id,
            'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CREATED),
            'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
            'subtotal' => 100, 'total' => 100, 'net_total' => 100, 'invoice_payable' => 100, 'balance' => 0,
        ]);
        $sale = $invoice("INV-T{$n}", false);
        $taSale = $invoice("TA-T{$n}", true);

        $row('invoice_items', ['invoice_id' => $sale, 'product_name' => "Loose item {$n}", 'is_unlisted' => true,
            'quantity' => 1, 'unit_price' => 110, 'gross_total' => 110, 'line_total' => 100,
            'discount_type' => 'fixed', 'discount_value' => 10, 'discount_amount' => 10]);
        $row('invoice_employees', ['invoice_id' => $sale, 'employee_id' => $employee->id, 'contributor_count' => 1]);
        $held = $row('held_sales', ['reference' => "H-{$n}", 'branch_id' => $branch->id,
            'till_id' => $till, 'pos_session_id' => $session, 'held_at' => $now]);

        $payment = fn (string $number, ?int $shift): int => $row('transactions', [
            'transaction_number' => $number, 'branch_id' => $branch->id, 'pos_session_id' => $shift,
            'payment_method_id' => $cash, 'status_id' => Status::idOf(Status::CTX_TRANSACTION, 'approved'),
            'amount' => 50, 'taken_on' => $now, 'created_by' => $user->id,
        ]);
        $inShift = $payment("TRN-S{$n}", $session);
        $outside = $payment("TRN-O{$n}", null);
        $row('transaction_claims', ['claim_number' => "CLM-{$n}", 'transaction_id' => $outside, 'invoice_id' => $sale, 'amount' => 50]);

        $return = $row('returns', ['return_number' => "RTN-{$n}", 'branch_id' => $branch->id, 'total' => 100, 'created_by' => $user->id,
            'status_id' => DB::table('statuses')->where('context', Status::CTX_RETURN)->value('id')]);
        $row('return_items', ['return_id' => $return, 'invoice_id' => $sale, 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100]);
        $note = $row('credit_notes', ['cn_number' => "CN-{$n}", 'return_id' => $return, 'amount' => 100, 'created_by' => $user->id,
            'status_id' => DB::table('statuses')->where('context', Status::CTX_CREDIT_NOTE)->value('id')]);

        $tills[] = compact('till', 'sale', 'taSale', 'held', 'inShift', 'outside', 'return', 'note');
    }

    return compact('employee', 'tills');
}

it('offers each till with its branch', function (): void {
    ['tills' => [$first, $second]] = tillSales();

    expect(TillFilter::options())->toBe([
        $first['till'] => 'Till 1 — Test Branch',
        $second['till'] => 'Till 2 — Test Branch',
    ]);
});

it('narrows each list to the chosen till', function (string $page, Closure $rows): void {
    ['tills' => [$first, $second]] = tillSales();

    $component = Livewire::test($page);
    if ($page === InvoiceOperationsAuditReport::class) {
        $component->filterTable('report_type', 'hold_bills');
    } elseif (! str_contains($page, 'Resources')) {
        $component->filterTable('date', ['range' => 'all']);
    }

    $component->filterTable('till_id', $first['till'])
        ->assertCanSeeTableRecords($rows($first))
        ->assertCanNotSeeTableRecords($rows($second));
})->with([
    'invoices' => [ListInvoices::class, fn (array $t) => Invoice::query()->whereKey($t['sale'])->get()],
    'TA invoices' => [ListTAInvoices::class, fn (array $t) => Invoice::query()->whereKey($t['taSale'])->get()],
    'payments' => [ListTransactions::class, fn (array $t) => Transaction::query()->whereKey([$t['inShift'], $t['outside']])->get()],
    'returns' => [ListReturns::class, fn (array $t) => ReturnDoc::query()->whereKey($t['return'])->get()],
    'credit notes' => [ListCreditNotes::class, fn (array $t) => CreditNote::query()->whereKey($t['note'])->get()],
    'invoice report' => [InvoicesReport::class, fn (array $t) => Invoice::query()->whereKey([$t['sale'], $t['taSale']])->get()],
    'held bills' => [InvoiceOperationsAuditReport::class, fn (array $t) => HeldSale::query()->whereKey($t['held'])->get()],
    'payment collections' => [PaymentsReport::class, fn (array $t) => Transaction::query()->whereKey([$t['inShift'], $t['outside']])->get()],
    'returns report' => [ReturnsReport::class, fn (array $t) => ReturnDoc::query()->whereKey($t['return'])->get()],
    'employee invoices' => [EmployeeInvoices::class, fn (array $t) => InvoiceEmployee::query()->where('invoice_id', $t['sale'])->get()],
]);

it('narrows an employee\'s own invoice list', function (): void {
    ['employee' => $employee, 'tills' => [$first, $second]] = tillSales();

    Livewire::test(InvoicesRelationManager::class, ['ownerRecord' => $employee, 'pageClass' => ViewEmployee::class])
        ->filterTable('till_id', $first['till'])
        ->assertCanSeeTableRecords(Invoice::query()->whereKey($first['sale'])->get())
        ->assertCanNotSeeTableRecords(Invoice::query()->whereKey($second['sale'])->get());
});

it('narrows the totalled reports to the chosen till', function (string $page, string $column, float $one): void {
    ['tills' => [$first]] = tillSales();

    $component = Livewire::test($page)->filterTable('date', ['range' => 'all']);
    $total = fn (): float => (float) array_sum(array_column($component->instance()->rows(), $column));

    expect($total())->toBe($one * 2);

    $component->filterTable('till_id', $first['till']);

    expect($total())->toBe($one);
})->with([
    'discounts' => [ItemDiscountWiseSalesReport::class, 'discount_amount', 10.0],
    'unlisted items' => [UnlistedItemSalesReport::class, 'net', 100.0],
    'payment methods' => [PaymentMethodReport::class, 'total_amount', 100.0],
]);
