<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\CardMachineResource;
use App\Filament\Resources\CardMachineResource\Pages\CreateCardMachine;
use App\Filament\Resources\CardMachineResource\Pages\ListCardMachines;
use App\Filament\Resources\CardMachineResource\Pages\ViewCardMachine;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Resources\TransactionResource\Pages\CreateTransaction;
use App\Filament\Resources\TransactionResource\Pages\EditTransaction;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\ReturnReason;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CardMachine;
use App\Models\Sales\CardMachineMovement;
use App\Models\Sales\CardMachineSettlement;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\BatchService;
use App\Services\CardMachineService;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\Pos\PosCheckoutContext;
use App\Services\Pos\PosCheckoutService;
use App\Services\PosSessionService;
use App\Services\ReturnService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Card machines: a card taken at the till names its machine once the branch
 * has one, each machine keeps an expected balance from its own ledger, and a
 * settlement takes it off against what was expected (App\Services\CardMachineService).
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function cmUser(Branch $branch, string ...$extra): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout', 'pos_cash_movements.create', ...$extra);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function cmSession(Branch $branch): PosSession
{
    $till = Till::create(['identifier' => 'CM-T-'.uniqid(), 'name' => 'Card Till', 'branch_id' => $branch->id, 'is_active' => true]);
    session(['pos_till_id' => $till->id]);

    return app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 0);
}

function cmMachine(Branch $branch, string $name = 'Front counter', array $attributes = []): CardMachine
{
    return CardMachine::create(['name' => $name, 'branch_id' => $branch->id, 'provider' => 'Sampath', 'is_active' => true] + $attributes);
}

function cmProduct(Branch $branch, float $price = 100): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'CMT'], ['name' => 'CMT', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Card item '.uniqid(), 'sku' => 'CMT-'.strtoupper(uniqid()),
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true,
    ]);
    app(StockMovementService::class)->record(branchId: $branch->id, productId: $product->id, movementTypeCode: MovementType::PURCHASE, quantityChange: 20, unitCost: 40);
    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id, 'internal_batch_number' => 'CMT-'.uniqid(),
        'received_quantity' => 20, 'available_quantity' => 20, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
        'sale_price' => $price, 'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return $product;
}

/** @return array<string, mixed> */
function cmPayload(Branch $branch, array $payments, float $price = 100, ?int $customerId = null): array
{
    $product = cmProduct($branch, $price);
    $lot = app(BatchService::class)->sellableFor($product->id, $branch->id)->first();

    return [
        'items' => [[
            'product_id' => $product->id, 'bundle_id' => null, 'name' => $product->name, 'quantity' => 1, 'price' => $price,
            'vat_rate' => 0, 'batch_id' => $lot->id, 'serial_ids' => [], 'discount_type' => null, 'discount_value' => 0,
        ]],
        'payments' => $payments,
        'customer_id' => $customerId,
        'employee_ids' => [testEmployeeId()],
    ];
}

/** @return array<string, mixed> */
function cmSale(Branch $branch, array $payments, float $price = 100): array
{
    return Livewire::test(Pos::class)->instance()->completeCheckout(cmPayload($branch, $payments, $price));
}

function cmBalance(CardMachine $machine): float
{
    return app(CardMachineService::class)->expectedBalance($machine);
}

// ── Taking a card at the till ───────────────────────────────────────────────

it('takes a card exactly as before while the branch has no card machine', function (): void {
    $branch = testBranch();
    $this->actingAs(cmUser($branch));
    cmSession($branch);

    $sale = cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'T-1']]);

    expect($sale['ok'])->toBeTrue()
        ->and(Transaction::latest('id')->first()->card_machine_id)->toBeNull()
        ->and(CardMachineMovement::count())->toBe(0)
        ->and(Livewire::test(Pos::class)->viewData('cardMachines'))->toBe([]);
});

