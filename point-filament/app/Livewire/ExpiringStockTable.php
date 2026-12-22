<?php

namespace App\Livewire;

use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Services\CurrentContext;
use App\Support\Quantity;
use Carbon\Carbon;
use Livewire\WithPagination;
use Livewire\Component;

class ExpiringStockTable extends Component
{
    public $page = 1;

    protected $paginationTheme = 'tailwind';

    /** Days ahead of expiry flagged on the dashboard. */
    public const WINDOW_DAYS = 30;

    public function gotoPage($page)
    {
        $this->page = $page;
    }

    public function render()
    {
        $branchId = app(CurrentContext::class)->branchId();
        $today = Carbon::today();

        $ids = StockBatch::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereNotNull('expiry_date')
            ->where(fn ($q) => $q->where('available_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))
            ->whereHas('status', fn ($q) => $q->whereIn('code', [Status::BATCH_ACTIVE, Status::BATCH_EXPIRED]))
            ->fefoOrder()
            ->get(['id', 'expiry_date'])
            ->map(fn (StockBatch $b): array => [
                'id' => $b->id,
                'days_until' => (int) $today->diffInDays($b->expiry_date, false),
            ])
            ->filter(fn (array $r): bool => $r['days_until'] < 0 || $r['days_until'] <= self::WINDOW_DAYS)
            ->sortBy('days_until')
            ->pluck('id');

        $batches = StockBatch::query()
            ->with(['product:id,name,sku,base_unit_id', 'product.baseUnit:id,code,name'])
            ->whereIn('id', $ids)
            ->orderBy('expiry_date')
            ->get();

        // Pagination
        $currentPage = $this->page;
        $perPage = 15;
        $pagedItems = $batches->forPage($currentPage, $perPage);
        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $pagedItems,
            $batches->count(),
            $perPage,
            $currentPage,
            ['path' => request()->url(), 'query' => request()->query()]
        );
        $paginator->onEachSide(2); // Show only 2 pages on each side of current page

        return view('livewire.expiring-stock-table', [
            'batches' => $paginator,
            'today' => $today,
            'windowDays' => self::WINDOW_DAYS,
        ]);
    }

    public function getExpiryStatus($batch, $today)
    {
        $days = (int) $today->diffInDays($batch->expiry_date, false);
        
        if ($days < 0) {
            return ['expired', 'Expired', 'danger', 'heroicon-m-x-circle'];
        } elseif ($days <= 7) {
            return ['critical', 'Critical', 'danger', 'heroicon-m-exclamation-triangle'];
        } else {
            return ['warning', 'Warning', 'warning', 'heroicon-m-clock'];
        }
    }

    public function getDaysText($days)
    {
        if ($days < 0) {
            return abs($days) . ' days ago';
        } elseif ($days === 0) {
            return 'today';
        } else {
            return $days . ' days left';
        }
    }
}
