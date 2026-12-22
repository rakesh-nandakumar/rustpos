# Master Control tenant insights

The central `/admin` dashboard preserves its original clock, account card, tenant overview and recent-tenants table. Tenant insights are appended underneath using standard Filament `StatsOverviewWidget`, `ChartWidget` and `TableWidget` components. Existing tenant dashboards and report pages remain available.

The additions show each tenant's own results rather than combined financial totals. Compare tenants on simple horizontal bars, or select one tenant for its daily sales, profit/loss, returns and named users. The 84-day view groups daily financial bars into complete weeks for readability. Usage shares use a standard doughnut chart. There are no custom chart renderers, heatmaps, scatter plots, profit waterfalls or additional dashboard CSS.

The tables provide exact values and the full list behind the charts: sales/profit/returns by tenant; tenants needing attention with an evidence dialog; system usage by tenant; usage by person; and who did what. Financial and usage tables support search, sorting and pagination. The activity log supports activity-type filtering, includes today's events and refreshes every minute. Its history starts at the selected period's beginning. Choose a tenant to limit every new report; the original overview remains unchanged.

## Financial scope

- Only non-deleted tenants in the `live` environment are included. Suspended and cancelled tenants retain their financial history. Test copies are excluded.
- Currencies are selected separately using tenant locale settings, defaulting to LKR. There is no currency conversion or mixed-currency total.
- The 7, 28 and 84 day windows end yesterday and are compared with the immediately preceding equal-length window. This avoids comparing partial days and preserves weekday composition. The platform timezone is shown; transaction grouping uses saved transaction dates.
- Net sales, VAT exclusions, historical missing costs and return-date COGS reversals reuse `GrossProfitService`. The new landlord entry point requires an active central administrator and an explicit central context with no tenant bound. Existing tenant report authorization is unchanged.
- Recorded net profit adds classified other income and subtracts all classified expenses, finance costs and tax. Expense templates, deleted entries and invalid classifications are excluded. Entries use their incurred/earned date, irrespective of payment status. Invalid classifications and missing purchase costs mark results provisional; businesses without recorded expenses are flagged separately. Daily profit includes the income and expenses incurred on that date.
- Returned sales use the same VAT-exclusive reversal evidence as tenant profit reports. Cash refunds only include documents with the cash refund method. The financial table also provides total refunds including credit notes as an optional column.
- Outstanding balances are available as an optional per-tenant financial column. They are a current snapshot, including VAT, not overdue debt: contractual due dates are unavailable. Till shortage signals use negative variances on sessions closed in the selected period, without netting off other sessions' overages.
- SaaS subscriptions, platform revenue, platform costs, churn predictions and infrastructure incidents are not fabricated from tenant financial data. Those require separate data sources.

## Signals and evidence

Signals are ranked by the amount involved, not an assumed probability or recoverable amount:

| Signal | Threshold |
| --- | --- |
| Sales decline / quiet business | At least 25% lower net sales against a positive preceding sales base |
| Cash refund review | At least 3 active returns; cash refunds at least 10% of invoiced value, including VAT |
| Margin compression | Sales growth at least 10% and gross margin down at least 5 percentage points |
| Cash shortage | Any negative closed-session variance |
| Recorded loss | Negative recorded net profit |
| Growth opportunity | Sales growth at least 30% with at least 10 invoices |

These are review signals. Refunds may concern sales from earlier periods; quiet periods can reflect closures or missing data. The evidence dialog explains the trigger and next step. The activity log shows all recorded action types, each with its tenant, actor and description. Raw audit context, credentials and IP addresses are not copied into this overview.

## Usage attribution

Usage counts come from saved audit events, sign-in events, invoice creators and return creators. A user with activity has at least one recorded audit event, invoice or return during the financial reporting period. This is neither time spent online nor a live presence indicator. Last sign-in is a separately labeled all-date snapshot. Archived users with historical activity retain their attribution; current account counts exclude deleted users. System/unattributed events appear as a separate doughnut segment. Charts show up to ten businesses/people or six named doughnut slices plus other/system groups; the tables provide the full list. File storage is a current cached snapshot and shows “Not checked” until calculated.

Financial and usage counts are cached for up to five minutes. Refresh tenant insights bypasses the selected cache and updates the native widgets. Tenant membership, environment, settings and reporting date contribute to the cache key; authorization is checked before reading cached results. Tenant selection is checked against live environment and currency membership on every request.

## Validation and assets

```powershell
php artisan test tests/Feature/Tenancy/BusinessPulseTest.php tests/Feature/Reports/GrossProfitTest.php tests/Feature/Reports/NetProfitTest.php tests/Feature/Reports/MissingCostTest.php --compact
php vendor/bin/pint --dirty --test
npm.cmd run build -- --configLoader runner
```

The Vite runner option avoids a restricted Windows environment's esbuild config-bundling directory lookup. Production can use the normal asset build. No database migration is required. Built assets remain ignored by Git and must be produced during deployment as usual.
