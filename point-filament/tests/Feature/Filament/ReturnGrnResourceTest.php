<?php

use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\GrnResource\Pages\EditGrn;
use App\Filament\Resources\GrnResource\Pages\ViewGrn;
use App\Filament\Resources\ReturnGrnResource\Pages\CreateReturnGrn;
use App\Filament\Resources\ReturnGrnResource\Pages\ListReturnGrns;
use App\Filament\Resources\ReturnGrnResource\Pages\ViewReturnGrn;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\ReturnGrn;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\ReturnGrnStatus;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnPrnCreditService;
use App\Services\GrnService;
use App\Services\ReturnGrnService;
use App\Services\StockMovementService;
use App\Services\SupplierService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * New supplier-returns document (the source Inertia app has no PRN —
 * see docs/migration-plan.md Decisions Log). Covers the draft→confirm→delete
 * lifecycle: create never touches stock, confirm posts `return_out`
 * movements and credits the supplier ledger, delete of a confirmed return
 * reverses stock and debits the supplier back, delete of a draft does not.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function returnGrnUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_return_grn.access', 'isms_return_grn.view', 'isms_return_grn.create', 'isms_return_grn.confirm', 'isms_return_grn.delete',
        'isms_suppliers.access',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function returnGrnSupplier(): Supplier
{
    return Supplier::create([
        'name' => 'Acme Gems',
        'credit_limit' => 0,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
}

function returnGrnProduct(): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'JWL'], ['name' => 'Jewellery', 'is_active' => true]);

    return Product::create([
        'name' => 'Gold Ring '.uniqid(), 'sku' => 'JWL-GEN-'.uniqid(), 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100,
    ]);
}

function returnGrnStock(Product $product, Branch $branch, float $qty = 10): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $qty,
        unitCost: 40,
    );
}

/**
 * An active lot at the branch — the PRN form now names the lot a line
 * returns, so fixtures with no lot cannot be returned through the form.
 */
function returnGrnLot(Branch $branch, Product $product, float $available): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-RET-'.uniqid(),
        'available_quantity' => $available, 'received_quantity' => $available,
        'sale_price' => 100, 'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function prnCreditRow(ReturnGrn $prn, int $quantity): array
{
    $items = app(GrnPrnCreditService::class)->selectionItems($prn->fresh());
    $items[0]['quantity'] = $quantity;

    return [
        'return_grn_id' => $prn->id,
        'items' => $items,
        'amount' => app(GrnPrnCreditService::class)->previewAmount($items),
    ];
}