it('asks which card machine once the branch has one, and books the card on it', function (): void {
    $branch = testBranch();
    $this->actingAs(cmUser($branch));
    cmSession($branch);
    $front = cmMachine($branch, 'Front counter');
    $back = cmMachine($branch, 'Back counter');

    $refused = cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'T-1']]);
    expect($refused['ok'])->toBeFalse()
        ->and($refused['errors'][0])->toContain('card machine')
        ->and(Invoice::count())->toBe(0);

    $sale = cmSale($branch, [
        ['method' => 'card', 'amount' => 60, 'reference' => 'T-2', 'card_machine_id' => $front->id],
        ['method' => 'cash', 'amount' => 40],
    ]);

    expect($sale['ok'])->toBeTrue()
        ->and(Transaction::where('card_machine_id', $front->id)->count())->toBe(1)
        ->and(cmBalance($front))->toBe(60.0)
        ->and(cmBalance($back))->toBe(0.0);

    $movement = CardMachineMovement::firstOrFail();
    expect($movement->source)->toBe(CardMachineMovement::SOURCE_SALE)
        ->and($movement->invoice_id)->toBe($sale['invoice_id'])
        ->and($movement->pos_session_id)->not->toBeNull()
        ->and(Livewire::test(Pos::class)->viewData('cardMachines'))->toHaveCount(2);
});

it('refuses a card machine from another branch', function (): void {
    $branch = testBranch();
    $other = testBranch(['name' => 'Other branch']);
    $this->actingAs(cmUser($branch));
    cmSession($branch);
    cmMachine($branch);
    $elsewhere = cmMachine($other, 'Elsewhere');

    $sale = cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'T-1', 'card_machine_id' => $elsewhere->id]]);

    expect($sale['ok'])->toBeFalse()
        ->and($sale['errors'][0])->toContain('another branch')
        ->and(CardMachineMovement::count())->toBe(0);
});

it('posts a sale rung up earlier without a machine rather than refuse a customer who has gone', function (): void {
    $branch = testBranch();
    $user = cmUser($branch);
    $this->actingAs($user);
    $session = cmSession($branch);
    cmMachine($branch);

    $invoice = app(PosCheckoutService::class)->checkout(
        cmPayload($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'T-9']]),
        new PosCheckoutContext(user: $user, branchId: $branch->id, session: $session, soldAt: now()->subMinutes(5)),
    );

    expect($invoice->exists)->toBeTrue()
        ->and(CardMachineMovement::count())->toBe(0);
});

it('takes a deleted sale\'s card back off its machine', function (): void {
    $branch = testBranch();
    $this->actingAs(cmUser($branch));
    cmSession($branch);
    $machine = cmMachine($branch);

    $sale = cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'T-1', 'card_machine_id' => $machine->id]]);
    expect(cmBalance($machine))->toBe(100.0);

    app(InvoiceService::class)->delete(Invoice::findOrFail($sale['invoice_id']));

    expect(cmBalance($machine))->toBe(0.0)
        ->and(CardMachineMovement::where('source', CardMachineMovement::SOURCE_REVERSAL)->value('amount'))->toBe('100.00');

    // A second delete event (force delete) reverses nothing more.
    Transaction::withTrashed()->where('card_machine_id', $machine->id)->first()->forceDelete();
    expect(cmBalance($machine))->toBe(0.0);
});

it('moves a corrected payment to the machine it was really taken on', function (): void {
    $branch = testBranch();
    $this->actingAs(cmUser($branch));
    cmSession($branch);
    $front = cmMachine($branch, 'Front counter');
    $back = cmMachine($branch, 'Back counter');

    $sale = cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'T-1', 'card_machine_id' => $front->id]]);
    $page = Livewire::test(Pos::class)->instance();

    $details = $page->salePayment($sale['invoice_id']);
    expect($details['payments'][0]['card_machine_id'])->toBe($front->id)
        ->and($details['card_machines'])->toHaveCount(2);

    $refused = $page->updateSalePayment($sale['invoice_id'], ['payments' => [['method' => 'card', 'amount' => 100, 'reference' => 'T-1']]]);
    expect($refused['ok'])->toBeFalse();

    $fixed = $page->updateSalePayment($sale['invoice_id'], ['payments' => [['method' => 'card', 'amount' => 100, 'reference' => 'T-1', 'card_machine_id' => $back->id]]]);

    expect($fixed['ok'])->toBeTrue()
        ->and(cmBalance($front))->toBe(0.0)
        ->and(cmBalance($back))->toBe(100.0);
});

