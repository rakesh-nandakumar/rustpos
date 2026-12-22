<?php

namespace App\Support;

/**
 * The one definition of what an employee earns from a sale, for queries and
 * for single records alike, so the employee page, Employee Master and
 * HRIS → Employee Invoices can never disagree.
 *
 *  - Their share of the sale: the invoice's net total divided by the number of
 *    employees on it (as the Employee KPI report has always counted it).
 *  - Their commission: that share x the commission rate kept on the sale
 *    (invoice_employees.commission_rate, a percent). A sale made before
 *    commission existed has no rate and earns nothing.
 *  - A voided (deleted) invoice earns nothing; callers leave those out.
 *
 * Kept to 4 decimal places until it is shown: at 0.01% most sales earn less
 * than a cent, and rounding each one would lose most of the balance.
 */
final class EmployeeCommission
{
    /** SQL for an employee's share of a sale, over `invoices` joined to `invoice_employees`. */
    public const SHARE_SQL = 'invoices.net_total / invoice_employees.contributor_count';

    /** SQL for the commission an employee earned from a sale, on the same join. */
    public const COMMISSION_SQL = 'invoices.net_total / invoice_employees.contributor_count * COALESCE(invoice_employees.commission_rate, 0) / 100';

    public static function share(mixed $netTotal, mixed $contributors): float
    {
        $contributors = max(1, (int) $contributors);

        return round((float) $netTotal / $contributors, 4);
    }

    public static function commission(mixed $netTotal, mixed $contributors, mixed $rate): float
    {
        return round(self::share($netTotal, $contributors) * (float) ($rate ?? 0) / 100, 4);
    }
}