it('applies partial PRN credits only once and releases them when the GRN is deleted', function (): void {
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    returnGrnStock($product, $branch);
    $lot = returnGrnLot($branch, $product, 10);
    app(SupplierService::class)->debit($supplier, 10000, null, 'opening');

    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 3, 'unit_cost' => 1000]],
    );
    expect($prn->refresh()->credit_eligible)->toBeFalse();
    app(ReturnGrnService::class)->confirm($prn, $user->id);
    expect($prn->credit_eligible)->toBeTrue()
        ->and($prn->creditUsageStatus())->toBe('Available')
        ->and((float) $supplier->refresh()->outstanding_balance)->toBe(7000.0);

    $grn = app(GrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id,
            'payment_details' => ['payment_type' => 'cash'],
            'prn_credit_details' => [prnCreditRow($prn, 2)]],
        [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 1000, 'sale_price' => 1100]],
    );

    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee($prn->return_grn_number)->assertSee('Not applied')->assertSee('8,000.00');
    $this->get(tenantUrl("/grns/{$grn->id}/print/a4"))->assertOk()
        ->assertSee($prn->return_grn_number)->assertSee('Not applied')->assertSee('8,000.00');
    app(GrnService::class)->confirm($grn, $user->id);

    expect((float) $grn->refresh()->total_cost)->toBe(10000.0)
        ->and((float) $grn->supplierPayments()->firstOrFail()->amount)->toBe(8000.0)
        ->and((float) $supplier->refresh()->outstanding_balance)->toBe(9000.0)
        ->and($prn->refresh()->creditUsageStatus())->toBe('Partially used')
        ->and(app(GrnPrnCreditService::class)->available($supplier->id, $branch->id)->first()->used_credit)->toEqual(2000);
    Livewire::test(ViewReturnGrn::class, ['record' => $prn->id])
        ->assertSee('Partially used')->assertSee($grn->grn_number);
    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee('Applied')->assertSee('Amount after PRN credit')->assertSee('8,000.00');

    $second = app(GrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id,
            'prn_credit_details' => [prnCreditRow($prn, 1)]],
        [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 1000, 'sale_price' => 1100]],
    );
    app(GrnService::class)->confirm($second, $user->id);
    expect($prn->refresh()->creditUsageStatus())->toBe('Used');

    expect(fn () => app(ReturnGrnService::class)->delete($prn, $user->id))
        ->toThrow(InvalidArgumentException::class, 'credit applied');
    app(GrnService::class)->delete($grn, $user->id);
    expect($prn->refresh()->creditUsageStatus())->toBe('Partially used');
    app(GrnService::class)->delete($second, $user->id);
    expect($prn->refresh()->creditUsageStatus())->toBe('Available')
        ->and($grn->prnCredits()->firstOrFail()->released_at)->not->toBeNull();
    app(ReturnGrnService::class)->delete($prn, $user->id);
});

it('shows returned products and calculates credit from whole quantities', function (): void {
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    $other = returnGrnProduct();
    $product->update(['supplier_id' => $supplier->id]);
    $other->update(['supplier_id' => $supplier->id]);
    returnGrnStock($product, $branch);
    returnGrnStock($other, $branch);
    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        [
            ['product_id' => $product->id, 'stock_batch_id' => returnGrnLot($branch, $product, 10)->id, 'quantity' => 3, 'unit_cost' => 1500],
            ['product_id' => $other->id, 'stock_batch_id' => returnGrnLot($branch, $other, 10)->id, 'quantity' => 2, 'unit_cost' => 500],
        ],
    );
    app(ReturnGrnService::class)->confirm($prn, $user->id);

    $form = Livewire::test(CreateGrn::class)
        ->set('data.branch_id', $branch->id)
        ->set('data.supplier_id', $supplier->id)
        ->set('data.prn_credit_details', ['credit' => ['return_grn_id' => null, 'amount' => 0, 'items' => []]])
        ->set('data.prn_credit_details.credit.return_grn_id', $prn->id)
        ->assertSee($product->name)->assertSee($other->name)->assertSee('1,500.00');
    $items = array_values($form->get('data.prn_credit_details.credit.items'));
    expect($items)->toHaveCount(2)->and($items[0]['available'])->toBe(3);
    $key = array_key_first($form->get('data.prn_credit_details.credit.items'));
    $form->set("data.prn_credit_details.credit.items.{$key}.quantity", 1);
    expect((float) $form->get('data.prn_credit_details.credit.amount'))->toBe(1500.0);

    $form->set('data.items', [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 3000, 'sale_price' => 3100]])
        ->set('data.payment_type', 'cash')
        ->call('create')->assertHasNoFormErrors();
    $grn = Grn::query()->firstOrFail();
    expect((float) $grn->prn_credit_details[0]['amount'])->toBe(1500.0);
    $row = $grn->prn_credit_details;
    $row[0]['amount'] = 1;
    $grn->update(['prn_credit_details' => $row]);
    app(GrnService::class)->confirm($grn, $user->id);
    expect((float) $grn->prnCredits()->firstOrFail()->amount)->toBe(1500.0)
        ->and((float) $grn->supplierPayments()->firstOrFail()->amount)->toBe(1500.0)
        ->and((float) $grn->refresh()->prn_credit_details[0]['amount'])->toBe(1500.0)
        ->and($grn->prnCredits()->firstOrFail()->items()->firstOrFail()->quantity)->toBe(1)
        ->and(app(GrnPrnCreditService::class)->selectionItems($prn->fresh())[0]['available'])->toBe(2);
    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertSee($product->name)->assertSee('1,500.00');
    $this->get(tenantUrl("/grns/{$grn->id}/print/a4"))->assertOk()->assertSee($product->name);
});

