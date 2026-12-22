<?php

use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\TenantSetting;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\LoyaltyTransactionType;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyPointTransaction;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Sales\Invoice;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PaymentService;
use App\Services\StockMovementService;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\InvoiceCode;
use App\Support\Invoice\InvoiceDocument;
use App\Support\Invoice\ProvisionalReceipt;
use App\Support\Invoice\SampleInvoice;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/**
 * The invoice print, on both stocks.
 *
 * The point of these tests is the guarantee the whole design rests on: the
 * Master Control live preview and the real printout are the SAME two blades
 * rendered against the same InvoiceDocument, so a landlord who approves the
 * preview has approved what comes out of the printer. A test that asserted
 * against the preview alone, or the print alone, would not catch the two
 * drifting apart — so parity is pinned at the call sites, not at the pixels.
 *
 * They also pin the nine landlord-managed business fields. Those are the only
 * configurable part of an invoice; everything else is fixed by what a valid tax
 * invoice has to state, and is asserted here as present rather than optional.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/** The nine fields, filled in, so a print can be asserted field by field. */
function printBusinessSettings(array $overrides = []): array
{
    return array_merge([
        'business_name' => 'Leo Lanka Impex (Pvt) Ltd',
        'business_description' => 'Automotive parts & workshop services',
        'business_address' => "No 31/B, Kumarasinghe Mawatha\nBadulla",
        'business_phone' => '0761726337, 0774707807',
        'business_email' => 'info@leomotorparts.com',
        'business_website' => 'leomotorparts.com',
        'business_registration_no' => 'PV00348376',
        'tax_registration_no' => '114770291-7000',
        // Not the VAT number's stem, so an assertion on one cannot pass on the other.
        'tin' => '409876543',
        'vat_enabled' => true,
        'branches' => [
            // The label matches the warehouse branch the tests bill from
            // (testBranch() → "Test Branch"), so its address row survives.
            ['label' => 'Test Branch', 'address' => '31/D, Kumarasinghe Mw', 'phone' => '011 2505406'],
            ['label' => 'Colombo', 'address' => '14 Galle Road', 'phone' => '011 2505407'],
        ],
    ], $overrides);
}

function configurePrintBusiness(array $overrides = []): array
{
    $invoice = printBusinessSettings($overrides);

    currentTestTenant()->settingsRow()->updateOrCreate([], TenantSetting::flatten([
        'invoice' => $invoice,
        'locale' => ['currency_symbol' => 'Rs.'],
    ]));

    return $invoice;
}

/**
 * Invoice is BranchScoped: one branch, bound once, per Decisions Log #24 — a
 * second branch silently hides the row from every subsequent query.
 */
