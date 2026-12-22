<?php

use App\Filament\Pages\Pos;
use App\Filament\Pages\Reports\VoucherCashoutReport;
use App\Filament\Pages\Reports\VoucherSalesReport;
use App\Filament\Resources\TillSessionResource\Pages\ViewTillSession;
use App\Filament\Resources\VoucherResource\Pages\CreateVoucher;
use App\Filament\Resources\VoucherResource\Pages\ListVouchers;
use App\Filament\Support\ReportDateRange;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Lookups\Status;
use App\Models\Lookups\VoucherType;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Models\Vouchers\VoucherEncashment;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Services\VoucherService;
use Carbon\Carbon;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Printed voucher runs (bulk create SV6000…SV8000, activate/void a range),
 * optional codes on a single voucher, cashing a (school) voucher out at the
 * till for its value less commission, the vouchers on a till's Z-report, and
 * the two voucher reports.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $this->branch = testBranch();
});

function vbUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...$permissions);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function vbGift(): VoucherType
{
    return VoucherType::findByCode(VoucherType::GIFT);
}

function vbSchool(float $percent = 5): VoucherType
{
    $type = VoucherType::findByCode(VoucherType::SCHOOL);
    $type->update(['encashment_commission_type' => 'percentage', 'encashment_commission_value' => $percent]);

    return $type->refresh();
}

// A printed run of vouchers that carry their value (school vouchers). Gift
// vouchers are printed blank and valued at the till (GiftVoucherTest).
function vbBulk(string $prefix, int $from, int $to, array $attributes = [], ?int $digits = null, string $type = VoucherType::SCHOOL): array
{
    $type = VoucherType::findByCode($type);

    return app(VoucherService::class)->bulkCreate(array_merge([
        'name' => $type->name,
        'voucher_type_id' => $type->id,
        'initial_balance' => 500,
    ], $attributes), $prefix, $from, $to, $digits);
}

function vbInvoice(Branch $branch, PosSession $session, float $total): Invoice
{
    return Invoice::create([
        'invoice_number' => 'INV-'.uniqid(),
        'branch_id' => $branch->id,
        'till_id' => $session->till_id,
        'pos_session_id' => $session->id,
        'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'net_total' => $total,
        'discount' => 0, 'invoice_payable' => $total, 'paid_amount' => $total, 'balance' => 0,
        'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CREATED),
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
        'channel' => 'pos',
    ]);
}

// ── Codes ───────────────────────────────────────────────────────────────

it('makes up a code when none is entered, and keeps the one that is', function (): void {
    $this->actingAs(vbUser($this->branch, 'isms_vouchers.access', 'isms_vouchers.create'));

    Livewire::test(CreateVoucher::class)
        ->fillForm(['voucher_type_id' => vbGift()->id, 'name' => 'Gift', 'initial_balance' => 250, 'code' => 'gov/2026-0042'])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateVoucher::class)
        ->fillForm(['voucher_type_id' => vbGift()->id, 'name' => 'Gift', 'initial_balance' => 250, 'code' => ''])
        ->call('create')
        ->assertHasNoFormErrors();

    $codes = Voucher::orderBy('id')->pluck('code')->all();
    expect($codes)->toHaveCount(2)
        ->and($codes[0])->toBe('GOV/2026-0042')
        ->and($codes[1])->not->toBeEmpty()->not->toBe('GOV/2026-0042');

    // The same code twice is refused, whatever its case.
    Livewire::test(CreateVoucher::class)
        ->fillForm(['voucher_type_id' => vbGift()->id, 'name' => 'Gift', 'initial_balance' => 250, 'code' => 'Gov/2026-0042'])
        ->call('create')
        ->assertHasFormErrors(['code']);
});

// ── Bulk create & range updates ─────────────────────────────────────────

