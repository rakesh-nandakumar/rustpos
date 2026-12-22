<?php

use App\Filament\Pages\Pos;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Filament\Resources\QuotationResource\Pages\EditQuotation;
use App\Filament\Resources\QuotationResource\Pages\ListQuotations;
use App\Filament\Resources\QuotationResource\Pages\ViewQuotation;
use App\Models\AuditLog;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Promotions\CartDiscount;
use App\Models\Sales\HeldSale;
use App\Models\Sales\Invoice;
use App\Models\Sales\Quotation;
use App\Models\Sales\Transaction;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\QuotationService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\Menu\SystemRoleDefinition;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    $this->tillSession = openTestTill($this->branch);
    $this->customer = Customer::create(['business_name' => 'Bulk Buyer', 'phone' => '0771234567', 'is_active' => true, 'allow_credit' => true, 'credit_limit' => 100000]);
});

function quotationProduct(float $price = 100, ?float $cost = 40, float $stock = 100, bool $batchTracked = true): Product
{
    $category = MainCategory::firstOrCreate(['sort_code' => 'QT'], ['name' => 'Quotation products', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Bulk product '.uniqid(), 'sku' => 'QT-'.uniqid(), 'barcode' => (string) random_int(100000000, 999999999), 'is_active' => true,
        'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => $batchTracked,
    ]);
    StockBatch::create([
        'branch_id' => test()->branch->id, 'product_id' => $product->id, 'internal_batch_number' => 'QLOT-'.uniqid(),
        'sale_price' => $price, 'batch_cost' => $cost, 'available_quantity' => $stock, 'received_quantity' => $stock,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    if ($stock > 0) {
        app(StockMovementService::class)->record(test()->branch->id, $product->id, MovementType::PURCHASE, $stock, $cost);
    }

    return $product;
}

function quotationData(Product $product, float $price = 80, float $quantity = 10, array $overrides = []): array
{
    return array_replace([
        'branch_id' => test()->branch->id, 'customer_id' => test()->customer->id,
        'expires_at' => null, 'note' => 'Bulk purchase terms',
        'items' => [['product_id' => $product->id, 'unit_price' => $price, 'quantity' => $quantity]],
    ], $overrides);
}

function confirmedQuotation(Product $product, float $price = 80, float $quantity = 10, array $overrides = []): Quotation
{
    $quote = app(QuotationService::class)->save(quotationData($product, $price, $quantity, $overrides));

    return app(QuotationService::class)->confirm($quote->id, true, $quote->revision);
}

function sendQuotation(Quotation $quote, bool $costApproved = false): Quotation
{
    return app(QuotationService::class)->sendToPos($quote->id, $quote->fresh()->revision, $costApproved);
}

/** Resumes the quotation's held sale at the POS, as the terminal does. */
function resumeQuotation(Quotation $quote): array
{
    $result = Livewire::test(Pos::class)->instance()->resumeSale($quote->fresh()->held_sale_id);
    expect($result['ok'])->toBeTrue();

    return $result['payload'];
}

/** The resumed cart as the terminal posts it (cartPayload()), optionally changed line by line. */
function quotationCart(array $payload, ?callable $change = null): array
{
    return collect($payload['items'])->map(function (array $item) use ($change): array {
        $line = [
            'product_id' => $item['product_id'], 'bundle_id' => null, 'is_unlisted' => (bool) $item['is_unlisted'],
            'unit_id' => $item['unit_id'], 'name' => $item['product_name'], 'quantity' => $item['quantity'],
            'price' => $item['unit_price'], 'vat_rate' => $item['vat_rate'], 'batch_id' => $item['stock_batch_id'],
            'serial_ids' => [], 'discount_type' => null, 'discount_value' => 0,
            ...(! empty($item['quotation_item_id']) ? ['quotation_item_id' => $item['quotation_item_id']] : []),
        ];

        return $change ? $change($line) : $line;
    })->all();
}

function checkoutQuotation(array $payload, array $items, float $cash): array
{
    return Livewire::test(Pos::class)->instance()->completeCheckout([
        'items' => $items,
        'payments' => $cash > 0 ? [['method' => 'cash', 'amount' => $cash]] : [],
        'customer_id' => $payload['header']['customer_id'],
        'quotation_id' => $payload['header']['quotation']['id'] ?? null,
    ]);
}

/** Send, resume and sell the quotation at the POS exactly as quoted. */
function sellQuotation(Quotation $quote, ?float $cash = null, bool $costApproved = false): Invoice
{
    sendQuotation($quote, $costApproved);
    $payload = resumeQuotation($quote);
    $result = checkoutQuotation($payload, quotationCart($payload), $cash ?? (float) $quote->net_total);
    expect($result['ok'])->toBeTrue(implode(' ', $result['errors'] ?? []));

    return Invoice::with('items')->findOrFail($result['invoice_id'] ?? $result['receipt']['invoice_id']);
}

it('saves multiple negotiated products without moving stock or money and does not trust reference prices or status', function (): void {
    $first = quotationProduct();
    $second = quotationProduct(50);
    $data = quotationData($first, overrides: ['status' => 'confirmed', 'net_total' => 1]);
    $data['items'][0]['reference_price'] = 999;
    $data['items'][] = ['product_id' => $second->id, 'unit_price' => 45, 'quantity' => 20];
    $quote = app(QuotationService::class)->save($data);
    expect($quote->status)->toBe('draft')->and($quote->quotation_number)->toStartWith('QT-')
        ->and((float) $quote->net_total)->toBe(1700.0)
        ->and((float) $quote->items->first()->reference_price)->toBe(100.0)
        ->and($quote->items->first()->discountPercentage())->toBe(20.0)
        ->and(Invoice::count())->toBe(0)->and(Transaction::count())->toBe(0)
        ->and((float) BranchStock::where('product_id', $first->id)->value('quantity'))->toBe(100.0);
});

it('saves a quotation without a customer and with unlisted items', function (): void {
    setTenantSettings(['pos_unlisted_items_enabled' => true]);
    $product = quotationProduct();
    $unit = UnitOfMeasure::first();
    $quote = app(QuotationService::class)->save(quotationData($product, overrides: [
        'customer_id' => null,
        'items' => [
            ['product_id' => $product->id, 'unit_price' => 80, 'quantity' => 10],
            ['is_unlisted' => true, 'product_name' => 'Custom signboard', 'unit_id' => $unit->id, 'unit_price' => 2500, 'quantity' => 1],
        ],
    ]));
    $unlisted = $quote->items->firstWhere('is_unlisted', true);
    expect($quote->customer_id)->toBeNull()->and((float) $quote->net_total)->toBe(3300.0)
        ->and($unlisted->product_id)->toBeNull()->and($unlisted->product_name)->toBe('Custom signboard')
        ->and($unlisted->unit_id)->toBe($unit->id)->and((float) $unlisted->vat_amount)->toBe(0.0);

    Livewire::test(ViewQuotation::class, ['record' => $quote->id])->assertSuccessful()
        ->assertSee('Walk-in customer')->assertSee('Custom signboard (unlisted)');

    setTenantSettings(['pos_unlisted_items_enabled' => false]);
    expect(fn () => app(QuotationService::class)->save(quotationData($product, overrides: [
        'items' => [['is_unlisted' => true, 'product_name' => 'Anything', 'unit_price' => 1, 'quantity' => 1]],
    ])))->toThrow(ValidationException::class, 'Unlisted items are disabled');
    expect(fn () => app(QuotationService::class)->save(quotationData($product, overrides: [
        'items' => [['product_id' => $product->id, 'unit_price' => 1, 'quantity' => 1], ['product_id' => $product->id, 'unit_price' => 2, 'quantity' => 1]],
    ])))->toThrow(ValidationException::class, 'only be on the quotation once');
});

it('quotes sold out products at the latest branch price and creates through the quick search editor', function (): void {
    $product = quotationProduct(80, stock: 0);
    $older = StockBatch::where('product_id', $product->id)->first();
    $older->forceFill(['created_at' => now()->subDay()])->saveQuietly();
    StockBatch::create([
        'branch_id' => $this->branch->id, 'product_id' => $product->id, 'internal_batch_number' => 'LATEST',
        'sale_price' => 125, 'available_quantity' => 0, 'received_quantity' => 5,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    $older->update(['available_quantity' => 0]); // consuming an older lot must not make it the latest price.
    expect(app(QuotationService::class)->latestPrice($product->id, $this->branch->id))->toBe(125.0);

    $page = Livewire::test(CreateQuotation::class)->assertSuccessful()
        ->assertDontSee('Main category')->assertSee('Scan, or search by product name, SKU or barcode');
    $details = collect($page->instance()->quotationProducts([$product->id], $this->branch->id))->sole();
    expect($details)->toMatchArray(['id' => $product->id, 'price' => 125.0, 'stock' => 0.0, 'is_active' => true])
        ->and(collect($page->instance()->quotationCatalogue())->pluck('id'))->toContain($product->id)
        ->and($page->instance()->quotationScan($product->barcode))->toMatchArray(['ok' => true, 'product_id' => $product->id, 'quantity' => 1.0])
        ->and($page->instance()->quotationScan($product->sku))->toMatchArray(['ok' => true, 'product_id' => $product->id])
        ->and($page->instance()->quotationScan('NO-SUCH-CODE')['ok'])->toBeFalse();

    $page->fillForm(['branch_id' => $this->branch->id, 'items' => [['product_id' => $product->id, 'quantity' => 50, 'unit_price' => 110]]])
        ->call('create')->assertHasNoFormErrors();
    $quote = Quotation::first();
    expect((float) $quote->net_total)->toBe(5500.0)->and($quote->customer_id)->toBeNull();
});

it('keeps searching the quotation list by its barcode number and by category', function (): void {
    $first = quotationProduct();
    $otherCategory = MainCategory::create(['name' => 'Other category', 'sort_code' => 'QO', 'is_active' => true]);
    $second = quotationProduct();
    $second->update(['main_category_id' => $otherCategory->id]);
    $one = app(QuotationService::class)->save(quotationData($first));
    $two = app(QuotationService::class)->save(quotationData($second));
    Livewire::test(ListQuotations::class)->assertSuccessful()->assertCanSeeTableRecords([$one, $two])
        ->searchTable($two->quotation_number)->assertCanSeeTableRecords([$two])->assertCanNotSeeTableRecords([$one]);
    Livewire::test(ListQuotations::class)->filterTable('main_category', $otherCategory->id)
        ->assertCanSeeTableRecords([$two])->assertCanNotSeeTableRecords([$one]);
});

it('sends a confirmed quotation to the POS as a held sale at the quoted prices without invoicing it', function (): void {
    $product = quotationProduct();
    $draft = app(QuotationService::class)->save(quotationData($product));
    expect(fn () => sendQuotation($draft))->toThrow(ValidationException::class, 'Only confirmed');

    $quote = sendQuotation(app(QuotationService::class)->confirm($draft->id, true, $draft->revision));
    $held = HeldSale::with('items')->findOrFail($quote->held_sale_id);
    expect($quote->status)->toBe(Quotation::STATUS_SENT_TO_POS)->and($quote->sent_to_pos_at)->not->toBeNull()
        ->and($held->status)->toBe('held')->and($held->branch_id)->toBe($this->branch->id)
        ->and($held->customer_id)->toBe($this->customer->id)->and($held->note)->toBe('Quotation '.$quote->quotation_number)
        ->and((float) $held->items->sole()->unit_price)->toBe(80.0)->and((float) $held->items->sole()->quantity)->toBe(10.0)
        ->and(Invoice::count())->toBe(0)->and(Transaction::count())->toBe(0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(100.0);

    // Sending again replaces the held sale still waiting at the till.
    $again = sendQuotation($quote);
    expect($again->held_sale_id)->not->toBe($held->id)->and($held->fresh()->status)->toBe('discarded');

    // Editing it takes it off the till and back to draft.
    $data = quotationData($product, overrides: ['revision' => $again->fresh()->revision]);
    $edited = app(QuotationService::class)->save($data, $quote->id);
    expect($edited->status)->toBe('draft')->and($edited->held_sale_id)->toBeNull()
        ->and(HeldSale::find($again->held_sale_id)->status)->toBe('discarded');
});

it('opens the quotation in the POS with its quoted prices and completes it as a normal POS sale', function (): void {
    $product = quotationProduct();
    $quote = confirmedQuotation($product);
    StockBatch::where('product_id', $product->id)->update(['sale_price' => 150]);
    sendQuotation($quote);

    $page = Livewire::withQueryParams(['resume_held' => $quote->fresh()->held_sale_id])->test(Pos::class);
    expect($page->viewData('resumeHeldSaleId'))->toBe($quote->fresh()->held_sale_id)
        ->and(collect($page->viewData('heldSales'))->firstWhere('id', $quote->fresh()->held_sale_id)['quotation_number'])->toBe($quote->quotation_number);

    $payload = resumeQuotation($quote);
    $line = $payload['items'][0];
    expect($payload['header']['quotation'])->toBe(['id' => $quote->id, 'number' => $quote->quotation_number])
        ->and($line['quotation_item_id'])->toBe($quote->items->sole()->id)
        ->and($line['quoted_price'])->toBe(80.0)->and($line['unit_price'])->toBe(80.0);

    $result = checkoutQuotation($payload, quotationCart($payload), 800);
    expect($result['ok'])->toBeTrue(implode(' ', $result['errors'] ?? []));
    $invoice = Invoice::with('items')->latest('id')->first();
    $sold = $invoice->items->sole();
    expect($invoice->channel)->toBe('till')->and($invoice->pos_session_id)->toBe($this->tillSession->id)
        ->and((float) $sold->unit_price)->toBe(80.0)->and((float) $invoice->net_total)->toBe(800.0)
        ->and((float) $invoice->balance)->toBe(0.0)->and($invoice->note)->toContain($quote->quotation_number)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(90.0)
        // The quoted price is the line's own: the lot keeps its catalogue price.
        ->and((float) StockBatch::where('product_id', $product->id)->value('sale_price'))->toBe(150.0);
    $quote->refresh();
    expect($quote->status)->toBe('invoiced')->and($quote->converted_invoice_id)->toBe($invoice->id)->and($quote->invoiced_at)->not->toBeNull()
        ->and(AuditLog::where('action', 'quotation.invoiced')->first()->context['channel'])->toBe('pos');

    // Completed once only.
    $again = checkoutQuotation($payload, quotationCart($payload), 800);
    expect($again['ok'])->toBeFalse()->and(implode(' ', $again['errors']))->toContain('already been invoiced')
        ->and(Invoice::count())->toBe(1);
});

it('lets the cashier change the quotation at the POS: quantities, extra items and price edits', function (): void {
    $product = quotationProduct();
    $extra = quotationProduct(30);
    $quote = confirmedQuotation($product);
    sendQuotation($quote);
    $payload = resumeQuotation($quote);
    $items = quotationCart($payload, fn (array $line): array => [...$line, 'quantity' => 12]);
    $lot = StockBatch::where('product_id', $extra->id)->first();
    $items[] = ['product_id' => $extra->id, 'bundle_id' => null, 'is_unlisted' => false, 'unit_id' => null, 'name' => $extra->name,
        'quantity' => 2, 'price' => 30, 'vat_rate' => 0, 'batch_id' => $lot->id, 'serial_ids' => [], 'discount_type' => null, 'discount_value' => 0,
        // Naming the quoted line of another product earns nothing.
        'quotation_item_id' => $quote->items->sole()->id];
    $result = checkoutQuotation($payload, $items, 12 * 80 + 2 * 30);
    expect($result['ok'])->toBeTrue(implode(' ', $result['errors'] ?? []));
    $invoice = Invoice::with('items')->latest('id')->first();
    expect((float) $invoice->net_total)->toBe(1020.0)
        ->and((float) $invoice->items->firstWhere('product_id', $product->id)->quantity)->toBe(12.0)
        ->and((float) $invoice->items->firstWhere('product_id', $extra->id)->unit_price)->toBe(30.0);

    // A price the cashier edits is sold as any other price edit, not as quoted.
    $editedProduct = quotationProduct();
    $editedLot = StockBatch::where('product_id', $editedProduct->id)->first();
    $edited = confirmedQuotation($editedProduct);
    sendQuotation($edited);
    $payload = resumeQuotation($edited);
    // On its lot, as the terminal puts a resumed quotation line (hydrateCart()).
    $result = checkoutQuotation($payload, quotationCart($payload, fn (array $line): array => [...$line, 'batch_id' => $editedLot->id, 'price' => 90, 'price_override' => true]), 900);
    expect($result['ok'])->toBeTrue(implode(' ', $result['errors'] ?? []))
        ->and((float) Invoice::with('items')->latest('id')->first()->items->sole()->unit_price)->toBe(90.0);
});

it('takes stock negative for a quotation sale even where the workspace does not allow negative stock', function (): void {
    setTenantSettings(['pos_allow_negative_stock' => false]);
    $short = quotationProduct(stock: 4);
    $soldOut = quotationProduct(stock: 0);
    $quote = app(QuotationService::class)->save(quotationData($short, overrides: ['items' => [
        ['product_id' => $short->id, 'unit_price' => 80, 'quantity' => 10],
        ['product_id' => $soldOut->id, 'unit_price' => 50, 'quantity' => 3],
    ]]));
    $quote = app(QuotationService::class)->confirm($quote->id, true, $quote->revision);
    expect(implode(' ', app(QuotationService::class)->costWarnings($quote)))->toContain('only 4 in stock', 'out of stock');
    expect(fn () => sendQuotation($quote))->toThrow(ValidationException::class, 'Explicit approval');

    $invoice = sellQuotation($quote, 950, costApproved: true);
    expect((float) $invoice->net_total)->toBe(950.0)
        ->and((float) BranchStock::where('product_id', $short->id)->value('quantity'))->toBe(-6.0)
        ->and((float) BranchStock::where('product_id', $soldOut->id)->value('quantity'))->toBe(-3.0)
        ->and(AuditLog::where('action', 'quotation.sent_to_pos')->first()->context['cost_warnings_approved'])->toBeTrue();

    // An ordinary POS sale is still held to the workspace setting.
    $plain = quotationProduct(stock: 1);
    $lot = StockBatch::where('product_id', $plain->id)->first();
    $result = Livewire::test(Pos::class)->instance()->completeCheckout(['items' => [[
        'product_id' => $plain->id, 'bundle_id' => null, 'is_unlisted' => false, 'unit_id' => null, 'name' => $plain->name,
        'quantity' => 3, 'price' => 100, 'vat_rate' => 0, 'batch_id' => $lot->id, 'serial_ids' => [], 'discount_type' => null, 'discount_value' => 0,
    ]], 'payments' => [['method' => 'cash', 'amount' => 300]]]);
    expect($result['ok'])->toBeFalse();
});

it('sells a quoted product never stocked at the branch, opening its lot at the quoted price', function (): void {
    $category = MainCategory::firstOrCreate(['sort_code' => 'QT'], ['name' => 'Quotation products', 'is_active' => true]);
    $product = Product::create(['name' => 'Special order', 'sku' => 'QT-NEW', 'is_active' => true,
        'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => false]);
    $quote = confirmedQuotation($product, 400, 2);
    $invoice = sellQuotation($quote, 800, costApproved: true);
    $lot = StockBatch::where('product_id', $product->id)->sole();
    expect((float) $invoice->net_total)->toBe(800.0)->and((float) $lot->sale_price)->toBe(400.0)
        ->and((float) $lot->available_quantity)->toBe(-2.0);
});

it('completes walk-in quotations with unlisted items at the POS', function (): void {
    setTenantSettings(['pos_unlisted_items_enabled' => true]);
    $product = quotationProduct();
    $quote = app(QuotationService::class)->save(quotationData($product, overrides: ['customer_id' => null, 'items' => [
        ['product_id' => $product->id, 'unit_price' => 80, 'quantity' => 10],
        ['is_unlisted' => true, 'product_name' => 'Installation', 'unit_price' => 500, 'quantity' => 1],
    ]]));
    $quote = app(QuotationService::class)->confirm($quote->id, true, $quote->revision);
    $invoice = sellQuotation($quote, 1300);
    expect($invoice->customer_id)->toBeNull()->and((float) $invoice->net_total)->toBe(1300.0)
        ->and($invoice->items->firstWhere('is_unlisted', true)->product_name)->toBe('Installation');

    setTenantSettings(['pos_unlisted_items_enabled' => false]);
    $other = app(QuotationService::class)->save(quotationData($product, overrides: ['items' => [['product_id' => $product->id, 'unit_price' => 80, 'quantity' => 1]]]));
    $other->items()->create(['is_unlisted' => true, 'product_name' => 'Legacy', 'quantity' => 1, 'reference_price' => 1, 'unit_price' => 1, 'line_total' => 1]);
    $other = app(QuotationService::class)->confirm($other->id, true, $other->revision);
    expect(fn () => sendQuotation($other))->toThrow(ValidationException::class, 'unlisted items are disabled');
});

it('keeps automatic promotions and cashier discount limits off the quoted price, with VAT', function (): void {
    setTenantSettings(['invoice_vat_enabled' => true, 'inventory_cost_price_mode' => 'calculated']);
    $product = quotationProduct();
    $product->update(['vat_rate' => 18]);
    StockBatch::where('product_id', $product->id)->update(['discount_limit_price' => 95]);
    CartDiscount::create([
        'name' => 'Spend and save', 'min_cart_value' => 100,
        'discount_type_id' => DiscountType::idOf('percentage'), 'discount_value' => 10, 'is_active' => true,
    ]);
    $quote = confirmedQuotation($product);
    expect((float) $quote->vat_total)->toBe(144.0)->and((float) $quote->net_total)->toBe(944.0);
    $invoice = sellQuotation($quote, 944);
    expect((float) $invoice->net_total)->toBe(944.0)->and((float) $invoice->vat_total)->toBe(144.0)
        ->and((float) $invoice->cart_discount_amount)->toBe(0.0)->and((float) $invoice->balance)->toBe(0.0);
});

it('refuses a till sale naming a quotation that is not waiting at this till', function (): void {
    $product = quotationProduct();
    $draft = app(QuotationService::class)->save(quotationData($product));
    $lot = StockBatch::where('product_id', $product->id)->first();
    $result = Livewire::test(Pos::class)->instance()->completeCheckout(['items' => [[
        'product_id' => $product->id, 'bundle_id' => null, 'is_unlisted' => false, 'unit_id' => null, 'name' => $product->name,
        'quantity' => 10, 'price' => 80, 'vat_rate' => 0, 'batch_id' => $lot->id, 'serial_ids' => [], 'discount_type' => null,
        'discount_value' => 0, 'quotation_item_id' => $draft->items->sole()->id,
    ]], 'payments' => [['method' => 'cash', 'amount' => 800]], 'quotation_id' => $draft->id]);
    expect($result['ok'])->toBeFalse()->and(implode(' ', $result['errors']))->toContain('changed after it was sent')
        ->and(Invoice::count())->toBe(0);
});

it('keeps the quotation with its cart when the cashier holds it again', function (): void {
    $quote = confirmedQuotation(quotationProduct());
    sendQuotation($quote);
    $payload = resumeQuotation($quote);
    $held = Livewire::test(Pos::class)->instance()->holdSale(['items' => quotationCart($payload), 'quotation_id' => $quote->id]);
    expect($held['ok'])->toBeTrue()->and($held['held_sale']['quotation_number'])->toBe($quote->quotation_number)
        ->and($quote->fresh()->held_sale_id)->toBe($held['held_sale']['id']);
    $again = resumeQuotation($quote);
    expect($again['header']['quotation']['id'])->toBe($quote->id)->and($again['items'][0]['quoted_price'])->toBe(80.0);
});

it('blocks expired quotations at the exact expiry boundary and requires reconfirmation after renewal', function (): void {
    $product = quotationProduct();
    $quote = confirmedQuotation($product, overrides: ['expires_at' => now()->addMinute()]);
    $this->travel(1)->minutes();
    expect(fn () => sendQuotation($quote))->toThrow(ValidationException::class, 'has expired');
    StockBatch::where('product_id', $product->id)->update(['sale_price' => 200]);
    $data = quotationData($product, overrides: ['revision' => $quote->revision]);
    $data['items'][0]['id'] = $quote->items->sole()->id;
    $renewed = app(QuotationService::class)->save($data, $quote->id);
    expect($renewed->expires_at)->toBeNull()->and($renewed->status)->toBe('draft')
        ->and($renewed->confirmed_by)->toBeNull()->and((float) $renewed->items->sole()->reference_price)->toBe(100.0);
    expect(fn () => sendQuotation($renewed))->toThrow(ValidationException::class, 'Only confirmed');
});

it('rejects stale edits and stale confirmation', function (): void {
    $product = quotationProduct();
    $quote = app(QuotationService::class)->save(quotationData($product));
    $data = quotationData($product, overrides: ['revision' => $quote->revision]);
    $updated = app(QuotationService::class)->save($data, $quote->id);
    expect(fn () => app(QuotationService::class)->save($data, $quote->id))->toThrow(ValidationException::class, 'changed');
    expect(fn () => app(QuotationService::class)->confirm($quote->id, true, $quote->revision))->toThrow(ValidationException::class, 'changed');
    expect(app(QuotationService::class)->confirm($updated->id, true, $updated->revision)->status)->toBe('confirmed');
});

it('keeps confirmation and sending to the POS separate from create and edit permissions', function (): void {
    $product = quotationProduct();
    $quote = app(QuotationService::class)->save(quotationData($product));
    $creator = userWithPermissions('isms_quotations.access', 'isms_quotations.view', 'isms_quotations.create', 'isms_quotations.edit');
    $creator->warehouses()->attach($this->branch->id);
    $this->actingAs($creator);
    expect(fn () => app(QuotationService::class)->confirm($quote->id, true, $quote->revision))
        ->toThrow(HttpException::class);
    Livewire::test(ViewQuotation::class, ['record' => $quote->id])->assertActionHidden('confirmQuotation')->assertActionHidden('sendToPos');
    $approver = userWithPermissions('isms_quotations.access', 'isms_quotations.view', 'isms_quotations.confirm');
    $approver->warehouses()->attach($this->branch->id);
    $this->actingAs($approver);
    expect(app(QuotationService::class)->confirm($quote->id, true, $quote->revision)->confirmed_by)->toBe($approver->id);
    expect(fn () => sendQuotation($quote))->toThrow(HttpException::class);
});

it('enforces tenant and branch isolation for lookups, edits, sending and print', function (): void {
    $product = quotationProduct();
    $quote = confirmedQuotation($product);
    $limited = userWithPermissions('isms_quotations.access', 'isms_quotations.view', 'isms_quotations.invoice', 'isms_quotations.print');
    $otherBranch = testBranch(['name' => 'Other branch']);
    $limited->warehouses()->attach($otherBranch->id);
    $this->actingAs($limited);
    app(CurrentContext::class)->clearBranchCache();
    expect(fn () => sendQuotation($quote))->toThrow(ModelNotFoundException::class);
    $this->get(tenantUrl('/quotations/'.$quote->id.'/print/a5'))->assertNotFound();
    $this->actingAs(fullAdmin());
    $firstTenant = currentTestTenant();
    testTenant();
    $this->actingAs(fullAdmin());
    expect(Quotation::find($quote->id))->toBeNull();
    $this->get(tenantUrl('/quotations/'.$quote->id.'/print/thermal80'))->assertNotFound();
    app(CurrentContext::class)->setTenant($firstTenant);
});

it('renders dedicated A5 and 80 mm quotation layouts with the same scannable code and no purchase costs', function (): void {
    setTenantSettings(['pos_unlisted_items_enabled' => true]);
    $product = quotationProduct(100, 37.19);
    $quote = confirmedQuotation($product, overrides: ['expires_at' => now()->addDays(5), 'note' => '<script>alert(1)</script>']);
    foreach (['a5', 'thermal80'] as $paper) {
        $response = $this->get(tenantUrl('/quotations/'.$quote->id.'/print/'.$paper))->assertOk();
        $response->assertSee($quote->quotation_number)->assertSee('QUOTATION')->assertSee('Bulk Buyer')
            ->assertSee('data:image/svg+xml;base64,', false)->assertSee('Barcode '.$quote->quotation_number)
            ->assertSee('800.00')->assertDontSee('37.19')->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('TAX INVOICE')
            ->assertSee($paper === 'a5' ? 'size: A5' : 'size: 80mm 297mm', false);
        if ($paper === 'a5') {
            $response->assertSee('.business-name { text-align: center; }', false)
                ->assertSee('class="business-name"', false);
        }
    }
    $walkIn = app(QuotationService::class)->save(quotationData($product, overrides: ['customer_id' => null, 'items' => [
        ['is_unlisted' => true, 'product_name' => 'Delivery to site', 'unit_price' => 300, 'quantity' => 1],
    ]]));
    $this->get(tenantUrl('/quotations/'.$walkIn->id.'/print/thermal80'))->assertOk()
        ->assertSee('Walk-in customer')->assertSee('Delivery to site');
    $this->get(tenantUrl('/quotations/'.$quote->id.'/print'))->assertOk()->assertSee('size: A5', false);
    $this->get(tenantUrl('/quotations/'.$quote->id.'/print/a4'))->assertNotFound();
    $viewer = userWithPermissions('isms_quotations.access', 'isms_quotations.view');
    $viewer->warehouses()->attach($this->branch->id);
    $this->actingAs($viewer);
    $this->get(tenantUrl('/quotations/'.$quote->id.'/print/a5'))->assertForbidden();
});

it('confirms through the native dialog and sends to the POS through its own dialog instead of invoicing', function (): void {
    $product = quotationProduct(100, 90);
    $quote = app(QuotationService::class)->save(quotationData($product));
    $page = Livewire::test(ViewQuotation::class, ['record' => $quote->id])->assertSuccessful()
        ->assertActionDoesNotExist('invoiceQuotation')->mountAction('confirmQuotation');
    expect($page->instance()->getMountedAction()->getModalHeading())->toContain('Are you sure');
    $page->callMountedAction()->assertHasNoActionErrors();
    $page = Livewire::test(ViewQuotation::class, ['record' => $quote->id])->mountAction('sendToPos');
    expect($page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->toHtml())
        ->toContain('below current', 'including any loss');
    $page->fillForm(['approve_cost_warnings' => true], $page->instance()->getMountedActionSchemaName())
        ->callMountedAction()->assertHasNoActionErrors()
        ->assertRedirect(Pos::getUrl(['resume_held' => $quote->fresh()->held_sale_id, 'branch_id' => $this->branch->id]));
    expect($quote->fresh()->status)->toBe(Quotation::STATUS_SENT_TO_POS)->and(Invoice::count())->toBe(0);
});

it('edits a quotation through the editor form without removing its products', function (): void {
    $product = quotationProduct();
    $quote = confirmedQuotation($product);
    Livewire::test(EditQuotation::class, ['record' => $quote->id])->assertSuccessful()
        ->fillForm(['expires_at' => now()->addDays(14)->format('Y-m-d H:i:s'), 'note' => 'Renewed terms', 'customer_id' => null])
        ->call('save')->assertHasNoFormErrors();
    $quote->refresh();
    expect($quote->status)->toBe('draft')->and($quote->items->count())->toBe(1)->and($quote->customer_id)->toBeNull()
        ->and((float) $quote->items->sole()->unit_price)->toBe(80.0);
});

it('does not let a regular invoice opt into quotation pricing with a crafted header or line', function (): void {
    $product = quotationProduct();
    $invoice = app(InvoiceService::class)->create([
        'channel' => 'sales_order', 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id,
        'quoted' => true, 'quotation_id' => 1, '_quotation_id' => 1, '_quoted_prices' => [1],
    ], [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 1, '_quoted_unit_price' => 1]],
        [['method' => 'cash', 'amount' => 100]], true);
    expect((float) $invoice->items->sole()->unit_price)->toBe(100.0);
});

it('registers distinct permissions and gives seeded sales people no confirmation or POS hand-off grant', function (): void {
    $names = DB::table('permissions')->where('name', 'like', 'isms_quotations.%')->pluck('name');
    expect($names)->toHaveCount(7)->toContain('isms_quotations.confirm', 'isms_quotations.invoice');
    $roles = SystemRoleDefinition::roles();
    expect($roles['Manager']['permissions']['isms_quotations'])->toContain('confirm', 'invoice')
        ->and($roles['Sales Person']['permissions']['isms_quotations'])->not->toContain('confirm', 'invoice');
});