function printUser(Branch $branch, string ...$permissions): User
{
    // `isms_invoices.print` is what actually gates the print route
    // (InvoiceResource::canPrint()); the rest is what these tests need to reach
    // the invoice at all.
    $user = userWithPermissions(...($permissions === []
        ? ['isms_invoices.access', 'isms_invoices.view', 'isms_invoices.view_all', 'isms_invoices.create', 'isms_invoices.print']
        : $permissions));

    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** A real, persisted invoice — the print reads figures, never recomputes them. */
function printableInvoice(Branch $branch, float $vatRate = 15): Invoice
{
    $product = Product::create([
        'name' => 'Brake pad set',
        'sku' => 'BRK-'.strtoupper(uniqid()),
        'main_category_id' => MainCategory::firstOrCreate(
            ['sort_code' => 'GEN'],
            ['name' => 'General', 'is_active' => true],
        )->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 1200,
        'vat_rate' => $vatRate,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: 20,
        unitCost: 800,
    );

    // The lot IS the price: the checkout reprices from the sellable lot, so
    // the lot must carry the same sale price the printed figures expect.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'PRT-B-'.uniqid(),
        'received_quantity' => 20,
        'available_quantity' => 20,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 1200,
        'batch_cost' => 800,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $customer = Customer::create([
        'business_name' => 'Acme Motors',
        'phone' => '0770000000',
        'is_active' => true,
    ]);

    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 1200,
                'vat_rate' => $vatRate,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    return Invoice::firstOrFail();
}

function printHtml(Invoice $invoice, string $paper): string
{
    return test()
        ->get(tenantUrl("/invoices/{$invoice->getKey()}/print/{$paper}"))
        ->assertOk()
        ->getContent();
}

function previewHtml(Invoice $invoice, string $paper): string
{
    return test()
        ->get(tenantUrl("/invoices/{$invoice->getKey()}/print/{$paper}").'?preview=1')
        ->assertOk()
        ->getContent();
}

it('prints on both stocks, each with its own paper size', function (string $paper, string $marker, string $pageSize): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();

    $html = printHtml(printableInvoice($branch), $paper);

    // The layout that actually rendered, and the @page it rendered under: a
    // receipt sent to A4 (or the reverse) is the failure mode that matters, and
    // both come off the same route.
    expect($html)->toContain($marker)
        ->and($html)->toContain($pageSize);
})->with([
    'A4' => ['a4', 'inv-a4', 'size: A4 portrait'],
    '80mm' => ['thermal80', 'inv-80', 'size: 80mm auto'],
]);

it('carries every landlord-managed field onto both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    $settings = configurePrintBusiness();

    $html = printHtml(printableInvoice($branch), $paper);

    // All nine minus the logo (not uploaded here) and the address, which spans
    // two lines and so is asserted on a distinctive fragment instead.
    foreach ([
        'business_name', 'business_description', 'business_phone', 'business_email',
        'business_website', 'business_registration_no', 'tax_registration_no', 'tin',
    ] as $field) {
        expect($html)->toContain(e($settings[$field]));
    }

    expect($html)->toContain('Kumarasinghe Mawatha')
        // Branches are landlord-managed too, and the letterhead prints the
        // ONE premises the sale was made from (testBranch() → "Test Branch")
        // — never the landlord's full branch list, which would print every
        // other location's address on a customer's receipt.
        ->and($html)->toContain('Badulla')
        ->and($html)->toContain('31/D, Kumarasinghe Mw')
        ->and($html)->not->toContain('14 Galle Road')
        ->and($html)->not->toContain('Colombo');
})->with(['a4', 'thermal80']);

it('falls back to the branch record when the landlord never entered a matching row', function (): void {
    $branch = testBranch(['name' => 'Kandy', 'address' => '5 Peradeniya Road', 'phone' => '081 2223344']);
    test()->actingAs(printUser($branch));
    // No "Kandy" row among the landlord's branches — only the two configured
    // by printBusinessSettings() (Test Branch, Colombo).
    configurePrintBusiness();

    $html = printHtml(printableInvoice($branch), 'a4');

    // Only the address prints on the letterhead — never the branch's phone
    // number, and never another branch's address. ("Kandy", the branch name,
    // still appears in the Details box elsewhere on the page.)
    expect($html)->toContain('Peradeniya Road')
        ->and($html)->not->toContain('081 2223344')
        ->and($html)->not->toContain('Colombo');
});

it('states everything a valid tax invoice has to state, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();
    $invoice = printableInvoice($branch);

    $html = printHtml($invoice, $paper);

    // Non-negotiable regardless of what the landlord configured: who issued it,
    // its unique number, when, to whom, what was sold, the tax charged and the
    // amount payable. These are not settings — they are what makes the document
    // an invoice. Case-folded because the 80mm layout shouts its title.
    expect(strtolower($html))->toContain('tax invoice');

    expect($html)->toContain($invoice->invoice_number)
        ->and($html)->toContain('Acme Motors')
        ->and($html)->toContain('Brake pad set')
        ->and($html)->toContain($invoice->created_at->format('d/m/Y H:i'))
        // Tax stated per rate — a legal requirement once more than one rate can
        // appear, and rate is per-product in this schema.
        ->and($html)->toContain('15%')
        ->and($html)->toContain(number_format((float) $invoice->vat_total, 2))
        ->and($html)->toContain(number_format((float) $invoice->net_total, 2));
})->with(['a4', 'thermal80']);

it('omits the customer block entirely for a walk-in sale, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();

    // POS walk-in sales persist with a null customer_id; the print must then
    // drop the Sold To box (A4) and the Customer row (80mm) completely — a
    // blank "Walk-in" block is noise on paper, not information.
    $invoice = printableInvoice($branch);
    $invoice->update(['customer_id' => null]);

    $html = printHtml($invoice, $paper);

    expect($html)
        ->not->toContain('Sold To')
        ->not->toContain('Walk-in customer')
        // 80mm labels its row "Customer", A4 never uses the word alone.
        ->not->toContain('<span>Customer</span>');
})->with(['a4', 'thermal80']);