it('creates a printed run of vouchers in one go, each usable at checkout', function (): void {
    $this->actingAs(vbUser($this->branch, 'isms_vouchers.access', 'isms_vouchers.create'));

    $result = vbBulk('sv', 6000, 6049);

    expect($result)->toMatchArray(['count' => 50, 'first' => 'SV6000', 'last' => 'SV6049', 'batch' => 'SV6000-SV6049'])
        ->and(Voucher::count())->toBe(50)
        ->and(Voucher::where('batch_reference', 'SV6000-SV6049')->count())->toBe(50)
        ->and(AuditLogModel::where('action', 'voucher.bulk_created')->count())->toBe(1);

    $voucher = app(VoucherService::class)->validate('SV6025', null, $this->branch->id, 1000);
    expect((float) $voucher->remaining_balance)->toBe(500.0)
        ->and($voucher->uuid)->not->toBeEmpty();
});

it('pads the numbers when asked', function (): void {
    expect(VoucherService::rangeCodes('sv', 7, 9, 4))->toBe(['SV0007', 'SV0008', 'SV0009'])
        ->and(VoucherService::rangeCodes('', 98, 100))->toBe(['98', '99', '100']);
});

it('creates nothing when any code of the run is already used', function (): void {
    $this->actingAs(vbUser($this->branch, 'isms_vouchers.access', 'isms_vouchers.create'));
    vbBulk('SV', 6005, 6005);

    expect(fn () => vbBulk('SV', 6000, 6010))->toThrow(RuntimeException::class, 'SV6005');
    expect(Voucher::count())->toBe(1);
});

it('bulk creates from the voucher list', function (): void {
    $this->actingAs(vbUser($this->branch, 'isms_vouchers.access', 'isms_vouchers.create'));

    Livewire::test(ListVouchers::class)
        ->callAction('bulkCreate', [
            'prefix' => 'SV', 'from' => 100, 'to' => 109,
            'voucher_type_id' => vbGift()->id, 'initial_balance' => 1000,
            'is_active' => false,
        ])
        ->assertHasNoActionErrors();

    expect(Voucher::count())->toBe(10)
        ->and(Voucher::where('is_active', true)->count())->toBe(0);
});

it('activates and voids a range of codes, however they were padded', function (): void {
    $this->actingAs(vbUser($this->branch, 'isms_vouchers.access', 'isms_vouchers.toggle_active', 'isms_vouchers.void'));
    vbBulk('SV', 1, 10, ['is_active' => false], 3);
    $service = app(VoucherService::class);

    expect(fn () => $service->validate('SV004', null, $this->branch->id, 1000))->toThrow(RuntimeException::class);

    expect($service->bulkSetActive($service->inRange('SV', 3, 5), true))->toBe(3)
        ->and(Voucher::where('is_active', true)->pluck('code')->sort()->values()->all())->toBe(['SV003', 'SV004', 'SV005'])
        ->and($service->validate('SV004', null, $this->branch->id, 1000)->code)->toBe('SV004');

    // Already active: nothing more to change.
    expect($service->bulkSetActive($service->inRange('SV', 3, 5), true))->toBe(0);

    expect($service->bulkVoid($service->inRange('SV', 1, 4), 'Lost book'))->toBe(4)
        ->and(Voucher::where('status_id', Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_VOID))->count())->toBe(4)
        ->and(AuditLogModel::where('action', 'voucher.bulk_voided')->exists())->toBeTrue();
    expect(fn () => $service->validate('SV004', null, $this->branch->id, 1000))->toThrow(RuntimeException::class);
});

it('updates a range from the voucher list', function (): void {
    $this->actingAs(vbUser($this->branch, 'isms_vouchers.access', 'isms_vouchers.toggle_active'));
    vbBulk('SV', 1, 20, ['is_active' => false]);

    Livewire::test(ListVouchers::class)
        ->callAction('rangeUpdate', ['operation' => 'activate', 'pick_by' => 'range', 'prefix' => 'SV', 'from' => 11, 'to' => 20])
        ->assertHasNoActionErrors();

    expect(Voucher::where('is_active', true)->count())->toBe(10);
});

// ── Cashing out at the till ─────────────────────────────────────────────

it('keeps voucher cash-out code inside its Alpine attribute instead of displaying it on the terminal', function (): void {
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.checkout', 'pos.voucher_encash', 'pos_cash_movements.create'));
    openTestTill($this->branch, 1000);

    $html = Livewire::test(Pos::class)->assertOk()->html();
    $document = new DOMDocument;
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $wrapper = $xpath->query('//*[@aria-label="Cash out a voucher"]/..')->item(0);

    expect($wrapper)->not->toBeNull()
        ->and($wrapper->getAttribute('x-data'))->toContain('Can be cashed out', 'async pay()', 'async printSlip()')
        ->and($wrapper->getAttribute('x-on:pos-voucher-encash-scan.window'))->toBe('onScan($event.detail.code)')
        ->and($xpath->query('./text()[normalize-space()]', $wrapper)->length)->toBe(0);
});

