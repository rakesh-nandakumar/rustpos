<?php

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductUnit;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Services\BarcodeSlots;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The product form's "Free codes" window: a series' codes grouped into slots,
 * one supplier's run each, with the codes still free in and after them - as
 * at VISVAM TRADERS, where LANSAN has VGW911-917, AL ARABIC VGW920-923 and
 * JAYASIRI FLOWERS VGW930-946, each next supplier starting on a round ten.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $this->unit = UnitOfMeasure::firstOrCreate(['code' => 'EACH'], ['name' => 'Each', 'is_active' => true, 'sort_order' => 1]);
    $this->department = Department::create(['name' => 'General', 'is_active' => true]);
    $this->gifts = MainCategory::create(['name' => 'Gift Range', 'sort_code' => 'GIFTR', 'department_id' => $this->department->id, 'is_active' => true]);
    $this->glass = SubCategory::create(['main_category_id' => $this->gifts->id, 'department_id' => $this->department->id, 'name' => 'Glassware', 'sort_code' => 'GLASS', 'is_active' => true]);

    foreach (['geethanjali' => 'GEETHANJALI PLASTIC', 'lansan' => 'LANSAN', 'alArabic' => 'AL ARABIC', 'jayasiri' => 'JAYASIRI FLOWERS', 'suguna' => 'SUGUNA'] as $key => $name) {
        $this->{$key} = Supplier::create(['name' => $name, 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    }
});

/** A product carrying a code as its barcode and SKU, as the VISVAM import leaves it. */
function slotProduct(string $code, ?Supplier $supplier, array $attributes = []): Product
{
    return Product::create($attributes + [
        'name' => "Item {$code}",
        'sku' => $code,
        'barcode' => $code,
        'main_category_id' => MainCategory::where('sort_code', 'GIFTR')->value('id'),
        'sub_category_id' => SubCategory::where('sort_code', 'GLASS')->value('id'),
        'supplier_id' => $supplier?->id,
        'base_unit_id' => UnitOfMeasure::where('code', 'EACH')->value('id'),
    ]);
}

/** VISVAM's VGW910-950, as it is on file. */
function visvamGlassSlots(object $test): void
{
    slotProduct('VGW910', $test->geethanjali);

    foreach (range(911, 917) as $number) {
        slotProduct("VGW{$number}", $test->lansan);
    }

    foreach ([920, 921, 923] as $number) {
        slotProduct("VGW{$number}", $test->alArabic);
    }

    foreach (range(930, 946) as $number) {
        slotProduct("VGW{$number}", $test->jayasiri);
    }

    slotProduct('VGW950', $test->suguna);
}

/** @return array<string, array{range: string, supplier: string, free: string, codes: list<string>}> */
function slotsByRange(array $series): array
{
    return collect($series['slots'])->mapWithKeys(fn (array $slot): array => [$slot['range'] => [
        'supplier' => $slot['supplier'],
        'used' => $slot['used'],
        'free' => $slot['free'],
        'codes' => $slot['codes'],
    ]])->all();
}

it('splits a series into one slot per supplier run, each with the codes free in and after it', function (): void {
    visvamGlassSlots($this);

    $series = app(BarcodeSlots::class)->slots('vgw');

    expect(slotsByRange($series))->toBe([
        'VGW910' => ['supplier' => 'GEETHANJALI PLASTIC', 'used' => 1, 'free' => '', 'codes' => []],
        'VGW911–917' => ['supplier' => 'LANSAN', 'used' => 7, 'free' => 'VGW918–919', 'codes' => ['VGW918', 'VGW919']],
        'VGW920–923' => ['supplier' => 'AL ARABIC', 'used' => 3, 'free' => 'VGW922, VGW924–929', 'codes' => ['VGW922', 'VGW924', 'VGW925', 'VGW926', 'VGW927', 'VGW928', 'VGW929']],
        'VGW930–946' => ['supplier' => 'JAYASIRI FLOWERS', 'used' => 17, 'free' => 'VGW947–949', 'codes' => ['VGW947', 'VGW948', 'VGW949']],
        // The top of the series keeps the rest of its ten...
        'VGW950' => ['supplier' => 'SUGUNA', 'used' => 1, 'free' => 'VGW951–959', 'codes' => ['VGW951', 'VGW952', 'VGW953', 'VGW954', 'VGW955', 'VGW956', 'VGW957', 'VGW958', 'VGW959']],
    ])
        // ...and a new slot starts on the next round ten.
        ->and($series['new'])->toBe(['range' => 'VGW960–969', 'first' => 'VGW960'])
        ->and($series['used'])->toBe(29)
        ->and($series['top'])->toBe('VGW950')
        ->and($series['strays'])->toBe([]);
});

