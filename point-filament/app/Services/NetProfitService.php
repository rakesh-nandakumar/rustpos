<?php

namespace App\Services;

use App\Filament\Support\ReportMonthRange;
use App\Models\Finance\Expense;
use App\Models\Finance\OtherIncome;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class NetProfitService
{
    public function report(array $period = [], ?int $branchId = null): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('reports_net_profit.access'), 403);
        [$from, $to] = ReportMonthRange::bounds($period);
        // Reuse the exact full-period totals and daily gross profit. Rounding
        // monthly COGS before adding it would change an annual result by cents.
        $gross = app(GrossProfitService::class)->report(['range' => 'custom',
            'from' => $from->toDateString(), 'to' => $to->toDateString()], $branchId, forNetProfit: true);
        $emptyAmounts = array_fill_keys(['other_operating_income', 'non_operating_income',
            'operating_expenses', 'non_operating_expenses', 'finance_costs', 'income_tax'], 0.0);
        $totals = $emptyAmounts;
        foreach (['net_sales', 'cogs', 'gross_profit'] as $key) {
            $totals[$key] = round($gross['totals'][$key], 2);
        }
        foreach (['verified_cogs', 'assumed_cogs'] as $key) {
            $totals[$key] = $gross['totals'][$key];
        }
        $grossByMonth = [];
        foreach ($gross['daily'] as $day => $profit) {
            $key = substr($day, 0, 7);
            $grossByMonth[$key] = ($grossByMonth[$key] ?? 0) + $profit;
        }
        $monthlySales = [];
        foreach ($gross['daily_metrics'] as $day => $amounts) {
            $key = substr($day, 0, 7);
            $monthlySales[$key] ??= ['net_sales' => 0.0, 'cogs' => 0.0];
            $monthlySales[$key]['net_sales'] += $amounts['net_sales'];
            $monthlySales[$key]['cogs'] += $amounts['cogs'];
        }
        $estimated = (bool) $gross['totals']['estimated'];
        $monthly = [];
        $categories = [];
        $warnings = [];
        $expenseCount = 0;

        for ($month = $from->copy(); $month->lte($to); $month->addMonthNoOverflow()) {
            $values = $emptyAmounts;
            $values['gross_profit'] = round($grossByMonth[$month->format('Y-m')] ?? 0, 2);
            $values['net_sales'] = round($monthlySales[$month->format('Y-m')]['net_sales'] ?? 0, 2);
            $values['cogs'] = round($monthlySales[$month->format('Y-m')]['cogs'] ?? 0, 2);
            $monthEstimated = (bool) $gross['totals']['estimated'];
            foreach ([Expense::class, OtherIncome::class] as $model) {
                $query = $this->entryQuery($model, $branchId)->with('category')
                    ->whereBetween($model::DATE_COLUMN, [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()]);
                if ($model === Expense::class) {
                    $query->where('is_template', false);
                }
                foreach ($query->lazy(200) as $entry) {
                    $classification = $entry->category?->classification;
                    if ($classification === null || ! array_key_exists($classification, $model::CATEGORY::CLASSIFICATIONS)) {
                        $warnings[] = 'Some recorded entries have no valid classification and are excluded. Review their categories.';
                        $monthEstimated = true;

                        continue;
                    }
                    $amount = (int) round((float) $entry->amount * 100);
                    if ($model === Expense::class) {
                        $expenseCount++;
                        $key = match ($classification) {
                            'operating' => 'operating_expenses', 'non_operating' => 'non_operating_expenses',
                            'finance' => 'finance_costs', 'income_tax' => 'income_tax',
                        };
                        $categories[$entry->category_id] ??= ['name' => $entry->category->name, 'classification' => $classification, 'cents' => 0];
                        $categories[$entry->category_id]['cents'] += $amount;
                    } else {
                        $key = $classification === 'operating' ? 'other_operating_income' : 'non_operating_income';
                    }
                    // Accumulate recorded amounts in whole cents.
                    $values[$key] = (round($values[$key] * 100) + $amount) / 100;
                }
            }
            $values = $this->profits($values);
            $values['estimated'] = $monthEstimated;
            $estimated = $estimated || $monthEstimated;
            $monthly[$month->format('Y-m')] = $values;
            foreach (array_keys($emptyAmounts) as $key) {
                $totals[$key] = round($totals[$key] + $values[$key], 2);
            }
        }
        $totals = $this->profits($totals);
        $totals['total_income'] = round($totals['net_sales'] + $totals['other_income'], 2);
        $totals['total_expenses'] = round($totals['cogs'] + $totals['operating_expenses'] + $totals['non_operating_expenses'] + $totals['finance_costs'] + $totals['income_tax'], 2);
        $totals['estimated'] = $estimated;
        $totals['net_margin'] = abs($totals['net_sales']) > 0.000001 ? round($totals['net_profit'] / $totals['net_sales'] * 100, 2) : null;
        if ($estimated) {
            $warnings[] = 'Estimated / Provisional. Missing costs or classifications prevent a verified Net Profit.';
        }
        if ($expenseCount === 0) {
            $warnings[] = 'No expense entries are recorded for this period. Unrecorded expenses are excluded from these results.';
        }
        $through = min($to->toDateString(), now(app(CurrentContext::class)->timezone())->toDateString());
        if ($this->entryQuery(Expense::class, $branchId)->where('is_template', true)->where('is_active', true)->where('next_occurrence_date', '<=', $through)->exists()) {
            $warnings[] = 'Recurring expense entries are due. Generate due entries from Expenses to include them in this report.';
        }
        $rows = [];
        $add = function (string $label, float $amount) use (&$rows, $estimated): void {
            $rows[] = ['line' => $label, 'amount' => $amount, 'status' => $estimated ? 'Estimated / Provisional' : 'Verified'];
        };
        $add('Gross Profit', $totals['gross_profit']);
        $add('Other Operating Income', $totals['other_operating_income']);
        foreach ($categories as $category) {
            if ($category['classification'] === 'operating') {
                $add('Operating expense — '.$category['name'], -$category['cents'] / 100);
            }
        }
        $add('Operating Expenses', -$totals['operating_expenses']);
        $add('Operating Profit', $totals['operating_profit']);
        $add('Non-operating Income', $totals['non_operating_income']);
        $add('Non-operating Expenses', -$totals['non_operating_expenses']);
        $add('Finance Costs', -$totals['finance_costs']);
        $add('Profit Before Tax', $totals['profit_before_tax']);
        $add('Income Tax', -$totals['income_tax']);
        $add('Net Profit', $totals['net_profit']);

        return ['totals' => $totals, 'monthly' => $monthly, 'categories' => $categories, 'rows' => $rows,
            'breakdown' => $gross['breakdown'], 'products' => $gross['products'], 'warnings' => array_values(array_unique($warnings))];
    }

    private function entryQuery(string $model, ?int $branchId): Builder
    {
        $query = $model::withoutGlobalScope(BranchScope::class);
        $accessible = app(CurrentContext::class)->accessibleBranchIds();
        if ($accessible !== null) {
            $query->whereIn('branch_id', $accessible);
        }
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        return $query;
    }

    private function profits(array $values): array
    {
        $values['other_income'] = round($values['other_operating_income'] + $values['non_operating_income'], 2);
        $values['operating_profit'] = round($values['gross_profit'] + $values['other_operating_income'] - $values['operating_expenses'], 2);
        $values['profit_before_tax'] = round($values['operating_profit'] + $values['non_operating_income'] - $values['non_operating_expenses'] - $values['finance_costs'], 2);
        $values['net_profit'] = round($values['profit_before_tax'] - $values['income_tax'], 2);

        return $values;
    }
}