it('apportions return rounding without losing or creating credit', function (): void {
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    returnGrnStock($product, $branch);
    $lot = returnGrnLot($branch, $product, 10);
    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        array_fill(0, 3, ['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 1, 'unit_cost' => 0.335]),
    );
    app(ReturnGrnService::class)->confirm($prn, $user->id);
    $items = app(GrnPrnCreditService::class)->selectionItems($prn->fresh());
    foreach ($items as &$item) {
        $item['quantity'] = 1;
    }
    unset($item);
    $grn = app(GrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id,
            'prn_credit_details' => [['return_grn_id' => $prn->id, 'items' => $items, 'amount' => 0]]],
        [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 2, 'sale_price' => 3]],
    );
    app(GrnService::class)->confirm($grn, $user->id);
    expect((float) $prn->total_cost)->toBe(1.01)
        ->and((float) $grn->prnCredits()->firstOrFail()->amount)->toBe(1.01)
        ->and($prn->refresh()->creditUsageStatus())->toBe('Used');
});

it('preserves rounded credit when an earlier allocation is released', function (): void {
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    returnGrnStock($product, $branch);
    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        [['product_id' => $product->id, 'stock_batch_id' => returnGrnLot($branch, $product, 10)->id, 'quantity' => 2, 'unit_cost' => 0.335]],
    );
    app(ReturnGrnService::class)->confirm($prn, $user->id);
    $create = fn () => app(GrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'prn_credit_details' => [prnCreditRow($prn, 1)]],
        [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 1, 'sale_price' => 2]],
    );
    $first = $create();
    app(GrnService::class)->confirm($first, $user->id);
    $second = $create();
    app(GrnService::class)->confirm($second, $user->id);
    expect((float) $first->prnCredits()->firstOrFail()->amount)->toBe(0.34)
        ->and((float) $second->prnCredits()->firstOrFail()->amount)->toBe(0.33);
    app(GrnService::class)->delete($first, $user->id);
    $replacement = $create();
    app(GrnService::class)->confirm($replacement, $user->id);
    expect((float) $replacement->prnCredits()->firstOrFail()->amount)->toBe(0.34)
        ->and($prn->refresh()->creditUsageStatus())->toBe('Used');
});

it('rejects fractional, excessive, stale and legacy amount-only credit selections', function (): void {
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    returnGrnStock($product, $branch);
    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        [['product_id' => $product->id, 'stock_batch_id' => returnGrnLot($branch, $product, 10)->id, 'quantity' => 2, 'unit_cost' => 1000]],
    );
    app(ReturnGrnService::class)->confirm($prn, $user->id);
    $create = fn (array $row) => app(GrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'prn_credit_details' => [$row]],
        [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 3000, 'sale_price' => 3100]],
    );
    $row = prnCreditRow($prn, 2);
    $fractional = $row;
    $fractional['items'][0]['quantity'] = 1.5;
    $excessive = $row;
    $excessive['items'][0]['quantity'] = 3;
    $stale = $create($row);
    expect(fn () => app(GrnService::class)->confirm($create($fractional), $user->id))->toThrow(ValidationException::class)
        ->and(fn () => app(GrnService::class)->confirm($create($excessive), $user->id))->toThrow(ValidationException::class)
        ->and(fn () => app(GrnService::class)->confirm($create(['return_grn_id' => $prn->id, 'amount' => 1000]), $user->id))->toThrow(ValidationException::class);
    app(GrnService::class)->confirm($create($row), $user->id);
    expect(fn () => app(GrnService::class)->confirm($stale, $user->id))->toThrow(ValidationException::class);
});

