<?php

use App\Filament\Pages\Pos;
use App\Filament\Pages\TillDetails;
use App\Http\Controllers\InvoicePrintController;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Role;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\ApprovalPasswords;
use App\Services\BatchService;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Services\StockMovementService;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\InvoiceDocument;
use App\Support\TillCash;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The drawer's cash is hidden at the till unless pos.view_till_cash is granted
 * on purpose (App\Support\TillCash), and a card payment carries the card's
 * last 4 digits through to the transaction and the receipt.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function tillCashUser(Branch $branch, string ...$extra): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout', 'pos_cash_movements.create', ...$extra);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function tillCashSession(Branch $branch): PosSession
{
    $till = Till::create(['identifier' => 'TC-'.uniqid(), 'name' => 'Cash Till', 'branch_id' => $branch->id, 'is_active' => true]);
    session(['pos_till_id' => $till->id]);

    return app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 500);
}

function tillCashProduct(Branch $branch, float $price = 100): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'TCH'], ['name' => 'TCH', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Till item '.uniqid(), 'sku' => 'TCH-'.strtoupper(uniqid()),
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true,
    ]);
    app(StockMovementService::class)->record(branchId: $branch->id, productId: $product->id, movementTypeCode: MovementType::PURCHASE, quantityChange: 10, unitCost: 40);
    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id, 'internal_batch_number' => 'TCH-'.uniqid(),
        'received_quantity' => 10, 'available_quantity' => 10, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
        'sale_price' => $price, 'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return $product;
}

function tillCashSale(Branch $branch, array $payments): array
{
    $product = tillCashProduct($branch);
    $instance = Livewire::test(Pos::class)->instance();
    $lot = app(BatchService::class)->sellableFor($product->id, $branch->id)->first();

    return $instance->completeCheckout([
        'items' => [[
            'product_id' => $product->id, 'bundle_id' => null, 'name' => $product->name, 'quantity' => 1, 'price' => 100,
            'vat_rate' => 0, 'batch_id' => $lot->id, 'serial_ids' => [], 'discount_type' => null, 'discount_value' => 0,
        ]],
        'payments' => $payments,
        'employee_ids' => [testEmployeeId()],
    ]);
}

it('hides the drawer cash at the till by default — even from a full administrator', function (): void {
    $branch = testBranch();
    $admin = User::factory()->create();
    $admin->roles()->sync([Role::where('is_full_admin', true)->value('id')]);
    $admin->flushPermissionCache();
    $admin->warehouses()->attach($branch->id);
    $this->actingAs($admin);
    tillCashSession($branch);

    $sale = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $page = Livewire::test(Pos::class);
    $reconciliation = $page->instance()->sessionReconciliation()['reconciliation'];

    expect(TillCash::visibleTo($admin))->toBeFalse()
        ->and($sale['ok'])->toBeTrue()
        ->and($sale['reconciliation'])->toBeNull()
        ->and($page->viewData('activeSession')['expected_cash'])->toBeNull()
        ->and($page->viewData('canSeeTillCash'))->toBeFalse()
        ->and($reconciliation['expected_balance'])->toBeNull()
        ->and($reconciliation['sales_cash'])->toBeNull()
        ->and($reconciliation['cash_hidden'])->toBeTrue()
        // Sales totals are not drawer cash.
        ->and($reconciliation['total_sales'])->toBe(100.0);
});

it('shows the drawer cash to someone granted pos.view_till_cash', function (): void {
    $branch = testBranch();
    $this->actingAs(tillCashUser($branch, TillCash::PERMISSION));
    tillCashSession($branch);

    $sale = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $page = Livewire::test(Pos::class);

    expect($sale['reconciliation']['expected_balance'])->toBe(600.0)
        ->and($page->viewData('activeSession')['expected_cash'])->toBe(600.0)
        ->and($page->instance()->sessionReconciliation()['reconciliation']['expected_balance'])->toBe(600.0);
});

