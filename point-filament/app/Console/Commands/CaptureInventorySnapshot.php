<?php

namespace App\Console\Commands;

use App\Models\Catalog\Product;
use App\Models\Inventory\InventorySnapshot;
use App\Models\Inventory\StockBatch;
use App\Models\Scopes\BranchScope;
use App\Services\BatchService;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CaptureInventorySnapshot extends Command
{
    protected $signature = 'app:capture-inventory-snapshot {--date= : The date to capture snapshot for (YYYY-MM-DD). Defaults to today.}';

    protected $description = 'Capture daily inventory snapshot (stock, value and price range per product per branch)';

    public function handle(): int
    {
        return app(CurrentContext::class)->runWithoutTenant(function () {
            $date = $this->option('date') ? $this->option('date') : now()->toDateString();
            Log::info("Starting inventory snapshot for date: {$date}");

            $branches = DB::table('warehouses')->get();

            foreach ($branches as $branch) {
                $count = 0;

                // Every lot is valued separately, using the same active/available
                // lots as the current report.
                $values = StockBatch::query()
                    ->withoutGlobalScope(BranchScope::class)
                    ->where('branch_id', $branch->id)
                    ->active()
                    ->where('available_quantity', '>', 0)
                    ->whereNotNull('sale_price')
                    ->selectRaw('product_id, SUM(available_quantity * sale_price) as total_value')
                    ->groupBy('product_id')
                    ->pluck('total_value', 'product_id');

                $costValues = $branch->tenant_id === null
                    ? null
                    : app(CurrentContext::class)->runForTenant((int) $branch->tenant_id, function () use ($branch) {
                        if (! app(CostTracking::class)->enabled()) {
                            return null;
                        }

                        return StockBatch::query()
                            ->withoutGlobalScope(BranchScope::class)
                            ->where('branch_id', $branch->id)
                            ->active()
                            ->where('available_quantity', '>', 0)
                            ->selectRaw('product_id, SUM(available_quantity * COALESCE(batch_cost, 0)) as total_value')
                            ->groupBy('product_id')
                            ->pluck('total_value', 'product_id');
                    });

                DB::transaction(function () use ($branch, $date, $values, $costValues, &$count) {
                    Product::query()
                        ->withStockFor($branch->id)
                        ->orderBy('products.id')
                        ->get()
                        ->chunk(500)
                        ->each(function ($chunk) use ($branch, $date, $values, $costValues, &$count) {
                            // One price-range query per chunk, not per product.
                            $ids = $chunk->pluck('id')->map(fn ($id) => (int) $id)->all();
                            $ranges = app(BatchService::class)->priceRangesFor($ids, $branch->id);

                            foreach ($chunk as $product) {
                                $range = $ranges[(int) $product->id] ?? null;

                                InventorySnapshot::updateOrCreate(
                                    [
                                        'snapshot_date' => $date,
                                        'product_id' => $product->id,
                                        'branch_id' => $branch->id,
                                    ],
                                    [
                                        'tenant_id' => $product->tenant_id,
                                        'stock_quantity' => (float) ($product->stock ?? 0),
                                        'stock_value' => (float) ($values[$product->id] ?? 0),
                                        'stock_cost_value' => $costValues === null ? null : (float) ($costValues[$product->id] ?? 0),
                                        'reorder_level' => $product->reorder_level,
                                        'sale_price_min' => $range['price_min'] ?? null,
                                        'sale_price_max' => $range['price_max'] ?? null,
                                    ]
                                );

                                $count++;
                            }
                        });
                });

                Log::info("Captured {$count} products for branch {$branch->name}");
            }

        Log::info("Inventory snapshot completed for date: {$date}");
        $this->info("Inventory snapshot captured for {$date}.");

        return Command::SUCCESS;
        });
    }
}
