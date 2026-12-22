<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\VoucherResource\Pages\ListVouchers;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Lookups\VoucherType;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Services\BatchService;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\Returns\ReturnableSale;
use App\Services\VoucherService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Gift vouchers: printed in bulk with no value ("Not issued"), sold at the
 * till for the amount the customer pays (that sale is the voucher's invoice),
 * then spent once — "Redeemed" — and never accepted again.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $this->branch = testBranch();
});

function gvUser(Branch $branch, string ...$extra): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout', 'pos.voucher', ...$extra);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** A printed run of blank gift vouchers, GV1…GV{n}. */
function gvPrint(int $count = 3): void
{
    $type = VoucherType::findByCode(VoucherType::GIFT);

    app(VoucherService::class)->bulkCreate(['name' => $type->name, 'voucher_type_id' => $type->id], 'GV', 1, $count);
}

function gvCode(string $code): Voucher
{
    return Voucher::with('status')->where('code', $code)->firstOrFail();
}

/** @return array<string, mixed> the till's answer to a sale */
function gvCheckout(array $items, array $payments, array $extra = []): array
{
    return Livewire::test(Pos::class)->instance()->completeCheckout(array_merge([
        'items' => $items,
        'payments' => $payments,
        'customer_id' => null,
        'employee_ids' => [testEmployeeId()],
    ], $extra));
}

/** @return array<string, mixed> a gift voucher line, as the till sends it */
function gvLine(string $code, float $amount): array
{
    return ['product_id' => null, 'bundle_id' => null, 'is_unlisted' => true, 'gift_voucher_code' => $code,
        'name' => 'Gift Voucher '.$code, 'quantity' => 1, 'price' => $amount, 'vat_rate' => 0,
        'batch_id' => null, 'serial_ids' => [], 'discount_type' => null, 'discount_value' => 0];
}

/** @return array<string, mixed> one unit of a stocked product at $price */
function gvGoods(Branch $branch, float $price): array
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'GVT'], ['name' => 'GVT', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gift test item '.uniqid(), 'sku' => 'GVT-'.strtoupper(uniqid()),
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true,
    ]);
    app(StockMovementService::class)->record(branchId: $branch->id, productId: $product->id, movementTypeCode: MovementType::PURCHASE, quantityChange: 20, unitCost: 40);
    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id, 'internal_batch_number' => 'GVT-'.uniqid(),
        'received_quantity' => 20, 'available_quantity' => 20, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
        'sale_price' => $price, 'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    $lot = app(BatchService::class)->sellableFor($product->id, $branch->id)->first();

    return ['product_id' => $product->id, 'bundle_id' => null, 'name' => $product->name, 'quantity' => 1, 'price' => $price,
        'vat_rate' => 0, 'batch_id' => $lot->id, 'serial_ids' => [], 'discount_type' => null, 'discount_value' => 0];
}

it('prints a run of gift vouchers with no value, not usable until issued', function (): void {
    gvPrint(3);

    $voucher = gvCode('GV2');
    expect(Voucher::count())->toBe(3)
        ->and($voucher->status->code)->toBe(Status::VOUCHER_NOT_ISSUED)
        ->and($voucher->initial_balance)->toBeNull()
        ->and($voucher->remaining_balance)->toBeNull()
        ->and(fn () => app(VoucherService::class)->validate('GV2', null, $this->branch->id, 1000))
        ->toThrow(RuntimeException::class, 'has not been issued yet');
});

it('bulk creates gift vouchers from the voucher list without a value', function (): void {
    $this->actingAs(gvUser($this->branch, 'isms_vouchers.access', 'isms_vouchers.create'));

    Livewire::test(ListVouchers::class)
        ->callAction('bulkCreate', [
            'prefix' => 'GV', 'from' => 1, 'to' => 5,
            'voucher_type_id' => VoucherType::idOf(VoucherType::GIFT),
        ])
        ->assertHasNoActionErrors();

    expect(Voucher::count())->toBe(5)
        ->and(Voucher::where('status_id', Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_NOT_ISSUED))->count())->toBe(5);
});

