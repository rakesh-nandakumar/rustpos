<?php

use App\Models\Catalog\Product;
use App\Services\CurrentContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('backfills existing inventory snapshots from the products workspace on supported database drivers', function (): void {
    $firstTenant = currentTestTenant();
    $firstProduct = Product::create(['name' => 'First product', 'sku' => 'SNAPSHOT-1']);
    $secondTenant = testTenant();
    $secondProduct = Product::create(['name' => 'Second product', 'sku' => 'SNAPSHOT-2']);

    Schema::drop('inventory_snapshots');
    (require database_path('migrations/2026_11_14_055739_create_inventory_snapshots_table.php'))->up();
    foreach ([$firstProduct, $secondProduct] as $product) {
        DB::table('inventory_snapshots')->insert(['product_id' => $product->id, 'snapshot_date' => '2026-11-14', 'stock_quantity' => 3]);
    }
    (require database_path('migrations/2026_11_14_064336_add_tenant_id_to_inventory_snapshots_table.php'))->up();

    expect(DB::table('inventory_snapshots')->where('product_id', $firstProduct->id)->value('tenant_id'))->toBe($firstTenant->id)
        ->and(DB::table('inventory_snapshots')->where('product_id', $secondProduct->id)->value('tenant_id'))->toBe($secondTenant->id)
        ->and(DB::table('inventory_snapshots')->sum('stock_quantity'))->toBe(6);
    app(CurrentContext::class)->setTenant($firstTenant);
});