it('does not guess product quantities for earlier amount-based allocations', function (): void {
    $branch = testBranch();
    $this->actingAs(fullAdmin());
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    $prn = ReturnGrn::create([
        'return_grn_number' => 'LEGACY-PRN', 'branch_id' => $branch->id, 'supplier_id' => $supplier->id,
        'return_grn_status_id' => ReturnGrnStatus::CONFIRMED, 'credit_eligible' => true, 'total_cost' => 3000,
    ]);
    $prn->items()->create(['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 1000, 'total_cost' => 3000]);
    $grn = Grn::create(['branch_id' => $branch->id, 'grn_number' => 'LEGACY-GRN', 'grn_status_id' => GrnStatus::DRAFT]);
    $prn->creditAllocations()->create(['grn_id' => $grn->id, 'amount' => 1500]);

    expect(app(GrnPrnCreditService::class)->available($supplier->id, $branch->id))->toBeEmpty();
    Livewire::test(CreateGrn::class)->set('data.supplier_id', $supplier->id)
        ->assertSee('Earlier PRN credit needs review')->assertDontSee('Apply available confirmed PRNs');
});

it('revalidates PRN credit eligibility and availability on confirmation', function (): void {
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $otherSupplier = returnGrnSupplier();
    $product = returnGrnProduct();
    returnGrnStock($product, $branch);
    $lot = returnGrnLot($branch, $product, 10);
    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 3, 'unit_cost' => 1000]],
    );
    app(ReturnGrnService::class)->confirm($prn, $user->id);
    $create = fn ($supplierId, $credits) => app(GrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplierId, 'prn_credit_details' => $credits],
        [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 3000, 'sale_price' => 3100]],
    );
    $row = prnCreditRow($prn, 3);
    $wrongSupplier = $create($otherSupplier->id, [$row]);
    $duplicate = $create($supplier->id, [$row, $row]);
    $stale = $create($supplier->id, [$row]);
    $first = $create($supplier->id, [$row]);
    $legacy = $create($supplier->id, [$row]);
    $prn->update(['credit_eligible' => false]);
    expect(fn () => app(GrnService::class)->confirm($legacy, $user->id))->toThrow(ValidationException::class);
    $prn->update(['credit_eligible' => true]);
    expect(fn () => app(GrnService::class)->confirm($wrongSupplier, $user->id))->toThrow(ValidationException::class)
        ->and(fn () => app(GrnService::class)->confirm($duplicate, $user->id))->toThrow(ValidationException::class);
    app(GrnService::class)->confirm($first, $user->id);
    expect($prn->refresh()->creditUsageStatus())->toBe('Used')
        ->and(app(GrnPrnCreditService::class)->available($supplier->id, $branch->id))->toBeEmpty();
    expect(fn () => app(GrnService::class)->confirm($stale, $user->id))->toThrow(ValidationException::class);
    expect($stale->refresh()->isDraft())->toBeTrue()->and($stale->prnCredits()->count())->toBe(0);
});

