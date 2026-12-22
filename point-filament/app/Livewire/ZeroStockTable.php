<?php

namespace App\Livewire;

use App\Models\Catalog\Product;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;
use Livewire\Component;

class ZeroStockTable extends Component
{
    public $page = 1;

    public function gotoPage($page)
    {
        $this->page = $page;
    }

    public function render()
    {
        $query = Product::query()
            ->withoutGlobalScope(\App\Models\Concerns\BranchScope::class)
            ->where('name', 'not like', '%bag%')
            ->where('name', 'not like', '%Bag%')
            ->with(['mainCategory'])
            ->withSum('branchStock as stock', 'quantity')
            ->having('stock', '<=', 0)
            ->orderBy('name');

        $products = $query->paginate(10, ['page' => $this->page]);
        $products->onEachSide(2); // Show only 2 pages on each side of current page

        return view('livewire.zero-stock-table', [
            'products' => $products,
        ]);
    }
}