it('prints the product unit of measure alongside the quantity, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();
    $invoice = printableInvoice($branch);

    // printableInvoice() sells 2 of a product whose base unit is
    // UnitOfMeasure::first() ("EACH"), and none of the create paths send an
    // explicit unit_id — the service must default it from the product so the
    // paper shows "2 EACH" rather than a bare "2".
    $unit = UnitOfMeasure::first();

    expect(printHtml($invoice, $paper))
        ->toContain('2 '.$unit->code);
})->with(['a4', 'thermal80']);

it('marks every landlord-managed field for the Master Control preview bridge', function (): void {
    $business = InvoiceBusiness::fromSettings(['invoice' => printBusinessSettings()]);
    $doc = SampleInvoice::build($business);

    // The Master Control preview passes `preview => true`, which renders every
    // landlord-controlled letterhead field behind the data-* markers the
    // preview bridge repaints as the landlord types. If a marker goes missing,
    // the field silently stops previewing — this pins them all.
    $a4 = view('invoices.print.a4', ['doc' => $doc, 'preview' => true])->render();
    $thermal = view('invoices.print.thermal80', ['doc' => $doc, 'preview' => true])->render();

    expect($a4)
        ->toContain('data-inv-bind="business_name"')
        ->toContain('data-inv-bind="business_description"')
        ->toContain('data-inv-bind="business_address"')
        ->toContain('data-inv-bind="business_phone"')
        ->toContain('data-inv-bind="business_email"')
        ->toContain('data-inv-bind="business_website"')
        ->toContain('data-inv-reg="1"')
        ->toContain('data-inv-title="1"')
        // Amounts are wrapped for the bridge on both stocks, so what it
        // reformats on currency change is exactly what prints.
        ->toContain('data-inv-amount')
        ->toContain('data-inv-symbol="1"');

    expect($thermal)
        ->toContain('data-inv-bind="business_name"')
        ->toContain('data-inv-bind="business_phone"')
        ->toContain('data-inv-bind="business_registration_no"')
        ->toContain('data-inv-bind="tin"')
        ->toContain('data-inv-bind="tax_registration_no"')
        ->toContain('data-inv-title="upper"')
        ->toContain('data-inv-amount');
})->group('preview');

it('keeps the preview markers in the DOM even when the landlord has not filled a field yet (regression: !empty() guards hid unset fields from the live-repaint bridge)', function (): void {
    // A tenant with no phone/email/website/registration configured yet. The
    // bridge (preview-bridge.blade.php) only repaints elements already present
    // in the DOM — it cannot create one — so these markers must render
    // unconditionally in preview mode, exactly as A4 already does, or the
    // corresponding field can never come alive as the landlord types it in.
    $business = InvoiceBusiness::fromSettings(['invoice' => printBusinessSettings([
        'business_phone' => null,
        'business_email' => null,
        'business_website' => null,
        'business_registration_no' => null,
        'tax_registration_no' => null,
        'tin' => null,
    ])]);
    $doc = SampleInvoice::build($business);

    $thermal = view('invoices.print.thermal80', ['doc' => $doc, 'preview' => true])->render();

    expect($thermal)
        ->toContain('data-inv-bind="business_phone"')
        ->toContain('data-inv-bind="business_email"')
        ->toContain('data-inv-bind="business_website"')
        ->toContain('data-inv-bind="business_registration_no"')
        ->toContain('data-inv-bind="tin"')
        ->toContain('data-inv-bind="tax_registration_no"');
})->group('preview');

it('does not print the till/counter row on the 80mm receipt', function (): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();

    $till = Till::create(['identifier' => 'T-01', 'name' => 'Front Counter', 'branch_id' => $branch->id, 'is_active' => true]);
    $invoice = printableInvoice($branch);
    $invoice->update(['till_id' => $till->id]);

    expect(printHtml($invoice, 'thermal80'))
        ->not->toContain('Counter')
        ->not->toContain('Front Counter');
});