it('closes a blind count without naming the expected balance', function (): void {
    $branch = testBranch();
    $this->actingAs(tillCashUser($branch));
    $session = tillCashSession($branch);
    tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);

    $refused = Livewire::test(Pos::class)->instance()->closeSession(550.0);
    expect($refused['ok'])->toBeFalse()
        ->and($refused['errors'][0])->toContain('Choose a reason for the difference')
        ->and($refused['errors'][0])->not->toContain('600');

    $closed = Livewire::test(Pos::class)->instance()->closeSession(550.0, null, 'counting_error');
    expect($closed['ok'])->toBeTrue()
        ->and($session->refresh()->isOpen())->toBeFalse()
        ->and($closed['receipt']['html'])->toContain('550.00')
        ->and($closed['receipt']['html'])->not->toContain('Expected Balance');
});

it('closes a blind till without any count, on the expected balance', function (): void {
    $branch = testBranch();
    $this->actingAs(tillCashUser($branch));
    $session = tillCashSession($branch);
    tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);

    $closed = Livewire::test(Pos::class)->instance()->closeSession(null);

    // The cashier's close records the expected balance as the count, so no
    // variance and no reason is asked for.
    expect($closed['ok'])->toBeTrue()
        ->and($session->refresh()->cashier_closed_at)->not->toBeNull()
        ->and((float) $session->cashier_counted_balance)->toBe(600.0)
        ->and((float) $session->cashier_expected_balance)->toBe(600.0);
});

it('keeps a card payment\'s last 4 digits and prints them on the receipt', function (): void {
    $branch = testBranch();
    $this->actingAs(tillCashUser($branch));
    tillCashSession($branch);

    $sale = tillCashSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'TXN-778', 'card_number' => '4242']]);
    expect($sale['ok'])->toBeTrue();

    $invoice = Invoice::with(InvoicePrintController::RELATIONS)->latest('id')->firstOrFail();
    $transaction = $invoice->claims->first()->transaction;
    $doc = InvoiceDocument::fromInvoice($invoice, InvoiceBusiness::fromSettings([]));

    expect($transaction->custom_fields['card_number'])->toBe('4242')
        ->and($doc->payments[0]['reference'])->toBe('TXN-778 · Card ****4242');
});

it('refuses a full card number', function (): void {
    $branch = testBranch();
    $this->actingAs(tillCashUser($branch));
    tillCashSession($branch);

    $sale = tillCashSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'TXN-1', 'card_number' => '4242424242424242']]);

    expect($sale['ok'])->toBeFalse()->and(Invoice::count())->toBe(0);
});

it('lets anyone working the till print a sale\'s receipt, with no invoice print permission', function (): void {
    $branch = testBranch();
    $this->actingAs(tillCashUser($branch));
    tillCashSession($branch);
    $sale = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);

    // A second cashier, POS only, reprinting the first one's bill.
    $other = userWithPermissions('pos.access');
    $other->warehouses()->attach($branch->id);
    $this->actingAs($other);
    $page = Livewire::test(Pos::class)->instance();

    expect($sale['receipt']['can_print'])->toBeTrue()
        ->and($sale['receipt']['html'])->not->toBe('')
        ->and($page->receiptDocument($sale['invoice_id'])['ok'])->toBeTrue()
        ->and($page->recentBills(null, 5)['bills'][0]['can_print'])->toBeTrue();
});

it('shows a TA user only the cash of normal invoices, and the real figure on Till Details', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true, 'ta_percentage' => 10]);
    $user = tillCashUser($branch, 'pos_till_details.access', 'pos_till_details.close');
    $user->update(['is_ta_user' => true]);
    $this->actingAs($user);
    $session = tillCashSession($branch);

    tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $secondSale = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    Invoice::query()->orderByDesc('id')->first()->update(['is_ta_invoice' => true]);

    $page = Livewire::test(Pos::class);
    expect($secondSale['reconciliation']['expected_balance'])->toBe(700.0)
        ->and($secondSale['reconciliation']['sales_cash'])->toBe(200.0)
        ->and($page->viewData('canSeeTillCash'))->toBeTrue()
        ->and($page->viewData('activeSession')['expected_cash'])->toBe(600.0)
        ->and($page->instance()->sessionReconciliation()['reconciliation']['sales_cash'])->toBe(100.0);

    $user->update(['is_ta_user' => false]);
    $this->actingAs($user->refresh());
    $details = Livewire::test(TillDetails::class);
    expect($details->instance()->tills()[0]['expected'])->toBe(700.0);

    $details->callAction(TestAction::make('closeTill')->arguments(['session' => $session->id]), ['closing_balance' => 700])
        ->assertHasNoActionErrors();
    expect($session->refresh()->isOpen())->toBeFalse()
        ->and((float) $session->expected_balance)->toBe(700.0);
});

