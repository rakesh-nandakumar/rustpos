<?php

require_once __DIR__.'/../Pos/SyncHelpers.php';

use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\ProductTrackingSettings;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Master Control → Inventory: a tenant may lock every product to one fixed
 * tracking shape (or leave it 'flexible', the default and today's existing
 * per-product behaviour). Product::booted()'s saving hook is the actual
 * guarantee — enforced regardless of write path — and ProductResource's form
 * visibility is the UX layer on top of it, tested separately below.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function ptsCatalogUser(): User
{
    return userWithPermissions('isms_products.access', 'isms_products.create', 'isms_products.edit');
}

function ptsBaseUnit(): UnitOfMeasure
{
    return UnitOfMeasure::firstOrCreate(['code' => 'EACH'], ['name' => 'Each', 'is_active' => true, 'sort_order' => 1]);
}

function ptsMainCategory(): MainCategory
{
    $department = Department::create(['name' => 'Tracking Dept '.uniqid(), 'is_active' => true]);

    return MainCategory::create(['name' => 'Tracking Test', 'sort_code' => 'TRK', 'department_id' => $department->id, 'is_active' => true]);
}

/**
 * What the product form needs filled in to save: the department and main
 * category it belongs to, and a base unit.
 *
 * @return array<string, mixed>
 */
function ptsFormBasics(string $name): array
{
    $category = ptsMainCategory();

    return [
        'name' => $name,
        'department_id' => $category->department_id,
        'main_category_id' => $category->id,
        'base_unit_id' => ptsBaseUnit()->id,
    ];
}

it('defaults every tenant to flexible, per-product tracking with no settings row change', function (): void {
    expect(app(ProductTrackingSettings::class)->mode())->toBe(ProductTrackingSettings::MODE_FLEXIBLE);
    expect(app(ProductTrackingSettings::class)->isFlexible())->toBeTrue();
    expect(app(ProductTrackingSettings::class)->forcedFlags())->toBeNull();
});

it('leaves a product exactly as submitted when the tenant is flexible', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'flexible']);

    $product = Product::create([
        'name' => 'Flexible Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => true,
        'is_serial_tracked' => true,
        'is_expiry_tracked' => true,
    ]);

    expect($product->is_batch_tracked)->toBeTrue();
    expect($product->is_serial_tracked)->toBeTrue();
    expect($product->is_expiry_tracked)->toBeTrue();
});

it('reads every product as the locked mode\'s shape, whatever the product itself says', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch_expiry']);

    expect(app(ProductTrackingSettings::class)->isFlexible())->toBeFalse();
    expect(app(ProductTrackingSettings::class)->forcedFlags())->toBe([
        'is_batch_tracked' => true,
        'is_serial_tracked' => false,
        'is_expiry_tracked' => true,
    ]);

    // A contradictory product (batch off, serial on) is read as the workspace's
    // locked shape — Master Control has the final say on how it is tracked.
    $product = Product::create([
        'name' => 'Pharmacy Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => false,
        'is_serial_tracked' => true,
        'is_expiry_tracked' => false,
    ]);

    expect($product->is_batch_tracked)->toBeTrue();
    expect($product->is_serial_tracked)->toBeFalse();
    expect($product->is_expiry_tracked)->toBeTrue();
    expect($product->refresh()->toArray())->toMatchArray(['is_batch_tracked' => true, 'is_serial_tracked' => false, 'is_expiry_tracked' => true]);
});

it('reads every product as no tracking at all under the "none" mode', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'none']);

    $product = Product::create([
        'name' => 'Simple Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => true,
        'is_serial_tracked' => true,
        'is_expiry_tracked' => true,
    ]);

    expect($product->is_batch_tracked)->toBeFalse();
    expect($product->is_serial_tracked)->toBeFalse();
    expect($product->is_expiry_tracked)->toBeFalse();
});

// ── The mode is an overlay: what a product holds is stored as set ──────────

function ptsStoredFlags(Product $product): array
{
    $row = DB::table('products')->where('id', $product->getKey())->first();

    return [(bool) $row->is_batch_tracked, (bool) $row->is_serial_tracked, (bool) $row->is_expiry_tracked];
}

function ptsUnifiedProduct(string $name = 'Overlay Widget'): Product
{
    return Product::create([
        'name' => $name,
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => false,
    ]);
}