it('cashes a school voucher out for its value less commission, from the drawer', function (): void {
    vbSchool(5);
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.checkout', 'pos.voucher_encash', 'pos_cash_movements.create'));
    $session = openTestTill($this->branch, 1000);

    expect(Livewire::test(Pos::class)->instance()->voucherEncashMode())->toBe('direct');

    // A government voucher the shop has never seen: registered on the spot.
    $lookup = Livewire::test(Pos::class)->instance()->lookupVoucherForEncash('gov-123');
    expect($lookup)->toMatchArray(['ok' => true, 'found' => false, 'code' => 'GOV-123']);

    $result = Livewire::test(Pos::class)->instance()->encashVoucher([
        'code' => 'gov-123', 'voucher_type_id' => vbSchool(5)->id, 'face_value' => 500, 'holder_name' => 'Parent',
    ]);

    expect($result['errors'] ?? [])->toBe([]);
    expect($result['ok'])->toBeTrue()
        ->and($result['encashment'])->toMatchArray(['code' => 'GOV-123', 'face_value' => 500.0, 'commission' => 25.0, 'payout' => 475.0]);

    $voucher = Voucher::where('code', 'GOV-123')->firstOrFail();
    expect((float) $voucher->remaining_balance)->toBe(0.0)
        ->and($voucher->status->code)->toBe(Status::VOUCHER_EXHAUSTED);

    $movement = CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_VOUCHER)->firstOrFail();
    expect($movement->type)->toBe(CashMovement::OUT)
        ->and((float) $movement->amount)->toBe(475.0)
        ->and(app(CashMovementService::class)->expectedBalance($session->refresh()))->toBe(525.0);

    $encashment = VoucherEncashment::firstOrFail();
    expect($encashment->cash_movement_id)->toBe($movement->id)
        ->and($encashment->holder_name)->toBe('Parent');

    // The Z-report shows it.
    $rec = app(PosSessionService::class)->reconciliation($session);
    expect((float) $rec['voucher_payouts'])->toBe(475.0)
        ->and($rec['voucher_encashments'][0])->toMatchArray(['code' => 'GOV-123', 'face_value' => 500.0, 'commission' => 25.0, 'payout' => 475.0])
        ->and($rec['voucher_commission'])->toBe(25.0);

    // Once only.
    $again = Livewire::test(Pos::class)->instance()->encashVoucher(['code' => 'GOV-123']);
    expect($again['ok'])->toBeFalse();
    expect(VoucherEncashment::count())->toBe(1);

    // The slip prints.
    $slip = Livewire::test(Pos::class)->instance()->voucherEncashmentSlip($encashment->id);
    expect($slip['ok'])->toBeTrue()
        ->and($slip['html'])->toContain('GOV-123')->toContain('475.00');
});

it('quotes a registered school voucher and refuses one the drawer cannot pay', function (): void {
    $school = vbSchool(10);
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.voucher_encash', 'isms_vouchers.create'));
    openTestTill($this->branch, 100);
    app(VoucherService::class)->bulkCreate(['name' => 'School', 'voucher_type_id' => $school->id, 'initial_balance' => 400, 'usage_limit' => 1], 'SCH', 1, 1);

    $lookup = Livewire::test(Pos::class)->instance()->lookupVoucherForEncash('sch1');
    expect($lookup)->toMatchArray(['ok' => true, 'found' => true, 'face_value' => 400.0, 'commission' => 40.0, 'payout' => 360.0]);

    $result = Livewire::test(Pos::class)->instance()->encashVoucher(['code' => 'SCH1']);
    expect($result['ok'])->toBeFalse()
        ->and(VoucherEncashment::count())->toBe(0)
        ->and(CashMovement::where('source', CashMovement::SOURCE_VOUCHER)->count())->toBe(0);
});

