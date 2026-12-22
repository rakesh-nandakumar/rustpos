<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Analysis\ProductMovementAnalysis;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;

class ProductMovementDashboardWidget extends Widget
{
    protected string $view = 'filament.widgets.product-movement-dashboard-widget';

    protected static ?int $sort = 7;

    protected static bool $isLazy = false;

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->user()?->hasPermissionTo('dashboard.access') ?? false;
    }

    public $kpiData;
    public $chartData;
    public $branchId;
    public $nonMovingPeriod = 'all';
    public $nonMovingQuarter = 'current';
    public $nonMovingWeek = 'current';

    public function mount(): void
    {
        $this->branchId = app(\App\Services\CurrentContext::class)->branchId();

        $productMovement = new ProductMovementAnalysis();
        $productMovement->fastMovingPeriod = 'all';
        $productMovement->fastMovingQuarter = 'current';
        $productMovement->fastMovingWeek = 'current';
        $productMovement->slowMovingPeriod = 'all';
        $productMovement->slowMovingQuarter = 'current';
        $productMovement->slowMovingWeek = 'current';
        $productMovement->branchId = $this->branchId;

        $this->kpiData = $productMovement->getKpiData();
        $this->chartData = $productMovement->getChartData();
    }

    public function getView(): View
    {
        return view($this->view, [
            'kpiData' => $this->kpiData,
            'chartData' => $this->chartData,
        ]);
    }
}
