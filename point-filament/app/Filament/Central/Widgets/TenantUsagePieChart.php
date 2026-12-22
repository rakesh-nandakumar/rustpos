<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Widgets\Concerns\HasTenantInsights;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;

class TenantUsagePieChart extends ChartWidget
{
    use HasTenantInsights;

    protected ?string $maxHeight = '350px';

    protected ?string $emptyStateHeading = 'No recorded actions in this period';

    protected function getType(): string
    {
        return 'doughnut';
    }

    public function getHeading(): string|Htmlable|null
    {
        return filled($this->pageFilters['tenant_id'] ?? null) ? 'Usage share by user' : 'System usage by tenant';
    }

    public function getDescription(): string|Htmlable|null
    {
        return $this->insightDescription().'. Share of saved audit events; this is activity volume, not hours online.';
    }

    protected function getData(): array
    {
        $report = $this->insightReport();
        $selected = filled($this->pageFilters['tenant_id'] ?? null);
        $rows = collect($selected ? $report['people'] : $report['tenants'])->where('events', '>', 0)->sortByDesc('events')->values();
        $top = $rows->take(6);
        $labels = $top->map(fn ($row) => $row['name'].($selected && $rows->where('name', $row['name'])->count() > 1 ? ' (#'.$row['id'].')' : ''))->all();
        $values = $top->pluck('events')->all();
        if ($rows->count() > 6) {
            $labels[] = $selected ? 'Other users' : 'Other tenants';
            $values[] = $rows->slice(6)->sum('events');
        }
        if ($selected) {
            $system = max(0, ($report['tenants'][0]['events'] ?? 0) - $rows->sum('events'));
            if ($system > 0) {
                $labels[] = 'System / unattributed';
                $values[] = $system;
            }
        }
        if (array_sum($values) === 0) {
            return [];
        }

        return ['labels' => $labels, 'datasets' => [['label' => 'Recorded actions', 'data' => $values,
            'backgroundColor' => ['#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#f43f5e', '#06b6d4', '#64748b', '#a3a3a3'], 'borderWidth' => 0]]];
    }

    protected function getOptions(): array
    {
        return ['plugins' => ['legend' => ['position' => 'bottom']], 'cutout' => '55%'];
    }
}
