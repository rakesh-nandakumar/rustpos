<?php

namespace App\Filament\Widgets;

use App\Models\Inventory\Damage;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Services\CurrentContext;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

/**
 * The headline figures from Isms\IsmsDashboardController::index()
 * (docs/migration-plan.md Phase 11): today's sales and collections, the
 * outstanding balance, month-to-date damage cost, and the return rate.
 *
 * Branch scoping matches the source: a concrete branch when one is selected,
 * otherwise the All aggregate (which BranchScope still limits to the user's
 * accessible branches).
 */
class IsmsStatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    // UI: section header, live refresh, 3x2 grid
    protected ?string $pollingInterval = '60s';

    protected ?string $heading = 'Business snapshot';

    protected ?string $description = 'Sales, collections and returns at a glance for the selected branch.';

    protected function getColumns(): int
    {
        return 3;
    }

    public static function canView(): bool
    {
        return Auth::user()?->hasPermissionTo('dashboard.access') ?? false;
    }

    protected function getStats(): array
    {
        $context = app(CurrentContext::class);
        $branchId = $context->branchId();
        $today = Carbon::today();
        $monthStart = Carbon::now()->startOfMonth();

        // Force widget to respect branch context
        if ($context->isAllBranches()) {
            $branchId = null;
        }

        // Also check if no branch is set but we're not in all-branches mode
        if ($branchId === null && ! $context->isAllBranches()) {
            // Try to get from session directly as fallback
            $branchId = session('selected_branch_id');
        }

        $branchInvoice = fn () => Invoice::query()->when($branchId, fn ($q) => $q->where('invoices.branch_id', $branchId));

        // Match the archive page's midnight reset: invoices and cash activity
        // are assigned to their calendar date, even in an overnight session.
        $todaySessions = PosSession::query()->where(function ($activity) use ($today): void {
            $activity->whereDate('opened_at', $today)
                ->orWhereHas('invoices', fn ($invoices) => $invoices->whereDate('created_at', $today))
                ->orWhereHas('cashMovements', fn ($movements) => $movements->whereDate('created_at', $today));
        })->whereHas('till', fn ($till) => $till->whereNull('tills.deleted_at'));
        $context->restrictToAccessibleTills($todaySessions, 'pos_sessions.till_id');
        if ($branchId) {
            $todaySessions->where('branch_id', $branchId);
        }
        $todaySessionIds = $todaySessions->pluck('id');
        $todayInvoices = $branchInvoice()->whereIn('pos_session_id', $todaySessionIds)->whereDate('created_at', $today);
        $totalSalesToday = (float) (clone $todayInvoices)->sum('net_total');
        $totalPaidToday = (float) (clone $todayInvoices)->sum('paid_amount');
        $totalPending = (float) $branchInvoice()->where('balance', '>', 0)->sum('balance');

        $damageCostMtd = (float) Damage::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('created_at', '>=', $monthStart)
            ->sum('total_damage_cost');

        $invoicedThisMonth = (int) $branchInvoice()
            ->whereNotNull('pos_session_id')
            ->where('created_at', '>=', $monthStart)
            ->count();
        $returnsThisMonth = (int) ReturnDoc::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('created_at', '>=', $monthStart)
            ->count();

        $returnRate = $invoicedThisMonth > 0
            ? round($returnsThisMonth / $invoicedThisMonth * 100, 2)
            : 0;

        // ---------- UI only: 7-day sparkline series (grouped, no N+1) ----------
        $days = collect(range(6, 0))->map(fn ($i) => Carbon::today()->subDays($i));
        $from = $days->first();

        $daily = $branchInvoice()
            ->whereNotNull('invoices.pos_session_id')
            ->where('invoices.created_at', '>=', $from)
            ->selectRaw('DATE(invoices.created_at) as d, SUM(invoices.net_total) as s, SUM(invoices.paid_amount) as p, COUNT(*) as c')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $damageDaily = Damage::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as d, SUM(total_damage_cost) as s')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $series = fn ($rows, string $col) => $days
            ->map(fn (Carbon $d) => (float) ($rows[$d->toDateString()]->{$col} ?? 0))
            ->all();

        $salesSeries = $series($daily, 's');
        $paidSeries = $series($daily, 'p');
        $countSeries = $series($daily, 'c');
        $damageSeries = $series($damageDaily, 's');

        // Day-over-day trend for sales
        $yesterday = $salesSeries[5] ?? 0;
        $trend = $yesterday > 0 ? round(($totalSalesToday - $yesterday) / $yesterday * 100, 1) : null;

        $salesDesc = match (true) {
            $trend === null => 'No sales yesterday to compare',
            $trend >= 0 => "{$trend}% up on yesterday",
            default => abs($trend).'% down on yesterday',
        };

        $collectedPct = $totalSalesToday > 0 ? round($totalPaidToday / $totalSalesToday * 100) : 0;

        // Calm by default: every card shares one blue accent (sparklines use 'info').
        // Attention states are flagged with a CSS class, not a loud colour.
        $salesState = $trend !== null && $trend < 0 ? 'vx-alert' : '';
        $outstandingState = $totalPending > 0 ? 'vx-warn' : '';
        $damageState = $damageCostMtd > 0 ? 'vx-alert' : '';
        $returnState = $returnRate > 10 ? 'vx-alert' : ($returnRate > 5 ? 'vx-warn' : '');

        return [
            Stat::make('Sales today', 'Rs. '.number_format($totalSalesToday, 2))
                ->description($salesDesc)
                ->descriptionIcon($trend !== null && $trend < 0 ? 'heroicon-m-arrow-trending-down' : 'heroicon-m-arrow-trending-up')
                ->color('info')
                ->chart($salesSeries)
                ->extraAttributes(['class' => "vx-stat vx-sales {$salesState}"]),

            Stat::make('Collected today', 'Rs. '.number_format($totalPaidToday, 2))
                ->description($collectedPct.'% of today\'s sales collected')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('info')
                ->chart($paidSeries)
                ->extraAttributes(['class' => 'vx-stat vx-collected']),

            Stat::make('Outstanding', 'Rs. '.number_format($totalPending, 2))
                ->description($totalPending > 0 ? 'Awaiting payment' : 'All settled')
                ->descriptionIcon($totalPending > 0 ? 'heroicon-m-clock' : 'heroicon-m-check-circle')
                ->color('gray')
                ->extraAttributes(['class' => "vx-stat vx-outstanding {$outstandingState}"]),

            Stat::make('Damage cost (MTD)', 'Rs. '.number_format($damageCostMtd, 2))
                ->description('Last 7 days trend')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color('info')
                ->chart($damageSeries)
                ->extraAttributes(['class' => "vx-stat vx-damage {$damageState}"]),

            Stat::make('Invoices (MTD)', (string) $invoicedThisMonth)
                ->description('Last 7 days activity')
                ->descriptionIcon('heroicon-m-document-text')
                ->color('info')
                ->chart($countSeries)
                ->extraAttributes(['class' => 'vx-stat vx-invoices']),

            Stat::make('Return rate (MTD)', $returnRate.'%')
                ->description($returnsThisMonth.' of '.$invoicedThisMonth.' invoices returned')
                ->descriptionIcon('heroicon-m-arrow-uturn-left')
                ->color('gray')
                ->extraAttributes(['class' => "vx-stat vx-returns {$returnState}"]),
        ];
    }
}
