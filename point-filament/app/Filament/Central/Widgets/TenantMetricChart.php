<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Widgets\Concerns\HasTenantInsights;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;

class TenantMetricChart extends ChartWidget
{
    use HasTenantInsights;

    #[Locked]
    public string $metric = 'sales';

    protected ?string $maxHeight = '350px';

    protected ?string $emptyStateHeading = 'No data for this period';

    protected ?string $emptyStateDescription = 'Choose another period or tenant.';

    protected function getType(): string
    {
        return 'bar';
    }

    public function getHeading(): string|Htmlable|null
    {
        $selected = filled($this->pageFilters['tenant_id'] ?? null);
        $interval = (int) ($this->pageFilters['days'] ?? 28) > 28 ? 'Weekly' : 'Daily';
        $heading = match ($this->metric) {
            'sales' => $selected ? $interval.' net sales' : 'Sales by tenant',
            'profit' => $selected ? $interval.' profit or loss' : 'Profit or loss by tenant',
            'returns' => $selected ? $interval.' returns' : 'Returns by tenant',
            'activity' => $selected ? 'Recorded actions by user' : 'Recorded actions by tenant',
            'users' => $selected ? 'Sales & returns handled by user' : 'Users with activity by tenant',
            default => abort(422),
        };

        return $heading;
    }

    public function getDescription(): string|Htmlable|null
    {
        $note = match ($this->metric) {
            'profit' => ' Recorded costs only; missing costs make profit provisional.',
            'returns' => ' Returned sales value, excluding VAT; cash refunds are listed in the table.',
            'activity' => ' Audit events measure recorded actions, not time spent online.',
            'users' => filled($this->pageFilters['tenant_id'] ?? null) ? ' Invoice and return counts attributed to their recorded creator.' : ' Users with a saved action, sale or return during the period.',
            default => ' Net sales after discounts and returns; VAT excluded.',
        };

        $limit = blank($this->pageFilters['tenant_id'] ?? null) || in_array($this->metric, ['activity', 'users'], true)
            ? ' Up to 10 businesses or people are shown; tables include the full list.' : '';

        return $this->insightDescription().'.'.$note.$limit;
    }

    protected function getData(): array
    {
        $report = $this->insightReport();
        $selected = filled($this->pageFilters['tenant_id'] ?? null);
        $financial = in_array($this->metric, ['sales', 'profit', 'returns'], true);
        if ($selected && $financial) {
            $field = ['sales' => 'sales', 'profit' => 'net_profit', 'returns' => 'returns'][$this->metric];
            $rows = collect($report['trend']);
            if ($report['days'] > 28) {
                $rows = $rows->chunk(7)->map(fn ($week) => ['date' => 'Week of '.$week->first()['date'], $field => $week->sum($field)]);
            }
            $label = ['sales' => 'Net sales', 'profit' => 'Recorded net profit / loss', 'returns' => 'Returned sales'][$this->metric].' ('.$report['currency'].')';
            $data = $rows->pluck($field)->map(fn ($v) => round((float) $v, 2))->values()->all();
            if (! collect($data)->contains(fn ($value) => $value != 0)) {
                return [];
            }

            return ['labels' => $rows->pluck('date')->values()->all(), 'datasets' => [[
                'label' => $label, 'data' => $data,
                ...($this->metric === 'profit' ? ['backgroundColor' => array_map(fn ($v) => $v < 0 ? '#f43f5e' : '#10b981', $data)] : []),
            ]]];
        }
        if ($selected) {
            $rows = collect($report['people'])->sortByDesc($this->metric === 'users' ? 'invoices' : 'events')->take(10)->values();
            $datasets = $this->metric === 'users'
                ? [['label' => 'Invoices handled', 'data' => $rows->pluck('invoices')->all()], ['label' => 'Returns handled', 'data' => $rows->pluck('returns')->all(), 'backgroundColor' => '#f59e0b']]
                : [['label' => 'Audit events', 'data' => $rows->pluck('events')->all()]];
        } else {
            $field = ['sales' => 'net_sales', 'profit' => 'net_profit', 'returns' => 'returned_sales', 'activity' => 'events', 'users' => 'active_users'][$this->metric] ?? abort(422);
            $rows = collect($report['tenants'])->filter(fn ($row) => abs($row[$field]) > 0.000001)->sortByDesc(fn ($row) => abs($row[$field]))->take(10)->values();
            $data = $rows->pluck($field)->map(fn ($v) => round((float) $v, 2))->all();
            $datasets = [['label' => match ($this->metric) {
                'sales' => 'Net sales', 'profit' => 'Recorded net profit / loss', 'returns' => 'Returned sales', 'activity' => 'Audit events', 'users' => 'Users with activity',
            }.($financial ? ' ('.$report['currency'].')' : ''), 'data' => $data,
                ...($this->metric === 'profit' ? ['backgroundColor' => array_map(fn ($v) => $v < 0 ? '#f43f5e' : '#10b981', $data)] : []),
            ]];
        }
        if ($rows->isEmpty() || ! collect($datasets)->flatMap(fn ($set) => $set['data'])->contains(fn ($value) => $value != 0)) {
            return [];
        }

        return ['labels' => $rows->map(fn ($row) => $row['name'].($selected && $rows->where('name', $row['name'])->count() > 1 ? ' (#'.$row['id'].')' : ''))->all(), 'datasets' => $datasets];
    }

    protected function getOptions(): array
    {
        $vertical = filled($this->pageFilters['tenant_id'] ?? null) && in_array($this->metric, ['sales', 'profit', 'returns'], true);

        return ['indexAxis' => $vertical ? 'x' : 'y', 'plugins' => ['legend' => ['display' => $this->metric === 'users' && filled($this->pageFilters['tenant_id'] ?? null)]],
            'scales' => [$vertical ? 'y' : 'x' => ['beginAtZero' => true, 'ticks' => ['precision' => in_array($this->metric, ['activity', 'users'], true) ? 0 : 2]],
                $vertical ? 'x' : 'y' => ['ticks' => ['autoSkip' => $vertical, 'maxTicksLimit' => $vertical ? 7 : 10]]]];
    }
}