it('saves and edits PRN selections and allocates split payments after the credit', function (): void {
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    $product->update(['supplier_id' => $supplier->id]);
    returnGrnStock($product, $branch);
    $lot = returnGrnLot($branch, $product, 10);
    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 3, 'unit_cost' => 1000]],
    );
    app(ReturnGrnService::class)->confirm($prn, $user->id);

    Livewire::test(CreateGrn::class)->fillForm([
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'prn_credit_details' => [prnCreditRow($prn, 2)],
        'payment_type' => 'split',
        'payment_allocations' => [
            ['method' => 'cash', 'amount' => 4000],
            ['method' => 'cheque', 'amount' => 4000, 'cheque_number' => 'CH-45', 'cheque_bank' => 'Bank', 'cheque_date' => '2026-12-12'],
        ],
        'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 1000, 'sale_price' => 1100]],
    ])->call('create')->assertHasNoFormErrors();
    $grn = Grn::query()->firstOrFail();
    expect($grn->prn_credit_details[0]['return_grn_id'])->toEqual($prn->id);

    $edit = Livewire::test(EditGrn::class, ['record' => $grn->id]);
    expect(array_values($edit->get('data.prn_credit_details'))[0]['return_grn_id'])->toEqual($prn->id);
    $edit->call('save')->assertHasNoFormErrors();
    $otherSupplier = returnGrnSupplier();
    $changedSupplier = Livewire::test(EditGrn::class, ['record' => $grn->id])
        ->set('data.supplier_id', $otherSupplier->id);
    expect($changedSupplier->get('data.prn_credit_details'))->toBeEmpty();
    app(GrnService::class)->confirm($grn->refresh(), $user->id);
    expect($grn->supplierPayments()->count())->toBe(2)
        ->and((float) $grn->supplierPayments()->sum('amount'))->toBe(8000.0);
});

it('permits a fully credited GRN without posting a zero-value payment', function (): void {
    $branch = testBranch();
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    returnGrnStock($product, $branch);
    $lot = returnGrnLot($branch, $product, 10);
    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 3, 'unit_cost' => 1000]],
    );
    app(ReturnGrnService::class)->confirm($prn, $user->id);
    $grn = app(GrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'payment_details' => ['payment_type' => 'cash'],
            'prn_credit_details' => [prnCreditRow($prn, 3)]],
        [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 3000, 'sale_price' => 3100]],
    );
    app(GrnService::class)->confirm($grn, $user->id);
    expect($grn->supplierPayments()->count())->toBe(0)
        ->and($prn->refresh()->creditUsageStatus())->toBe('Used')
        ->and((float) $supplier->refresh()->outstanding_balance)->toBe(0.0);
});

it('restricts PRN credits to the same branch and workspace and rolls back failed payments', function (): void {
    $branch = testBranch();
    $otherBranch = testBranch(['name' => 'Other branch']);
    $user = fullAdmin();
    $this->actingAs($user);
    app(CurrentContext::class)->setBranch($branch->id);
    $supplier = returnGrnSupplier();
    $product = returnGrnProduct();
    returnGrnStock($product, $branch);
    $lot = returnGrnLot($branch, $product, 10);
    $prn = app(ReturnGrnService::class)->create(
        ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 3, 'unit_cost' => 1000]],
    );
    app(ReturnGrnService::class)->confirm($prn, $user->id);
    $tenant = Tenant::create(['name' => 'Other tenant', 'slug' => 'prn-credit-other', 'status' => Tenant::STATUS_ACTIVE]);
    $otherPrn = app(CurrentContext::class)->runForTenant($tenant, fn () => ReturnGrn::create([
        'return_grn_number' => 'FOREIGN-PRN', 'branch_id' => $otherBranch->id,
        'supplier_id' => $supplier->id, 'return_grn_status_id' => ReturnGrnStatus::CONFIRMED,
        'total_cost' => 3000, 'credit_eligible' => true,
    ]));
    $service = app(GrnPrnCreditService::class);
    expect($service->available($supplier->id, $otherBranch->id))->toBeEmpty()
        ->and($service->available($supplier->id, $branch->id)->pluck('id')->all())->toBe([$prn->id]);

    $create = fn ($branchId, $prnId, $payment = null) => app(GrnService::class)->create(
        ['branch_id' => $branchId, 'supplier_id' => $supplier->id,
            'payment_details' => $payment, 'prn_credit_details' => [[
                'return_grn_id' => $prnId, 'items' => [['return_grn_item_id' => $prn->items->first()->id, 'quantity' => 2]], 'amount' => 2000,
            ]]],
        [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 3000, 'sale_price' => 3100]],
    );
    $foreign = $create($branch->id, $otherPrn->id);
    $wrongBranch = $create($otherBranch->id, $prn->id);
    $badPayment = $create($branch->id, $prn->id, [
        'payment_type' => 'split', 'payment_allocations' => [['method' => 'cash', 'amount' => 999]],
    ]);
    expect(fn () => app(GrnService::class)->confirm($foreign, $user->id))->toThrow(ValidationException::class);
    app(CurrentContext::class)->setBranch($otherBranch->id);
    expect(fn () => app(GrnService::class)->confirm($wrongBranch, $user->id))->toThrow(ValidationException::class);
    app(CurrentContext::class)->setBranch($branch->id);
    expect(fn () => app(GrnService::class)->confirm($badPayment, $user->id))->toThrow(ValidationException::class);
    expect($badPayment->refresh()->isDraft())->toBeTrue()
        ->and($badPayment->prnCredits()->count())->toBe(0)
        ->and($prn->refresh()->creditUsageStatus())->toBe('Available');
});