it('closes a TA cashier\'s till in one step, on their normal-invoice count, keeping the real drawer', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    setTenantSettings(['pos_employee_commission_enabled' => true]);
    $user = tillCashUser($branch, 'isms_ta.mark_as_ta');
    $user->update(['is_ta_user' => true]);
    $this->actingAs($user);
    $session = tillCashSession($branch);

    $normalCash = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $normalCard = tillCashSale($branch, [['method' => 'card', 'amount' => 100]]);
    $taCash = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $taCard = tillCashSale($branch, [['method' => 'card', 'amount' => 100]]);
    expect($normalCash['ok'])->toBeTrue()->and($normalCard['ok'])->toBeTrue()
        ->and($taCash['ok'])->toBeTrue()->and($taCard['ok'])->toBeTrue();
    Invoice::whereIn('id', [$taCash['invoice_id'], $taCard['invoice_id']])->update(['is_ta_invoice' => true]);

    $page = Livewire::test(Pos::class)->instance();
    $rec = $page->sessionReconciliation()['reconciliation'];
    expect($rec['total_sales'])->toBe(200.0)
        ->and($rec['total_paid'])->toBe(200.0)
        ->and($rec['total_balance'])->toBe(0.0)
        ->and($rec['sales_cash'])->toBe(100.0)
        ->and($rec['expected_balance'])->toBe(600.0)
        ->and($rec['payment_methods']->sum('amount'))->toBe(100.0)
        ->and(array_sum(array_column($rec['employee_sales'], 'total')))->toBe(200.0);

    $refused = $page->closeSession(700.0);
    expect($refused['ok'])->toBeFalse()
        ->and($refused['errors'][0])->not->toContain('700');

    $closed = $page->closeSession(600.0);
    expect($closed['ok'])->toBeTrue()
        ->and($closed)->not->toHaveKey('cashier_closed')
        ->and($closed['previous_closing_balance'])->toBe(600.0)
        ->and($closed['receipt']['html'])->toContain('<span>Total Sales</span><span>Rs. 200.00</span>')
        ->and($closed['receipt']['html'])->toContain('<span>Total Paid</span><span>Rs. 200.00</span>')
        ->and($session->refresh()->isOpen())->toBeFalse()
        ->and($session->cashier_closed_at)->toBeNull()
        ->and((float) $session->expected_balance)->toBe(700.0)
        ->and((float) $session->closing_balance)->toBe(700.0)
        ->and((float) $session->variance)->toBe(0.0);

    $full = app(PosSessionService::class)->reconciliation($session);
    expect($full['total_sales'])->toBe(400.0)
        ->and($full['total_paid'])->toBe(400.0)
        ->and($full['payment_methods']->sum('amount'))->toBe(200.0);

    // Straight on to the next opening, carrying the real drawer forward.
    $opened = $page->startSession(600.0, null, null, $session->till_id);
    expect($opened['ok'])->toBeTrue()
        ->and((float) PosSession::findOrFail($opened['session']['id'])->opening_balance)->toBe(700.0);
});

it('prints the real count and variance for a cashier authorized to see till cash', function (): void {
    $branch = testBranch();
    $this->actingAs(tillCashUser($branch, TillCash::PERMISSION));
    tillCashSession($branch);
    tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);

    $closed = Livewire::test(Pos::class)->instance()->closeSession(600.0);

    expect($closed['ok'])->toBeTrue()
        ->and($closed['receipt']['html'])->toContain('<span>Counted (Actual)</span><span>Rs. 600.00</span>')
        ->and($closed['receipt']['html'])->toContain('No variance — drawer balanced');
});

