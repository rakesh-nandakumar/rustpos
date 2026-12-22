<?php

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\UnitOfMeasureResource\Pages\CreateUnitOfMeasure;
use App\Filament\Resources\UnitOfMeasureResource\Pages\EditUnitOfMeasure;
use App\Filament\Resources\UnitOfMeasureResource\Pages\ListUnitOfMeasures;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Lookups\UnitOfMeasure;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The unit of measure master and the tracking defaults it carries.
 *
 * The contract these tests exist to pin down: a unit's defaults are a PREFILL
 * TEMPLATE for the product form and nothing more. They fill the toggles in
 * when a base unit is chosen, the operator may then contradict every one of
 * them, and the product's own flags are what actually get saved and used.
 * Editing a unit never reaches back into products that already exist.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('blocks the unit list without isms_units.access', function (): void {
    $user = userWithPermissions('dashboard.access');

    $this->actingAs($user)
        ->get(tenantUrl('/app/unit-of-measures'))
        ->assertForbidden();
});

it('renders the unit list for a permitted user', function (): void {
    $user = userWithPermissions('isms_units.access');

    $this->actingAs($user)->get(tenantUrl('/app/unit-of-measures'))->assertOk();
});

it('seeds discrete units as batch-tracked by default and divisible ones as not', function (): void {
    $batched = ['EACH', 'BOX', 'PAIR', 'SET'];
    $unbatched = ['KG', 'LTR', 'ML', 'MTR'];

    foreach ($batched as $code) {
        expect(UnitOfMeasure::findByCode($code)->default_is_batch_tracked)
            ->toBeTrue("{$code} should default to batch-tracked");
    }

    foreach ($unbatched as $code) {
        expect(UnitOfMeasure::findByCode($code)->default_is_batch_tracked)
            ->toBeFalse("{$code} should not default to batch-tracked");
    }

    // Serial and expiry are opt-in per product everywhere.
    foreach (array_merge($batched, $unbatched) as $code) {
        $unit = UnitOfMeasure::findByCode($code);
        expect($unit->default_is_serial_tracked)->toBeFalse();
        expect($unit->default_is_expiry_tracked)->toBeFalse();
    }
});

