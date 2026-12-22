<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Widgets\Concerns\HasTenantInsights;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

class TenantSummaryWidget extends StatsOverviewWidget
{
    use HasTenantInsights;

    protected function getHeading(): ?string
    {
        return $this->insightReport()['tenants'][0]['name'] ?? 'Select a tenant';
    }

    protected function getDescription(): ?string
    {
        return $this->insightDescription();
    }

    protected function getStats(): array
    {
        if (blank($this->pageFilters['tenant_id'] ?? null)) {
            return [];
        }
        $report = $this->insightReport();
        $row = $report['tenants'][0] ?? null;
        if ($row === null) {
            return [];
        }
        $money = fn ($value) => Number::currency($value, in: $report['currency']);

        return [
            Stat::make('Net sales', $money($row['net_sales']))->description($row['invoices'].' saved invoices · VAT excluded'),
            Stat::make('Recorded profit / loss', $money($row['net_profit']))->color($row['net_profit'] < 0 ? 'danger' : 'success')
                ->description($row['estimated'] || $row['expense_count'] === 0 ? 'Provisional · review missing costs / expenses' : 'After recorded costs; unrecorded costs excluded'),
            Stat::make('Returned sales', $money($row['returned_sales']))->description($row['returns'].' returns · '.$money($row['refunded']).' cash refunded')->color('warning'),
            Stat::make('Users with activity', (string) $row['active_users'])->description($row['users'].' current user accounts'),
            Stat::make('Recorded actions', number_format($row['events']))->description('Saved audit events in this period'),
            Stat::make('Sign-ins', number_format($row['logins']))->description('Successful sign-in events in this period'),
        ];
    }
}