it('heads the document "Invoice" until a tax registration number is configured', function (): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness(['tax_registration_no' => null]);

    $html = printHtml(printableInvoice($branch), 'a4');

    // A seller who is not VAT-registered must NOT issue a "Tax Invoice", so the
    // title follows the one field that decides it rather than being hardcoded.
    // Pinned to the title element: "Invoice No." elsewhere on the page would
    // satisfy a looser match while the heading itself was wrong. The marker is
    // the same one the Master Control preview bridge repaints client-side.
    expect($html)->toContain('class="title" data-inv-title="1">Invoice<')
        ->and($html)->not->toContain('Tax Invoice')
        // And the VAT number row drops out of the letterhead with it.
        ->and($html)->not->toContain('VAT No');
});

it('hides VAT everywhere on the print when the tenant has not switched it on', function (): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    // A tax registration number is configured (so the ONLY thing gating "Tax
    // Invoice"/VAT is the master switch, defaulted off here), and the product
    // still carries a VAT rate — proving the toggle, not the rate being zero,
    // is what suppresses the charge and every trace of it on paper.
    configurePrintBusiness(['vat_enabled' => false]);

    $invoice = printableInvoice($branch, vatRate: 15);

    $html = printHtml($invoice, 'a4');

    expect((float) $invoice->vat_total)->toBe(0.0)
        ->and($html)->toContain('class="title" data-inv-title="1">Invoice<')
        ->and($html)->not->toContain('Tax Invoice')
        ->and($html)->not->toContain('VAT No')
        ->and($html)->not->toContain('VAT');
});

it('prints the TIN whenever it is filled in, VAT-registered or not, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    // Not VAT-registered: the VAT number stays off the paper, the TIN does not.
    configurePrintBusiness(['vat_enabled' => false]);

    $html = printHtml(printableInvoice($branch), $paper);

    expect($html)->toContain('TIN: 409876543')
        ->and($html)->not->toContain('114770291-7000');
})->with(['a4', 'thermal80']);

it('prints no TIN line while the TIN is blank, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness(['tin' => '  ']);

    $html = printHtml(printableInvoice($branch), $paper);

    expect($html)->not->toContain('TIN:')
        // The VAT number still prints for a VAT-registered tenant, under its own label.
        ->and($html)->toContain('VAT No: 114770291-7000');
})->with(['a4', 'thermal80']);

it('puts the TIN on the receipt a till prints by itself', function (): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness(['vat_enabled' => false]);

    // The letterhead the POS draws its own receipts from — instant sales and
    // sales rung up while the till is offline — not the server's print.
    expect(ProvisionalReceipt::letterhead($branch->id)['registration'])
        ->toContain(['label' => 'TIN', 'value' => '409876543'])
        ->not->toContain(['label' => 'VAT No', 'value' => '114770291-7000']);
});

it('falls back to the branding logo when no invoice logo is set', function (): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));

    currentTestTenant()->settingsRow()->updateOrCreate([], TenantSetting::flatten([
        'invoice' => printBusinessSettings(['business_logo' => null]),
        'branding' => ['logo_url' => 'https://cdn.test/brand-mark.png'],
    ]));

    // A tenant who uploaded a mark once should not have to upload it again to
    // get a letterhead.
    expect(printHtml(printableInvoice($branch), 'a4'))->toContain('https://cdn.test/brand-mark.png');
});

it('renders a complete document even when the landlord has configured nothing', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    $invoice = printableInvoice($branch);

    // No settings row at all. The print must still be issuable — a counter
    // cannot be blocked because Master Control has a blank tab.
    $html = printHtml($invoice, $paper);

    expect($html)->toContain($invoice->invoice_number)
        ->and($html)->toContain('Your business name');
})->with(['a4', 'thermal80']);

it('rejects an unknown paper size rather than silently falling back', function (): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    $invoice = printableInvoice($branch);

    test()->get(tenantUrl("/invoices/{$invoice->getKey()}/print/a5"))->assertNotFound();
});

