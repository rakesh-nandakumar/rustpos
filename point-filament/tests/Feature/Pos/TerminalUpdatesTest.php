<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Filament\Resources\StockAdjustmentResource\Pages\CreateStockAdjustment;
use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\AdjustmentReason;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Promotions\Deal;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\LotPricingService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/**
 * What an open till is told when something is changed elsewhere: it asks
 * pos/updates every few seconds, sending back what the last answer said it has.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $this->branch = testBranch();
    $this->actingAs(fullAdmin());
    spOpenShift($this->branch);
    $this->rice = spStockedProduct($this->branch, price: 100, qty: 10);
    $this->soap = spStockedProduct($this->branch, price: 50, qty: 4);
    // Written long before the till opened.
    $this->travel(10)->minutes();
});

/** @param  array<string, mixed>  $known  the till's last answer */
function tuAsk(array $known = []): TestResponse
{
    $send = array_intersect_key($known, array_flip(['cursor', 'catalog_signature', 'seen', 'deals_version', 'customers_seen', 'held_signature', 'page_signature', 'page_hash']));

    return test()->postJson(tenantUrl('/pos/updates'), $send + ['page_cursor' => $known['cursor'] ?? null, 'branch_id' => test()->branch->id])->assertOk();
}

/**
 * Has the till up to date, makes the change and returns what it hears.
 *
 * @return array<string, mixed>
 */
function tuAfter(Closure $change, int $secondsLater = 5): array
{
    $first = tuAsk()->json();
    $quiet = tuAsk($first)->assertJsonMissingPath('products')->json();
    $change();
    test()->travel($secondsLater)->seconds();

    return tuAsk($quiet + $first)->assertJsonMissingPath('full')->json();
}

it('gives a till that has nothing the whole catalogue, then nothing until something changes', function (): void {
    $first = tuAsk()->assertJsonPath('full', true)->json();
    expect(collect($first['products'])->pluck('id')->sort()->values()->all())->toBe([$this->rice->id, $this->soap->id]);

    $next = tuAsk($first)->json();
    expect($next)->not->toHaveKeys(['full', 'products', 'removed', 'deals', 'held', 'page']);
});

it('does not put the catalogue in the page', function (): void {
    $this->get(tenantUrl('/app/pos'))->assertOk()->assertDontSee($this->rice->sku)->assertSee('VellixPosCatalog', escape: false);
});

it('sends a confirmed GRN\'s stock and price, and that product only', function (): void {
    $answer = tuAfter(function (): void {
        $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id], [[
            'product_id' => $this->rice->id, 'unit_id' => null, 'min_sale_price' => null, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 160,
        ]]);
        app(GrnService::class)->confirm($grn, auth()->id());
    });

    expect($answer['products'])->toHaveCount(1)
        ->and($answer['products'][0])->toMatchArray(['id' => $this->rice->id, 'quantity' => 15, 'price_max' => 160]);
});

it('sends a stock adjustment', function (): void {
    $answer = tuAfter(fn () => Livewire::test(CreateStockAdjustment::class)
        ->fillForm([
            'branch_id' => $this->branch->id, 'product_id' => $this->soap->id, 'adjustment_reason_id' => AdjustmentReason::first()->id,
            'stock_batch_id' => StockBatch::where('product_id', $this->soap->id)->value('id'), 'new_stock' => 9,
        ])
        ->call('create')->assertHasNoFormErrors());

    expect($answer['products'])->toHaveCount(1)
        ->and($answer['products'][0])->toMatchArray(['id' => $this->soap->id, 'quantity' => 9]);
});

it('sends every price change, two in the same second included', function (): void {
    $lot = StockBatch::where('product_id', $this->rice->id)->firstOrFail();
    $this->freezeSecond();

    $first = tuAsk()->json();
    app(LotPricingService::class)->update($lot, 60, 120);
    $second = tuAsk($first)->assertJsonPath('products.0.front_lot.sale_price', 120)->json();
    app(LotPricingService::class)->update($lot->fresh(), 60, 130);
    tuAsk($second)->assertJsonPath('products.0.front_lot.sale_price', 130);
});

it('still hears of a change whose transaction took longer than the till\'s last question', function (): void {
    $first = tuAsk()->json();
    $written = now()->format('Y-m-d H:i:s');
    $this->travel(30)->seconds();
    $next = tuAsk($first)->assertJsonMissingPath('products')->json();

    // Committed only now, stamped when it was written.
    DB::table('branch_stock')->where('product_id', $this->soap->id)->update(['quantity' => 3, 'updated_at' => $written]);

    tuAsk($next)->assertJsonPath('products.0.id', $this->soap->id);
});

it('says which products are no longer sold, and sends one switched on', function (): void {
    $answer = tuAfter(fn () => $this->soap->update(['is_active' => false]));
    expect($answer['removed'])->toBe([$this->soap->id])->and($answer['products'])->toBe([]);

    $answer = tuAfter(fn () => $this->soap->update(['is_active' => true]));
    expect(array_column($answer['products'], 'id'))->toBe([$this->soap->id])->and($answer['removed'])->toBe([]);

    $answer = tuAfter(fn () => $this->rice->delete());
    expect($answer['removed'])->toBe([$this->rice->id]);
});

