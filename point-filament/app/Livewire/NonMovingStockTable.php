<?php

namespace App\Livewire;

use App\Models\Catalog\Product;
use App\Models\Sales\InvoiceItem;
use Illuminate\Database\Eloquent\Builder;
use Livewire\WithPagination;
use Livewire\Component;

class NonMovingStockTable extends Component
{
    public $page = 1;

    public function gotoPage($page)
    {
        $this->page = $page;
    }

    public function render()
    {
        $startDate = now()->subDays(30)->toDateString();
        $endDate = now()->toDateString();

        $soldProductIds = InvoiceItem::query()
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->whereBetween('invoices.created_at', [$startDate, $endDate])
            ->pluck('invoice_items.product_id')
            ->toArray();

        $query = Product::query()
            ->withoutGlobalScope(\App\Models\Concerns\BranchScope::class)
            ->where('name', 'not like', '%bag%')
            ->where('name', 'not like', '%Bag%')
            ->whereNotIn('id', $soldProductIds)
            ->with(['mainCategory'])
            ->withSum('branchStock as stock', 'quantity')
            ->orderBy('name');

        $products = $query->paginate(10, ['page' => $this->page]);
        $products->onEachSide(2); // Show only 2 pages on each side of current page

        return view('livewire.non-moving-stock-table', [
            'products' => $products,
        ]);
    }
}
