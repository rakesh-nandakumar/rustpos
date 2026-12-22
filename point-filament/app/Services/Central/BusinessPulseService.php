<?php

namespace App\Services\Central;

use App\Models\AuditLog;
use App\Models\Central\Tenant;
use App\Models\Finance\Expense;
use App\Models\Finance\OtherIncome;
use App\Models\Lookups\Status;
use App\Models\Returns\RefundMethod;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrossProfitService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class BusinessPulseService
{
    public const PERIODS = [7 => 'Last 7 complete days', 28 => 'Last 28 complete days', 84 => 'Last 84 complete days'];

    public function authorize(): void
    {
        $context = app(CurrentContext::class);
        abort_unless(Auth::guard('central')->user()?->is_active && $context->isCentral() && $context->tenantId() === null, 403);
    }

    public function currencies(): array
    {
        $this->authorize();

        return Tenant::query()->live()->with('settingsRow')->get()
            ->map(fn (Tenant $tenant) => $this->currency($tenant))->unique()->sort()->values()->all();
    }

    public function report(int $days, string $currency, bool $refresh = false, ?int $tenantId = null): array
    {
        $this->authorize();
        abort_unless(array_key_exists($days, self::PERIODS) && preg_match('/^[A-Z]{3}$/', $currency), 422);
        $tenants = Tenant::query()->live()->with('settingsRow')->when($tenantId !== null, fn ($q) => $q->whereKey($tenantId))->orderBy('name')->get()
            ->filter(fn (Tenant $tenant) => $this->currency($tenant) === $currency)->keyBy('id');
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $from = $today->subDays($days);
        // Membership in the key prevents deleted/test/re-currency tenants surviving in a cached result.
        $fingerprint = sha1($tenants->map(fn ($t) => [$t->id, $t->updated_at?->toISOString(), $t->settingsRow?->updated_at?->toISOString()])->toJson());
        $key = 'central-business-pulse:v2:'.$currency.':'.$days.':'.$today->toDateString().':'.$fingerprint;
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, 300, function () use ($tenants, $today, $from, $days, $currency): array {
            $ids = $tenants->keys()->all();
            $previousFrom = $from->subDays($days);
            $dates = fn ($start, $end) => ['range' => 'custom', 'from' => $start->toDateString(), 'to' => $end->subDay()->toDateString()];
            $gross = app(GrossProfitService::class)->centralReport($dates($from, $today), $ids);
            $previous = app(GrossProfitService::class)->centralReport($dates($previousFrom, $from), $ids);
            $currentEntries = $this->entries($ids, $from, $today);
            $previousEntries = $this->entries($ids, $previousFrom, $from);
            $invoiceStats = $this->invoices($ids)->where('created_at', '>=', $from)->where('created_at', '<', $today)
                ->selectRaw('tenant_id, COUNT(*) AS invoice_count, SUM(net_total) AS invoiced')->groupBy('tenant_id')->get()->keyBy('tenant_id');
            $refundStats = ReturnDoc::withoutGlobalScope(BranchScope::class)->whereIn('tenant_id', $ids)
                ->whereDoesntHave('status', fn ($q) => $q->where('code', Status::RETURN_CANCELLED))
                ->whereHas('items.invoice', fn ($q) => $q->withoutGlobalScope(BranchScope::class)->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', [Status::CANCELLED, Status::VOID])))
                ->where('created_at', '>=', $from)->where('created_at', '<', $today)
                ->selectRaw('tenant_id, COUNT(*) AS return_count, SUM(refund_amount) AS refund_total, SUM(CASE WHEN refund_method_id = ? THEN refund_amount ELSE COALESCE(exchange_cash_back, 0) END) AS refunded', [RefundMethod::query()->where('code', 'cash')->value('id') ?? -1])
                ->groupBy('tenant_id')->get()->keyBy('tenant_id');
            // Outstanding is a current balance, not overdue debt: invoices have no contractual due date.
            $balances = $this->invoices($ids)->where('balance', '>', 0)->where('created_at', '<=', now())
                ->selectRaw('tenant_id, SUM(balance) AS outstanding')->groupBy('tenant_id')->get()->keyBy('tenant_id');
            $aging = [0.0, 0.0, 0.0, 0.0];
            foreach ($this->invoices($ids)->where('balance', '>', 0)->where('created_at', '<=', now())
                ->selectRaw('DATE(created_at) AS day, SUM(balance) AS amount')->groupByRaw('DATE(created_at)')->get() as $row) {
                $age = (int) CarbonImmutable::parse($row->day)->diffInDays($today, false);
                $aging[$age <= 7 ? 0 : ($age <= 30 ? 1 : ($age <= 60 ? 2 : 3))] += (float) $row->amount;
            }
            $shortages = PosSession::withoutGlobalScope(BranchScope::class)->whereIn('tenant_id', $ids)
                ->where('closed_at', '>=', $from)->where('closed_at', '<', $today)->where('variance', '<', 0)
                ->selectRaw('tenant_id, COUNT(*) AS sessions, SUM(variance) AS variance')->groupBy('tenant_id')->get()->keyBy('tenant_id');
            $activity = $this->invoices($ids)->where('created_at', '>=', $from)->where('created_at', '<', $today)
                ->selectRaw('tenant_id, DATE(created_at) AS day, COUNT(*) AS invoices')->groupBy('tenant_id')->groupByRaw('DATE(created_at)')->get();
            $usage = $this->usage($ids, $from, $today);
            $weekCount = (int) ($days / 7);
            $weeks = [];
            for ($week = 0; $week < $weekCount; $week++) {
                $weeks[] = $from->addWeeks($week)->format('d M');
            }

            $rows = [];
            $signals = [];
            foreach ($tenants as $id => $tenant) {
                $values = $this->financials($gross['tenants'][$id] ?? [], $currentEntries[$id] ?? []);
                $prior = $this->financials($previous['tenants'][$id] ?? [], $previousEntries[$id] ?? []);
                $row = $values + [
                    'id' => $id, 'name' => $tenant->name, 'status' => $tenant->status,
                    'previous_sales' => $prior['net_sales'], 'change' => $this->change($values['net_sales'], $prior['net_sales']),
                    'sales_delta' => $values['net_sales'] - $prior['net_sales'],
                    'invoices' => (int) ($invoiceStats[$id]->invoice_count ?? 0),
                    'refunded' => (float) ($refundStats[$id]->refunded ?? 0),
                    'refund_total' => (float) ($refundStats[$id]->refund_total ?? 0),
                    'returns' => (int) ($refundStats[$id]->return_count ?? 0),
                    'returned_sales' => (float) ($gross['tenants'][$id]['sales_returns'] ?? 0),
                    'outstanding' => (float) ($balances[$id]->outstanding ?? 0),
                    'shortage' => -(float) ($shortages[$id]->variance ?? 0),
                    'weeks' => array_fill(0, $weekCount, 0),
                    'users' => $usage['tenants'][$id]['users'] ?? 0,
                    'active_users' => $usage['tenants'][$id]['active_users'] ?? 0,
                    'events' => $usage['tenants'][$id]['events'] ?? 0,
                    'logins' => $usage['tenants'][$id]['logins'] ?? 0,
                    'last_activity' => $usage['tenants'][$id]['last_activity'] ?? null,
                    'storage_bytes' => $tenant->storage_calculated_at ? (int) $tenant->storage_used_bytes : null,
                    'storage_calculated_at' => $tenant->storage_calculated_at?->toDateTimeString(),
                ];
                foreach ($activity->where('tenant_id', $id) as $day) {
                    $index = (int) floor($from->diffInDays(CarbonImmutable::parse($day->day)) / 7);
                    if (isset($row['weeks'][$index])) {
                        $row['weeks'][$index] += (int) $day->invoices;
                    }
                }
                $add = function (string $kind, string $title, string $evidence, float $impact) use (&$signals, $row): void {
                    $signals[] = ['tenant_id' => $row['id'], 'tenant' => $row['name'], 'kind' => $kind, 'title' => $title, 'evidence' => $evidence, 'impact' => $impact];
                };
                if ($row['change'] !== null && $row['change'] <= -25 && $prior['net_sales'] > 0) {
                    $add('warning', $row['invoices'] === 0 ? 'Sales have gone quiet' : 'Sales are losing momentum',
                        'Net sales fell '.number_format(abs($row['change']), 1).'% against the previous '.$days.' complete days. Check closures and missing data before intervening.', abs($row['sales_delta']));
                }
                $invoiced = (float) ($invoiceStats[$id]->invoiced ?? 0);
                if ($row['returns'] >= 3 && $invoiced > 0 && $row['refunded'] / $invoiced >= 0.1) {
                    $add('warning', 'Cash refunds deserve a closer look', $row['returns'].' returns; cash refunds are '.number_format($row['refunded'] / $invoiced * 100, 1).'% of invoiced value (including VAT). Returns may relate to earlier sales. This is a review signal, not a fraud finding.', $row['refunded']);
                }
                if ($row['change'] !== null && $row['change'] >= 10 && $row['margin'] !== null && $prior['margin'] !== null && $prior['margin'] - $row['margin'] >= 5) {
                    $add('warning', 'More sales, less margin', 'Sales rose '.number_format($row['change'], 1).'% while gross margin fell '.number_format($prior['margin'] - $row['margin'], 1).' percentage points. Review discounts, returns and purchase costs.', abs($row['net_sales'] * ($prior['margin'] - $row['margin']) / 100));
                }
                if ($row['shortage'] > 0) {
                    $add('danger', 'Cash closed below expectations', ($shortages[$id]->sessions ?? 0).' closed till sessions recorded a cash shortage. Review reconciliation notes; overages are not netted against shortages.', $row['shortage']);
                }
                if ($row['net_profit'] < 0) {
                    $add('danger', 'Recorded costs exceed income', 'The business recorded a loss for this period. '.($row['estimated'] ? 'Missing cost evidence makes this result provisional.' : 'Unrecorded expenses remain excluded.'), abs($row['net_profit']));
                }
                if ($row['change'] !== null && $row['change'] >= 30 && $row['invoices'] >= 10) {
                    $add('opportunity', 'A business is picking up speed', 'Net sales grew '.number_format($row['change'], 1).'% with '.$row['invoices'].' invoices. Review capacity and tenant needs before suggesting an expansion.', $row['sales_delta']);
                }
                $rows[] = $row;
            }
            usort($signals, fn ($a, $b) => $b['impact'] <=> $a['impact']);
            $totals = $this->financials($gross['totals'], $this->sumEntries($currentEntries));
            $priorTotals = $this->financials($previous['totals'], $this->sumEntries($previousEntries));
            $trend = [];
            for ($date = $from; $date->lt($today); $date = $date->addDay()) {
                $day = $date->toDateString();
                $dailyIncome = $dailyExpenses = 0;
                foreach ($currentEntries as $entry) {
                    $dailyIncome += $entry['daily'][$day]['income'] ?? 0;
                    $dailyExpenses += $entry['daily'][$day]['expenses'] ?? 0;
                }
                $dailyGross = (float) ($gross['daily_metrics'][$day]['gross_profit'] ?? 0);
                $trend[] = ['date' => $date->format('d M'), 'sales' => (float) ($gross['daily_metrics'][$day]['net_sales'] ?? 0),
                    'profit' => $dailyGross, 'net_profit' => round($dailyGross + ($dailyIncome - $dailyExpenses) / 100, 2),
                    'returns' => (float) ($gross['daily_metrics'][$day]['sales_returns'] ?? 0)];
            }
            $events = AuditLog::query()->whereIn('tenant_id', $ids)->where('created_at', '>=', $from)->where('created_at', '<', $today)
                ->whereIn('action', ['invoice.deleted', 'invoice.payment_voided', 'return.deleted', 'credit_note.voided', 'user.impersonated', 'user.locked', 'role.updated', 'user.password_reset_by_admin', 'damage.recorded'])
                ->latest('created_at')->limit(8)->get()->map(fn ($event) => [
                    'tenant_id' => $event->tenant_id, 'tenant' => $tenants[$event->tenant_id]->name,
                    'action' => str_replace(['.', '_'], ' ', $event->action), 'at' => CarbonImmutable::parse($event->created_at)->format('d M H:i'),
                    // Audit descriptions and context may contain customer data; detail stays in the tenant audit log.
                ])->all();

            return [
                'currency' => $currency, 'from' => $from->format('d M Y'), 'to' => $today->subDay()->format('d M Y'),
                'days' => $days, 'generated_at' => now()->format('d M H:i'), 'timezone' => config('app.timezone'),
                'totals' => $totals, 'previous' => $priorTotals, 'sales_change' => $this->change($totals['net_sales'], $priorTotals['net_sales']),
                'outstanding' => array_sum(array_column($rows, 'outstanding')), 'shortage' => array_sum(array_column($rows, 'shortage')),
                'invoice_count' => array_sum(array_column($rows, 'invoices')), 'signals' => $signals, 'tenants' => $rows,
                'trend' => $trend, 'weeks' => $weeks, 'aging' => $aging, 'events' => $events,
                'people' => array_map(fn ($person) => $person + ['tenant' => $tenants[$person['tenant_id']]->name], $usage['people']),
                'costs_estimated' => (bool) $gross['totals']['estimated'],
                'missing_expenses' => count(array_filter($rows, fn ($row) => $row['expense_count'] === 0 && $row['invoices'] > 0)),
                'bridge' => [
                    ['label' => 'Net sales', 'amount' => $totals['net_sales'], 'total' => true],
                    ['label' => 'Goods cost', 'amount' => -$totals['cogs'], 'total' => false],
                    ['label' => 'Other income', 'amount' => $totals['income'], 'total' => false],
                    ['label' => 'Expenses & tax', 'amount' => -$totals['expenses'], 'total' => false],
                    ['label' => 'Net profit', 'amount' => $totals['net_profit'], 'total' => true],
                ],
            ];
        });
    }

    private function currency(Tenant $tenant): string
    {
        return strtoupper(trim($tenant->settingsRow?->locale_currency ?: 'LKR'));
    }

    /** Validate all widget filters at the service boundary, including Livewire requests. */
    public function scope(array $filters): array
    {
        $this->authorize();
        $days = (int) ($filters['days'] ?? 28);
        $currency = (string) ($filters['currency'] ?? 'LKR');
        $id = $filters['tenant_id'] ?? null;
        abort_unless(array_key_exists($days, self::PERIODS) && preg_match('/^[A-Z]{3}$/', $currency), 422);
        abort_unless(blank($id) || (ctype_digit((string) $id) && (int) $id > 0), 422);
        $tenants = Tenant::query()->live()->with('settingsRow')->get()
            ->filter(fn ($tenant) => $this->currency($tenant) === $currency);
        if (filled($id)) {
            abort_unless($tenants->contains('id', (int) $id), 404);
            $tenants = $tenants->where('id', (int) $id);
        }
        $until = CarbonImmutable::now(config('app.timezone'))->startOfDay();

        return ['days' => $days, 'currency' => $currency, 'tenant_id' => filled($id) ? (int) $id : null,
            'ids' => $tenants->pluck('id')->all(), 'from' => $until->subDays($days), 'until' => $until];
    }

    public function dashboardReport(array $filters, bool $refresh = false): array
    {
        $scope = $this->scope($filters);

        return $this->report($scope['days'], $scope['currency'], $refresh, $scope['tenant_id']);
    }

    public function tenantOptions(string $currency): array
    {
        $this->authorize();

        return Tenant::query()->live()->with('settingsRow')->orderBy('name')->get()
            ->filter(fn ($tenant) => $this->currency($tenant) === $currency)->pluck('name', 'id')->all();
    }

    private function usage(array $ids, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $logs = AuditLog::query()->whereIn('tenant_id', $ids)->where('created_at', '>=', $from)->where('created_at', '<', $until);
        $tenantLogs = (clone $logs)->selectRaw("tenant_id, COUNT(*) AS events, SUM(CASE WHEN action = 'user.login' THEN 1 ELSE 0 END) AS logins, MAX(created_at) AS last_activity")
            ->groupBy('tenant_id')->get()->keyBy('tenant_id');
        $userLogs = (clone $logs)->whereNotNull('actor_id')
            ->selectRaw("tenant_id, actor_id, COUNT(*) AS events, SUM(CASE WHEN action = 'user.login' THEN 1 ELSE 0 END) AS logins, MAX(created_at) AS last_activity")
            ->groupBy('tenant_id', 'actor_id')->get()->keyBy(fn ($row) => $row->tenant_id.':'.$row->actor_id);
        $sales = $this->invoices($ids)->where('created_at', '>=', $from)->where('created_at', '<', $until)->whereNotNull('created_by')
            ->selectRaw('tenant_id, created_by, COUNT(*) AS invoices')->groupBy('tenant_id', 'created_by')->get()->keyBy(fn ($row) => $row->tenant_id.':'.$row->created_by);
        $returns = ReturnDoc::withoutGlobalScope(BranchScope::class)->whereIn('tenant_id', $ids)
            ->whereDoesntHave('status', fn ($q) => $q->where('code', Status::RETURN_CANCELLED))
            ->whereHas('items.invoice', fn ($q) => $q->withoutGlobalScope(BranchScope::class)->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', [Status::CANCELLED, Status::VOID])))
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)->whereNotNull('created_by')
            ->selectRaw('tenant_id, created_by, COUNT(*) AS returns, SUM(CASE WHEN refund_method_id = ? THEN refund_amount ELSE COALESCE(exchange_cash_back, 0) END) AS refunded', [RefundMethod::query()->where('code', 'cash')->value('id') ?? -1])
            ->groupBy('tenant_id', 'created_by')->get()->keyBy(fn ($row) => $row->tenant_id.':'.$row->created_by);
        $people = [];
        $tenants = [];
        foreach (User::withTrashed()->whereIn('tenant_id', $ids)->orderBy('name')->get(['id', 'tenant_id', 'name', 'status', 'last_login_at', 'deleted_at']) as $user) {
            $key = $user->tenant_id.':'.$user->id;
            $events = (int) ($userLogs[$key]->events ?? 0);
            $invoices = (int) ($sales[$key]->invoices ?? 0);
            $returnCount = (int) ($returns[$key]->returns ?? 0);
            $tenants[$user->tenant_id] ??= ['users' => 0, 'active_users' => 0];
            if (! $user->trashed()) {
                $tenants[$user->tenant_id]['users']++;
            }
            if ($events > 0 || $invoices > 0 || $returnCount > 0) {
                $tenants[$user->tenant_id]['active_users']++;
            }
            if ($user->trashed() && $events === 0 && $invoices === 0 && $returnCount === 0) {
                continue;
            }
            $people[] = ['id' => $user->id, 'tenant_id' => $user->tenant_id, 'name' => $user->name,
                'status' => $user->trashed() ? 'archived' : $user->status, 'events' => $events,
                'logins' => (int) ($userLogs[$key]->logins ?? 0), 'invoices' => $invoices,
                'returns' => $returnCount, 'refunded' => (float) ($returns[$key]->refunded ?? 0),
                'last_activity' => $userLogs[$key]->last_activity ?? null, 'last_login' => $user->last_login_at?->toDateTimeString()];
        }
        foreach ($tenantLogs as $id => $row) {
            $tenants[$id] = ($tenants[$id] ?? ['users' => 0, 'active_users' => 0]) + ['events' => (int) $row->events, 'logins' => (int) $row->logins, 'last_activity' => $row->last_activity];
        }

        return ['people' => $people, 'tenants' => $tenants];
    }

    private function invoices(array $ids): Builder
    {
        return Invoice::withoutGlobalScope(BranchScope::class)->whereIn('tenant_id', $ids)
            ->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', [Status::CANCELLED, Status::VOID]));
    }

    private function entries(array $ids, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $result = [];
        foreach ([Expense::class, OtherIncome::class] as $model) {
            $query = $model::withoutGlobalScope(BranchScope::class)->with('category')->whereIn('tenant_id', $ids)
                ->where($model::DATE_COLUMN, '>=', $from->toDateString())->where($model::DATE_COLUMN, '<', $until->toDateString());
            if ($model === Expense::class) {
                $query->where('is_template', false);
            }
            foreach ($query->lazy(200) as $entry) {
                $id = $entry->tenant_id;
                $result[$id] ??= ['income' => 0, 'expenses' => 0, 'expense_count' => 0, 'estimated' => false];
                if (! array_key_exists($entry->category?->classification ?? '', $model::CATEGORY::CLASSIFICATIONS)) {
                    $result[$id]['estimated'] = true;

                    continue;
                }
                $field = $model === Expense::class ? 'expenses' : 'income';
                $result[$id][$field] += (int) round((float) $entry->amount * 100);
                $day = $entry->{$model::DATE_COLUMN}->toDateString();
                $result[$id]['daily'][$day][$field] = ($result[$id]['daily'][$day][$field] ?? 0) + (int) round((float) $entry->amount * 100);
                if ($model === Expense::class) {
                    $result[$id]['expense_count']++;
                }
            }
        }

        return $result;
    }

    private function sumEntries(array $entries): array
    {
        return [
            'income' => array_sum(array_column($entries, 'income')), 'expenses' => array_sum(array_column($entries, 'expenses')),
            'expense_count' => array_sum(array_column($entries, 'expense_count')), 'estimated' => in_array(true, array_column($entries, 'estimated'), true),
        ];
    }

    private function financials(array $gross, array $entries): array
    {
        $sales = (float) ($gross['net_sales'] ?? 0);
        $profit = (float) ($gross['gross_profit'] ?? 0);
        $income = ($entries['income'] ?? 0) / 100;
        $expenses = ($entries['expenses'] ?? 0) / 100;

        return [
            'net_sales' => $sales, 'cogs' => (float) ($gross['cogs'] ?? 0), 'gross_profit' => $profit,
            'income' => $income, 'expenses' => $expenses, 'net_profit' => round($profit + $income - $expenses, 2),
            'margin' => $sales > 0 ? $profit / $sales * 100 : null,
            'expense_count' => (int) ($entries['expense_count'] ?? 0),
            'estimated' => (bool) ($gross['estimated'] ?? false) || (bool) ($entries['estimated'] ?? false),
        ];
    }

    private function change(float $current, float $previous): ?float
    {
        return $previous > 0 ? ($current - $previous) / $previous * 100 : null;
    }
}