it('shows each machine\'s card takings on the shift\'s Z-report', function (): void {
    $branch = testBranch();
    $this->actingAs(cmUser($branch));
    $session = cmSession($branch);
    $front = cmMachine($branch, 'Front counter');
    $back = cmMachine($branch, 'Back counter');

    cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'A', 'card_machine_id' => $front->id]]);
    cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'B', 'card_machine_id' => $front->id]]);
    cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'C', 'card_machine_id' => $back->id]]);

    $breakdown = app(PosSessionService::class)->reconciliation($session->fresh())['card_machines'];

    expect($breakdown)->toHaveCount(2)
        ->and($breakdown[0])->toMatchArray(['name' => 'Back counter (Sampath)', 'net' => 100.0, 'count' => 1])
        ->and($breakdown[1])->toMatchArray(['name' => 'Front counter (Sampath)', 'net' => 200.0, 'count' => 2]);

    $closed = Livewire::test(Pos::class)->instance()->closeSession(0.0);
    expect($closed['ok'])->toBeTrue()
        ->and($closed['receipt']['html'])->toContain('Front counter (Sampath) (2)');
});

// ── Card refunds ────────────────────────────────────────────────────────────

it('takes a card refund off the machine it was given on, and puts it back if the return is deleted', function (): void {
    $branch = testBranch();
    $this->actingAs(cmUser($branch, 'isms_returns.create'));
    cmSession($branch);
    $machine = cmMachine($branch);
    $customer = Customer::create(['business_name' => 'Card customer', 'phone' => '0770000000', 'is_active' => true]);

    $invoice = app(PosCheckoutService::class)->checkout(
        cmPayload($branch, [['method' => 'card', 'amount' => 100, 'reference' => 'T-1', 'card_machine_id' => $machine->id]], customerId: $customer->id),
        new PosCheckoutContext(user: auth()->user(), branchId: $branch->id, session: PosSession::latest('id')->first()),
    );
    $line = $invoice->items()->firstOrFail();
    $header = ['customer_id' => $customer->id, 'branch_id' => $branch->id, 'refund_method' => 'card'];
    $lines = [[
        'product_id' => $line->product_id, 'invoice_id' => $invoice->id,
        'return_reason_code' => ReturnReason::first()->code, 'quantity' => 1, 'unit_price' => 100,
        'is_add_back_to_stock' => true,
    ]];

    expect(fn () => app(ReturnService::class)->create(header: $header, lines: $lines))
        ->toThrow(RuntimeException::class, 'card machine');

    $return = app(ReturnService::class)->create(header: $header + ['card_machine_id' => $machine->id], lines: $lines);

    expect($return->refresh()->card_machine_id)->toBe($machine->id)
        ->and(cmBalance($machine))->toBe(0.0);

    app(ReturnService::class)->delete(ReturnDoc::findOrFail($return->id));

    expect(cmBalance($machine))->toBe(100.0)
        ->and(app(CardMachineService::class)->statement($machine)['refunds'])->toBe(0.0);
});

// ── Settling ────────────────────────────────────────────────────────────────

/** A machine holding 300 from three card sales. */
function cmLoaded($test): CardMachine
{
    $branch = testBranch();
    $test->actingAs(cmUser($branch));
    cmSession($branch);
    $machine = cmMachine($branch);

    foreach (['A', 'B', 'C'] as $reference) {
        cmSale($branch, [['method' => 'card', 'amount' => 100, 'reference' => $reference, 'card_machine_id' => $machine->id]]);
    }

    return $machine;
}

it('settles a batch that matches, leaving nothing on the machine', function (): void {
    $machine = cmLoaded($this);

    $settlement = app(CardMachineService::class)->settle($machine, ['settled_amount' => 300, 'fee_amount' => 6, 'batch_number' => '000123']);

    expect((float) $settlement->expected_amount)->toBe(300.0)
        ->and((float) $settlement->variance)->toBe(0.0)
        ->and((float) $settlement->net_amount)->toBe(294.0)
        ->and($settlement->settlement_number)->toStartWith('CMS-')
        ->and(cmBalance($machine))->toBe(0.0);

    expect(fn () => app(CardMachineService::class)->settle($machine, ['settled_amount' => 0]))
        ->toThrow(RuntimeException::class, 'nothing to settle');
});

