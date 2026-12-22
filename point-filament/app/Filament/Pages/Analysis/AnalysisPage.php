<?php

namespace App\Filament\Pages\Analysis;

use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Facades\Auth;

abstract class AnalysisPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Analysis';

    protected static ?int $navigationSort = 100;

    protected string $view = 'filament.pages.analysis.analysis';

    /** Branch filter state, bound to the view's selector. */
    public ?string $branchId = null;

    /** The permission module key, e.g. `analysis_sales`. */
    abstract public static function moduleKey(): string;

    /**
     * The analysis's base query with filters applied.
     */
    abstract protected function reportQuery(): \Illuminate\Database\Eloquent\Builder;

    /**
     * Filter definitions for the analysis.
     */
    abstract protected function tableFilters(): array;

    /**
     * Table configuration.
     */
    abstract public function table(\Filament\Tables\Table $table): \Filament\Tables\Table;

    /**
     * Get chart data for the analysis page.
     * @return array<int, array<string, mixed>>
     */
    abstract public function getChartData(): array;

    /**
     * Get KPI summary cards data.
     * @return array<string, mixed>
     */
    abstract public function getKpiData(): array;

    public function mount(): void
    {
        $this->mountInteractsWithTable();
        $this->branchId = app(\App\Services\CurrentContext::class)->branchId();
    }

    public static function canAccess(): bool
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        if (!$user) {
            return false;
        }

        // Check user permission
        if (!$user->hasPermissionTo(static::moduleKey().'.access')) {
            return false;
        }

        // Check tenant entitlement for analytics
        $tenant = app(\App\Services\CurrentContext::class)->tenant();
        if (!$tenant) {
            return false;
        }

        // Check if tenant has analytics permission entitlement
        $entitledPermissions = $tenant->entitledPermissionNames();
        $hasAnalyticsEntitlement = in_array(static::moduleKey().'.access', $entitledPermissions);

        return $hasAnalyticsEntitlement;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /**
     * Get the branch filter value.
     */
    protected function branchFilter(): ?string
    {
        return $this->branchId === 'all' ? null : $this->branchId;
    }
}
