<?php

namespace App\Livewire;

use App\Models\Catalog\Product;
use App\Services\CurrentContext;
use App\Support\Quantity;
use Livewire\WithPagination;
use Livewire\Component;

class LowStockTable extends Component
{
    public $page = 1;

    protected $paginationTheme = 'tailwind';

    public function gotoPage($page)
    {
        $this->page = $page;
    }

    public function render()
    {
        $branchId = app(CurrentContext::class)->branchId();
        $threshold = 5; // Default threshold

        $query = Product::query()
            ->withoutGlobalScope(\App\Models\Concerns\BranchScope::class)
            ->with(['baseUnit:id,code,name,is_fractional'])
            ->withStockFor($branchId)
            ->where('name', 'not like', '%bag%')
            ->where('name', 'not like', '%Bag%')
            ->get();

        // Filter by threshold in PHP (same as original)
        $low = $query->filter(function ($product) use ($threshold) {
            $effectiveThreshold = $product->reorder_level !== null ? (float) $product->reorder_level : (float) $threshold;
            return ((float) ($product->stock ?? 0)) <= $effectiveThreshold;
        })->sortBy('stock');

        // Pagination
        $currentPage = $this->page;
        $perPage = 15;
        $pagedItems = $low->forPage($currentPage, $perPage);
        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $pagedItems,
            $low->count(),
            $perPage,
            $currentPage,
            ['path' => request()->url(), 'query' => request()->query()]
        );
        $paginator->onEachSide(2); // Show only 2 pages on each side of current page

        return view('livewire.low-stock-table', [
            'products' => $paginator,
            'threshold' => $threshold,
        ]);
    }

    public function getStatus($product, $threshold)
    {
        $stock = (float) ($product->stock ?? 0);
        $effectiveThreshold = $product->reorder_level !== null ? (float) $product->reorder_level : (float) $threshold;

        if ($stock <= 0) {
            return ['out', 'Out of stock', 'danger', 'heroicon-m-x-circle'];
        } elseif ($stock <= $effectiveThreshold / 2) {
            return ['critical', 'Critical', 'danger', 'heroicon-m-exclamation-triangle'];
        } else {
            return ['low', 'Low', 'warning', 'heroicon-m-arrow-trending-down'];
        }
    }

    public function getStockLevelPct($product, $threshold)
    {
        $effectiveThreshold = $product->reorder_level !== null ? (float) $product->reorder_level : (float) $threshold;
        $stock = (float) ($product->stock ?? 0);
        $pct = $effectiveThreshold > 0 ? max(0, min(100, $stock / $effectiveThreshold * 100)) : 0;

        $color = match ($this->getStatus($product, $threshold)[0]) {
            'out' => 'linear-gradient(90deg,#f43f5e,#e11d48)',
            'critical' => 'linear-gradient(90deg,#f97316,#f43f5e)',
            default => 'linear-gradient(90deg,#f59e0b,#f97316)',
        };

        return [
            'pct' => round($pct),
            'color' => $color,
        ];
    }
}
