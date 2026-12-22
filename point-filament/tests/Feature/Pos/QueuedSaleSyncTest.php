<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Filament\Pages\Pos;
use App\Models\BranchStock;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\QueuedSale;
use App\Models\Sales\Till;
use App\Services\Pos\QueuedSaleProcessor;
use App\Services\PosSessionService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The store-first sync path: an instant till sale reaches the server after the
 * cashier has already moved on. Two promises matter above the rest — a sale the
 * server has acknowledged is never lost, and a sale is never posted twice.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // About how the server stores and parks sales, so it must not heal them
    // first (QueuedSaleAutoResolutionTest covers that).
    config(['pos.auto_resolve_sync_issues' => false]);
});

function spSyncUrl(): string
{
    return tenantUrl('pos/sales');
}

it('keeps a sale arriving after cashier close for manager review', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch, 100);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100);
    app(PosSessionService::class)->closeCashier($session, 100);

    $this->postJson(spSyncUrl(), $body)
        ->assertOk()
        ->assertJsonPath('stored', true)
        ->assertJsonPath('status', 'needs_review')
        ->assertJsonPath('reason', 'session');

    expect(QueuedSale::firstOrFail()->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and(Invoice::count())->toBe(0)
        ->and($session->refresh()->isOpen())->toBeTrue();
});

it('stores the sale and posts it as an invoice, answering with the receipt', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch, 100);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $line = spLine($product, qty: 2, price: 100);

    $body = spEnvelope($session, [$line], 200);
    $body['reference'] = 'T49261100105';
    $response = $this->postJson(spSyncUrl(), $body)->assertOk();

    $response->assertJsonPath('stored', true)
        ->assertJsonPath('status', 'posted')
        ->assertJsonStructure(['invoice_number', 'receipt' => ['html', 'can_print'], 'reconciliation']);

    $invoice = Invoice::firstOrFail();
    $sale = QueuedSale::firstOrFail();

    expect($sale->status)->toBe(QueuedSale::POSTED)
        ->and($sale->invoice_id)->toBe($invoice->id)
        ->and($invoice->uuid)->toBe($sale->uuid)
        ->and($sale->reference)->toBe('T49261100105')
        ->and($invoice->offline_reference)->toBe($sale->reference)
        ->and((float) $invoice->net_total)->toBe(200.0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(8.0);

    expect($response->json('reference'))->toBe($invoice->offline_reference)
        ->and($response->json('receipt.html'))->toContain($invoice->offline_reference);

    // Its cash went into the drawer, like any till sale.
    expect((float) CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_SALE)->sum('amount'))->toBe(200.0);
});

it('keeps the whole payload as sent, payments included', function (): void {
    // Regression: validated() drops array keys with no rule of their own, which
    // once stored the items and lost the payments — a fully paid sale posted as
    // an unpaid invoice.
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100);
    $body['payload']['payments'] = [
        ['method' => 'cash', 'amount' => 40],
        ['method' => 'card', 'amount' => 60, 'reference' => 'AUTH-777'],
    ];
    $body['payload']['order_notes'] = 'gift wrap';

    $this->postJson(spSyncUrl(), $body)->assertOk()->assertJsonPath('status', 'posted');

    $sale = QueuedSale::firstOrFail();
    $invoice = Invoice::firstOrFail();

    expect($sale->payload['payments'])->toHaveCount(2)
        ->and($sale->payload['payments'][1]['reference'])->toBe('AUTH-777')
        ->and($sale->payload['order_notes'])->toBe('gift wrap')
        ->and((float) $invoice->paid_amount)->toBe(100.0)
        ->and($invoice->note)->toBe('gift wrap');

    // Only the cash split enters the drawer.
    expect((float) CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_SALE)->sum('amount'))->toBe(40.0);
});

it('refuses a payload that carries no payments at all', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch);
    $body = spEnvelope($session, [spLine($product)], 100);
    unset($body['payload']['payments']);

    $this->postJson(spSyncUrl(), $body)->assertStatus(422);

    expect(QueuedSale::count())->toBe(0);
});

