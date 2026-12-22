<?php

namespace App\Filament\Central\Pages;

use App\Filament\Central\Widgets\TenantActivityLogWidget;
use App\Filament\Central\Widgets\TenantFinancialsWidget;
use App\Filament\Central\Widgets\TenantMetricChart;
use App\Filament\Central\Widgets\TenantPeopleWidget;
use App\Filament\Central\Widgets\TenantSignalsWidget;
use App\Filament\Central\Widgets\TenantSummaryWidget;
use App\Filament\Central\Widgets\TenantUsagePieChart;
use App\Filament\Central\Widgets\TenantUsageWidget;
use App\Services\Central\BusinessPulseService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public static function canAccess(): bool
    {
        return (bool) Auth::guard('central')->user()?->is_active;
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('days')->label('Period')->options(BusinessPulseService::PERIODS)->default(28)->required()->selectablePlaceholder(false),
            Select::make('currency')->label('Currency')->options(fn () => array_combine($codes = app(BusinessPulseService::class)->currencies() ?: ['LKR'], $codes))
                ->default(fn () => (in_array('LKR', $codes = app(BusinessPulseService::class)->currencies(), true) ? 'LKR' : ($codes[0] ?? 'LKR')))
                ->afterStateUpdated(fn (Set $set) => $set('tenant_id', null))->required()->selectablePlaceholder(false),
            Select::make('tenant_id')->label('Tenant')->placeholder('Compare tenants')
                ->options(fn ($get) => app(BusinessPulseService::class)->tenantOptions($get('currency') ?: 'LKR'))
                ->searchable()->preload(),
        ])->columns(3);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            // Preserve the original dashboard in its original order.
            Grid::make($this->getColumns())->schema(fn () => $this->getWidgetsSchemaComponents(parent::getWidgets())),
            Section::make('Tenant insights')
                ->description('Compare named tenants, or choose one tenant to see its users and activity. Financial figures belong to each business.')
                ->schema([EmbeddedSchema::make('filtersForm')]),
            Grid::make($this->getColumns())->schema(function (): array {
                $widgets = $this->getWidgetsSchemaComponents($this->insightWidgets());
                $widgets[0]->visible(filled($this->filters['tenant_id'] ?? null));

                return $widgets;
            }),
        ]);
    }

    public function getWidgets(): array
    {
        return [...parent::getWidgets(), ...$this->insightWidgets()];
    }

    protected function insightWidgets(): array
    {
        return [
            TenantSummaryWidget::class,
            TenantFinancialsWidget::class,
            TenantSignalsWidget::class,
            TenantMetricChart::make(['metric' => 'sales']),
            TenantMetricChart::make(['metric' => 'profit']),
            TenantMetricChart::make(['metric' => 'returns']),
            TenantUsagePieChart::class,
            TenantMetricChart::make(['metric' => 'activity']),
            TenantMetricChart::make(['metric' => 'users']),
            TenantUsageWidget::class,
            TenantPeopleWidget::class,
            TenantActivityLogWidget::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('refreshInsights')->label('Refresh tenant insights')->icon('heroicon-m-arrow-path')->color('gray')->action(fn () => $this->refreshData())];
    }

    public function refreshData(): void
    {
        app(BusinessPulseService::class)->dashboardReport($this->filters ?? [], refresh: true);
        $this->filters['revision'] = (int) ($this->filters['revision'] ?? 0) + 1;
        $this->updatedFilters();
    }
}
