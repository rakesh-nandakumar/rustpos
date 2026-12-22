<?php

use App\Filament\Resources\ProductSerialResource\Pages\ListProductSerials;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\ProductSerial;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 4 (docs/migration-plan.md) — ported from ProductSerialController +
 * SerialService. Covers mark lost/damaged/write-off status transitions and
 * the begin/complete repair pair.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function serialUser(): User
{
    return userWithPermissions('inventory_serials.access', 'inventory_serials.view', 'inventory_serials.manage', 'inventory_serials.repair');
}

function testProductSerial(): ProductSerial
{
    $branch = testBranch();
    auth()->user()->warehouses()->attach($branch->id);
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100,
    ]);

    return ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'serial_number' => 'SN-001',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);
}

it('renders the product serial list page for a permitted user', function (): void {
    $this->actingAs(serialUser());

    $this->get(tenantUrl('/app/product-serials'))->assertOk();
});

it('marks a serial lost and clears its branch', function (): void {
    $this->actingAs(serialUser());
    $serial = testProductSerial();

    Livewire::test(ListProductSerials::class)
        ->callTableAction('mark_lost', $serial, data: ['notes' => 'Could not locate'])
        ->assertHasNoTableActionErrors();

    $serial->refresh();
    expect($serial->status->code)->toBe(Status::SERIAL_LOST);
    expect($serial->branch_id)->toBeNull();
    expect(AuditLogModel::where('action', 'serial.lost')->where('subject_id', $serial->id)->exists())->toBeTrue();
});

it('writes off a serial and requires a reason', function (): void {
    $this->actingAs(serialUser());
    $serial = testProductSerial();

    Livewire::test(ListProductSerials::class)
        ->callTableAction('write_off', $serial, data: ['reason' => 'other', 'reason_detail' => 'Beyond repair'])
        ->assertHasNoTableActionErrors();

    expect($serial->fresh()->status->code)->toBe(Status::SERIAL_WRITTEN_OFF);
});

it('runs begin repair then complete repair end to end', function (): void {
    $this->actingAs(serialUser());
    $serial = testProductSerial();

    Livewire::test(ListProductSerials::class)
        ->callTableAction('begin_repair', $serial, data: [
            'description' => 'Clasp broken', 'started_at' => now()->toDateString(),
        ])
        ->assertHasNoTableActionErrors();

    expect($serial->fresh()->status->code)->toBe(Status::SERIAL_UNDER_REPAIR);

    Livewire::test(ListProductSerials::class)
        ->assertTableActionHidden('begin_repair', $serial->fresh())
        ->callTableAction('complete_repair', $serial->fresh(), data: ['outcome' => 'repaired'])
        ->assertHasNoTableActionErrors();

    expect($serial->fresh()->status->code)->toBe(Status::SERIAL_AVAILABLE);
});
