<div class="pm-table-container">
    <table class="pm-data-table">
        <thead>
            <tr>
                <th>Product Name</th>
                <th>Category</th>
            </tr>
        </thead>
        <tbody>
            @forelse($products as $product)
                <tr>
                    <td>{{ $product->name }}</td>
                    <td>{{ $product->mainCategory->name ?? 'N/A' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="2" class="text-center py-4 text-gray-400">No non-moving products found</td>
                </tr>
            @endforelse
        </tbody>
    </table>
    <div class="pm-pagination">
        @if($products->hasPages())
            <button wire:click="gotoPage({{ $products->currentPage() - 1 }})" {{ $products->onFirstPage() ? 'disabled' : '' }}>&laquo;</button>
            @php
                $currentPage = $products->currentPage();
                $lastPage = $products->lastPage();
                $start = max(1, $currentPage - 2);
                $end = min($lastPage, $currentPage + 2);
            @endphp
            @if($start > 1)
                <button wire:click="gotoPage(1)">1</button>
                @if($start > 2)
                    <span>...</span>
                @endif
            @endif
            @for($i = $start; $i <= $end; $i++)
                @if($i == $currentPage)
                    <span class="active" style="background: linear-gradient(135deg, #3b82f6, #2563eb) !important; color: white !important; border-color: #3b82f6 !important; font-weight: 700 !important; transform: scale(1.1) !important;">{{ $i }}</span>
                @else
                    <button wire:click="gotoPage({{ $i }})">{{ $i }}</button>
                @endif
            @endfor
            @if($end < $lastPage)
                @if($end < $lastPage - 1)
                    <span>...</span>
                @endif
                <button wire:click="gotoPage({{ $lastPage }})">{{ $lastPage }}</button>
            @endif
            <button wire:click="gotoPage({{ $products->currentPage() + 1 }})" {{ $products->hasMorePages() ? '' : 'disabled' }}>&raquo;</button>
        @endif
    </div>
</div>

<style>
    .pm-table-container { background: #1f2937; border-radius: 1rem; padding: 1rem; }
    .pm-data-table { width: 100%; border-collapse: collapse; }
    .pm-data-table th { text-align: left; padding: 0.75rem; border-bottom: 2px solid #374151; font-weight: 600; color: #e5e7eb; }
    .pm-data-table td { padding: 0.75rem; border-bottom: 1px solid #374151; color: #d1d5db; }
    .pm-data-table tr:hover { background: #374151; }
    .pm-pagination { display: flex; gap: 0.5rem; justify-content: center; margin-top: 1rem; align-items: center; }
    .pm-pagination button, .pm-pagination span { padding: 0.5rem 0.75rem; border: 1px solid #4b5563; border-radius: 0.375rem; color: #e5e7eb; background: transparent; cursor: pointer; min-width: 2.5rem; }
    .pm-pagination button:hover:not(:disabled) { background: #374151; }
    .pm-pagination button:disabled { opacity: 0.5; cursor: not-allowed; }
    .pm-pagination span.active {
        background: linear-gradient(135deg, #3b82f6, #2563eb);
        color: white;
        border-color: #3b82f6;
        font-weight: 700;
        transform: scale(1.1);
    }
</style>