it('refreshes the permitted till balance when a completed sale is marked or unmarked as TA', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true, 'ta_percentage' => 10]);
    $user = tillCashUser($branch, 'isms_ta.mark_as_ta');
    $user->update(['is_ta_user' => true]);
    $this->actingAs($user);
    $session = tillCashSession($branch);

    $sale = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $page = Livewire::test(Pos::class)->instance();
    $marked = $page->setSaleTaStatus($sale['invoice_id'], true);

    expect($marked['pos_session_id'])->toBe($session->id)
        ->and($marked['expected_cash'])->toBe(500.0)
        ->and(app(CashMovementService::class)->expectedBalance($session))->toBe(600.0);

    $unmarked = $page->setSaleTaStatus($sale['invoice_id'], false);

    expect($unmarked['expected_cash'])->toBe(600.0);
});

it('does not disclose the till balance when a blind cashier marks a sale as TA', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $this->actingAs(tillCashUser($branch, 'isms_ta.mark_as_ta'));
    tillCashSession($branch);

    $sale = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $result = Livewire::test(Pos::class)->instance()->setSaleTaStatus($sale['invoice_id'], true);

    expect($result['ok'])->toBeTrue()
        ->and($result['expected_cash'])->toBeNull();
});

it('keeps the full till balance for an authorized non-TA user marking a sale', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $this->actingAs(tillCashUser($branch, 'isms_ta.mark_as_ta', TillCash::PERMISSION));
    tillCashSession($branch);

    $sale = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $result = Livewire::test(Pos::class)->instance()->setSaleTaStatus($sale['invoice_id'], true);

    expect($result['expected_cash'])->toBe(600.0);
});

it('stores and carries forward only normal cash for a TA cashier across shifts', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $user = tillCashUser($branch);
    $user->update(['is_ta_user' => true]);
    $this->actingAs($user);
    $first = tillCashSession($branch);
    $tillId = $first->till_id;

    $normal = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $ta = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    Invoice::findOrFail($ta['invoice_id'])->update(['is_ta_invoice' => true]);
    $page = Livewire::test(Pos::class)->instance();
    $closed = $page->closeSession(600.0);
    expect($closed['ok'])->toBeTrue();

    expect($page->latestPreviousClosingBalance($tillId))->toBe(600.0)
        ->and((float) $first->refresh()->closing_balance)->toBe(700.0)
        ->and(Livewire::test(Pos::class)->viewData('previousClosingBalance'))->toBe(600.0);

    $manager = tillCashUser($branch, TillCash::PERMISSION);
    $this->actingAs($manager);
    expect($page->latestPreviousClosingBalance($tillId))->toBe(700.0);
    $this->actingAs($user);

    $opened = $page->startSession(600.0, null, null, $tillId);
    $second = PosSession::findOrFail($opened['session']['id']);
    expect($opened['ok'])->toBeTrue()
        ->and((float) $second->opening_balance)->toBe(600.0)
        ->and($second->normal_cash_carry_forward)->toBeFalse()
        ->and($opened['session']['opening_balance'])->toBe(600.0)
        ->and($opened['session']['expected_cash'])->toBe(600.0)
        ->and($page->sessionReconciliation()['reconciliation']['opening_balance'])->toBe(600.0);

    tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $secondTa = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    Invoice::findOrFail($secondTa['invoice_id'])->update(['is_ta_invoice' => true]);
    $closed = $page->closeSession(700.0);
    expect($closed['ok'])->toBeTrue();
    expect($page->latestPreviousClosingBalance($tillId))->toBe(700.0)
        ->and((float) $second->refresh()->closing_balance)->toBe(800.0);

    Invoice::findOrFail($normal['invoice_id'])->update(['is_ta_invoice' => true]);
    expect($page->latestPreviousClosingBalance($tillId))->toBe(700.0);

    $opened = $page->startSession(700.0, null, null, $tillId);
    expect($opened['session']['opening_balance'])->toBe(700.0)
        ->and($opened['session']['expected_cash'])->toBe(700.0)
        ->and((float) PosSession::findOrFail($opened['session']['id'])->opening_balance)->toBe(700.0);
});

/** Turns on approval passwords and gives a manager a password of the requested category. */
function tillApprovalPassword(string $category, string $password): void
{
    setTenantSettings(['pos_approval_passwords_enabled' => true]);

    $actor = auth()->user();
    auth()->setUser(fullAdmin());

    try {
        app(ApprovalPasswords::class)->create([
            'user_id' => userWithPermissions()->id,
            'category' => $category,
            'password' => $password,
        ]);
    } finally {
        $actor ? auth()->setUser($actor) : auth()->forgetUser();
    }
}