it('wants a reason for a short settlement, and writes it off or carries it forward', function (): void {
    $machine = cmLoaded($this);
    $service = app(CardMachineService::class);

    expect(fn () => $service->settle($machine, ['settled_amount' => 200]))
        ->toThrow(RuntimeException::class, 'Choose a reason')
        ->and(fn () => $service->settle($machine, ['settled_amount' => 200, 'reason' => 'other']))
        ->toThrow(RuntimeException::class, 'Describe the reason');

    // A sale after the batch cut-off: it will be in the next batch.
    $carried = $service->settle($machine, ['settled_amount' => 200, 'reason' => 'batch_cutoff', 'carry_forward' => true]);
    expect((float) $carried->variance)->toBe(-100.0)
        ->and((float) $carried->carried_forward)->toBe(100.0)
        ->and(cmBalance($machine))->toBe(100.0)
        ->and($service->sinceLastSettlement($machine)['brought_forward'])->toBe(100.0);

    // The next batch comes up 40 short for good: written off.
    $writtenOff = $service->settle($machine, ['settled_amount' => 60, 'reason' => 'voided_on_terminal']);
    expect((float) $writtenOff->variance)->toBe(-40.0)
        ->and((float) $writtenOff->carried_forward)->toBe(0.0)
        ->and(cmBalance($machine))->toBe(0.0)
        ->and(CardMachineMovement::where('source', CardMachineMovement::SOURCE_VARIANCE)->value('note'))->toBe('Voided or Reversed on the Terminal');
});

it('writes a settlement surplus in, never carries it', function (): void {
    $machine = cmLoaded($this);

    $settlement = app(CardMachineService::class)->settle($machine, ['settled_amount' => 350, 'reason' => 'not_rung_through_pos', 'carry_forward' => true]);

    expect((float) $settlement->variance)->toBe(50.0)
        ->and((float) $settlement->carried_forward)->toBe(0.0)
        ->and(cmBalance($machine))->toBe(0.0);
});

it('adjusts a balance only with a reason, and never below nothing', function (): void {
    $machine = cmLoaded($this);
    $service = app(CardMachineService::class);

    expect(fn () => $service->adjust($machine, 'out', 50, null))
        ->toThrow(RuntimeException::class, 'Choose why')
        ->and(fn () => $service->adjust($machine, 'out', 301, 'wrong_machine'))
        ->toThrow(RuntimeException::class, 'more than');

    $service->adjust($machine, 'out', 100, 'wrong_machine');
    $service->adjust($machine, 'in', 25, 'other', 'Manual imprint sale');

    expect(cmBalance($machine))->toBe(225.0)
        ->and(app(CardMachineService::class)->statement($machine))->toMatchArray([
            'sales' => 300.0, 'adjustments_in' => 25.0, 'adjustments_out' => 100.0, 'closing' => 225.0,
        ]);
});

// ── Back office ─────────────────────────────────────────────────────────────

it('lists, creates, shows and settles card machines for someone allowed to', function (): void {
    $machine = cmLoaded($this);
    $manager = userWithPermissions('pos_card_machines.access', 'pos_card_machines.view', 'pos_card_machines.create', 'pos_card_machines.settle', 'pos_card_machines.adjust');
    $manager->warehouses()->attach($machine->branch_id);
    $this->actingAs($manager);

    Livewire::test(ListCardMachines::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$machine])
        ->assertTableColumnStateSet('expected_balance', 300, $machine);

    Livewire::test(CreateCardMachine::class)
        ->fillForm(['name' => 'Second counter', 'branch_id' => $machine->branch_id, 'terminal_id' => 'TID-2'])
        ->call('create')
        ->assertHasNoFormErrors();
    expect(CardMachine::where('name', 'Second counter')->value('identifier'))->toStartWith('CM-');

    Livewire::test(ViewCardMachine::class, ['record' => $machine->getRouteKey()])
        ->assertOk()
        ->assertSee('Waiting to be settled')
        ->callAction('settle', ['settled_amount' => 290, 'reason' => 'bank_adjustment', 'settled_at' => now()])
        ->assertHasNoActionErrors();

    expect(CardMachineSettlement::count())->toBe(1)
        ->and(cmBalance($machine))->toBe(0.0);
});