it('sends a new product', function (): void {
    $answer = tuAfter(fn () => Product::create([
        'name' => 'Fresh', 'sku' => 'TU-NEW', 'main_category_id' => $this->rice->main_category_id, 'base_unit_id' => UnitOfMeasure::first()->id,
    ]));

    expect(array_column($answer['products'], 'sku'))->toBe(['TU-NEW']);
});

it('answers about products a till asks for by name', function (): void {
    $first = tuAsk()->json();
    $this->postJson(tenantUrl('/pos/updates'), ['branch_id' => $this->branch->id, 'recheck' => [$this->soap->id]] + $first)
        ->assertJsonPath('products.0.id', $this->soap->id)->assertJsonCount(1, 'products');
});

it('sends the whole catalogue again when a setting or category behind it changes', function (): void {
    $first = tuAsk()->json();
    $this->travel(5)->seconds();
    $this->rice->mainCategory->update(['name' => 'Groceries']);
    $second = tuAsk($first)->assertJsonPath('full', true)->json();
    expect(array_unique(array_column($second['products'], 'main_category')))->toBe(['Groceries']);

    $this->travel(5)->seconds();
    setTenantSettings(['pos_approval_passwords_enabled' => true]);
    tuAsk($second)->assertJsonPath('full', true);
});

it('sends a deal when it starts by the clock', function (): void {
    Deal::create(['name' => 'Evening', 'discount_type_id' => DiscountType::where('code', 'percentage')->value('id'), 'discount_value' => 10, 'applies_to_all' => true, 'is_active' => true, 'starts_at' => now()->addMinute(), 'ends_at' => now()->addDay()]);
    $first = tuAsk()->assertJsonPath('deals', [])->json();

    $this->travel(2)->minutes();
    $answer = tuAsk($first)->json();
    expect($answer['deals'][0]['name'])->toBe('Evening')
        ->and(collect($answer['deals'][0]['products'])->sort()->values()->all())->toBe([$this->rice->id, $this->soap->id]);
});

it('sends customers added, edited and switched off', function (): void {
    $customer = null;
    $answer = tuAfter(function () use (&$customer): void {
        $customer = Customer::create(['business_name' => 'New shop', 'phone' => '0771234567']);
    });
    expect($answer['customers']['rows'])->toBe([['id' => $customer->id, 'business_name' => 'New shop', 'phone' => '0771234567']]);

    $next = tuAsk($answer)->assertJsonMissingPath('customers')->json();
    $customer->update(['is_active' => false]);
    tuAsk($next)->assertJsonPath('customers.removed', [$customer->id]);
});

it('sends a sale put on hold at another till', function (): void {
    $answer = tuAfter(fn () => expect(spPos()->holdSale(['items' => [spLine($this->rice)]])['ok'])->toBeTrue());
    expect($answer['held'])->toHaveCount(1);
});

it('sends a setting the page was opened with, and only when it differs', function (): void {
    $first = tuAsk()->json();
    $this->travel(10)->minutes();
    $same = tuAsk($first)->assertJsonMissingPath('page')->json();

    setTenantSettings(['pos_credit_sales_enabled' => ! $first['page']['creditSalesEnabled']]);
    tuAsk($same + $first)->assertJsonPath('page.creditSalesEnabled', ! $first['page']['creditSalesEnabled']);
});

it('keeps to the till\'s own branch', function (): void {
    $other = testBranch(['name' => 'Elsewhere']);
    $answer = tuAfter(function () use ($other): void {
        app(CurrentContext::class)->setBranch($other->id);
        $grn = app(GrnService::class)->create(['branch_id' => $other->id], [[
            'product_id' => $this->rice->id, 'unit_id' => null, 'min_sale_price' => null, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 160,
        ]]);
        app(GrnService::class)->confirm($grn, auth()->id());
    });

    foreach ($answer['products'] ?? [] as $product) {
        expect($product['quantity'])->toEqual(10)->and($product['price_max'])->toEqual(100);
    }
});

it('refuses someone without the POS, and a branch that is not theirs', function (): void {
    $this->actingAs(userWithPermissions('isms_deals.access'));
    $this->postJson(tenantUrl('/pos/updates'), ['branch_id' => $this->branch->id])->assertForbidden();

    session()->flush();
    $cashier = userWithPermissions('pos.access');
    $cashier->warehouses()->attach(Branch::create(['name' => 'Theirs', 'is_active' => true])->id);
    $this->actingAs($cashier);
    $this->postJson(tenantUrl('/pos/updates'), ['branch_id' => $this->branch->id])->assertForbidden();
});

it('does not save the session it was asked with, so it cannot undo what the cashier just did', function (): void {
    tuAsk();
    expect(session()->getHandler())->toBeInstanceOf(NullSessionHandler::class)->and(session('pos_kept_alive_at'))->toBeNull();
});

it('keeps a working cashier signed in, writing the session once in a while', function (): void {
    $this->postJson(tenantUrl('/pos/updates'), ['branch_id' => $this->branch->id, 'active' => true])->assertOk();
    expect(session()->getHandler())->not->toBeInstanceOf(NullSessionHandler::class)->and(session('pos_kept_alive_at'))->toBe(now()->getTimestamp());

    $this->postJson(tenantUrl('/pos/updates'), ['branch_id' => $this->branch->id, 'active' => true])->assertOk();
    expect(session()->getHandler())->toBeInstanceOf(NullSessionHandler::class);
});