it('does not cash out a voucher type that is not set up for it', function (): void {
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.voucher_encash', 'isms_vouchers.create'));
    openTestTill($this->branch, 1000);
    vbBulk('GV', 1, 1, type: VoucherType::REFUND);

    $lookup = Livewire::test(Pos::class)->instance()->lookupVoucherForEncash('GV1');
    expect($lookup['ok'])->toBeFalse();
});

it('asks for an Administrator password before cashing out where the business uses them', function (): void {
    setTenantSettings(['pos_approval_passwords_enabled' => true]);
    vbSchool();
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.voucher_encash'));
    openTestTill($this->branch, 1000);

    expect(Livewire::test(Pos::class)->instance()->voucherEncashMode())->toBe('password');

    $result = Livewire::test(Pos::class)->instance()->encashVoucher(['code' => 'GOV-9', 'voucher_type_id' => vbSchool()->id, 'face_value' => 100]);
    expect($result['ok'])->toBeFalse()
        ->and($result['approval_required'])->toBeTrue()
        ->and(Voucher::count())->toBe(0);
});

it('is not offered without its permission', function (): void {
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.checkout'));

    expect(Livewire::test(Pos::class)->instance()->voucherEncashMode())->toBeNull();
});

// ── Z-report & reports ──────────────────────────────────────────────────

it('lists every voucher applied on a shift in its reconciliation', function (): void {
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.checkout', 'isms_vouchers.create'));
    $session = openTestTill($this->branch, 0);
    vbBulk('SV', 1, 2);
    $service = app(VoucherService::class);

    $invoice = vbInvoice($this->branch, $session, 800);
    $service->apply($service->validate('SV1', null, $this->branch->id, 800), $invoice, 300);
    $service->apply($service->validate('SV2', null, $this->branch->id, 800), $invoice, 200);

    $rec = app(PosSessionService::class)->reconciliation($session);

    expect(array_column($rec['vouchers_applied'], 'code'))->toBe(['SV1', 'SV2'])
        ->and($rec['vouchers_applied'][0])->toMatchArray(['amount' => 300.0, 'balance_after' => 200.0, 'invoice' => $invoice->invoice_number])
        ->and($rec['vouchers_applied_total'])->toBe(500.0);

    $invoice->update(['is_ta_invoice' => true]);
    $normal = app(PosSessionService::class)->reconciliation($session, normalInvoicesOnly: true);
    expect($normal['vouchers_applied'])->toBe([])
        ->and($normal['vouchers_applied_total'])->toBe(0.0)
        ->and(app(PosSessionService::class)->reconciliation($session)['vouchers_applied'])->toHaveCount(2);
});

it('prints a shift\'s vouchers on its closing report, its A4 report and its session page', function (): void {
    vbSchool(5);
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.checkout', 'pos.voucher_encash', 'isms_vouchers.create', 'pos_cash_movements.access'));
    $session = openTestTill($this->branch, 1000);
    vbBulk('SV', 1, 1);
    $service = app(VoucherService::class);
    $service->apply($service->validate('SV1', null, $this->branch->id, 800), vbInvoice($this->branch, $session, 800), 300);
    expect(Livewire::test(Pos::class)->instance()->encashVoucher(['code' => 'GOV-77', 'voucher_type_id' => vbSchool(5)->id, 'face_value' => 200])['ok'])->toBeTrue();

    $closed = app(PosSessionService::class)->close($session->fresh(), 810);

    $this->get(tenantUrl("/till-sessions/{$closed->id}/print/thermal80"))
        ->assertOk()
        ->assertSee('Voucher Cash-outs')
        ->assertSee('VOUCHERS APPLIED')
        ->assertSee('SV1')
        ->assertSee('VOUCHERS CASHED OUT')
        ->assertSee('GOV-77');

    $this->get(tenantUrl("/till-sessions/{$closed->id}/print/a4"))
        ->assertOk()
        ->assertSee('Vouchers applied on this shift')
        ->assertSee('SV1')
        ->assertSee('Vouchers cashed out')
        ->assertSee('GOV-77');

    Livewire::test(ViewTillSession::class, ['record' => $closed->getRouteKey()])
        ->assertOk()
        ->assertSee('SV1')
        ->assertSee('GOV-77');
});