it('renders the PRN list page for a permitted user', function (): void {
    $this->actingAs(returnGrnUser(testBranch()));

    $this->get(tenantUrl('/app/return-grns'))->assertOk();
});

it('blocks the PRN list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/return-grns'))->assertForbidden();
});

it('creates a draft PRN with a generated number and no stock effect yet', function (): void {
    $branch = testBranch();
    $this->actingAs(returnGrnUser($branch));
    $product = returnGrnProduct();
    $supplier = returnGrnSupplier();
    $lot = returnGrnLot($branch, $product, 10.0);

    Livewire::test(CreateReturnGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'reason' => 'defective',
            'items' => [
                ['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 5, 'unit_cost' => 40],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $returnGrn = ReturnGrn::where('branch_id', $branch->id)->firstOrFail();
    expect($returnGrn->return_grn_number)->not->toBeNull();
    expect($returnGrn->return_grn_status_id)->toBe(ReturnGrnStatus::DRAFT);
    expect((float) $returnGrn->total_cost)->toBe(200.0);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity') ?? 0)->toBe(0.0);
    expect((float) $lot->refresh()->available_quantity)->toBe(10.0);
    expect(AuditLogModel::where('action', 'return_grn.created')->where('subject_id', $returnGrn->id)->exists())->toBeTrue();
});

it('confirming a draft PRN posts a stock-out and credits the supplier ledger', function (): void {
    $branch = testBranch();
    $user = returnGrnUser($branch);
    $this->actingAs($user);
    $product = returnGrnProduct();
    $supplier = returnGrnSupplier();
    returnGrnStock($product, $branch, 10);
    $lot = returnGrnLot($branch, $product, 10.0);

    $returnGrn = app(ReturnGrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 5, 'unit_cost' => 40]],
    );

    app(SupplierService::class)->debit($supplier, 500, null, 'opening');

    Livewire::test(ListReturnGrns::class)
        ->callTableAction('confirm', $returnGrn)
        ->assertHasNoTableActionErrors();

    $returnGrn->refresh();
    expect($returnGrn->return_grn_status_id)->toBe(ReturnGrnStatus::CONFIRMED);
    expect($returnGrn->confirmed_by)->toBe($user->id);
    expect($returnGrn->confirmed_at)->not->toBeNull();
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(5.0);
    expect(StockMovement::where('reference_number', $returnGrn->return_grn_number)
        ->where('movement_type_id', MovementType::idOf(MovementType::RETURN_OUT))->count())->toBe(1);
    expect((float) $supplier->refresh()->outstanding_balance)->toBe(300.0); // 500 debit - 200 credit
    expect(AuditLogModel::where('action', 'return_grn.confirmed')->where('subject_id', $returnGrn->id)->exists())->toBeTrue();
});

it('hides confirm for an already-confirmed PRN and for users without the verb', function (): void {
    $branch = testBranch();
    $user = returnGrnUser($branch);
    $this->actingAs($user);
    $product = returnGrnProduct();
    $supplier = returnGrnSupplier();
    returnGrnStock($product, $branch, 10);
    $lot = returnGrnLot($branch, $product, 10.0);

    $returnGrn = app(ReturnGrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 5, 'unit_cost' => 40]],
    );
    app(ReturnGrnService::class)->confirm($returnGrn, $user->id);

    Livewire::test(ListReturnGrns::class)
        ->assertTableActionHidden('confirm', $returnGrn->refresh());

    // A user with access but no confirm verb never sees the action.
    $noConfirm = userWithPermissions('isms_return_grn.access', 'isms_return_grn.view');
    $noConfirm->warehouses()->attach($branch->id);
    $this->actingAs($noConfirm);

    Livewire::test(ListReturnGrns::class)
        ->assertTableActionHidden('confirm', $returnGrn);
});