it('sells a gift voucher at the till for the amount paid, on an invoice of its own', function (): void {
    $this->actingAs(gvUser($this->branch));
    $session = openTestTill($this->branch, 0);
    gvPrint();

    expect(Livewire::test(Pos::class)->instance()->checkGiftVoucher('gv1'))->toMatchArray(['ok' => true, 'code' => 'GV1']);

    $sale = gvCheckout([gvLine('GV1', 5000)], [['method' => 'cash', 'amount' => 5000]]);
    expect($sale['ok'])->toBeTrue();

    $invoice = Invoice::findOrFail($sale['invoice_id']);
    $voucher = gvCode('GV1');
    $line = InvoiceItem::where('invoice_id', $invoice->id)->sole();

    expect((float) $invoice->net_total)->toBe(5000.0)
        ->and((float) $invoice->balance)->toBe(0.0)
        ->and($line->product_name)->toBe('Gift Voucher GV1')
        ->and($line->voucher_id)->toBe($voucher->id)
        ->and($line->is_unlisted)->toBeFalse()
        ->and($voucher->status->code)->toBe(Status::VOUCHER_ACTIVE)
        ->and((float) $voucher->remaining_balance)->toBe(5000.0)
        ->and($voucher->usage_limit)->toBe(1)
        ->and($voucher->issued_by_invoice_id)->toBe($invoice->id)
        ->and(app(CashMovementService::class)->expectedBalance($session->fresh()))->toBe(5000.0);

    // Sold once only.
    expect(Livewire::test(Pos::class)->instance()->checkGiftVoucher('GV1')['errors'][0])->toContain('already been issued');
    $again = gvCheckout([gvLine('GV1', 5000)], [['method' => 'cash', 'amount' => 5000]]);
    expect($again['ok'])->toBeFalse()
        ->and($again['errors'][0])->toContain('already been issued');
});

it('sells a gift voucher on its own, at its full value', function (): void {
    $this->actingAs(gvUser($this->branch, 'pos.cart_discount'));
    openTestTill($this->branch, 0);
    gvPrint();

    $mixed = gvCheckout([gvLine('GV1', 1000), gvGoods($this->branch, 100)], [['method' => 'cash', 'amount' => 1100]]);
    expect($mixed['ok'])->toBeFalse()->and($mixed['errors'][0])->toContain('bill of its own');

    $discounted = gvCheckout([gvLine('GV1', 1000)], [['method' => 'cash', 'amount' => 900]], ['discount' => 100]);
    expect($discounted['ok'])->toBeFalse()->and($discounted['errors'][0])->toContain('full value');

    expect(gvCheckout([gvLine('GV9', 1000)], [['method' => 'cash', 'amount' => 1000]])['errors'][0])->toContain('not found')
        ->and(gvCode('GV1')->status->code)->toBe(Status::VOUCHER_NOT_ISSUED)
        ->and(Invoice::count())->toBe(0);
});

it('spends an issued gift voucher once, then refuses it for good', function (): void {
    $this->actingAs(gvUser($this->branch));
    openTestTill($this->branch, 0);
    gvPrint();
    gvCheckout([gvLine('GV1', 500)], [['method' => 'cash', 'amount' => 500]]);

    $preview = Livewire::test(Pos::class)->instance()->previewVoucher('GV1', null, $this->branch->id, 300);
    expect($preview['ok'])->toBeTrue()
        ->and($preview['discount'])->toBe(300.0)
        ->and($preview['rule']['single_use'])->toBeTrue();

    $sale = gvCheckout([gvGoods($this->branch, 300)], [], ['voucher_codes' => ['GV1']]);
    expect($sale['ok'])->toBeTrue();

    $voucher = gvCode('GV1');
    expect($voucher->status->code)->toBe(Status::VOUCHER_REDEEMED)
        ->and($voucher->used_count)->toBe(1)
        ->and((float) Invoice::findOrFail($sale['invoice_id'])->net_total)->toBe(0.0);

    // The Rs. 200 the bill did not use is not kept for another one.
    $next = gvCheckout([gvGoods($this->branch, 100)], [], ['voucher_codes' => ['GV1']]);
    expect($next['ok'])->toBeFalse()
        ->and($next['errors'][0])->toContain('already been redeemed');
});

