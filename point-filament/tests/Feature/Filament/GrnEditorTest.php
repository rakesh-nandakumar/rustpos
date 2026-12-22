<?php

use App\Filament\Resources\GrnResource;
use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\GrnResource\Pages\EditGrn;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductUnit;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Inventory\Grn;
use App\Models\Inventory\ReturnGrn;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\ReturnGrnStatus;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use App\Services\GrnService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    $category = MainCategory::create(['name' => 'Editor category', 'sort_code' => 'EDT']);
    $this->product = Product::create(['name' => 'Editor shoes', 'sku' => 'EDITOR-001',
        'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => true, 'is_serial_tracked' => true]);
});

it('renders a full-width table and loads its Alpine editor on the create page', function (): void {
    $response = $this->get(tenantUrl('/app/grns/create'))->assertOk()->assertSee('data-grn-desk', false)
        ->assertSee('window.VellixGrnPricing = { calculate }', false);
    expect((new CreateGrn)->getMaxContentWidth())->toBe(Width::Full);
    expect($response->getContent())->not->toContain('wire:click="addDiscount');
});

it('shows PRN credits only when the supplier and branch have available eligible credit', function (): void {
    $supplier = Supplier::create([
        'name' => 'Credit supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $otherSupplier = Supplier::create([
        'name' => 'Other supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $otherBranch = testBranch(['name' => 'Other branch']);
    $prn = fn (array $attributes) => ReturnGrn::create(array_merge([
        'return_grn_number' => 'PRN-'.uniqid(), 'branch_id' => $this->branch->id,
        'supplier_id' => $supplier->id, 'return_grn_status_id' => ReturnGrnStatus::CONFIRMED,
        'credit_eligible' => true, 'total_cost' => 100,
    ], $attributes));
    $prn(['return_grn_status_id' => ReturnGrnStatus::DRAFT]);
    $prn(['credit_eligible' => false]);
    $prn(['supplier_id' => $otherSupplier->id]);
    $prn(['branch_id' => $otherBranch->id]);

    $form = Livewire::test(CreateGrn::class)
        ->assertDontSee('Apply available confirmed PRNs')
        ->set('data.supplier_id', $supplier->id)
        ->assertDontSee('Apply available confirmed PRNs')
        ->assertFormFieldEnabled('payment_type');

    $eligible = $prn([]);
    $item = $eligible->items()->create(['product_id' => $this->product->id, 'quantity' => 2, 'unit_cost' => 50, 'total_cost' => 100]);
    $form->call('$refresh')->assertSee('Apply available confirmed PRNs');
    $grn = Grn::create(['branch_id' => $this->branch->id, 'grn_number' => 'CREDIT-GRN', 'grn_status_id' => GrnStatus::DRAFT]);
    $allocation = $eligible->creditAllocations()->create(['grn_id' => $grn->id, 'amount' => 50]);
    $allocatedItem = $allocation->items()->create(['return_grn_item_id' => $item->id, 'quantity' => 1, 'amount' => 50]);
    $form->call('$refresh')->assertSee('Apply available confirmed PRNs');
    $allocation->update(['amount' => 100]);
    $allocatedItem->update(['quantity' => 2, 'amount' => 100]);
    $form->call('$refresh')->assertDontSee('Apply available confirmed PRNs');
    $form->set('data.supplier_id', null)->assertFormFieldDisabled('payment_type');
});

it('lets a draft remove a selected PRN that has become unavailable', function (): void {
    $this->product->update(['is_serial_tracked' => false]);
    $supplier = Supplier::create([
        'name' => 'Credit supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $this->product->update(['supplier_id' => $supplier->id]);
    $prn = ReturnGrn::create([
        'return_grn_number' => 'PRN-EXHAUSTED', 'branch_id' => $this->branch->id,
        'supplier_id' => $supplier->id, 'return_grn_status_id' => ReturnGrnStatus::CONFIRMED,
        'credit_eligible' => true, 'total_cost' => 100,
    ]);
    $grn = app(GrnService::class)->create(
        ['branch_id' => $this->branch->id, 'supplier_id' => $supplier->id,
            'prn_credit_details' => [['return_grn_id' => $prn->id, 'amount' => 100]]],
        [['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 100, 'sale_price' => 150]],
    );
    $otherGrn = Grn::create(['branch_id' => $this->branch->id, 'grn_number' => 'OTHER-GRN', 'grn_status_id' => GrnStatus::DRAFT]);
    $prn->creditAllocations()->create(['grn_id' => $otherGrn->id, 'amount' => 100]);

    Livewire::test(EditGrn::class, ['record' => $grn->id])
        ->assertDontSee('Apply available confirmed PRNs')
        ->assertSee('Selected credit unavailable')
        ->call('save')->assertHasNoFormErrors();
    expect($grn->refresh()->prn_credit_details)->toHaveCount(1);

    Livewire::test(EditGrn::class, ['record' => $grn->id])
        ->callAction(TestAction::make('clearUnavailablePrnCredits')->schemaComponent('unavailablePrnCredits'))
        ->assertDontSee('Selected credit unavailable')
        ->call('save')->assertHasNoFormErrors();
    expect($grn->refresh()->prn_credit_details)->toBe([]);
});

it('keeps approval credentials out of the GRN until requested and disables form autofill', function (): void {
    $html = $this->get(tenantUrl('/app/grns/create'))->assertOk()->getContent();

    expect($html)
        ->toMatch('/<template x-if="priceApprovalOpen">\s*<input[^>]*type="password"[^>]*autocomplete="new-password"/s')
        ->toMatch('/<input\b(?=[^>]*wire:model[^=]*="data\.reference")(?=[^>]*autocomplete="off")[^>]*>/s')
        ->toMatch('/<textarea\b(?=[^>]*wire:model[^=]*="data\.note")(?=[^>]*autocomplete="off")[^>]*>/s');
});

it('accepts client-created rows and discounts with deferred serial input', function (): void {
    Livewire::test(CreateGrn::class)
        ->set('data.branch_id', $this->branch->id)
        ->set('data.items', ['client-row' => [
            'product_id' => $this->product->id, 'quantity' => 2, 'free_quantity' => 1,
            'unit_cost' => 100, 'sale_price' => 200,
            'serial_numbers' => [['serial' => 'A'], ['serial' => 'B'], ['serial' => 'C']],
            'discounts' => [['_key' => 'local-line-discount', 'label' => 'Unit saving', 'scope' => 'unit', 'type' => 'fixed', 'value' => '10']],
        ]])
        ->set('data.discounts', [['_key' => 'local-bill-discount', 'label' => 'Cash saving', 'type' => 'fixed', 'value' => '30']])
        ->call('create')->assertHasNoFormErrors();
    $grn = Grn::firstOrFail();
    expect((float) $grn->net_total)->toBe(150.0);
    expect($grn->items->first()->serial_numbers)->toBe(['A', 'B', 'C']);
    expect($grn->discounts[0]['label'])->toBe('Cash saving');
    $this->get(tenantUrl('/app/grns/'.$grn->id.'/edit'))->assertOk()
        ->assertSee('data-grn-desk', false)->assertSee('window.VellixGrnPricing = { calculate }', false);
});

it('searches products by SKU without rendering the form or including another tenant', function (): void {
    $page = Livewire::test(CreateGrn::class);
    $options = $page->instance()->grnProductOptions('EDITOR-001', branchId: $this->branch->id);
    expect(array_column($options, 'id'))->toBe([$this->product->id]);
    expect($options[0]['is_serial_tracked'])->toBeTrue();
    $tenant = currentTestTenant();
    testTenant();
    $category = MainCategory::create(['name' => 'Other tenant', 'sort_code' => 'OTH']);
    $foreign = Product::create(['name' => 'Other shoes', 'sku' => 'EDITOR-OTHER', 'main_category_id' => $category->id]);
    app(CurrentContext::class)->setTenant($tenant);
    expect($page->instance()->grnProductOptions(ids: [$foreign->id], branchId: $this->branch->id))->toBe([]);
});

it('rejects product lookups without GRN create permission or outside the accessible branch', function (): void {
    $otherBranch = testBranch();
    $user = userWithPermissions('isms_grn.access', 'isms_grn.create');
    $user->warehouses()->attach($this->branch);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    expect(fn () => (new CreateGrn)->grnProductOptions(branchId: $otherBranch->id))->toThrow(HttpException::class);
    $this->actingAs(userWithPermissions('dashboard.access'));
    expect(fn () => (new CreateGrn)->grnProductOptions())->toThrow(HttpException::class);
});

it('finds a scanned code exactly: barcode, SKU, or a carton barcode with its size', function (): void {
    $this->product->update(['barcode' => '4790000000017']);
    $carton = UnitOfMeasure::create(['code' => 'GRNCTN', 'name' => 'Carton']);
    ProductUnit::create(['product_id' => $this->product->id, 'unit_id' => $carton->id, 'conversion_factor' => 12, 'barcode' => 'CTN-EDITOR']);
    // A look-alike that a loose search would also find.
    Product::create(['name' => 'Editor shoes deluxe', 'sku' => 'EDITOR-0017', 'barcode' => '4790000000017-9',
        'main_category_id' => $this->product->main_category_id, 'base_unit_id' => UnitOfMeasure::first()->id]);
    $page = Livewire::test(CreateGrn::class)->instance();

    $scan = fn (string $code, ?int $supplierId = null) => $page->grnScanProduct($code, $this->branch->id, $supplierId);
    expect($scan('4790000000017'))->toMatchArray(['ok' => true, 'quantity' => 1.0, 'unit' => null])
        ->and($scan('4790000000017')['product']['id'])->toBe($this->product->id)
        ->and($scan(' EDITOR-001 ')['product']['id'])->toBe($this->product->id)
        ->and($scan('CTN-EDITOR'))->toMatchArray(['ok' => true, 'quantity' => 12.0, 'unit' => 'Carton'])
        // Part of two products' codes: never a guess.
        ->and($scan('479000000001')['ok'])->toBeFalse()
        ->and($scan('479000000001')['message'])->toContain('part of the code of more than one product')
        ->and($scan('NO-SUCH-CODE')['message'])->toBe('No product has the barcode or code "NO-SUCH-CODE".');

    // Only products that are on.
    $this->product->update(['is_active' => false]);
    expect($scan('4790000000017')['message'])->toContain('is switched off');

    // Another workspace's codes are never found.
    $tenant = currentTestTenant();
    testTenant();
    $category = MainCategory::create(['name' => 'Other tenant', 'sort_code' => 'OTH']);
    Product::create(['name' => 'Other shoes', 'sku' => 'FOREIGN-1', 'barcode' => 'FOREIGN-BAR', 'main_category_id' => $category->id]);
    app(CurrentContext::class)->setTenant($tenant);
    expect($scan('FOREIGN-BAR')['ok'])->toBeFalse()->and($scan('FOREIGN-1')['ok'])->toBeFalse();

    $this->actingAs(userWithPermissions('dashboard.access'));
    expect(fn () => (new CreateGrn)->grnScanProduct('EDITOR-001'))->toThrow(HttpException::class);
});

it('finds the one product a legacy item code points to, as the till does', function (): void {
    $unit = UnitOfMeasure::first()->id;
    $make = fn (string $code): Product => Product::create(['name' => "Legacy {$code}", 'sku' => $code, 'barcode' => $code,
        'main_category_id' => $this->product->main_category_id, 'base_unit_id' => $unit]);
    $extra = $make('479600045283847');   // the printed EAN-13 with two digits after it
    $short = $make('692800183882');      // cut short of its check digit
    $upc = $make('072879068733');        // a UPC-A, scanned as EAN-13 with a leading 0
    $spaced = $make('CT 023');
    $make('9990001112223');
    $make('9990001112224');
    $page = Livewire::test(CreateGrn::class)->instance();
    $scan = fn (string $code, ?int $supplierId = null) => $page->grnScanProduct($code, $this->branch->id, $supplierId);

    expect($scan('4796000452838')['product']['id'])->toBe($extra->id)
        ->and($scan('6928001838825')['product']['id'])->toBe($short->id)
        ->and($scan('0072879068733')['product']['id'])->toBe($upc->id)
        ->and($scan('CT023')['product']['id'])->toBe($spaced->id)
        ->and($scan('ct 023')['product']['id'])->toBe($spaced->id)
        // Two products end in a digit the scan lacks: no guess.
        ->and($scan('999000111222')['ok'])->toBeFalse()
        // LIKE wildcards in a scan are only characters.
        ->and($scan('4796%')['ok'])->toBeFalse()
        ->and($scan('479_00045283847')['ok'])->toBeFalse();

    // Narrowed to the supplier's products first, then every
    // product, so another supplier's product is refused by name.
    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    $mine = Supplier::create(['name' => 'Legacy House', 'status_id' => $active]);
    $other = Supplier::create(['name' => 'Other House', 'status_id' => $active]);
    $short->update(['supplier_id' => $mine->id]);
    $extra->update(['supplier_id' => $other->id]);
    $make('69280018388251')->update(['supplier_id' => $other->id]);  // another product the scan is part of the code of
    expect($scan('6928001838825')['ok'])->toBeFalse()
        ->and($scan('6928001838825', $mine->id)['product']['id'])->toBe($short->id)
        ->and($scan('4796000452838', $mine->id)['message'])->toContain('is bought from Other House, not Legacy House');
});

it('takes the product from a label the shop printed', function (): void {
    $label = BarcodeLabel::create(['code' => 'LBL-GRN-1', 'product_id' => $this->product->id,
        'branch_id' => $this->branch->id, 'base_quantity' => 1]);
    $page = Livewire::test(CreateGrn::class)->instance();

    expect($page->grnScanProduct('LBL-GRN-1', $this->branch->id))->toMatchArray(['ok' => true, 'quantity' => 1.0])
        ->and($page->grnScanProduct('LBL-GRN-1', $this->branch->id)['product']['id'])->toBe($this->product->id);

    $label->update(['is_active' => false]);
    expect($page->grnScanProduct('LBL-GRN-1', $this->branch->id)['ok'])->toBeFalse();
});

it('offers only the GRN supplier\'s own products, whatever their category', function (): void {
    $cosmetics = Department::create(['name' => 'Cosmetics', 'is_active' => true]);
    $hardware = Department::create(['name' => 'Hardware', 'is_active' => true]);
    $perfumes = MainCategory::create(['name' => 'Perfumes', 'sort_code' => 'PRF', 'department_id' => $cosmetics->id, 'is_active' => true]);
    $tools = MainCategory::create(['name' => 'Tools', 'sort_code' => 'TOO', 'department_id' => $hardware->id, 'is_active' => true]);
    $mist = SubCategory::create(['name' => 'Mist', 'sort_code' => 'MIS', 'main_category_id' => $perfumes->id, 'department_id' => $cosmetics->id, 'is_active' => true]);
    $make = fn (string $sku, Department $department, MainCategory $main, ?SubCategory $sub = null): Product => Product::create([
        'name' => "Narrow {$sku}", 'sku' => $sku, 'barcode' => "BAR-{$sku}", 'department_id' => $department->id, 'main_category_id' => $main->id,
        'sub_category_id' => $sub?->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true,
    ]);
    $mistProduct = $make('N-MIST', $cosmetics, $perfumes, $mist);
    $perfume = $make('N-PERF', $cosmetics, $perfumes);
    $tool = $make('N-TOOL', $hardware, $tools);
    $make('N-FREE', $hardware, $tools);
    $carton = UnitOfMeasure::create(['code' => 'NCTN', 'name' => 'Carton']);
    ProductUnit::create(['product_id' => $tool->id, 'unit_id' => $carton->id, 'conversion_factor' => 6, 'barcode' => 'CTN-N-TOOL']);
    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    $perfumer = Supplier::create(['name' => 'Perfume House', 'status_id' => $active]);
    $toolman = Supplier::create(['name' => 'Tool House', 'status_id' => $active]);
    $mistProduct->update(['supplier_id' => $perfumer->id]);
    $perfume->update(['supplier_id' => $perfumer->id]);
    $tool->update(['supplier_id' => $toolman->id]);
    $unset = Supplier::create(['name' => 'Not set up', 'status_id' => $active]);

    $page = Livewire::test(CreateGrn::class)->instance();
    $catalogue = fn (?int $supplierId = null): array => collect($page->grnCatalogue($supplierId)['products'])
        ->filter(fn (array $p): bool => str_starts_with($p['sku'], 'N-'))->pluck('sku')->sort()->values()->all();
    $skus = fn (?int $supplierId = null): array => collect($page->grnProductOptions('Narrow', [], $this->branch->id, $supplierId))->pluck('sku')->sort()->values()->all();

    // The list the editor searches and scans in the browser, as the POS does.
    expect($catalogue())->toBe(['N-FREE', 'N-MIST', 'N-PERF', 'N-TOOL'])
        // Not another supplier's, and not one with no supplier set.
        ->and($catalogue($perfumer->id))->toBe(['N-MIST', 'N-PERF'])
        ->and($catalogue($unset->id))->toBe([])
        ->and($skus($perfumer->id))->toBe(['N-MIST', 'N-PERF'])
        ->and($skus())->toBe(['N-FREE', 'N-MIST', 'N-PERF', 'N-TOOL']);

    // What the browser needs to match a scan exactly: barcode, SKU and a carton's code with its size.
    $entry = collect($page->grnCatalogue()['products'])->firstWhere('sku', 'N-TOOL');
    expect($entry)->toMatchArray(['barcode' => 'BAR-N-TOOL', 'codes' => [['code' => 'CTN-N-TOOL', 'factor' => 6.0, 'unit' => 'Carton']]])
        ->and($entry)->not->toHaveKey('unit_cost');

    // A scan of another supplier's product is refused, saying whose it is.
    expect($page->grnScanProduct('BAR-N-TOOL', $this->branch->id, $perfumer->id))
        ->toMatchArray(['ok' => false, 'reason' => 'supplier', 'message' => '"Narrow N-TOOL" is bought from Tool House, not Perfume House. Choose Tool House for this GRN, or add the goods from Perfume House as a separate product.'])
        ->and($page->grnScanProduct('BAR-N-PERF', $this->branch->id, $perfumer->id)['ok'])->toBeTrue()
        // So is one with no supplier, and the filter-only supplier refuses the same way.
        ->and($page->grnScanProduct('BAR-N-FREE', $this->branch->id, $perfumer->id))->toMatchArray(['ok' => false, 'reason' => 'supplier'])
        ->and($page->grnScanProduct('BAR-N-FREE', $this->branch->id, $perfumer->id)['message'])->toContain('has no supplier set')
        ->and($page->grnScanProduct('BAR-N-TOOL', $this->branch->id, null, $perfumer->id))->toMatchArray(['ok' => false, 'reason' => 'supplier'])
        ->and($page->grnScanProduct('BAR-N-FREE', $this->branch->id)['ok'])->toBeTrue();

    // The form refuses to save them too; without a supplier anything goes.
    $lines = [['product_id' => Product::where('sku', 'N-FREE')->value('id'), 'quantity' => 1, 'sale_price' => 10]];
    expect(fn () => GrnResource::assertPricingValid(['supplier_id' => $perfumer->id, 'items' => $lines]))
        ->toThrow(ValidationException::class, 'has no supplier set');

    $this->actingAs(userWithPermissions('dashboard.access'));
    expect(fn () => (new CreateGrn)->grnCatalogue())->toThrow(HttpException::class);
});

it('keeps the supplier and category filters in step with each other', function (): void {
    $status = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    $make = function (string $name) use ($status): array {
        $supplier = Supplier::create(['name' => "{$name} supplier", 'status_id' => $status]);
        $department = Department::create(['name' => "{$name} department", 'sort_code' => "D{$name}", 'is_active' => true]);
        $main = MainCategory::create(['name' => "{$name} main", 'sort_code' => "M{$name}", 'department_id' => $department->id]);
        $sub = SubCategory::create(['name' => "{$name} sub", 'sort_code' => "S{$name}", 'main_category_id' => $main->id, 'department_id' => $department->id]);
        Product::create(['name' => "{$name} product", 'sku' => "FILTER-{$name}", 'supplier_id' => $supplier->id,
            'department_id' => $department->id, 'main_category_id' => $main->id, 'sub_category_id' => $sub->id,
            'base_unit_id' => UnitOfMeasure::first()->id]);

        return compact('supplier', 'department', 'main', 'sub');
    };
    [$a, $b] = [$make('A'), $make('B')];
    $offered = fn ($form, string $field): array => array_keys($form->instance()->form->getFlatFields()[$field]->getOptions());

    $form = Livewire::test(CreateGrn::class)->set('data.supplier_id', $a['supplier']->id);
    expect($offered($form, 'filter_department_id'))->toBe([$a['department']->id])
        ->and($offered($form, 'filter_sub_category_id'))->toBe([$a['sub']->id]);

    // A sub category narrows the others and fills in its parents.
    $form = Livewire::test(CreateGrn::class)->set('data.filter_sub_category_id', $b['sub']->id)
        ->assertSet('data.filter_main_category_id', $b['main']->id)
        ->assertSet('data.filter_department_id', $b['department']->id);
    expect($offered($form, 'supplier_id'))->toBe([$b['supplier']->id]);

    // A supplier with nothing in them clears them.
    $form->set('data.supplier_id', $a['supplier']->id)
        ->assertSet('data.filter_department_id', null)
        ->assertSet('data.filter_main_category_id', null)
        ->assertSet('data.filter_sub_category_id', null);
});

it('always offers a supplier filter, filter-only for an account without supplier access', function (): void {
    Livewire::test(CreateGrn::class)
        ->assertFormFieldVisible('supplier_id')
        ->assertFormFieldHidden('filter_supplier_id');

    $user = userWithPermissions('isms_grn.access', 'isms_grn.create');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);

    Livewire::test(CreateGrn::class)
        ->assertFormFieldHidden('supplier_id')
        ->assertFormFieldVisible('filter_supplier_id');
});