it('parks a sale sent as fully paid whose payments fall short of its total', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100);
    $body['payload']['payments'] = [['method' => 'cash', 'amount' => 30]];

    $this->postJson(spSyncUrl(), $body)
        ->assertOk()
        ->assertJsonPath('status', 'needs_review')
        ->assertJsonPath('reason', 'validation');

    // Held whole for a manager; nothing was sold and no walk-in debt was made.
    expect(QueuedSale::firstOrFail()->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and(Invoice::count())->toBe(0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0);
});

it('never posts the same sale twice, however many times it is sent', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100);

    $first = $this->postJson(spSyncUrl(), $body)->assertOk();
    $second = $this->postJson(spSyncUrl(), $body)->assertOk();
    $third = $this->postJson(spSyncUrl(), $body)->assertOk();

    expect(Invoice::count())->toBe(1)
        ->and(QueuedSale::count())->toBe(1)
        ->and($second->json('invoice_number'))->toBe($first->json('invoice_number'))
        ->and($third->json('status'))->toBe('posted')
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(9.0);
});

it('is idempotent on the sale id for a cashier who waits, too', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $saleId = spSaleId();
    $payload = spPayload([spLine($product, qty: 1, price: 100)], cash: 100);

    $first = spPos()->completeCheckout($payload, $saleId);
    $second = spPos()->completeCheckout($payload, $saleId);

    expect($first['ok'])->toBeTrue()
        ->and($second['ok'])->toBeTrue()
        ->and($second['invoice_id'])->toBe($first['invoice_id'])
        ->and(Invoice::count())->toBe(1)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(9.0);
});

it('refuses a sale id that is not a ULID', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product)], 100, ['sale_id' => 'not-a-ulid']))
        ->assertStatus(422)
        ->assertJsonPath('stored', false);

    expect(QueuedSale::count())->toBe(0);
});

it('keeps nothing for a caller who is not signed in', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch);
    $body = spEnvelope($session, [spLine($product)], 100);

    // The terminal's session has expired since the shift was opened.
    auth()->guard('web')->forgetUser();

    $this->postJson(spSyncUrl(), $body)->assertUnauthorized();

    expect(QueuedSale::count())->toBe(0)->and(Invoice::count())->toBe(0);
});

it('refuses a user who may not check out', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch, 'pos.access'));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product)], 100))->assertForbidden();

    expect(QueuedSale::count())->toBe(0);
});

it('refuses a branch the cashier cannot sell from', function (): void {
    $branch = testBranch();
    $other = testBranch(['name' => 'Elsewhere']);
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product)], 100, ['branch_id' => $other->id]))->assertForbidden();

    expect(QueuedSale::count())->toBe(0);
});

it('parks a sale the system prices differently, instead of booking a different amount', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 120, qty: 10);

    // The customer was quoted 100 (the price when the lot was last seen); the
    // lot now says 120.
    $line = spLine($product, qty: 1, price: 100);

    $response = $this->postJson(spSyncUrl(), spEnvelope($session, [$line], 100))->assertOk();

    $response->assertJsonPath('stored', true)
        ->assertJsonPath('status', 'needs_review')
        ->assertJsonPath('reason', 'price_changed');

    $sale = QueuedSale::firstOrFail();

    // Kept whole, posted as nothing: no invoice, no stock out, no cash in.
    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($sale->invoice_id)->toBeNull()
        ->and($sale->payload['items'][0]['price'])->toEqual(100)
        ->and(Invoice::count())->toBe(0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0)
        ->and(CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_SALE)->count())->toBe(0);
});

it('parks the second sale when two tills sold the last unit', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    $line = spLine($product, qty: 1, price: 100);

    $first = $this->postJson(spSyncUrl(), spEnvelope($session, [$line], 100))->assertOk();
    $second = $this->postJson(spSyncUrl(), spEnvelope($session, [$line], 100))->assertOk();

    expect($first->json('status'))->toBe('posted')
        ->and($second->json('status'))->toBe('needs_review')
        ->and(Invoice::count())->toBe(1)
        ->and(QueuedSale::where('status', QueuedSale::NEEDS_REVIEW)->count())->toBe(1)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(0.0);
});

it('parks a sale whose till shift was closed before it arrived', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product)], 100);

    app(PosSessionService::class)->close($session, 0.0);

    $this->postJson(spSyncUrl(), $body)
        ->assertOk()
        ->assertJsonPath('status', 'needs_review')
        ->assertJsonPath('reason', 'session');

    expect(Invoice::count())->toBe(0);
});