it('creates a unit with its own tracking defaults, upcasing the code', function (): void {
    $user = userWithPermissions('isms_units.access', 'isms_units.create');
    $this->actingAs($user);

    Livewire::test(CreateUnitOfMeasure::class)
        ->fillForm([
            'code' => 'drum',
            'name' => 'Drum',
            'is_fractional' => false,
            'default_is_batch_tracked' => true,
            'default_is_serial_tracked' => true,
            'sort_order' => 80,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $unit = UnitOfMeasure::findByCode('DRUM');

    expect($unit)->not->toBeNull();
    expect($unit->trackingDefaults())->toBe([
        'is_batch_tracked' => true,
        'is_serial_tracked' => true,
        'is_expiry_tracked' => false,
    ]);
    expect(AuditLogModel::where('action', 'unit_of_measure.created')->where('subject_id', $unit->id)->exists())->toBeTrue();
});

it('refuses to store expiry tracking on a unit that is not batch-tracked', function (): void {
    // Expiry only means anything alongside batch tracking — GrnService demands
    // a date only when both are set, so the template must not describe a
    // combination a product could never be saved in.
    $unit = UnitOfMeasure::create([
        'code' => 'CRATE',
        'name' => 'Crate',
        'default_is_batch_tracked' => false,
        'default_is_expiry_tracked' => true,
    ]);

    expect($unit->fresh()->default_is_expiry_tracked)->toBeFalse();
    expect($unit->trackingDefaults()['is_expiry_tracked'])->toBeFalse();
});

it('audits an edit to a unit and leaves existing products alone', function (): void {
    $user = userWithPermissions('isms_units.access', 'isms_units.edit');
    $this->actingAs($user);

    $kg = UnitOfMeasure::findByCode('KG');
    $main = MainCategory::create(['name' => 'Produce', 'sort_code' => 'PRD', 'is_active' => true]);

    // A product saved while KG defaulted to unbatched.
    $product = Product::create([
        'name' => 'Loose Rice',
        'sku' => 'PRD-GEN-001',
        'main_category_id' => $main->id,
        'base_unit_id' => $kg->id,
        'is_batch_tracked' => false,
    ]);

    Livewire::test(EditUnitOfMeasure::class, ['record' => $kg->getRouteKey()])
        ->fillForm(['default_is_batch_tracked' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($kg->fresh()->default_is_batch_tracked)->toBeTrue();

    // The template moved; the product did not. Changing a default must never
    // silently re-key how stock already on the shelf is tracked.
    expect($product->fresh()->is_batch_tracked)->toBeFalse();

    expect(AuditLogModel::where('action', 'unit_of_measure.updated')->where('subject_id', $kg->id)->exists())->toBeTrue();
});

it('deletes and restores a unit that products still measure in, without disturbing them', function (): void {
    $user = userWithPermissions('isms_units.access', 'isms_units.delete');
    $this->actingAs($user);

    $each = UnitOfMeasure::findByCode('EACH');
    $main = MainCategory::create(['name' => 'Grocery', 'sort_code' => 'GRC', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Tinned Fish',
        'sku' => 'GRC-GEN-001',
        'main_category_id' => $main->id,
        'base_unit_id' => $each->id,
    ]);

    expect($each->products()->exists())->toBeTrue();

    // In-use is no longer a reason to refuse deletion — it's a soft delete,
    // so the product keeps resolving its base unit via ->withTrashed(); the
    // unit just stops being offered on new products.
    Livewire::test(ListUnitOfMeasures::class)
        ->callTableAction('delete', $each)
        ->assertHasNoTableActionErrors();

    expect($each->refresh()->trashed())->toBeTrue();
    expect($product->refresh()->baseUnit)->not->toBeNull();
    expect(AuditLogModel::where('action', 'unit_of_measure.deleted')->where('subject_id', $each->id)->exists())->toBeTrue();

    Livewire::test(ListUnitOfMeasures::class)
        ->callTableAction('restore', $each)
        ->assertHasNoTableActionErrors();

    expect($each->refresh()->trashed())->toBeFalse();
    expect(AuditLogModel::where('action', 'unit_of_measure.restored')->where('subject_id', $each->id)->exists())->toBeTrue();
});

it('resolves prefill defaults by id and returns null for an unknown unit', function (): void {
    $each = UnitOfMeasure::findByCode('EACH');
    $kg = UnitOfMeasure::findByCode('KG');

    expect(UnitOfMeasure::trackingDefaultsFor($each->id))->toBe([
        'is_batch_tracked' => true,
        'is_serial_tracked' => false,
        'is_expiry_tracked' => false,
    ]);
    expect(UnitOfMeasure::trackingDefaultsFor($kg->id)['is_batch_tracked'])->toBeFalse();

    // Null means "leave the form alone", not "switch everything off".
    expect(UnitOfMeasure::trackingDefaultsFor(null))->toBeNull();
    expect(UnitOfMeasure::trackingDefaultsFor(999999))->toBeNull();
});

it('prefills the product tracking toggles from the chosen base unit', function (): void {
    $user = userWithPermissions('isms_products.access', 'isms_products.create');
    $this->actingAs($user);

    $kg = UnitOfMeasure::findByCode('KG');
    $each = UnitOfMeasure::findByCode('EACH');

    Livewire::test(CreateProduct::class)
        // KG is unbatched, so picking it turns the form's default off.
        ->fillForm(['base_unit_id' => $kg->id])
        ->assertFormSet(['is_batch_tracked' => false])
        // Switching to a discrete unit turns it back on.
        ->fillForm(['base_unit_id' => $each->id])
        ->assertFormSet(['is_batch_tracked' => true]);
});

it('lets the product override the unit default, and saves the product value', function (): void {
    $user = userWithPermissions('isms_products.access', 'isms_products.create');
    $this->actingAs($user);

    $each = UnitOfMeasure::findByCode('EACH');
    $main = MainCategory::create(['name' => 'Bulk', 'sort_code' => 'BLK', 'is_active' => true]);

    Livewire::test(CreateProduct::class)
        ->fillForm(['name' => 'Contradiction', 'main_category_id' => $main->id, 'base_unit_id' => $each->id])
        // Prefilled on from EACH...
        ->assertFormSet(['is_batch_tracked' => true])
        // ...and deliberately contradicted.
        ->fillForm(['is_batch_tracked' => false])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Contradiction')->firstOrFail();

    // The product wins. Nothing re-reads the unit's template afterwards.
    expect($product->is_batch_tracked)->toBeFalse();
    expect($product->base_unit_id)->toBe($each->id);
    expect($each->fresh()->default_is_batch_tracked)->toBeTrue();
});
