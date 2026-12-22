<?php

use App\Filament\Pages\Pos;
use App\Filament\Pages\Reports\ReturnBox;
use App\Filament\Resources\ReturnResource;
use App\Filament\Resources\ReturnResource\Pages\CreateReturn;
use App\Filament\Resources\ReturnResource\Pages\ViewReturn;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\ReturnReason;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\ReturnDoc;
use App\Models\StockMovement;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\GrossProfitService;
use App\Services\InvoiceService;
use App\Services\MissingCostService;
use App\Services\NetProfitService;
use App\Services\ReturnService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
});

function rbSale($branch, ?float $cost = 20, bool $serial = false)
{
    return app(CurrentContext::class)->runForBranch($branch->id, function () use ($branch, $cost, $serial) {
        $category = MainCategory::firstOrCreate(['sort_code' => 'RB'], ['name' => 'Return Box']);
        $product = Product::create(['name' => uniqid('Unused product '), 'sku' => uniqid('RB'), 'main_category_id' => $category->id,
            'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true, 'is_serial_tracked' => $serial]);
        $grn = app(GrnService::class)->create(['branch_id' => $branch->id], [['product_id' => $product->id, 'quantity' => 4,
            'unit_cost' => $cost, 'sale_price' => 100, 'serial_numbers' => $serial ? [uniqid('RB1'), uniqid('RB2'), uniqid('RB3'), uniqid('RB4')] : []]]);
        app(GrnService::class)->confirm($grn, auth()->id());
        $serialIds = $serial ? ProductSerial::where('product_id', $product->id)->limit(2)->pluck('id')->all() : [];
        if ($serial) {
            expect($serialIds)->toHaveCount(2);
        }

        return app(InvoiceService::class)->create(['branch_id' => $branch->id, 'channel' => 'sales'], [[
            'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100,
            'serial_ids' => $serialIds,
        ]])->fresh('items');
    });
}

function rbReturn($branch, $invoice, array $changes = [], array $header = [])
{
    $item = $invoice->items->first();

    return app(ReturnService::class)->create(array_merge(['branch_id' => $branch->id, 'refund_method' => 'cash'], $header), [array_merge([
        'invoice_id' => $invoice->id, 'invoice_item_id' => $item->id, 'product_id' => $item->product_id,
        'quantity' => 1, 'unit_price' => 100, 'is_in_return_box' => true,
        'reason_note' => 'Held for inspection.',
    ], $changes)])->fresh('items');
}

it('holds unused returned goods outside inventory and retains original COGS', function (): void {
    $invoice = rbSale($this->branch);
    $source = $invoice->items->first();
    $movements = StockMovement::count();
    $return = rbReturn($this->branch, $invoice, ['is_add_back_to_stock' => true]);
    $item = $return->items->first();
    expect($item->is_in_return_box)->toBeTrue()->and($item->is_add_back_to_stock)->toBeFalse();
    expect(StockMovement::count())->toBe($movements)
        ->and((float) BranchStock::where('product_id', $source->product_id)->value('quantity'))->toBe(2.0)
        ->and((float) StockBatch::find($source->stock_batch_id)->available_quantity)->toBe(2.0);
    expect((float) $item->net_sales_reversal)->toBe(100.0)->and((float) $item->verified_cogs_reversal)->toBe(0.0);
    expect(app(GrossProfitService::class)->report()['totals'])->toMatchArray(['net_sales' => 100.0, 'cogs' => 40.0, 'gross_profit' => 60.0]);
    expect(app(NetProfitService::class)->report()['totals']['net_profit'])->toBe(60.0);
    Livewire::test(ReturnBox::class)->assertOk()->assertCanSeeTableRecords([$item])->assertSee($source->product_name);
    Livewire::test(ViewReturn::class, ['record' => $return->id])->assertOk()->assertSee('Held separately');
});

it('keeps missing costs estimated and retains corrected costs on held returns', function (): void {
    $invoice = rbSale($this->branch, null);
    $item = rbReturn($this->branch, $invoice)->items->first();
    expect(app(GrossProfitService::class)->report()['totals'])->toMatchArray(['net_sales' => 100.0, 'assumed_cogs' => 200.0, 'estimated' => true]);
    app(MissingCostService::class)->correct($invoice->items->first()->id, 25);
    expect((float) $item->fresh()->verified_cogs_reversal)->toBe(0.0);
    expect(app(NetProfitService::class)->report()['totals'])->toMatchArray(['cogs' => 50.0, 'net_profit' => 50.0, 'estimated' => false]);
});

it('keeps normal serialized restocks working and reverses them on deletion', function (): void {
    $invoice = rbSale($this->branch, serial: true);
    $return = rbReturn($this->branch, $invoice, ['is_in_return_box' => false]);
    $item = $return->items->first();
    expect($item->serial->fresh()->isAvailable())->toBeTrue()
        ->and((float) $item->stockBatch->fresh()->available_quantity)->toBe(3.0);
    app(ReturnService::class)->delete($return);
    expect($item->serial->fresh()->isSold())->toBeTrue()
        ->and((float) $item->stockBatch->fresh()->available_quantity)->toBe(2.0);
});

it('preserves serial and batch references without making held serials available', function (): void {
    $invoice = rbSale($this->branch, serial: true);
    $source = $invoice->items->first();
    $item = rbReturn($this->branch, $invoice)->items->first();
    expect($source->product_serial_id)->not->toBeNull();
    expect($item->product_serial_id)->toBe($source->product_serial_id)->and($item->stock_batch_id)->toBe($source->stock_batch_id);
    expect(ProductSerial::available()->whereKey($item->product_serial_id)->exists())->toBeFalse();
    expect($item->serial->status->code)->toBe(Status::SERIAL_RETURNED)->and($item->serial->branch_id)->toBe($this->branch->id);
    Livewire::test(ReturnBox::class)->assertSee($item->serial->serial_number)->assertSee($item->stockBatch->internal_batch_number);
    app(ReturnService::class)->delete($item->returnDoc);
    expect($item->serial->fresh()->status->code)->toBe(Status::SERIAL_SOLD);
    expect(ProductSerial::available()->whereKey($item->product_serial_id)->exists())->toBeFalse();
});

it('protects against duplicate submissions and over-returning held items', function (): void {
    $invoice = rbSale($this->branch);
    $first = rbReturn($this->branch, $invoice, header: ['request_key' => 'held-return-1']);
    $retry = rbReturn($this->branch, $invoice, header: ['request_key' => 'held-return-1']);
    expect($retry->id)->toBe($first->id)->and(ReturnDoc::count())->toBe(1);
    expect(fn () => rbReturn($this->branch, $invoice, ['quantity' => 2]))->toThrow(RuntimeException::class, 'remain returnable');
    expect(ReturnDoc::count())->toBe(1);
    rbReturn($this->branch, $invoice);
    expect(fn () => rbReturn($this->branch, $invoice))->toThrow(RuntimeException::class, 'remain returnable');
});

it('keeps normal restocking refund-only and damage paths separate from the return box', function (): void {
    $invoice = rbSale($this->branch);
    $normal = rbReturn($this->branch, $invoice, ['is_in_return_box' => false]);
    expect($normal->items->first()->is_add_back_to_stock)->toBeTrue();
    $refund = rbReturn($this->branch, $invoice, ['is_in_return_box' => false, 'is_add_back_to_stock' => false]);
    $damageInvoice = rbSale($this->branch);
    $reason = ReturnReason::where('triggers_damage', true)->firstOrFail();
    $damaged = rbReturn($this->branch, $damageInvoice, ['return_reason_code' => $reason->code]);
    expect($damaged->items->first()->is_in_return_box)->toBeFalse()->and($damaged->items->first()->is_add_back_to_stock)->toBeFalse();
    Livewire::test(ReturnBox::class)->assertCanNotSeeTableRecords([$normal->items->first(), $refund->items->first(), $damaged->items->first()]);
});

it('removes deleted and cancelled returns from the box without changing saleable stock', function (): void {
    $invoice = rbSale($this->branch);
    $return = rbReturn($this->branch, $invoice);
    $movements = StockMovement::count();
    app(ReturnService::class)->delete($return);
    expect(StockMovement::count())->toBe($movements);
    Livewire::test(ReturnBox::class)->assertCanNotSeeTableRecords($return->items);
    $replacement = rbReturn($this->branch, $invoice);
    $replacement->update(['status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_CANCELLED)]);
    Livewire::test(ReturnBox::class)->assertCanNotSeeTableRecords($replacement->items);
});

it('uses existing return permissions ownership and authorized branch scope', function (): void {
    $first = rbReturn($this->branch, rbSale($this->branch));
    $other = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setBranch($other->id);
    $foreign = rbReturn($other, rbSale($other));
    $user = userWithPermissions('isms_return_box.access', 'isms_returns.access', 'isms_returns.view');
    $user->warehouses()->attach($this->branch->id);
    $first->forceFill(['created_by' => $user->id])->save();
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    $page = Livewire::test(ReturnBox::class)->assertCanSeeTableRecords($first->items)->assertCanNotSeeTableRecords($foreign->items);
    $page->set('branchId', (string) $other->id)->assertCanNotSeeTableRecords($foreign->items);
    $first->forceFill(['created_by' => null])->save();
    $page->call('$refresh')->assertCanNotSeeTableRecords($first->items);
    $this->actingAs(userWithPermissions('isms_returns.access'));
    $this->get(tenantUrl('/app/return-box'))->assertForbidden();
});

it('isolates return box records between tenants', function (): void {
    $tenant = currentTestTenant();
    $own = rbReturn($this->branch, rbSale($this->branch));
    testTenant();
    $this->seed(LookupSeeder::class);
    $other = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setBranch($other->id);
    $foreign = rbReturn($other, rbSale($other));
    app(CurrentContext::class)->setTenant($tenant);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setBranch($this->branch->id);
    Livewire::test(ReturnBox::class)->assertCanSeeTableRecords($own->items)->assertCanNotSeeTableRecords($foreign->items);
});

it('saves the return box choice from the back-office return form', function (): void {
    $invoice = rbSale($this->branch);
    $source = $invoice->items->first();
    $reason = ReturnReason::where('triggers_damage', false)->where('requires_note', false)->firstOrFail();
    Livewire::test(CreateReturn::class)->fillForm(['return_basis' => ReturnResource::BASIS_SALE, 'sale_invoice_id' => $invoice->id,
        'return_reason_id' => $reason->id, 'add_back_to_stock' => false, 'stock_reason' => 'Held for inspection.',
        'branch_id' => $this->branch->id, 'refund_method' => 'cash', 'items' => [[
            'invoice_item_id' => $source->id, 'returnable' => (float) $source->quantity,
            'invoice_id' => $invoice->id, 'product_id' => $source->product_id, 'return_reason_id' => $reason->id,
            'quantity' => 1, 'unit_price' => 100, 'is_in_return_box' => true,
        ]]])->call('create')->assertHasNoFormErrors();
    $return = ReturnDoc::latest('id')->firstOrFail();
    expect($return->items->first()->is_in_return_box)->toBeTrue()->and($return->items->first()->is_add_back_to_stock)->toBeFalse();
    Livewire::test(ReturnBox::class)->assertSee('Held for inspection.');
    Livewire::test(ViewReturn::class, ['record' => $return->id])->assertSee('Held for inspection.');
});

it('defaults to adding goods back to stock and requires a reason when unticked', function (): void {
    $invoice = rbSale($this->branch);
    $live = Livewire::test(CreateReturn::class)
        ->set('data.invoice_code', $invoice->invoice_number)->call('findInvoice')
        ->assertFormSet(['add_back_to_stock' => true])
        ->call('setReturnQuantities', true)
        ->set('data.return_reason_id', ReturnReason::where('triggers_damage', false)->where('requires_note', false)->first()->id)
        ->set('data.add_back_to_stock', false)
        ->call('create')->assertHasFormErrors(['stock_reason']);
    expect(ReturnDoc::count())->toBe(0);
    $live->set('data.stock_reason', 'Hold for inspection.')->call('create')->assertHasNoFormErrors();
    expect(ReturnDoc::first()->items->first()->reason_note)->toBe('Hold for inspection.');
});

it('saves the return box choice from POS including an unlisted sold item', function (): void {
    $invoice = app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [[
        'product_name' => 'Unlisted unused item', 'is_unlisted' => true, 'quantity' => 1, 'unit_price' => 100,
    ]])->fresh('items');
    $item = $invoice->items->first();
    $result = Livewire::test(Pos::class)->instance()->createReturn(['invoice_id' => $invoice->id,
        'lines' => [['invoice_item_id' => $item->id, 'quantity' => 1]], 'refund_method' => 'cash', 'in_return_box' => true,
        'stock_reason' => 'Held for inspection.']);
    expect($result['ok'])->toBeTrue();
    $return = ReturnDoc::latest('id')->firstOrFail();
    expect($return->items->first()->is_in_return_box)->toBeTrue()->and($return->items->first()->product_id)->toBeNull();
    Livewire::test(ReturnBox::class)->assertCanSeeTableRecords($return->items)->assertSee('Unlisted unused item');
    expect(StockMovement::count())->toBe(0);
});

it('adds the return box flag without reclassifying historical return records and rolls back cleanly', function (): void {
    $invoice = rbSale($this->branch);
    $item = rbReturn($this->branch, $invoice, ['is_in_return_box' => false, 'is_add_back_to_stock' => false])->items->first();
    $migration = require database_path('migrations/2026_11_13_000003_add_return_box_to_return_items.php');
    $migration->down();
    expect(Schema::hasColumn('return_items', 'is_in_return_box'))->toBeFalse();
    $migration->up();
    expect($item->fresh()->is_in_return_box)->toBeFalse()
        ->and($item->fresh()->is_add_back_to_stock)->toBeFalse()
        ->and((float) $item->fresh()->net_sales_reversal)->toBe(100.0);
});