function tillManagementPassword(string $password = '4321'): void
{
    tillApprovalPassword(ApprovalPasswords::TILL_MANAGEMENT, $password);
}

function tillAdministratorPassword(string $password = '1234'): void
{
    tillApprovalPassword(ApprovalPasswords::ADMINISTRATOR, $password);
}

it('shows a blind cashier the expected balance and the opening balance only once the Till management password is entered', function (): void {
    $branch = testBranch();
    $session = tillCashSession($branch);
    tillManagementPassword('4321');
    $this->actingAs(tillCashUser($branch));
    $tillId = $session->till_id;
    tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);

    $page = Livewire::test(Pos::class);
    $pos = $page->instance();

    // Closing: hidden until the password, and a wrong one shows nothing.
    expect($page->viewData('canSeeTillCash'))->toBeFalse()
        ->and($page->viewData('tillCashBehindPassword'))->toBeTrue()
        ->and($pos->sessionReconciliation()['reconciliation']['expected_balance'])->toBeNull();

    $wrong = $pos->revealCloseReconciliation('1111');
    expect($wrong['ok'])->toBeFalse()->and($wrong)->not->toHaveKey('reconciliation');

    $revealed = $pos->revealCloseReconciliation('4321');
    expect($revealed['ok'])->toBeTrue()
        ->and($revealed['reconciliation']['expected_balance'])->toBe(600.0)
        ->and($revealed['reconciliation']['sales_cash'])->toBe(100.0)
        ->and($revealed['reconciliation'])->not->toHaveKey('cash_hidden');

    $closed = $pos->closeSession(600.0, null, null, '4321');
    expect($closed['ok'])->toBeTrue()
        ->and($session->refresh()->isOpen())->toBeFalse()
        // The next opening's balance is kept back as well…
        ->and($closed['previous_closing_balance'])->toBeNull()
        ->and($closed['previous_closing_hidden'])->toBeTrue()
        ->and($pos->latestPreviousClosingBalance($tillId))->toBeNull();

    $reloaded = Livewire::test(Pos::class);
    expect($reloaded->viewData('previousClosingBalance'))->toBeNull()
        ->and($reloaded->viewData('previousClosingHidden'))->toBeTrue();

    // …until the password is entered in the Open Till dialog.
    expect($pos->revealOpeningBalance('1111', $tillId)['ok'])->toBeFalse();
    $opening = $pos->revealOpeningBalance('4321', $tillId);
    expect($opening['ok'])->toBeTrue()
        ->and($opening['previous_closing_balance'])->toBe(600.0);

    $opened = $pos->startSession(600.0, null, null, $tillId, false, '4321');
    expect($opened['ok'])->toBeTrue()
        ->and((float) PosSession::findOrFail($opened['session']['id'])->opening_balance)->toBe(600.0);
});

it('needs no password to show the till cash to someone granted pos.view_till_cash', function (): void {
    $branch = testBranch();
    $session = tillCashSession($branch);
    tillManagementPassword('4321');
    $this->actingAs(tillCashUser($branch, TillCash::PERMISSION));
    app(PosSessionService::class)->close($session, 500.0);

    $page = Livewire::test(Pos::class);

    expect($page->viewData('tillCashBehindPassword'))->toBeFalse()
        ->and($page->viewData('previousClosingHidden'))->toBeFalse()
        ->and($page->viewData('previousClosingBalance'))->toBe(500.0)
        ->and($page->instance()->revealOpeningBalance('4321', $session->till_id)['ok'])->toBeFalse();
});

it('keeps the opening balance on show for a blind cashier where no Till management password is asked', function (): void {
    $branch = testBranch();
    $this->actingAs(tillCashUser($branch));
    $session = tillCashSession($branch);
    app(PosSessionService::class)->close($session, 500.0);

    $page = Livewire::test(Pos::class);

    expect($page->viewData('tillCashBehindPassword'))->toBeFalse()
        ->and($page->viewData('previousClosingHidden'))->toBeFalse()
        ->and($page->viewData('previousClosingBalance'))->toBe(500.0);
});