it('stores what the product itself says and only reads it through a locked mode', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch']);

    $product = ptsUnifiedProduct();

    expect(ptsFlagsOf($product))->toBe([true, false, false]);
    expect(ptsStoredFlags($product))->toBe([false, false, false]);
    expect($product->ownTracking('is_batch_tracked'))->toBeFalse();

    // Saving the product does not write the mode onto it either.
    $product->update(['name' => 'Renamed Overlay Widget']);
    expect(ptsStoredFlags($product))->toBe([false, false, false]);
});

it('gives every product back exactly as set when the tenant returns to Custom', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch_expiry_serial']);

    $unified = ptsUnifiedProduct('Unified Widget');
    $batched = Product::create([
        'name' => 'Batched Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => true,
        'is_expiry_tracked' => true,
    ]);

    expect(ptsFlagsOf($unified->refresh()))->toBe([true, true, true]);
    expect(ptsFlagsOf($batched->refresh()))->toBe([true, true, true]);

    setTenantSettings(['inventory_tracking_mode' => 'flexible']);

    expect(ptsFlagsOf($unified->refresh()))->toBe([false, false, false]);
    expect(ptsFlagsOf($batched->refresh()))->toBe([true, false, true]);
});

it('does not touch a product\'s own tracking when it is edited under a locked mode', function (): void {
    $category = ptsMainCategory();
    $product = Product::create([
        'name' => 'Edited Widget',
        'sku' => 'TRK-'.uniqid(),
        'department_id' => $category->department_id,
        'main_category_id' => $category->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => true,
        'is_serial_tracked' => true,
        'is_expiry_tracked' => true,
    ]);

    setTenantSettings(['inventory_tracking_mode' => 'none']);
    $this->actingAs(ptsCatalogUser());

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->assertFormFieldHidden('is_batch_tracked')
        ->fillForm(['name' => 'Edited Widget Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($product->refresh()->name)->toBe('Edited Widget Renamed');
    expect(ptsStoredFlags($product))->toBe([true, true, true]);
    expect(ptsFlagsOf($product))->toBe([false, false, false]);
});

it('starts a product created under a locked mode as the shape it will be tracked as', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch_serial']);
    $this->actingAs(ptsCatalogUser());

    Livewire::test(CreateProduct::class)
        ->fillForm(ptsFormBasics('Started Widget'))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Started Widget')->firstOrFail();

    expect(ptsStoredFlags($product))->toBe([true, true, false]);
});

it('lays the locked shape over plain rows and raw SQL, which skip the model', function (): void {
    $product = ptsUnifiedProduct();
    $tracking = app(ProductTrackingSettings::class);

    // Custom: nothing is laid over anything.
    $rows = DB::table('products')->where('id', $product->getKey())->get(['id', 'is_batch_tracked', 'is_expiry_tracked']);
    $tracking->overlay($rows);
    expect((bool) $rows->first()->is_batch_tracked)->toBeFalse();
    expect($tracking->sqlFlag('p.is_batch_tracked', 'is_batch_tracked'))->toBe('p.is_batch_tracked');

    setTenantSettings(['inventory_tracking_mode' => 'batch_expiry']);

    $rows = DB::table('products')->where('id', $product->getKey())->get(['id', 'is_batch_tracked', 'is_expiry_tracked']);
    $tracking->overlay($rows);
    expect($rows->first()->is_batch_tracked)->toBeTrue();
    expect($rows->first()->is_expiry_tracked)->toBeTrue();
    expect($tracking->sqlFlag('p.is_batch_tracked', 'is_batch_tracked'))->toBe('1');
    expect($tracking->sqlFlag('p.is_serial_tracked', 'is_serial_tracked'))->toBe('0');
});

it('shows the till a product the way Master Control says it is tracked', function (): void {
    $product = ptsUnifiedProduct('Till Widget');
    $branch = testBranch();
    $this->actingAs(spCashier($branch, 'pos.access'));
    spOpenShift($branch);

    $sellsAsBatch = fn (): ?bool => collect(posProducts())->firstWhere('id', $product->getKey())['is_batch_tracked'] ?? null;

    expect($sellsAsBatch())->toBeFalse();

    setTenantSettings(['inventory_tracking_mode' => 'batch']);
    expect($sellsAsBatch())->toBeTrue();

    setTenantSettings(['inventory_tracking_mode' => 'flexible']);
    expect($sellsAsBatch())->toBeFalse();
});

it('hides the tracking toggles on the product form when the tenant is locked to a mode', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch_serial']);
    $this->actingAs(ptsCatalogUser());

    Livewire::test(CreateProduct::class)
        ->assertFormFieldHidden('is_batch_tracked')
        ->assertFormFieldHidden('is_serial_tracked')
        ->assertFormFieldHidden('is_expiry_tracked');
});