it('knows when an invoice is fully paid and when it still carries a balance', function (): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();
    $business = InvoiceBusiness::fromSettings(['invoice' => printBusinessSettings()]);

    // The worst-case sample is deliberately part-paid — its pending cheque
    // does not settle it — so every layout keeps stating what is outstanding.
    $sample = SampleInvoice::build($business);
    expect($sample->balance)->toBeGreaterThan(0);
    expect($sample->isFullyPaid())->toBeFalse();

    // A settled invoice — paid in full — is the one case that reports paid.
    $invoice = printableInvoice($branch);
    $invoice->update(['paid_amount' => $invoice->net_total, 'balance' => 0]);

    $doc = InvoiceDocument::fromInvoice($invoice, $business);
    expect((float) $doc->balance)->toBe(0.0);
    expect($doc->isFullyPaid())->toBeTrue();
});

it('states the tendered amount and change given on an overpaid cash receipt, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();
    $invoice = printableInvoice($branch);

    // A genuine POS cash overpayment: settle what is owed, then record what
    // was actually handed over and the change returned from the drawer.
    app(PaymentService::class)->settleInvoice(
        $invoice,
        [['method' => 'cash', 'amount' => (float) $invoice->net_total]],
        confirmShortfall: true,
    );
    $invoice->update([
        'tendered_amount' => round((float) $invoice->net_total + 500, 2),
        'change_amount' => 500,
    ]);

    $html = printHtml($invoice->refresh(), $paper);

    expect($html)->toContain('Tendered')
        ->and($html)->toContain('Change given')
        ->and($html)->toContain(number_format(500, 2))
        ->and($html)->toContain(number_format((float) $invoice->tendered_amount, 2));
})->with(['a4', 'thermal80']);

it('omits the tendered/change rows when no cash change was returned, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();

    $html = printHtml(printableInvoice($branch), $paper);

    expect($html)->not->toContain('Tendered')
        ->and($html)->not->toContain('Change given');
})->with(['a4', 'thermal80']);

it('shows loyalty points for a member customer, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();

    $invoice = printableInvoice($branch);

    // Create loyalty transaction
    $program = LoyaltyProgram::create([
        'name' => 'Test Program',
        'base_earn_rate' => 1,
        'redemption_rate' => 100,
        'minimum_purchase_to_earn' => 0,
        'minimum_points_to_redeem' => 0,
        'is_active' => true,
    ]);

    $customer = $invoice->customer;
    $balance = CustomerLoyaltyBalance::create([
        'customer_id' => $customer->id,
        'program_id' => $program->id,
        'points_balance' => 100,
        'lifetime_points' => 100,
    ]);

    $type = LoyaltyTransactionType::where('code', 'earn')->first();
    LoyaltyPointTransaction::create([
        'customer_id' => $customer->id,
        'program_id' => $program->id,
        'invoice_id' => $invoice->id,
        'loyalty_transaction_type_id' => $type->id,
        'points' => 100,
        'balance_after' => 100,
        'expires_at' => now()->addDays(365)->toDateString(),
        'description' => 'Earned on invoice',
        'is_reversed' => false,
    ]);

    $html = printHtml($invoice->refresh(), $paper);

    expect($html)->toContain('Points earned')
        ->and($html)->toContain('100');
})->with(['a4', 'thermal80']);

it('hides loyalty section for walk-in customers, on both stocks', function (string $paper): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();

    $invoice = printableInvoice($branch);
    $invoice->update(['customer_id' => null]);

    $html = printHtml($invoice->refresh(), $paper);

    expect($html)->not->toContain('Points earned')
        ->and($html)->not->toContain('Points balance');
})->with(['a4', 'thermal80']);

it('refuses the print to a user who may not view the invoice', function (): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    $invoice = printableInvoice($branch);

    // The print is a second door onto the same record, so it enforces the same
    // rule — through InvoiceResource::canView(), not a restatement of it.
    $outsider = userWithPermissions('isms_products.access');
    $outsider->warehouses()->attach($branch->id);

    test()->actingAs($outsider)
        ->get(tenantUrl("/invoices/{$invoice->getKey()}/print/a4"))
        ->assertForbidden();
});