it('shows the vouchers applied in the voucher sales report, down to the time of day', function (): void {
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.checkout', 'isms_vouchers.create', 'reports_vouchers.access', 'reports_vouchers.export'));
    $session = openTestTill($this->branch, 0);
    vbBulk('SV', 1, 2);
    $service = app(VoucherService::class);

    $morning = $service->apply($service->validate('SV1', null, $this->branch->id, 500), vbInvoice($this->branch, $session, 500), 100);
    $morning->update(['redeemed_at' => today()->setTime(9, 15)]);
    $evening = $service->apply($service->validate('SV2', null, $this->branch->id, 500), vbInvoice($this->branch, $session, 500), 150);
    $evening->update(['redeemed_at' => today()->setTime(18, 40)]);

    Livewire::test(VoucherSalesReport::class)
        ->filterTable('date', ['range' => 'today'])
        ->assertOk()
        ->assertCanSeeTableRecords([$morning, $evening])
        ->filterTable('date', ['range' => 'today', 'from_time' => '08:00', 'to_time' => '12:00'])
        ->assertCanSeeTableRecords([$morning])
        ->assertCanNotSeeTableRecords([$evening]);

    $page = Livewire::test(VoucherSalesReport::class)->filterTable('date', ['range' => 'today'])->instance();
    expect($page->summary())->toMatchArray(['Vouchers applied' => '2', 'Distinct vouchers' => '2', 'Reversed' => '0']);
});

it('totals the vouchers cashed out in the cash-out report', function (): void {
    vbSchool(5);
    $this->actingAs(vbUser($this->branch, 'pos.access', 'pos.voucher_encash', 'reports_vouchers.access'));
    openTestTill($this->branch, 1000);

    foreach ([['GOV-1', 200], ['GOV-2', 300]] as [$code, $value]) {
        expect(Livewire::test(Pos::class)->instance()->encashVoucher(['code' => $code, 'voucher_type_id' => vbSchool(5)->id, 'face_value' => $value])['ok'])->toBeTrue();
    }

    $page = Livewire::test(VoucherCashoutReport::class)
        ->filterTable('date', ['range' => 'today'])
        ->assertOk()
        ->assertCanSeeTableRecords(VoucherEncashment::all())
        ->instance();

    $currency = app(CurrentContext::class)->currencySymbol();
    expect($page->summary())->toBe([
        'Vouchers cashed out' => '2',
        'Voucher value (to claim)' => $currency.' 500.00',
        'Commission kept' => $currency.' 25.00',
        'Cash paid out' => $currency.' 475.00',
    ]);
});

it('keeps the voucher reports to those allowed to see them', function (): void {
    $this->actingAs(vbUser($this->branch, 'pos.access'));

    expect(VoucherSalesReport::canAccess())->toBeFalse()
        ->and(VoucherCashoutReport::canAccess())->toBeFalse();
});

it('narrows a report date range to a time of day', function (): void {
    Carbon::setTestNow('2026-12-07 15:00:00');

    [$from, $to] = ReportDateRange::bounds(['range' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-03', 'from_time' => '09:30', 'to_time' => '17:00']);
    expect($from->toDateTimeString())->toBe('2026-12-01 09:30:00')
        ->and($to->toDateTimeString())->toBe('2026-12-03 17:00:59');

    [$from, $to] = ReportDateRange::bounds(['range' => 'today', 'from_time' => '08:00']);
    expect($from->toDateTimeString())->toBe('2026-12-07 08:00:00')
        ->and($to->toDateTimeString())->toBe('2026-12-07 23:59:59');

    // Without times nothing changes.
    [$from, $to] = ReportDateRange::bounds(['range' => 'yesterday']);
    expect($from->toDateTimeString())->toBe('2026-12-06 00:00:00')
        ->and($to->toDateTimeString())->toBe('2026-12-06 23:59:59');

    expect(ReportDateRange::describe(['range' => 'today', 'from_time' => '08:00', 'to_time' => '12:30']))->toBe('Today, 08:00 – 12:30')
        ->and(ReportDateRange::describe(['range' => 'this_week']))->toBe('This Week');

    Carbon::setTestNow();
});