it('counts every code in use - a deleted product\'s, a SKU, a pack barcode - and lets another supplier\'s code end a slot', function (): void {
    foreach ([920, 921, 923] as $number) {
        slotProduct("VGW{$number}", $this->alArabic);
    }

    slotProduct('VGW922', $this->alArabic)->delete();
    ProductUnit::create(['product_id' => slotProduct('VGW900', $this->lansan)->id, 'unit_id' => $this->unit->id, 'conversion_factor' => 12, 'barcode' => 'VGW924']);
    slotProduct('4792154291507', $this->alArabic, ['sku' => 'vgw925']);
    slotProduct('VGW927', $this->suguna);

    $slots = slotsByRange(app(BarcodeSlots::class)->slots('VGW'));

    expect(array_keys($slots))->toBe(['VGW900', 'VGW920–923', 'VGW924', 'VGW925', 'VGW927'])
        ->and($slots['VGW900']['free'])->toBe('VGW901–919')
        ->and($slots['VGW920–923']['free'])->toBe('')
        // A pack of LANSAN's sits between, so 924 is a slot of its own.
        ->and($slots['VGW924']['supplier'])->toBe('LANSAN')
        ->and($slots['VGW925']['supplier'])->toBe('AL ARABIC')
        ->and($slots['VGW925']['free'])->toBe('VGW926')
        ->and($slots['VGW927']['free'])->toBe('VGW928–929')
        ->and(app(BarcodeSlots::class)->isFree('VGW922'))->toBeFalse()
        ->and(app(BarcodeSlots::class)->isFree('VGW 926'))->toBeTrue()
        ->and(app(BarcodeSlots::class)->isFree('4792154291508'))->toBeFalse();
});

it('leaves a lone stray far above the series out of the slots, and starts the new slot below it', function (): void {
    slotProduct('VGW10', $this->alArabic);
    slotProduct('VGW11', $this->alArabic);
    slotProduct('VGW25', $this->alArabic);
    slotProduct('VGW5000', $this->suguna);

    $series = app(BarcodeSlots::class)->slots('VGW');

    // VGW25 is more than a slot's gap past VGW11: a second slot.
    expect(array_keys(slotsByRange($series)))->toBe(['VGW10–11', 'VGW25'])
        ->and(slotsByRange($series)['VGW10–11']['free'])->toBe('VGW12–24')
        ->and($series['strays'])->toBe(['VGW5000'])
        ->and($series['top'])->toBe('VGW25')
        ->and($series['new'])->toBe(['range' => 'VGW30–39', 'first' => 'VGW30']);
});

it('writes free codes the way their slot writes its own', function (): void {
    slotProduct('CT 1220', $this->lansan);
    slotProduct('CT 1221', $this->lansan);
    slotProduct('ET05436', $this->jayasiri);

    expect(slotsByRange(app(BarcodeSlots::class)->slots('CT'))['CT 1220–1221']['free'])->toBe('CT 1222–1229')
        ->and(app(BarcodeSlots::class)->slots('CT')['new'])->toBe(['range' => 'CT 1230–1239', 'first' => 'CT 1230'])
        ->and(slotsByRange(app(BarcodeSlots::class)->slots('ET'))['ET05436']['codes'])->toBe(['ET05437', 'ET05438', 'ET05439'])
        ->and(app(BarcodeSlots::class)->slots('LBL'))->toBeNull();
});

