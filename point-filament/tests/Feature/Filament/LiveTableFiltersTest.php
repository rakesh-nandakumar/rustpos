<?php

use App\Filament\Pages\Reports\ExpiryReport;
use App\Filament\Pages\Reports\InventoryReport;
use App\Filament\Pages\Reports\NetProfitReport;
use App\Filament\Pages\Reports\PaymentsReport;
use App\Filament\Resources\CustomerResource\Pages\ListCustomers;
use App\Filament\Support\ReportDateRange;
use App\Filament\Support\ReportMonthRange;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Table filters apply as soon as they change (App\Filament\Support\LiveTableFilters):
 * there is no "Apply filters" step, and typed values are debounced. A filter
 * therefore runs while it is still being filled in, so those in-between states
 * must neither break the page nor narrow the result by surprise.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    app(CurrentContext::class)->setBranch(testBranch()->id);
    $this->actingAs(fullAdmin());
});

it('filters a listing as the value changes, with no apply button', function (): void {
    $acme = Customer::create(['business_name' => 'Acme Stores', 'phone' => '0770000001', 'is_active' => true]);
    $other = Customer::create(['business_name' => 'Bright Traders', 'phone' => '0770000002', 'is_active' => true]);

    $page = Livewire::test(ListCustomers::class);

    expect($page->instance()->getTable()->hasDeferredFilters())->toBeFalse();

    $page->assertDontSeeHtml('applyTableFilters')
        // Typed values wait for a pause; choices apply at once.
        ->assertSeeHtml('wire:model.live.debounce.500ms="tableFilters.business_name.value"')
        ->assertSeeHtml('wire:model.live="tableFilters.is_active.value"')
        ->set('tableFilters.business_name.value', 'Acme')
        ->assertCanSeeTableRecords([$acme])
        ->assertCanNotSeeTableRecords([$other]);
});

it('leaves a custom date range unfiltered until a date is entered', function (): void {
    $page = Livewire::test(PaymentsReport::class)
        ->assertSeeHtml('wire:model.live="tableFilters.date.range"')
        ->set('tableFilters.date.range', 'custom')
        ->assertSeeHtml('wire:model.live.debounce.500ms="tableFilters.date.from"');

    $bounds = fn (): ?array => ReportDateRange::bounds($page->instance()->getTableFilterState('date'));

    expect($bounds())->toBeNull()
        ->and($page->instance()->getTable()->getFilterIndicators())->toBeEmpty();

    $page->set('tableFilters.date.from', '2026-01-05');
    expect($bounds()[0]->toDateString())->toBe('2026-01-05');

    // A cleared date box arrives as "", not null.
    $page->set('tableFilters.date.from', '');
    expect($bounds())->toBeNull();
});

it('reads a blank or half-typed month or year as the current one', function (string $range, string $field, string $typed): void {
    Livewire::test(NetProfitReport::class)
        ->set('tableFilters.period.range', $range)
        ->set("tableFilters.period.{$field}", $typed)
        ->assertOk();

    $expected = $range === 'year' ? now()->startOfYear() : now()->startOfMonth();

    expect(ReportMonthRange::bounds(['range' => $range, $field => $typed])[0]->toDateString())
        ->toBe($expected->toDateString());
})->with([
    'cleared month' => ['selected_month', 'month', ''],
    'cleared year' => ['year', 'year', ''],
    'year still being typed' => ['year', 'year', '20'],
]);

it('keeps report number boxes usable while they are empty', function (): void {
    $category = MainCategory::create(['sort_code' => 'LTF', 'name' => 'LTF', 'is_active' => true]);
    Product::create(['name' => 'Unstocked item', 'sku' => 'LTF-1', 'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id]);

    Livewire::test(InventoryReport::class)
        ->assertSeeHtml('wire:model.live.debounce.500ms="threshold"')
        ->set('threshold', '')
        ->assertOk()
        ->assertSee('Unstocked item');

    Livewire::test(ExpiryReport::class)
        ->assertSeeHtml('wire:model.live.debounce.500ms="withinDays"')
        ->set('withinDays', '')
        ->assertOk();

    $expiry = Livewire::test(ExpiryReport::class)->set('tableFilters.min_value_at_risk.value', '');

    expect($expiry->instance()->getFilteredTableQuery()->toSql())->not->toContain('having');
});

it('keeps the inventory history on yesterday until a custom snapshot date is picked', function (): void {
    $page = Livewire::withQueryParams(['view' => 'historical'])
        ->test(InventoryReport::class)
        ->set('tableFilters.snapshot_date.date_preset', 'custom');

    $bindings = fn (): array => $page->instance()->getFilteredTableQuery()->getBindings();

    expect($bindings())->toContain(now()->subDay()->toDateString())->not->toContain('custom');

    $page->set('tableFilters.snapshot_date.custom_date', '2026-01-02');
    expect($bindings())->toContain('2026-01-02');
});
