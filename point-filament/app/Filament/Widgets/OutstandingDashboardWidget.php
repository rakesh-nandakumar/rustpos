<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Analysis\OutstandingAnalysis;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;

class OutstandingDashboardWidget extends Widget
{
    protected string $view = 'filament.widgets.outstanding-dashboard-widget';

    protected static ?int $sort = 8;

    protected static bool $isLazy = false;

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->user()?->hasPermissionTo('dashboard.access') ?? false;
    }

    public $kpiData;
    public $chartData;
    public $reportDescription;

    public function mount(): void
    {
        $outstanding = new OutstandingAnalysis();
        $outstanding->branchId = app(\App\Services\CurrentContext::class)->branchId();

        $this->kpiData = $outstanding->getKpiData();
        $this->chartData = $outstanding->getChartData();
        $this->reportDescription = $outstanding->reportDescription();
    }

    public function getView(): View
    {
        return view($this->view, [
            'kpiData' => $this->kpiData,
            'chartData' => $this->chartData,
            'reportDescription' => $this->reportDescription,
        ]);
    }
}