it('deleting a confirmed PRN reverses every stock effect and debits the supplier back', function (): void {
    $branch = testBranch();
    $user = returnGrnUser($branch);
    $this->actingAs($user);
    $product = returnGrnProduct();
    $supplier = returnGrnSupplier();
    returnGrnStock($product, $branch, 10);
    $lot = returnGrnLot($branch, $product, 10.0);

    $returnGrn = app(ReturnGrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 5, 'unit_cost' => 40]],
    );
    app(ReturnGrnService::class)->confirm($returnGrn, $user->id);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(5.0);

    Livewire::test(ListReturnGrns::class)
        ->callTableAction('delete', $returnGrn->refresh())
        ->assertHasNoTableActionErrors();

    $returnGrn->refresh();
    expect($returnGrn->return_grn_status_id)->toBe(ReturnGrnStatus::DELETED);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(10.0);
    expect(StockMovement::where('reference_number', $returnGrn->return_grn_number)
        ->where('movement_type_id', MovementType::idOf(MovementType::RETURN_OUT_REVERSAL))->count())->toBe(1);
    expect((float) $supplier->refresh()->outstanding_balance)->toBe(200.0); // the credit returned to the ledger
    expect(AuditLogModel::where('action', 'return_grn.deleted')->where('subject_id', $returnGrn->id)->exists())->toBeTrue();
});

it('deleting a draft PRN does not touch stock and keeps the row visible', function (): void {
    $branch = testBranch();
    $user = returnGrnUser($branch);
    $this->actingAs($user);
    $product = returnGrnProduct();
    $supplier = returnGrnSupplier();

    $returnGrn = app(ReturnGrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 40]],
    );

    Livewire::test(ListReturnGrns::class)
        ->callTableAction('delete', $returnGrn)
        ->assertHasNoTableActionErrors();

    $returnGrn->refresh();
    expect($returnGrn->return_grn_status_id)->toBe(ReturnGrnStatus::DELETED);
    expect($returnGrn->deleted_at)->not->toBeNull();
    expect(ReturnGrn::find($returnGrn->id)->id)->toBe($returnGrn->id); // status change, not a row delete
    expect(BranchStock::where('product_id', $product->id)->exists())->toBeFalse();
});

it('a PRN with serials consumes the serials\' lot and flags them returned', function (): void {
    $branch = testBranch();
    $user = returnGrnUser($branch);
    $this->actingAs($user);
    $product = returnGrnProduct();
    $supplier = returnGrnSupplier();
    returnGrnStock($product, $branch, 10);
    $lot = returnGrnLot($branch, $product, 10.0);
    $serial = ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-RET-1',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    $returnGrn = app(ReturnGrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 40, 'serial_numbers' => 'SN-RET-1']],
    );
    app(ReturnGrnService::class)->confirm($returnGrn, $user->id);

    // The serial's own lot is consumed (B3), never a catch-all batch.
    expect((float) $lot->refresh()->available_quantity)->toBe(9.0);
    expect($serial->refresh()->status_id)->toBe(Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_RETURNED_TO_SUPPLIER));
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(9.0);
});