it('puts a gift voucher back to Not issued when the bill that sold it is voided, unless it has been spent', function (): void {
    $this->actingAs(gvUser($this->branch));
    openTestTill($this->branch, 0);
    gvPrint();

    $first = Invoice::findOrFail(gvCheckout([gvLine('GV1', 500)], [['method' => 'cash', 'amount' => 500]])['invoice_id']);
    app(InvoiceService::class)->delete($first);

    $voucher = gvCode('GV1');
    expect($voucher->status->code)->toBe(Status::VOUCHER_NOT_ISSUED)
        ->and($voucher->remaining_balance)->toBeNull()
        ->and($voucher->issued_by_invoice_id)->toBeNull();

    // Sold again, then spent: the sale that issued it stands.
    $second = Invoice::findOrFail(gvCheckout([gvLine('GV1', 500)], [['method' => 'cash', 'amount' => 500]])['invoice_id']);
    gvCheckout([gvGoods($this->branch, 200)], [], ['voucher_codes' => ['GV1']]);

    expect(fn () => app(InvoiceService::class)->delete($second->fresh()))->toThrow(RuntimeException::class, 'already been spent')
        ->and($second->fresh()->trashed())->toBeFalse();
});

it('does not take a gift voucher back as a return', function (): void {
    $this->actingAs(gvUser($this->branch));
    openTestTill($this->branch, 0);
    gvPrint();

    $invoice = Invoice::findOrFail(gvCheckout([gvLine('GV1', 500)], [['method' => 'cash', 'amount' => 500]])['invoice_id']);

    expect(ReturnableSale::payload($invoice)['lines'])->toBe([]);
});

it('does not hold a bill that sells a gift voucher', function (): void {
    $this->actingAs(gvUser($this->branch));
    openTestTill($this->branch, 0);
    gvPrint();

    $held = Livewire::test(Pos::class)->instance()->holdSale(['items' => [gvLine('GV1', 500)], 'customer_id' => null]);

    expect($held['ok'])->toBeFalse()
        ->and($held['errors'][0])->toContain('cannot be held')
        ->and(gvCode('GV1')->status->code)->toBe(Status::VOUCHER_NOT_ISSUED);
});

it('takes back the sale of a gift voucher with the same card on the bill, issued again when re-paid', function (): void {
    $this->actingAs(gvUser($this->branch));
    openTestTill($this->branch, 0);
    gvPrint();

    $original = Invoice::findOrFail(gvCheckout([gvLine('GV1', 500)], [['method' => 'cash', 'amount' => 500]])['invoice_id']);

    $amended = Livewire::test(Pos::class)->instance()->amendSale($original->id);
    expect($amended['ok'])->toBeTrue()
        ->and($amended['payload']['items'][0])->toMatchArray(['gift_voucher_code' => 'GV1', 'is_unlisted' => true, 'unit_price' => 500.0])
        ->and($amended['payload']['items'][0]['gift_voucher_terms'])->toMatchArray(['balance_based' => true, 'value' => 500.0])
        ->and(gvCode('GV1')->status->code)->toBe(Status::VOUCHER_NOT_ISSUED);

    $again = gvCheckout([gvLine('GV1', 600)], [['method' => 'cash', 'amount' => 600]]);
    expect($again['ok'])->toBeTrue();

    $voucher = gvCode('GV1');
    expect($voucher->status->code)->toBe(Status::VOUCHER_ACTIVE)
        ->and((float) $voucher->remaining_balance)->toBe(600.0)
        ->and($voucher->issued_by_invoice_id)->toBe($again['invoice_id']);
});

