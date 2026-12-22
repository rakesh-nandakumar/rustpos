<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Analysis\SalesAnalysis;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;

class SalesAnalysisDashboardWidget extends Widget
{
    protected string $view = 'filament.widgets.sales-analysis-dashboard-widget';

    protected static ?int $sort = 6;

    protected static bool $isLazy = false;

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->user()?->hasPermissionTo('dashboard.access') ?? false;
    }

    public $kpiData;
    public $chartData;

    public function mount(): void
    {
        $salesAnalysis = new SalesAnalysis();
        $salesAnalysis->sharedPeriod = 'all';
        $salesAnalysis->sharedQuarter = 'current';
        $salesAnalysis->sharedWeek = 'current';
        $salesAnalysis->sharedMonth = 'current';
        $salesAnalysis->dayOfWeek = 'all';
        $salesAnalysis->tableFilters = ['group_by' => ['value' => 'all']];
        $salesAnalysis->branchId = app(\App\Services\CurrentContext::class)->branchId();

        $this->kpiData = $salesAnalysis->getKpiData();
        $this->chartData = $salesAnalysis->getChartData();
    }

    public function getView(): View
    {
        return view($this->view, [
            'kpiData' => $this->kpiData,
            'chartData' => $this->chartData,
        ]);
    }
}