it('only offers products with an active lot at the chosen branch, and the lot picker has at least one option once one is chosen', function (): void {
    $branch = testBranch();
    $this->actingAs(returnGrnUser($branch));
    $withLot = returnGrnProduct();
    $lot = returnGrnLot($branch, $withLot, 10.0);

    // No lot at all — never receivable back.
    $noLot = returnGrnProduct();

    // A lot exists, but it's deactivated — must not count as "active".
    $deactivatedLotProduct = returnGrnProduct();
    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $deactivatedLotProduct->id,
        'internal_batch_number' => 'BATCH-RET-INACTIVE-'.uniqid(),
        'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100, 'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE),
    ]);

    Livewire::test(CreateReturnGrn::class)
        ->set('data.branch_id', $branch->id)
        ->set('data.items', [['product_id' => $withLot->id]])
        ->call('callSchemaComponentMethod', 'form.items.0.product_id', 'getOptionsForJs')
        ->assertReturned([
            ['label' => $withLot->name, 'value' => (string) $withLot->id, 'isDisabled' => false],
        ])
        ->call('callSchemaComponentMethod', 'form.items.0.stock_batch_id', 'getOptionsForJs')
        ->assertReturned(function (array $options) use ($lot): bool {
            return count($options) === 1
                && $options[0]['value'] === (string) $lot->id
                && str_starts_with($options[0]['label'], $lot->internal_batch_number);
        });
});

it('never offers a lot from another branch, regardless of that branch\'s id', function (): void {
    // Regression guard for a real bug: the options() closure used to test
    // `(int) $get('../../branch_id') > 0` as the `when()` condition but then
    // used the SECOND callback param as the branch id — Laravel's when()
    // passes the condition's own value (a boolean here) into the callback,
    // so the filter silently became `where('branch_id', true)`, i.e.
    // `branch_id = 1`. Any branch other than id 1 saw an empty lot picker no
    // matter how many active lots the product actually had.
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = returnGrnUser($branchA);
    $user->warehouses()->attach($branchB->id);
    $this->actingAs($user);
    $product = returnGrnProduct();
    returnGrnLot($branchA, $product, 10.0);

    Livewire::test(CreateReturnGrn::class)
        ->set('data.branch_id', $branchB->id)
        ->set('data.items', [['product_id' => $product->id]])
        ->call('callSchemaComponentMethod', 'form.items.0.stock_batch_id', 'getOptionsForJs')
        ->assertReturned([]);
});

it('confirms a PRN with no supplier on the header', function (): void {
    $branch = testBranch();
    $user = returnGrnUser($branch);
    $this->actingAs($user);
    $product = returnGrnProduct();
    returnGrnStock($product, $branch, 10);
    $lot = returnGrnLot($branch, $product, 10.0);

    $returnGrn = app(ReturnGrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => null],
        lines: [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'quantity' => 4, 'unit_cost' => 40]],
    );

    app(ReturnGrnService::class)->confirm($returnGrn, $user->id);

    $returnGrn->refresh();
    expect($returnGrn->return_grn_status_id)->toBe(ReturnGrnStatus::CONFIRMED);
    expect($returnGrn->supplier_id)->toBeNull();
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(6.0);
    expect((float) $lot->refresh()->available_quantity)->toBe(6.0);
});

it('opens the GRN and PRN forms with the supplier from the supplier page already chosen', function (): void {
    $this->actingAs(fullAdmin());
    $supplier = returnGrnSupplier();

    Livewire::withQueryParams(['supplier' => $supplier->id])->test(CreateGrn::class)
        ->assertSet('data.supplier_id', $supplier->id);
    Livewire::withQueryParams(['supplier' => $supplier->id])->test(CreateReturnGrn::class)
        ->assertSet('data.supplier_id', $supplier->id);
    Livewire::withQueryParams(['supplier' => 999999999])->test(CreateGrn::class)
        ->assertSet('data.supplier_id', null);
});