it('renders the preview and the print from one shared pair of layouts', function (): void {
    // Structural, deliberately. Comparing two rendered documents would only
    // prove that two fixtures happened to agree; comparing the VIEWS each call
    // site pulls in proves they cannot diverge in the first place. If someone
    // forks a "preview-only" copy of a layout, this fails immediately — which is
    // the failure the landlord would otherwise discover at the printer.
    $layoutsIn = function (string $path): array {
        preg_match_all("/invoices\.print\.([a-z0-9]+)/i", file_get_contents(resource_path($path)), $matches);

        return array_values(array_unique($matches[1]));
    };

    $print = $layoutsIn('views/invoices/print/document.blade.php');
    $preview = $layoutsIn('views/filament/central/tenant/invoice-preview.blade.php');

    sort($print);
    sort($preview);

    expect($print)->toBe(['a4', 'thermal80'])
        ->and($preview)->toBe($print);
});

it('embeds the shared layout verbatim in the printed document', function (string $paper, string $marker): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();

    $html = printHtml(printableInvoice($branch), $paper);

    // The layout is wrapped, not reimplemented: the chrome around it (toolbar,
    // @page, sheet) is the ONLY thing the print adds over the preview, and the
    // toolbar is print-hidden so it never reaches paper.
    expect($html)->toContain($marker)
        ->and($html)->toContain('class="sheet"')
        ->and($html)->toContain('toolbar no-print')
        ->and($html)->toContain('.no-print { display: none !important; }');
})->with([
    'A4' => ['a4', 'inv-a4'],
    '80mm' => ['thermal80', 'inv-80'],
]);

it('renders the sheet for the POS receipt modal without hijacking the print dialog', function (string $paper, string $marker): void {
    $branch = testBranch();
    test()->actingAs(printUser($branch));
    configurePrintBusiness();

    $invoice = printableInvoice($branch);

    // The plain print opens the browser dialog on arrival using iframe-based
    // printing so the counter just presses OK…
    expect(printHtml($invoice, $paper))->toContain('printDocument');

    // …but the same document asked for as a preview (embedded in the POS
    // receipt modal) must not — it paints in an iframe and the dialog would
    // fire every sale. The sheet itself is still rendered, so the cashier
    // sees the invoice before picking 80mm/A4.
    expect(previewHtml($invoice, $paper))->toContain($marker)
        ->and(previewHtml($invoice, $paper))->not->toContain('printDocument');
})->with([
    'A4' => ['a4', 'inv-a4'],
    '80mm' => ['thermal80', 'inv-80'],
]);

it('previews the worst-case sample on both stocks from those same layouts', function (): void {
    $business = InvoiceBusiness::fromSettings(['invoice' => printBusinessSettings()]);
    $doc = SampleInvoice::build($business);

    $a4 = view('invoices.print.a4', ['doc' => $doc])->render();
    $thermal = view('invoices.print.thermal80', ['doc' => $doc])->render();

    // Every hostile feature the schema allows has to survive the letterhead, on
    // both stocks — that is the whole point of previewing a worst case rather
    // than a two-line happy path.
    foreach ([$a4, $thermal] as $html) {
        // Case-folded: the 80mm layout shouts its title.
        expect(strtolower($html))->toContain('tax invoice');

        expect($html)->toContain($business->name)
            ->and($html)->toContain('Ranaweera Motors')
            // Mixed rates force the tax summary to group, and a zero-rated line
            // still has to be shown as zero-rated rather than omitted. The
            // leading space keeps " 8%" from matching inside "18%".
            ->and($html)->toContain('18%')
            ->and($html)->toContain(' 8%')
            ->and($html)->toContain(' 0%')
            // Three invoice-level discount sources, each named.
            ->and($html)->toContain('NEWYEAR25')
            ->and($html)->toContain('Loyalty points redeemed')
            ->and($html)->toContain('Invoice discount')
            // A line discounted to nothing is still a line on the document.
            ->and($html)->toContain('Microfibre Cloth (complimentary)')
            // A tender that must not be counted as settled, and says so.
            ->and($html)->toContain('Cheque')
            ->and($html)->toContain('(pending)')
            // Part-paid, so a balance is outstanding and stated. Asserted on the
            // figure rather than money(): the 80mm column is too narrow to
            // repeat the currency symbol on every row.
            ->and($html)->toContain(number_format($doc->balance, 2));
    }

    // The features only A4 has the width to carry: a bundle grouped under a
    // heading, and the payable spelled out in words.
    expect($a4)->toContain('Full Service Bundle')
        ->and($a4)->toContain('Amount in words')
        ->and($a4)->toContain($doc->amountInWords());

    expect($doc->balance)->toBeGreaterThan(0)
        ->and($doc->isSample)->toBeTrue();
})->group('preview');

