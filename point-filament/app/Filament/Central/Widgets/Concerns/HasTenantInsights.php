<?php

namespace App\Filament\Central\Widgets\Concerns;

use App\Services\Central\BusinessPulseService;
use Filament\Support\ArrayRecord;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

trait HasTenantInsights
{
    use InteractsWithPageFilters;

    public static function isDiscovered(): bool
    {
        return false;
    }

    private ?array $insightCache = null;

    private ?string $insightFilterKey = null;

    public static function canView(): bool
    {
        return (bool) Auth::guard('central')->user()?->is_active;
    }

    protected function insightReport(): array
    {
        $key = json_encode($this->pageFilters);
        if ($this->insightFilterKey !== $key) {
            $this->insightCache = null;
            $this->insightFilterKey = $key;
        }

        return $this->insightCache ??= app(BusinessPulseService::class)->dashboardReport($this->pageFilters ?? []);
    }

    public function updatedPageFilters(): void
    {
        $this->insightCache = null;
        if (method_exists($this, 'resetTablePage')) {
            $this->resetTablePage();
        }
    }

    protected function insightScope(): array
    {
        return app(BusinessPulseService::class)->scope($this->pageFilters ?? []);
    }

    protected function insightDescription(): string
    {
        $report = $this->insightReport();

        return $report['from'].' – '.$report['to'].' · '.$report['currency'].' · '.(filled($this->pageFilters['tenant_id'] ?? null) ? ($report['tenants'][0]['name'] ?? 'Tenant') : 'Each business is shown separately');
    }

    protected function insightRecords(Collection $rows, ?string $search, ?string $sortColumn, ?string $sortDirection, int|string $page, int|string $recordsPerPage): LengthAwarePaginator
    {
        if (filled($search)) {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(fn ($row) => str_contains(mb_strtolower(($row['name'] ?? '').' '.($row['tenant'] ?? '').' '.($row['title'] ?? '')), $needle));
        }
        if ($sortColumn !== null) {
            $rows = $sortDirection === 'desc' ? $rows->sortByDesc($sortColumn) : $rows->sortBy($sortColumn);
        }
        $perPage = $recordsPerPage === 'all' ? max(1, $rows->count()) : max(1, (int) $recordsPerPage);

        $rows = $rows->map(fn ($row) => $row + [ArrayRecord::getKeyName() => isset($row['id']) ? (string) $row['id'] : $row['tenant_id'].'-'.sha1($row['title'])]);

        return new LengthAwarePaginator($rows->values()->forPage((int) $page, $perPage), $rows->count(), $perPage, (int) $page);
    }

    protected function insightTable(Table $table, string $dataset): Table
    {
        return $table->description(fn () => $this->insightDescription())
            ->records(fn (?string $search, ?string $sortColumn, ?string $sortDirection, int|string $page, int|string $recordsPerPage) => $this->insightRecords(
                collect($this->insightReport()[$dataset]), $search, $sortColumn, $sortDirection, $page, $recordsPerPage))
            ->paginationPageOptions([10, 25, 50])->defaultPaginationPageOption(10);
    }
}