it('parks a sale sent for a shift on a till the cashier may not use', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);

    // The cashier is assigned to one till only — and names a different till's shift.
    $theirs = Till::create(['identifier' => 'T-MINE', 'name' => 'Mine', 'branch_id' => $branch->id, 'is_active' => true]);
    DB::table('user_till_access')->insert(['user_id' => $cashier->id, 'till_id' => $theirs->id]);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product)], 100))
        ->assertOk()
        ->assertJsonPath('status', 'needs_review')
        ->assertJsonPath('reason', 'permission');

    expect(Invoice::count())->toBe(0)
        ->and(CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_SALE)->count())->toBe(0);
});

it('lets a cashier post into the shift of a till they are assigned to', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);

    DB::table('user_till_access')->insert(['user_id' => $cashier->id, 'till_id' => $session->till_id]);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product)], 100))
        ->assertOk()
        ->assertJsonPath('status', 'posted');
});

it('settles a cent of rounding between the quoted total and the system total instead of refusing the tender', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);

    // The terminal quoted and took 200.01; the system says 200.00. One cent of
    // rounding, not a price change — the sale posts, fully paid, balance nil.
    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product, qty: 2, price: 100)], 200.01))
        ->assertOk()
        ->assertJsonPath('status', 'posted');

    $invoice = Invoice::firstOrFail();
    expect((float) $invoice->net_total)->toBe(200.0)
        ->and((float) $invoice->paid_amount)->toBe(200.0)
        ->and((float) $invoice->balance)->toBe(0.0);
});

it('still parks a sale whose quoted total is more than rounding away', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product, qty: 2, price: 100)], 200.05))
        ->assertOk()
        ->assertJsonPath('status', 'needs_review')
        ->assertJsonPath('reason', 'price_changed');
});

it('records the offline reference and real sale time when a sale arrives late', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $soldAt = now()->subMinutes(20);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product)], 100, [
        'reference' => 'T9261100001',
        'sold_at' => $soldAt->toIso8601String(),
    ]))->assertOk()->assertJsonPath('status', 'posted');

    $invoice = Invoice::firstOrFail();

    expect($invoice->offline_reference)->toBe('T9261100001')
        ->and($invoice->offline_sold_at->diffInMinutes($soldAt, true))->toBeLessThan(1);
});

it('leaves no offline trail on a sale that posts as it was rung up', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product)], 100))->assertOk();

    expect(Invoice::firstOrFail()->offline_sold_at)->toBeNull();
});

it('never accepts a sale dated in the future', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);

    $this->postJson(spSyncUrl(), spEnvelope($session, [spLine($product)], 100, [
        'sold_at' => now()->addDays(3)->toIso8601String(),
    ]))->assertOk();

    expect(QueuedSale::firstOrFail()->sold_at->isFuture())->toBeFalse();
});

it('posts sales that were stored but never processed, for every tenant', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch, 50);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100);

    // A request that died after storing the sale but before posting it.
    $sale = QueuedSale::create([
        'uuid' => $body['sale_id'],
        'reference' => $body['reference'],
        'branch_id' => $branch->id,
        'till_id' => $session->till_id,
        'pos_session_id' => $session->id,
        'user_id' => $cashier->id,
        'sold_at' => now()->subMinutes(5),
        'received_at' => now()->subMinutes(5),
        'payload' => $body['payload'],
        'expected_total' => 100,
        'status' => QueuedSale::RECEIVED,
    ]);
    QueuedSale::whereKey($sale->id)->update(['updated_at' => now()->subMinutes(5)]);

    $this->artisan('pos:process-queued-sales')->assertSuccessful();

    expect($sale->refresh()->status)->toBe(QueuedSale::POSTED)
        ->and(Invoice::count())->toBe(1)
        ->and(Invoice::firstOrFail()->created_by)->toBe($cashier->id);
});