it('finds slots by series, by the start of a code and by supplier name', function (): void {
    visvamGlassSlots($this);
    slotProduct('VGR5', $this->jayasiri);
    slotProduct('4792154291507', $this->suguna);

    $lookup = app(BarcodeSlots::class);
    $ranges = fn (array $found): array => collect($found['results'])->mapWithKeys(fn (array $series): array => [$series['prefix'] => array_column($series['slots'], 'range')])->all();

    // Nothing typed, or letters only starting some series: the series to pick from.
    expect($lookup->lookup('')['series'])->toBe([['prefix' => 'VGW', 'codes' => 29], ['prefix' => 'VGR', 'codes' => 1]])
        ->and(array_column($lookup->lookup('vg')['series'], 'prefix'))->toBe(['VGW', 'VGR'])
        // A series: its slots with room (GEETHANJALI's full one left out)...
        ->and($ranges($lookup->lookup('VGW')))->toBe(['VGW' => ['VGW911–917', 'VGW920–923', 'VGW930–946', 'VGW950']])
        ->and($ranges($lookup->lookup('VGW', roomOnly: false)))->toBe(['VGW' => ['VGW910', 'VGW911–917', 'VGW920–923', 'VGW930–946', 'VGW950']])
        // ...one supplier's...
        ->and($ranges($lookup->lookup('VGW', $this->alArabic->id)))->toBe(['VGW' => ['VGW920–923']])
        // ...those reaching a code begun with VGW92 (AL ARABIC's runs to 929)...
        ->and($ranges($lookup->lookup('vgw92')))->toBe(['VGW' => ['VGW920–923']])
        // ...or a supplier's, by name, in every series they have codes in.
        ->and($ranges($lookup->lookup('jayasiri')))->toBe(['VGW' => ['VGW930–946'], 'VGR' => ['VGR5']])
        ->and($ranges($lookup->lookup('VGW jaya')))->toBe(['VGW' => ['VGW930–946']])
        ->and($lookup->lookup('VGW jaya', $this->alArabic->id)['results'][0]['slots'][0]['supplier'])->toBe('JAYASIRI FLOWERS')
        ->and($lookup->lookup('nobody')['message'])->toBe('No series or supplier matches "nobody".')
        ->and($lookup->lookup('VGW77')['results'][0]['empty'])->toBe('No slot reaches VGW77.')
        // Without access to suppliers, a name finds nothing.
        ->and($lookup->lookup('jayasiri', byName: false)['message'])->toBe('No series matches "jayasiri".');
});

it('opens Free codes on the product\'s series and supplier and puts the clicked code in the Barcode box', function (): void {
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create', 'isms_suppliers.access'));
    visvamGlassSlots($this);

    $page = Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Opal glass bowl',
            'supplier_id' => $this->alArabic->id,
            'department_id' => $this->department->id,
            'main_category_id' => $this->gifts->id,
            'sub_category_id' => $this->glass->id,
            'base_unit_id' => $this->unit->id,
        ])
        ->mountAction(TestAction::make('freeCodes')->schemaComponent('barcode'))
        ->assertActionDataSet(['search' => 'VGW', 'product_supplier_id' => $this->alArabic->id, 'mine' => true, 'room' => true])
        ->assertMountedActionModalSee(['VGW920–923', 'AL ARABIC', 'VGW924', 'VGW960–969'])
        ->assertMountedActionModalDontSee('JAYASIRI FLOWERS')
        ->setActionData(['mine' => false])
        ->assertMountedActionModalSee(['JAYASIRI FLOWERS', 'VGW947']);

    // A code in use - another tab may have just taken it - is refused.
    $page->setActionData(['code' => 'VGW921'])->callMountedAction()->assertHasActionErrors(['code']);

    $page->setActionData(['code' => 'VGW924'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertFormSet(['barcode' => 'VGW924'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'Opal glass bowl')->value('barcode'))->toBe('VGW924');
});

it('keeps supplier names out of Free codes for whoever may not see suppliers', function (): void {
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create'));
    visvamGlassSlots($this);

    Livewire::test(CreateProduct::class)
        ->fillForm(['department_id' => $this->department->id, 'main_category_id' => $this->gifts->id, 'sub_category_id' => $this->glass->id])
        ->mountAction(TestAction::make('freeCodes')->schemaComponent('barcode'))
        ->assertActionDataSet(['search' => 'VGW', 'product_supplier_id' => null, 'mine' => false])
        ->assertMountedActionModalSee(['VGW920–923', 'VGW924'])
        ->assertMountedActionModalDontSee(['AL ARABIC', 'JAYASIRI FLOWERS']);
});

it('asks for the supplier first and the barcode last, after the categories, unit and tracking', function (): void {
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create', 'isms_suppliers.access'));

    $fields = array_keys(Livewire::test(CreateProduct::class)->instance()->form->getFlatFields(withHidden: true));
    $order = array_values(array_intersect($fields, ['name', 'supplier_id', 'department_id', 'main_category_id', 'sub_category_id', 'base_unit_id', 'is_batch_tracked', 'is_expiry_tracked', 'barcode']));

    expect($order)->toBe(['name', 'supplier_id', 'department_id', 'main_category_id', 'sub_category_id', 'base_unit_id', 'is_batch_tracked', 'is_expiry_tracked', 'barcode']);
});