it('requires a Till management password for opening and closing but accepts either type for till withdrawals', function (): void {
    $branch = testBranch();
    $session = tillCashSession($branch);
    $secondTill = Till::create([
        'identifier' => 'TC-'.uniqid(),
        'name' => 'Second cash till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);
    tillManagementPassword('4321');
    tillAdministratorPassword('1234');
    $this->actingAs(tillCashUser($branch));
    $pos = Livewire::test(Pos::class)->instance();

    $adminClose = $pos->closeSession(500.0, null, null, '1234');
    expect($adminClose['ok'])->toBeFalse()
        ->and($adminClose['errors'][0])->toContain('cannot approve')
        ->and($session->refresh()->isOpen())->toBeTrue();

    $closed = $pos->closeSession(500.0, null, null, '4321');
    expect($closed['ok'])->toBeTrue()
        ->and($closed['cashier_closed'])->toBeTrue()
        ->and($session->refresh()->cashier_closed_at)->not->toBeNull();

    $adminOpen = $pos->startSession(0.0, null, null, $secondTill->id, false, '1234');
    expect($adminOpen['ok'])->toBeFalse()
        ->and($adminOpen['errors'][0])->toContain('cannot approve');

    $opened = $pos->startSession(0.0, null, null, $secondTill->id, false, '4321');
    expect($opened['ok'])->toBeTrue();

    expect($pos->verifyCashOutApproval('1234')['ok'])->toBeTrue()
        ->and($pos->verifyCashOutApproval('4321')['ok'])->toBeTrue()
        ->and($pos->verifyStockWithdrawalApproval('1234')['ok'])->toBeTrue()
        ->and($pos->verifyStockWithdrawalApproval('4321')['ok'])->toBeTrue();
});

it('finishes a till the old two-step TA close left waiting, with the cashier\'s count, and asks to open again', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $this->actingAs(tillCashUser($branch));
    $session = tillCashSession($branch);
    tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    $ta = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    Invoice::findOrFail($ta['invoice_id'])->update(['is_ta_invoice' => true]);

    // The old cashier close: normal cash counted, 10 short of the normal 600.
    app(PosSessionService::class)->closeCashier($session, 590.0, null, 'counting_error');

    $page = Livewire::test(Pos::class);
    expect($page->viewData('activeSession')['cashier_closed'])->toBeTrue();

    $finished = $page->instance()->finishCashierClose();
    expect($finished['ok'])->toBeTrue()
        ->and($finished['receipt']['html'])->not->toBe('')
        ->and($session->refresh()->isOpen())->toBeFalse()
        // The real drawer: 700 expected, the cashier's 10 short kept.
        ->and((float) $session->expected_balance)->toBe(700.0)
        ->and((float) $session->closing_balance)->toBe(690.0)
        ->and((float) $session->variance)->toBe(-10.0)
        ->and($finished['previous_closing_balance'])->toBe(690.0);

    $opened = $page->instance()->startSession(690.0, null, null, $session->till_id);
    expect($opened['ok'])->toBeTrue();
});

it('records a TA cashier manual opening override exactly as entered', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $user = tillCashUser($branch);
    $user->update(['is_ta_user' => true]);
    $this->actingAs($user);
    $session = tillCashSession($branch);
    $sale = tillCashSale($branch, [['method' => 'cash', 'amount' => 100]]);
    Invoice::findOrFail($sale['invoice_id'])->update(['is_ta_invoice' => true]);
    $page = Livewire::test(Pos::class)->instance();
    expect($page->closeSession(500.0)['ok'])->toBeTrue()
        ->and((float) $session->refresh()->closing_balance)->toBe(600.0);

    $refused = $page->startSession(400.0, null, null, $session->till_id, true);
    expect($refused['ok'])->toBeFalse()
        ->and($refused['errors'][0])->not->toContain('600');

    $opened = $page->startSession(400.0, null, 'cash_missing', $session->till_id, true);
    expect($opened['ok'])->toBeTrue()
        ->and($opened['session']['opening_balance'])->toBe(400.0)
        ->and($opened['session']['expected_cash'])->toBe(400.0)
        ->and((float) PosSession::findOrFail($opened['session']['id'])->opening_balance)->toBe(400.0);
});