it('closes a till on a blank count including the cash of the sales it posts at the close', function (): void {
    // Regression: the blank count was taken as the expected balance BEFORE the
    // close posted the shift's queued sales, so their cash showed up as a
    // shortage and the close was refused.
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch, 50);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100);

    QueuedSale::create([
        'uuid' => $body['sale_id'],
        'reference' => $body['reference'],
        'branch_id' => $branch->id,
        'till_id' => $session->till_id,
        'pos_session_id' => $session->id,
        'user_id' => $cashier->id,
        'sold_at' => now(),
        'received_at' => now(),
        'payload' => $body['payload'],
        'expected_total' => 100,
        'status' => QueuedSale::RECEIVED,
    ]);

    $result = Livewire\Livewire::test(Pos::class)->instance()->closeSession(null);

    expect($result['ok'])->toBeTrue()
        ->and(Invoice::count())->toBe(1)
        ->and((float) $session->refresh()->closing_balance)->toBe(150.0)
        ->and((float) $session->variance)->toBe(0.0)
        ->and($result['previous_closing_balance'])->toBe(150.0);
});

it('releases only the closing shift\'s stuck sales when asked for one shift', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $mine = spOpenShift($branch);
    $theirs = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($mine, [spLine($product)], 100);

    $stuck = fn ($session) => tap(QueuedSale::create([
        'uuid' => strtoupper((string) Str::ulid()), 'branch_id' => $branch->id, 'till_id' => $session->till_id,
        'pos_session_id' => $session->id, 'user_id' => $cashier->id, 'sold_at' => now(), 'received_at' => now(),
        'payload' => $body['payload'], 'expected_total' => 100, 'status' => QueuedSale::PROCESSING, 'attempts' => 1,
    ]), fn (QueuedSale $s) => QueuedSale::whereKey($s->id)->update(['updated_at' => now()->subMinutes(10)]));

    $ours = $stuck($mine);
    $other = $stuck($theirs);

    app(QueuedSaleProcessor::class)->releaseStale($mine->id);

    expect($ours->refresh()->status)->toBe(QueuedSale::RECEIVED)
        ->and($other->refresh()->status)->toBe(QueuedSale::PROCESSING);
});

it('re-queues a sale whose worker died, but hands one that keeps dying to a manager', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $manager = spManager($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product)], 100);

    $make = fn (int $attempts) => tap(QueuedSale::create([
        'uuid' => strtoupper((string) Str::ulid()), 'branch_id' => $branch->id, 'till_id' => $session->till_id,
        'pos_session_id' => $session->id, 'user_id' => $cashier->id, 'sold_at' => now(), 'received_at' => now(),
        'payload' => $body['payload'], 'expected_total' => 100, 'status' => QueuedSale::PROCESSING, 'attempts' => $attempts,
    ]), fn (QueuedSale $s) => QueuedSale::whereKey($s->id)->update(['updated_at' => now()->subMinutes(10)]));

    $retryable = $make(2);
    $hopeless = $make(QueuedSaleProcessor::MAX_ATTEMPTS);

    app(QueuedSaleProcessor::class)->releaseStale();

    expect($retryable->refresh()->status)->toBe(QueuedSale::RECEIVED)
        ->and($hopeless->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($hopeless->error)->toContain('stopped trying')
        ->and($manager->fresh()->notifications->map(fn ($n) => $n->data['title'] ?? null)->all())->toContain('A till sale needs review');
});

it('does not touch a sale that is only just being processed', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product)], 100);

    $sale = QueuedSale::create([
        'uuid' => $body['sale_id'], 'branch_id' => $branch->id, 'till_id' => $session->till_id,
        'pos_session_id' => $session->id, 'user_id' => $cashier->id,
        'sold_at' => now(), 'received_at' => now(), 'payload' => $body['payload'],
        'expected_total' => 100, 'status' => QueuedSale::RECEIVED,
    ]);

    $this->artisan('pos:process-queued-sales')->assertSuccessful();

    // Young enough that the request which stored it may still be posting it.
    expect($sale->refresh()->status)->toBe(QueuedSale::RECEIVED)->and(Invoice::count())->toBe(0);
});

it('tells the till why when the server fails to take a sale, so it can show it', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product, qty: 1, price: 100)], 100);

    $this->mock(QueuedSaleProcessor::class)
        ->shouldReceive('receive')
        ->andThrow(new RuntimeException('The disk is full.'));

    $this->postJson(spSyncUrl(), $body)
        ->assertStatus(500)
        ->assertJsonPath('stored', false)
        ->assertJsonPath('message', 'The disk is full.');
});
