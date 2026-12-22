<?php

namespace App\Filament\Widgets;

use App\Services\CurrentContext;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

/**
 * KPI header widget for Sales Orders list page.
 * Shows total orders, total value, and order counts by status.
 */
class SalesOrderTotalsOverview extends Widget
{
    use InteractsWithPageTable;

    protected string $view = 'filament.widgets.sales-order-totals-overview';

    // Take the full width of the header widget grid instead of half
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        // Only show on the Sales Orders list page, not on dashboard
        $currentPage = request()->route()?->getName();
        return (Auth::user()?->hasPermissionTo('isms_sales_orders.view') ?? false)
            && str($currentPage)->contains('sales-orders');
    }

    protected function getTablePage(): string
    {
        return \App\Filament\Resources\SalesOrderResource\Pages\ListSalesOrders::class;
    }

    public function getViewData(): array
    {
        $query = $this->getPageTableQuery();

        return [
            'currency' => app(CurrentContext::class)->currencySymbol(),
            'totalOrders' => (clone $query)->count(),
            'totalValue' => (float) (clone $query)->sum('net_total'),
            'pendingCount' => (clone $query)->whereHas('status', function ($q) {
                $q->where('code', 'pending');
            })->count(),
            'completedCount' => (clone $query)->whereHas('status', function ($q) {
                $q->where('code', 'completed');
            })->count(),
        ];
    }
}