it('shows the tracking toggles on the product form when the tenant is flexible', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'flexible']);
    $this->actingAs(ptsCatalogUser());

    Livewire::test(CreateProduct::class)
        ->assertFormFieldVisible('is_batch_tracked');
});

it('saves a locked-mode product created through the Filament form with the forced flags', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch_expiry']);
    $this->actingAs(ptsCatalogUser());

    Livewire::test(CreateProduct::class)
        ->fillForm(ptsFormBasics('Pharmacy Item'))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Pharmacy Item')->firstOrFail();
    expect($product->is_batch_tracked)->toBeTrue();
    expect($product->is_serial_tracked)->toBeFalse();
    expect($product->is_expiry_tracked)->toBeTrue();
});

it('saves the inventory tracking mode from Master Control\'s Inventory tab', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));

    $tenant = Tenant::create([
        'name' => 'Acme Pharmacy',
        'slug' => 'acme-pharmacy-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->fillForm([
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'settings' => [
                'inventory' => ['tracking_mode' => 'batch_expiry'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tenant->refresh()->settingsRow->inventory_tracking_mode)->toBe('batch_expiry');
});

// ── "Custom": the landlord ticks which tracking types the business uses ─────
//
// `flexible` used to offer every combination of batch / serial / expiry to every
// business. Master Control can now narrow it: tick only the types the business
// actually uses, and the product form offers just those.

function ptsOffer(string ...$profiles): void
{
    setTenantSettings([
        'inventory_tracking_mode' => 'flexible',
        'inventory_allowed_modes' => array_values($profiles),
    ]);
}

function ptsFlagsOf(Product $product): array
{
    return [(bool) $product->is_batch_tracked, (bool) $product->is_serial_tracked, (bool) $product->is_expiry_tracked];
}

it('keeps the three toggles when every tracking type is ticked, as it always did', function (): void {
    ptsOffer('none', 'batch', 'batch_expiry', 'batch_serial', 'batch_expiry_serial');
    $this->actingAs(ptsCatalogUser());

    expect(app(ProductTrackingSettings::class)->isUnrestricted())->toBeTrue();

    Livewire::test(CreateProduct::class)
        ->assertFormFieldVisible('is_batch_tracked')
        ->assertFormFieldVisible('is_serial_tracked')
        ->assertFormFieldHidden('tracking_profile');
});

it('offers only the ticked tracking types on the product form, in one choice', function (): void {
    ptsOffer('batch_expiry', 'batch_serial');
    $this->actingAs(ptsCatalogUser());

    $tracking = app(ProductTrackingSettings::class);
    expect($tracking->isFlexible())->toBeTrue();
    expect($tracking->isUnrestricted())->toBeFalse();
    expect($tracking->allowedProfiles())->toBe(['batch_expiry', 'batch_serial']);

    Livewire::test(CreateProduct::class)
        ->assertFormFieldVisible('tracking_profile')
        ->assertFormFieldHidden('is_batch_tracked')
        ->assertFormFieldHidden('is_serial_tracked')
        ->assertFormFieldHidden('is_expiry_tracked')
        ->assertFormFieldExists('tracking_profile', fn (Select $field): bool => array_keys($field->getOptions()) === ['batch_expiry', 'batch_serial'])
        // The first type on offer is what a new product starts as.
        ->assertFormSet(['tracking_profile' => 'batch_expiry']);
});

it('saves the chosen tracking type as the three tracking flags', function (): void {
    ptsOffer('batch_expiry', 'batch_serial');
    $this->actingAs(ptsCatalogUser());

    Livewire::test(CreateProduct::class)
        ->fillForm(ptsFormBasics('Serial Widget') + ['tracking_profile' => 'batch_serial'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ptsFlagsOf(Product::where('name', 'Serial Widget')->firstOrFail()))->toBe([true, true, false]);
});

it('refuses a tracking type the business does not use', function (): void {
    ptsOffer('batch_expiry', 'batch_serial');
    $this->actingAs(ptsCatalogUser());

    Livewire::test(CreateProduct::class)
        ->fillForm(ptsFormBasics('Untracked Widget') + ['tracking_profile' => 'none'])
        ->call('create')
        ->assertHasFormErrors(['tracking_profile']);

    expect(Product::where('name', 'Untracked Widget')->exists())->toBeFalse();
});

it('can leave out "no tracking" so that no product is ever created without batches', function (): void {
    ptsOffer('batch', 'batch_expiry', 'batch_serial', 'batch_expiry_serial');
    $this->actingAs(ptsCatalogUser());

    $tracking = app(ProductTrackingSettings::class);
    expect($tracking->allows(false, false, false))->toBeFalse();
    expect($tracking->allows(true, false, false))->toBeTrue();

    Livewire::test(CreateProduct::class)
        ->assertFormFieldExists('tracking_profile', fn (Select $field): bool => ! array_key_exists('none', $field->getOptions()));

    // A write that skips the form lands on a batch type rather than on none.
    $product = Product::create([
        'name' => 'Imported Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => false,
    ]);

    expect(ptsFlagsOf($product))->toBe([true, false, false]);
});

it('treats a single ticked type as a locked mode', function (): void {
    ptsOffer('batch_serial');
    $this->actingAs(ptsCatalogUser());

    $tracking = app(ProductTrackingSettings::class);
    expect($tracking->isFlexible())->toBeFalse();
    expect($tracking->forcedFlags())->toBe(['is_batch_tracked' => true, 'is_serial_tracked' => true, 'is_expiry_tracked' => false]);

    Livewire::test(CreateProduct::class)
        ->assertFormFieldHidden('tracking_profile')
        ->assertFormFieldHidden('is_batch_tracked');

    $product = Product::create([
        'name' => 'Locked Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => false,
    ]);

    expect(ptsFlagsOf($product))->toBe([true, true, false]);
});

it('moves a write that names an unticked type to the closest ticked one, earlier type first on a tie', function (): void {
    ptsOffer('batch_expiry', 'batch_serial');

    $tracking = app(ProductTrackingSettings::class);

    // none is two switches from either; batch_expiry comes first.
    expect($tracking->nearestAllowed(false, false, false))->toBe('batch_expiry');
    expect($tracking->nearestAllowed(true, false, false))->toBe('batch_expiry');
    expect($tracking->nearestAllowed(true, true, true))->toBe('batch_expiry');
    expect($tracking->nearestAllowed(true, true, false))->toBe('batch_serial');
});

it('does not re-shape a product that predates the narrowing just because its name is edited', function (): void {
    $product = Product::create([
        'name' => 'Old Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => false,
    ]);

    ptsOffer('batch_expiry', 'batch_serial');

    $product->update(['name' => 'Renamed Widget']);

    expect(ptsFlagsOf($product->refresh()))->toBe([false, false, false]);
});

it('keeps an existing product\'s own tracking type selectable, flagged as no longer offered', function (): void {
    $category = ptsMainCategory();
    $product = Product::create([
        'name' => 'Old Widget',
        'sku' => 'TRK-'.uniqid(),
        'department_id' => $category->department_id,
        'main_category_id' => $category->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => false,
    ]);

    ptsOffer('batch_expiry', 'batch_serial');
    $this->actingAs(ptsCatalogUser());

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->assertFormSet(['tracking_profile' => 'none'])
        ->assertFormFieldExists('tracking_profile', fn (Select $field): bool => str_contains((string) ($field->getOptions()['none'] ?? ''), 'no longer offered'))
        ->fillForm(['name' => 'Renamed Widget'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(ptsFlagsOf($product->refresh()))->toBe([false, false, false]);
});

it('lets the product list flip only the tracking switches the business offers', function (): void {
    ptsOffer('batch', 'batch_expiry');
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.edit'));

    $product = Product::create([
        'name' => 'List Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => true,
    ]);

    $tracking = app(ProductTrackingSettings::class);
    expect($tracking->allowsToggling(true, false, false, 'is_expiry_tracked'))->toBeTrue();
    expect($tracking->allowsToggling(true, false, false, 'is_serial_tracked'))->toBeFalse();
    expect($tracking->allowsToggling(true, false, false, 'is_batch_tracked'))->toBeFalse();

    // Serial would leave the offered types: refused, nothing saved.
    Livewire::test(ListProducts::class)->call('toggleProductTracking', $product->getKey(), 'is_serial_tracked');
    expect(ptsFlagsOf($product->refresh()))->toBe([true, false, false]);

    // Expiry stays inside them: allowed.
    Livewire::test(ListProducts::class)->call('toggleProductTracking', $product->getKey(), 'is_expiry_tracked');
    expect(ptsFlagsOf($product->refresh()))->toBe([true, false, true]);
});

it('greys out the product card\'s tracking switches the business does not offer, and says why', function (): void {
    ptsOffer('batch', 'batch_expiry');
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.edit'));

    Product::create([
        'name' => 'Card Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
        'is_batch_tracked' => true,
    ]);

    // Serial and batch would leave the two offered types; expiry would not.
    Livewire::test(ListProducts::class)
        ->assertSee('this would leave a tracking type your business does not use');
});

it('says tracking is fixed on the product card when the workspace is locked to one type', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch_expiry']);
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.edit'));

    Product::create([
        'name' => 'Locked Card Widget',
        'sku' => 'TRK-'.uniqid(),
        'main_category_id' => ptsMainCategory()->id,
        'base_unit_id' => ptsBaseUnit()->id,
    ]);

    Livewire::test(ListProducts::class)->assertSee('Tracking is fixed for this workspace');
});

it('does not offer a serial or expiry switch on a product that is not batch-tracked', function (): void {
    $tracking = app(ProductTrackingSettings::class);

    expect($tracking->allowsToggling(false, false, false, 'is_serial_tracked'))->toBeFalse();
    expect($tracking->allowsToggling(false, false, false, 'is_expiry_tracked'))->toBeFalse();
    expect($tracking->allowsToggling(false, false, false, 'is_batch_tracked'))->toBeTrue();
    // Turning batch off takes serial and expiry with it - still a valid change.
    expect($tracking->allowsToggling(true, true, true, 'is_batch_tracked'))->toBeTrue();
});

it('freezes every product list switch under a locked mode', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch_expiry']);

    $tracking = app(ProductTrackingSettings::class);

    foreach (['is_batch_tracked', 'is_serial_tracked', 'is_expiry_tracked'] as $field) {
        expect($tracking->allowsToggling(true, false, true, $field))->toBeFalse();
    }
});

it('saves the tracking types ticked in Master Control\'s Inventory tab', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));

    $tenant = Tenant::create([
        'name' => 'Acme Mixed',
        'slug' => 'acme-mixed-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->fillForm([
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'settings' => ['inventory' => [
                'tracking_mode' => 'flexible',
                'allowed_modes' => ['batch_expiry', 'batch_serial'],
            ]],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $row = $tenant->refresh()->settingsRow;

    expect($row->inventory_tracking_mode)->toBe('flexible');
    expect($row->inventory_allowed_modes)->toBe(['batch_expiry', 'batch_serial']);
});

it('shows the tracking types to tick only while the mode is Custom', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));

    $tenant = Tenant::create([
        'name' => 'Acme Switch',
        'slug' => 'acme-switch-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->fillForm(['settings' => ['inventory' => ['tracking_mode' => 'flexible']]])
        ->assertFormFieldVisible('settings.inventory.allowed_modes')
        // Every type starts ticked, so a tenant that never narrows it is unchanged.
        ->assertFormSet(['settings.inventory.allowed_modes' => ['none', 'batch', 'batch_expiry', 'batch_serial', 'batch_expiry_serial']])
        ->fillForm(['settings' => ['inventory' => ['tracking_mode' => 'batch_expiry']]])
        ->assertFormFieldHidden('settings.inventory.allowed_modes');
});

it('refuses Custom tracking with no type ticked', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));

    $tenant = Tenant::create([
        'name' => 'Acme Empty',
        'slug' => 'acme-empty-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->fillForm([
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'settings' => ['inventory' => ['tracking_mode' => 'flexible', 'allowed_modes' => []]],
        ])
        ->call('save')
        ->assertHasFormErrors(['settings.inventory.allowed_modes']);

    // The section's own Save button skips the field rules, so the same
    // refusal is made where it persists.
    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->fillForm(['settings' => ['inventory' => ['tracking_mode' => 'flexible', 'allowed_modes' => []]]])
        ->call('saveSection', 'inventory')
        ->assertHasErrors(['data.settings.inventory.allowed_modes']);

    expect($tenant->refresh()->settingsRow?->inventory_allowed_modes)->toBeNull();
});