it('keeps what a gift run was given as defaults, offered at the till to confirm', function (): void {
    $this->actingAs(gvUser($this->branch));
    openTestTill($this->branch, 0);
    $type = VoucherType::findByCode(VoucherType::GIFT);
    $until = now()->addMonths(6)->toDateString();
    app(VoucherService::class)->bulkCreate(['name' => $type->name, 'voucher_type_id' => $type->id, 'initial_balance' => 2500,
        'minimum_purchase' => 1000, 'valid_until' => now()->addMonths(6)->endOfDay()], 'GV', 1, 2);

    $voucher = gvCode('GV1');
    expect($voucher->status->code)->toBe(Status::VOUCHER_NOT_ISSUED)
        ->and((float) $voucher->initial_balance)->toBe(2500.0)
        ->and($voucher->remaining_balance)->toBeNull()
        ->and(fn () => app(VoucherService::class)->validate('GV1', null, $this->branch->id, 5000))->toThrow(RuntimeException::class, 'has not been issued yet');

    $check = Livewire::test(Pos::class)->instance()->checkGiftVoucher('GV1');
    expect($check['terms'])->toMatchArray(['balance_based' => true, 'value' => 2500.0, 'minimum_purchase' => 1000.0, 'valid_until' => $until]);

    // Confirmed as they are.
    expect(gvCheckout([gvLine('GV1', 2500)], [['method' => 'cash', 'amount' => 2500]])['ok'])->toBeTrue();
    $voucher = gvCode('GV1');
    expect((float) $voucher->remaining_balance)->toBe(2500.0)
        ->and((float) $voucher->minimum_purchase)->toBe(1000.0)
        ->and($voucher->valid_until->toDateString())->toBe($until);

    // Changed before it went on the bill.
    $later = now()->addYear()->toDateString();
    $line = gvLine('GV2', 4000) + ['gift_voucher_terms' => ['value' => 4000, 'minimum_purchase' => null, 'valid_until' => $later]];
    expect(gvCheckout([$line], [['method' => 'cash', 'amount' => 4000]])['ok'])->toBeTrue();
    $voucher = gvCode('GV2');
    expect((float) $voucher->remaining_balance)->toBe(4000.0)
        ->and((float) $voucher->minimum_purchase)->toBe(0.0)
        ->and($voucher->valid_until->toDateString())->toBe($later);
});

it('refuses gift voucher details that cannot stand', function (): void {
    $this->actingAs(gvUser($this->branch));
    openTestTill($this->branch, 0);
    gvPrint();

    $expired = gvLine('GV1', 500) + ['gift_voucher_terms' => ['valid_until' => now()->subDay()->toDateString()]];
    $sale = gvCheckout([$expired], [['method' => 'cash', 'amount' => 500]]);

    expect($sale['ok'])->toBeFalse()
        ->and($sale['errors'][0])->toContain('expire before today')
        ->and(gvCode('GV1')->status->code)->toBe(Status::VOUCHER_NOT_ISSUED);
});

it('sells a discount-type gift voucher for a price, on the discount confirmed at the till', function (): void {
    $this->actingAs(gvUser($this->branch));
    openTestTill($this->branch, 0);
    VoucherType::findByCode(VoucherType::GIFT)->update(['is_balance_based' => false, 'discount_type_id' => DiscountType::idOf(DiscountType::PERCENTAGE), 'default_value' => 10]);
    gvPrint(1);

    expect(Livewire::test(Pos::class)->instance()->checkGiftVoucher('GV1')['terms'])
        ->toMatchArray(['balance_based' => false, 'value' => 10.0, 'discount_type' => DiscountType::PERCENTAGE]);

    $line = gvLine('GV1', 300) + ['gift_voucher_terms' => ['value' => 20, 'discount_type' => DiscountType::PERCENTAGE, 'maximum_discount' => 50]];
    expect(gvCheckout([$line], [['method' => 'cash', 'amount' => 300]])['ok'])->toBeTrue();

    $voucher = gvCode('GV1');
    expect((float) $voucher->discount_value)->toBe(20.0)
        ->and($voucher->initial_balance)->toBeNull()
        ->and((float) $voucher->maximum_discount)->toBe(50.0);

    // 20% of 400 is 80, held to 50; then it is used up.
    $spend = gvCheckout([gvGoods($this->branch, 400)], [['method' => 'cash', 'amount' => 350]], ['voucher_codes' => ['GV1']]);
    expect($spend['ok'])->toBeTrue()
        ->and((float) Invoice::findOrFail($spend['invoice_id'])->net_total)->toBe(350.0)
        ->and(gvCode('GV1')->status->code)->toBe(Status::VOUCHER_REDEEMED);
});
