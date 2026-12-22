# Employee sales commission

Employees selected on a POS sale earn a percentage of it as sales commission. This builds on the existing employee sale points (Master Control → POS → *Employee commission (sale points)*), which award 1 point per sale shared between the employees on it.

## Setting the rate

Master Control (central panel) → the workspace → POS → Master control:

- **Employee commission (sale points)**: must be on. Off, the till offers no employee picker and no sale earns points or commission.
- **Give commission**: on or off. Off, employees earn sale points only.
- **Employee commission rate**: a percent of each sale, to 4 decimal places, from 0 to 100. For example, 0.05 means 0.05%, so a sale of 10,000 earns 5.00. The default is 0.05%.

The workspace can change **Give commission** and the rate itself. A **Commission: …** button at the top of HRIS → Employee Master and HRIS → Employee Invoices shows the current setting (for example *Commission: 0.05%* or *Commission: off*) and opens a window with both fields. The button shows while Master Control has employee commission on, for users with `hris_employees.edit`.

Stored as `tenant_settings.pos_employee_commission_given` and `tenant_settings.pos_employee_commission_rate`. Read through `PosSettings::employeeCommissionRate()`, which returns 0 while commission is off in Master Control or not given.

Migration `2026_12_06_000002` adds the switch. A workspace that already had a rate above 0 keeps giving commission at that rate. A workspace with a rate of 0 has the switch turned off and its rate set to 0.05%, so it earns nothing until someone turns commission on.

## What a sale earns

For each employee on a sale:

- **Their share** = the invoice's net total ÷ the number of employees on it. This is the same figure the Employee Sales & KPI report has always used.
- **Commission** = their share × the commission rate kept on the sale.

The rate is copied onto each employee's row of the sale (`invoice_employees.commission_rate`) at checkout. Changing the rate in Master Control affects later sales only. Sales tagged before this feature have no rate and earn nothing.

An employee's **sales commission balance** is the sum of what their sales earned. A voided (deleted) invoice earns nothing. Customer returns do not reduce it, the same as sale points. There are no payouts yet, so the balance only grows.

Amounts are kept to 4 decimal places and shown to the cent (to 4 places when smaller), because at 0.01% most single sales earn less than a cent. The arithmetic lives in one place, `App\Support\EmployeeCommission`, used by every screen below.

## Where it shows

- **HRIS → Employee Master**: a *Commission* column with each employee's balance. Each employee's page shows the *Sales commission balance* and an **Invoices** tab listing every sale they were on: date, invoice, branch, invoice total, employees on the sale, their share, the rate and the commission.
- **HRIS → Employee Invoices** (new menu): the same rows for every employee, one row per employee per invoice. It has date range (All Time by default), branch and employee filters, search, summary cards (invoices, employees, employee sales, commission earned) and CSV, JSON, PDF and print exports.

Branch access works as on every other screen: a user sees sales from the branches they may see.

## Permissions

New module `hris_employee_invoices` (HRIS → Employee Invoices) with `access` and `export`. Migration `2026_11_27_140001` registers the menu and permissions and grants:

- `access` to every workspace and role that has `hris_employees.access`;
- `export` to every workspace and role that has `reports_employee_kpi.export`.

The Invoices tab on an employee's page needs only `hris_employees.view`. Invoice numbers link to the invoice when the user may open it.

## Deployment

1. `php artisan migrate --force` runs `2026_11_27_140000` (the two columns), `2026_11_27_140001` (menu and permissions) and `2026_12_06_000002` (the give-commission switch, rate default 0.05%).
2. `php artisan menu:sync` (or GET `/migrate/menu`) as after any menu change.
3. Set the rate per workspace in Master Control → POS.

## Tests

```powershell
php vendor/bin/pest tests/Feature/Filament/EmployeeCommissionTest.php
php vendor/bin/pest tests/Feature/Filament/EmployeeKpiTest.php
```
