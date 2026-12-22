<?php

namespace App\Support\Reports;

use Carbon\Carbon;

/** Presentation only: all sales and cost values come from the existing reports. */
class ProfitPresentation
{
    public static function amount(float $value, bool $deduction = false): string
    {
        $formatted = number_format(abs($value), 2);

        return $value < 0 || ($deduction && $value == 0) ? '('.$formatted.')' : $formatted;
    }

    public static function ratio(float $numerator, float $denominator, float $multiplier = 100): ?float
    {
        return is_finite($numerator) && is_finite($denominator) && $denominator > 0.000001
            ? $numerator / $denominator * $multiplier : null;
    }

    public static function measure(?float $value, string $unit = '%'): string
    {
        if ($value === null) {
            return 'N/A';
        }
        $formatted = number_format(abs($value), 2).$unit;

        return $value < 0 ? '('.$formatted.')' : $formatted;
    }

    public static function make(array $report, bool $net = false): array
    {
        $t = $report['totals'];
        $b = $report['breakdown'];
        $rows = [];
        $add = function (string $label, float $amount, string $formula, string $kind = 'line', bool $deduction = false) use (&$rows): void {
            $rows[] = compact('label', 'amount', 'formula', 'kind', 'deduction');
        };
        $add('Sales before discounts', $b['gross_sales'], 'Pre-discount selling amounts where available; VAT excluded. Historical unitemized sales use their recorded net sales.');
        $add('Less: sales discounts', -$b['discounts'], 'All applicable discounts, including allocated invoice discounts, counted once.', deduction: true);
        $add('Less: sales returns', -$b['sales_returns'], 'Original net selling amounts reversed by returns dated in this period.', deduction: true);
        $add('Net Sales', $t['net_sales'], 'Sales before discounts − Sales discounts − Sales returns', 'subtotal');
        $add($t['cogs'] < 0 ? 'COGS — net return credit' : 'Less: Cost of Goods Sold', -$t['cogs'],
            'Sold costs '.self::amount($b['sold_cogs']).' − saleable return cost reversals '.self::amount($b['returned_cogs']).' = '.self::amount($t['cogs']), deduction: true);
        $add('Verified COGS', -$t['verified_cogs'], 'Included in COGS above. Captured original purchase costs, net of saleable returns.', 'detail', true);
        $add('Assumed COGS', -$t['assumed_cogs'], 'Included in COGS above, not deducted again. Missing costs use original net selling amounts.', 'detail', true);
        $add('Gross Profit', $t['gross_profit'], 'Net Sales − COGS', $net ? 'subtotal' : 'result');
        if ($net) {
            $add('Add: other operating income', $t['other_operating_income'], 'Recorded operating income excluding POS sales and VAT.');
            $add('Less: operating expenses', -$t['operating_expenses'], 'Recorded operating expense entries; recurring templates are excluded.', deduction: true);
            $add('Operating Profit', $t['operating_profit'], 'Gross Profit + Other operating income − Operating expenses', 'subtotal');
            $add('Add: non-operating income', $t['non_operating_income'], 'Recorded non-operating income for the selected period.');
            $add('Less: non-operating expenses', -$t['non_operating_expenses'], 'Recorded expenses classified as non-operating.', deduction: true);
            $add('Less: finance costs', -$t['finance_costs'], 'Recorded expenses classified as finance costs.', deduction: true);
            $add('Profit Before Tax', $t['profit_before_tax'], 'Operating Profit + Non-operating income − Non-operating expenses − Finance costs', 'subtotal');
            $add('Less: income tax', -$t['income_tax'], 'Recorded income-tax entries; no tax liability is inferred.', deduction: true);
            $add('Net Profit', $t['net_profit'], 'Profit Before Tax − Income tax', 'result');
        }
        $equations = [
            'Net Sales' => [$b['gross_sales'], -$b['discounts'], -$b['sales_returns']],
            ($t['cogs'] < 0 ? 'COGS — net return credit' : 'Less: Cost of Goods Sold') => [-$b['sold_cogs'], $b['returned_cogs']],
            'Gross Profit' => [$t['net_sales'], -$t['cogs']],
        ];
        if ($net) {
            $equations += ['Operating Profit' => [$t['gross_profit'], $t['other_operating_income'], -$t['operating_expenses']],
                'Profit Before Tax' => [$t['operating_profit'], $t['non_operating_income'], -$t['non_operating_expenses'], -$t['finance_costs']],
                'Net Profit' => [$t['profit_before_tax'], -$t['income_tax']]];
        }
        foreach ($rows as &$row) {
            $row['components'] = $equations[$row['label']] ?? [];
        }
        unset($row);

        $metrics = [];
        $metric = function (string $label, float $numerator, float $denominator, string $formula, string $unit = '%') use (&$metrics): void {
            $metrics[] = ['label' => $label, 'value' => self::ratio($numerator, $denominator, $unit === '×' ? 1 : 100),
                'numerator' => $numerator, 'denominator' => $denominator, 'formula' => $formula, 'unit' => $unit];
        };
        $metric('Gross margin', $t['gross_profit'], $t['net_sales'], 'Gross Profit ÷ Net Sales × 100');
        $metric('Markup on cost', $t['gross_profit'], $t['cogs'], 'Gross Profit ÷ COGS × 100');
        if ($net) {
            $metric('Net profit margin', $t['net_profit'], $t['net_sales'], 'Net Profit ÷ Net Sales × 100');
            $metric('Operating margin', $t['operating_profit'], $t['net_sales'], 'Operating Profit ÷ Net Sales × 100');
            $metric('Pre-tax margin', $t['profit_before_tax'], $t['net_sales'], 'Profit Before Tax ÷ Net Sales × 100');
            $metric('Expense-to-income ratio', $t['total_expenses'], $t['total_income'], 'All recorded costs including COGS ÷ Total income × 100');
            $metric('Operating expense ratio', $t['operating_expenses'], $t['net_sales'], 'Operating expenses ÷ Net Sales × 100');
            $metric('Finance-cost coverage', $t['profit_before_tax'] + $t['finance_costs'], $t['finance_costs'], '(Profit Before Tax + Finance costs) ÷ Finance costs', '×');
        } else {
            $metric('COGS-to-sales ratio', $t['cogs'], $t['net_sales'], 'COGS ÷ Net Sales × 100');
            $metric('Verified cost share', $t['verified_cogs'], $t['cogs'], 'Verified COGS ÷ Total COGS × 100');
            $metric('Discount rate', $b['discounts'], $b['gross_sales'], 'Sales discounts ÷ Sales before discounts × 100');
            $metric('Period return ratio', $b['sales_returns'], $b['gross_sales'] - $b['discounts'], 'Period sales returns ÷ Period sales after discounts × 100');
        }

        $profit = $net ? $t['net_profit'] : $t['gross_profit'];
        $margin = self::ratio($profit, $t['net_sales']);
        $assessments = [
            ['label' => $profit < 0 ? 'Recorded loss' : 'Recorded profit', 'tone' => $profit < 0 ? 'negative' : 'positive',
                'text' => $margin === null ? 'A retained-profit ratio is unavailable because net sales are zero or negative.'
                    : 'For every 100 in net sales, this period '.($profit < 0 ? 'lost ' : 'retained ').number_format(abs($margin), 2).' after '.($net ? 'all recorded costs.' : 'cost of goods sold.')],
            ['label' => $t['estimated'] ? 'Cost confidence: Estimated' : 'Purchase costs captured', 'tone' => $t['estimated'] ? 'warning' : 'neutral',
                'text' => $t['estimated'] ? 'Resolve missing purchase costs or classifications before relying on final profit and ratios.' : 'Purchase-cost snapshots are recorded. Completeness still depends on all income and expenses being entered.'],
        ];
        $products = array_values($report['products'] ?? []);
        $losses = array_filter($products, fn ($p) => $p['gross_profit'] < 0);
        if ($losses !== []) {
            $assessments[] = ['label' => count($losses).' loss-making product groups', 'tone' => 'negative',
                'text' => 'Together these product groups contributed '.self::amount(array_sum(array_column($losses, 'gross_profit'))).' in gross profit. Review their pricing, discounts and original costs.'];
        }
        $categories = array_values($report['categories'] ?? []);
        usort($categories, fn ($a, $b) => $b['cents'] <=> $a['cents']);
        if ($net && $categories !== []) {
            $assessments[] = ['label' => 'Largest recorded expense', 'tone' => 'neutral',
                'text' => $categories[0]['name'].' accounts for '.self::amount($categories[0]['cents'] / 100).' of recorded expenses, excluding COGS.'];
        }

        $series = $net ? $report['monthly'] : ($report['daily_metrics'] ?? []);
        // Fill gaps in activity; long daily series are grouped by month for legibility.
        if (! $net && count($series) > 0) {
            $start = Carbon::parse(array_key_first($series));
            $end = Carbon::parse(array_key_last($series));
            $monthly = $start->diffInDays($end) > 90;
            $filled = [];
            for ($day = $start->copy(); $day->lte($end); $monthly ? $day->addMonthNoOverflow()->startOfMonth() : $day->addDay()) {
                $key = $day->format($monthly ? 'Y-m' : 'Y-m-d');
                $filled[$key] = ['net_sales' => 0.0, 'cogs' => 0.0, 'gross_profit' => 0.0];
            }
            foreach ($series as $day => $values) {
                $key = $monthly ? substr($day, 0, 7) : $day;
                foreach (['net_sales', 'cogs', 'gross_profit'] as $field) {
                    $filled[$key][$field] += $values[$field];
                }
            }
            $series = $filled;
        }
        $trend = self::trend($series, $net ? ['net_sales' => 'Net Sales', 'cogs' => 'COGS', 'net_profit' => 'Net Profit'] : ['net_sales' => 'Net Sales', 'cogs' => 'COGS', 'gross_profit' => 'Gross Profit']);
        $bridge = [];
        $balance = 0.0;
        foreach ($rows as $row) {
            if ($row['kind'] === 'detail') {
                continue;
            }
            $total = in_array($row['kind'], ['subtotal', 'result'], true);
            $end = $total ? $row['amount'] : $balance + $row['amount'];
            $bridge[] = $row + ['start' => $total ? 0 : $balance, 'end' => $end];
            $balance = $end;
        }
        $composition = ['Verified COGS' => $t['verified_cogs'], 'Assumed COGS' => $t['assumed_cogs']];
        $compositionValid = min($composition) >= 0 && array_sum($composition) > 0;
        if (! $compositionValid) {
            foreach ($metrics as &$measure) {
                if ($measure['label'] === 'Verified cost share') {
                    $measure['value'] = null;
                }
            }
            unset($measure);
        }
        $contributions = [];
        foreach ($products as $product) {
            $contributions[$product['product']] = ($contributions[$product['product']] ?? 0) + $product['gross_profit'];
        }
        uasort($contributions, fn ($a, $b) => abs($b) <=> abs($a));
        usort($products, fn ($a, $b) => abs($b['gross_profit']) <=> abs($a['gross_profit']));

        return ['kind' => $net ? 'net' : 'gross', 'title' => $net ? 'Net Profit' : 'Gross Profit', 'estimated' => (bool) $t['estimated'],
            'missing_costs' => count(array_filter($products, fn ($p) => $p['missing_cost'] ?? false)) > 0,
            'statement' => $rows, 'metrics' => $metrics, 'assessments' => $assessments, 'trend' => $trend, 'bridge' => $bridge,
            'composition' => $compositionValid ? $composition : [], 'products' => $products, 'categories' => $categories,
            'contributions' => array_slice($contributions, 0, 6, true),
            'profit' => $profit, 'margin' => $margin, 'totals' => $t, 'warnings' => $report['warnings'] ?? []];
    }

    private static function trend(array $values, array $fields): array
    {
        $numbers = [0.0];
        foreach ($values as $row) {
            foreach ($fields as $field => $label) {
                $numbers[] = (float) ($row[$field] ?? 0);
            }
        }
        $min = min($numbers);
        $max = max($numbers);
        $range = max(1, $max - $min);
        $y = fn ($v) => round(182 - (($v - $min) / $range * 158), 2);
        $datasets = [];
        foreach ($fields as $field => $label) {
            $points = [];
            foreach (array_values($values) as $index => $row) {
                $points[] = ['x' => count($values) === 1 ? 340 : round(62 + $index * 548 / max(1, count($values) - 1), 2),
                    'y' => $y($row[$field] ?? 0), 'value' => (float) ($row[$field] ?? 0), 'label' => array_keys($values)[$index]];
            }
            $datasets[] = compact('label', 'field', 'points');
        }
        $ticks = [];
        for ($i = 0; $i <= 4; $i++) {
            $value = $min + $range * $i / 4;
            $ticks[] = ['y' => $y($value), 'value' => $value];
        }

        return ['datasets' => $datasets, 'ticks' => $ticks, 'zero' => $y(0), 'count' => count($values)];
    }
}