it('keeps card machines away from someone without the permission', function (): void {
    $branch = testBranch();
    $this->actingAs(cmUser($branch));

    expect(CardMachineResource::canViewAny())->toBeFalse();
    $this->get(CardMachineResource::getUrl('index'))->assertForbidden();
});

// ── Card payments taken in the back office ──────────────────────────────────

it('puts a card payment added to an invoice on the machine named', function (): void {
    $branch = testBranch();
    $this->actingAs(cmUser($branch, 'isms_invoices.access', 'isms_invoices.view', 'isms_invoices.view_all', 'isms_invoices.add_payment'));
    $machine = cmMachine($branch);
    $customer = Customer::create(['business_name' => 'Account customer', 'phone' => '0771111111', 'is_active' => true]);
    $product = cmProduct($branch);
    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
    );

    $page = fn () => Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()]);

    $page()->callAction('addPayment', ['method' => 'card', 'amount' => 200, 'reference' => 'T-1'])
        ->assertHasActionErrors(['card_machine_id' => 'required']);
    $page()->callAction('addPayment', ['method' => 'card', 'amount' => 200, 'reference' => 'T-1', 'card_machine_id' => $machine->id])
        ->assertHasNoActionErrors();

    expect((float) $invoice->refresh()->paid_amount)->toBe(200.0)
        ->and(cmBalance($machine))->toBe(200.0);
});

it('puts a customer\'s card payment on its machine, and keeps the machine in step when the payment is edited', function (): void {
    $branch = testBranch();
    $user = cmUser($branch, 'isms_transactions.access', 'isms_transactions.view', 'isms_transactions.view_all', 'isms_transactions.create', 'isms_transactions.approve');
    $this->actingAs($user);
    $front = cmMachine($branch, 'Front counter');
    $back = cmMachine($branch, 'Back counter');
    $customer = Customer::create(['business_name' => 'Account customer', 'phone' => '0772222222', 'is_active' => true]);
    $card = PaymentMethod::findByCode(PaymentMethod::CARD);
    $cash = PaymentMethod::findByCode(PaymentMethod::CASH);

    Livewire::test(CreateTransaction::class)
        ->fillForm(['customer_id' => $customer->id, 'branch_id' => $branch->id, 'payment_method_id' => $card->id, 'amount' => 300, 'reference' => 'T-9'])
        ->call('create')
        ->assertHasFormErrors(['card_machine_id' => 'required'])
        ->fillForm(['card_machine_id' => $front->id])
        ->call('create')
        ->assertHasNoFormErrors();

    $payment = Transaction::latest('id')->firstOrFail();
    expect($payment->card_machine_id)->toBe($front->id)
        ->and(cmBalance($front))->toBe(300.0);

    $edit = fn (array $data) => Livewire::test(EditTransaction::class, ['record' => $payment->getKey()])
        ->fillForm($data)
        ->call('save')
        ->assertHasNoFormErrors();

    // The amount corrected: the machine follows.
    $edit(['amount' => 250]);
    expect(cmBalance($front))->toBe(250.0);

    // It went through the other machine.
    $edit(['card_machine_id' => $back->id]);
    expect(cmBalance($front))->toBe(0.0)->and(cmBalance($back))->toBe(250.0);

    // It was cash after all: off every machine.
    $edit(['payment_method_id' => $cash->id]);
    expect($payment->refresh()->card_machine_id)->toBeNull()
        ->and(cmBalance($front))->toBe(0.0)
        ->and(cmBalance($back))->toBe(0.0);

    // Deleted after that: nothing more to take off.
    $payment->delete();
    expect(CardMachineMovement::where('source', CardMachineMovement::SOURCE_REVERSAL)->count())->toBe(3);
});
