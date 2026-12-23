//! `App\Support\EmployeeCommission`: the one definition of what an employee earns from a sale, for
//! queries and for single records alike, so the employee page, Employee Master and HRIS → Employee
//! Invoices can never disagree.
//!
//! - Their share of the sale is the invoice's net total divided by the number of employees on it.
//! - Their commission is that share times the commission rate kept on the sale
//!   (`invoice_employees.commission_rate`, a percent). A sale from before commissions existed has
//!   no rate and earns nothing.
//! - A voided (deleted) invoice earns nothing; callers leave those out.
//!
//! Amounts keep 4 decimal places until they are shown: at 0.01% most sales earn less than a cent,
//! and rounding each one would lose most of the balance.

use super::php;

/// SQL for an employee's share of a sale, over `invoices` joined to `invoice_employees`.
pub const SHARE_SQL: &str = "invoices.net_total / invoice_employees.contributor_count";

/// SQL for the commission an employee earned from a sale, on the same join.
pub const COMMISSION_SQL: &str = "invoices.net_total / invoice_employees.contributor_count \
     * COALESCE(invoice_employees.commission_rate, 0) / 100";

pub fn share(net_total: f64, contributors: i64) -> f64 {
    php::round(net_total / contributors.max(1) as f64, 4)
}

pub fn commission(net_total: f64, contributors: i64, rate: Option<f64>) -> f64 {
    php::round(share(net_total, contributors) * rate.unwrap_or(0.0) / 100.0, 4)
}