it('prints invoice dates in dd/mm/yyyy and 24-hour time across layouts', function (): void {
    $business = InvoiceBusiness::fromSettings(['invoice' => printBusinessSettings()]);
    Carbon::setTestNow('2026-12-01 15:16:00');

    try {
        $doc = SampleInvoice::build($business);
        $views = [
            'invoices.print.a4',
            'invoices.print.thermal80',
            'invoices.print.template2.a4',
            'invoices.print.template2.thermal80',
            'invoices.print.template3.a4',
            'invoices.print.template3.thermal80',
            'invoices.print.custom.thermal80',
        ];

        foreach ($views as $view) {
            expect(view($view, ['doc' => $doc])->render())
                ->toContain('01/12/2026 15:16')
                ->not->toContain('01 Dec 2026')
                ->not->toContain('03:16 PM');
        }
    } finally {
        Carbon::setTestNow();
    }
});

it('prints the bill discount heading and total on every thermal invoice layout', function (): void {
    $business = InvoiceBusiness::fromSettings(['invoice' => printBusinessSettings()]);
    $doc = SampleInvoice::build($business);
    $views = [
        'invoices.print.thermal80',
        'invoices.print.template2.thermal80',
        'invoices.print.template3.thermal80',
    ];

    foreach ($views as $view) {
        $html = view($view, ['doc' => $doc, 'showDiscountDetails' => true])->render();

        expect($html)
            ->toContain('YOUR TOTAL DISCOUNT FOR THE BILL IS')
            ->toContain(number_format($doc->lineDiscountTotal + $doc->invoiceDiscountTotal, 2));

        if ($view === 'invoices.print.template3.thermal80') {
            expect($html)
                ->toContain('width:80%;box-sizing:border-box;margin:2mm auto;')
                ->toContain('font-weight:700;font-size:9px;">YOUR TOTAL DISCOUNT FOR THE BILL IS')
                ->toContain('font-weight:700;font-size:13px;">-');
        }
    }
});

it('keeps printed invoice barcodes compact on thermal and A4 bills', function (): void {
    $business = InvoiceBusiness::fromSettings(['invoice' => printBusinessSettings()]);
    $doc = SampleInvoice::build($business);
    $thermal = view('invoices.print.thermal80', ['doc' => $doc])->render();
    $a4 = view('invoices.print.a4', ['doc' => $doc])->render();
    $template3 = view('invoices.print.template3.thermal80', ['doc' => $doc])->render();

    // Bars 33.75 mm wide and 8 mm tall, as before, but 3 thermal dots a module
    // (0.375 mm) in code set C, with a quiet zone either side, so they scan.
    $sized = 'width:41.25mm;max-width:100%;height:8mm;';
    $number = InvoiceCode::barcode($doc->number);
    expect(strlen($number))->toBe(10)
        ->and($thermal)->toContain($sized)->toContain('aria-label="'.$number.'"')
        ->and($a4)->toContain($sized)
        ->and($template3)->toContain($sized)->not->toContain('preserveAspectRatio="none" fill="#000" style="display:block;width:34mm');
});

it('omits the Om symbol and invoice title from template3 thermal bills', function (): void {
    $business = InvoiceBusiness::fromSettings(['invoice' => printBusinessSettings()]);
    $doc = SampleInvoice::build($business);
    $html = view('invoices.print.template3.thermal80', ['doc' => $doc])->render();
    $metaPosition = strpos($html, '<span>No</span>');

    expect($metaPosition)->not->toBeFalse();

    $header = substr($html, 0, $metaPosition);

    expect($header)
        ->toContain('margin-top:1mm;font-size:12px;')
        ->toContain('style="font-size:12px;">Tel: ')
        ->toContain('grid-template-columns:repeat(2,minmax(0,1fr))')
        ->toContain('border-left:0.3mm solid #000;')
        ->toContain('.template3-meta > div > :last-child { font-weight:600; }')
        ->not->toContain('/images/file_000000006fe48211863cc2205d04ae68.png')
        ->not->toContain('alt="Om"')
        ->not->toContain('INVOICE')
        ->not->toContain('ॐ')
        ->not->toContain('border-top:1px dashed #000;');
});
