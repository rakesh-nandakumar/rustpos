<?php

namespace Database\Seeders\Menu;

use App\Filament\Pages\Pos;
use App\Filament\Pages\Reports\CashMovementsReport;
use App\Filament\Pages\Reports\VoucherCashoutReport;
use App\Filament\Pages\Reports\VoucherSalesReport;
use App\Filament\Pages\WriteCheque;
use App\Filament\Resources\ChequeAccountResource;
use App\Filament\Resources\ChequeResource;
use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\LoyaltyBalanceResource;
use App\Filament\Resources\LoyaltyProgramResource;
use App\Filament\Resources\LoyaltyTransactionResource;
use App\Filament\Resources\OtherIncomeResource;
use App\Filament\Resources\PackagingProductResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\StockWithdrawalResource;
use App\Filament\Resources\TillResource;
use App\Filament\Resources\TillSessionResource;

/**
 * The platform's menu / permission vocabulary, ordered by operational
 * importance: the surfaces people touch every day (POS, sales) come first,
 * reference data ("Master Data") sits mid-list, and low-frequency or
 * campaign-oriented features (promotions, loyalty) sink to the bottom.
 *
 * Section order here drives BOTH the permission matrix rendered by
 * PermissionCatalog (RoleResource / UserResource / TenantResource) and the
 * Filament sidebar group order (see TenantPanelProvider::navigationGroups()).
 * Keep the two in lockstep.
 */
class MenuDefinition
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function tree(): array
    {
        return [
            [
                'name' => 'Dashboard',
                'icon' => 'home',
                'route_name' => 'dashboard',
                'module_key' => 'dashboard',
                'actions' => ['access'],
            ],
            [
                'name' => 'Point of Sale',
                'icon' => 'shopping-cart',
                'children' => [
                    [
                        'name' => 'POS Terminal',
                        'route_name' => 'pos',
                        'module_key' => 'pos',
                        // Every way a checkout can end up cheaper is its own
                        // permission, so a role can allow a cashier to take a
                        // line discount without letting them hand out a cart
                        // discount, vouchers or loyalty points:
                        //   cart_discount  = the whole-invoice discount on the
                        //                    checkout sheet (and the discount
                        //                    saved on a held sale).
                        //   line_discount  = the per-line discount control on
                        //                    each cart row.
                        //   edit_price     = changing a product's selected lot
                        //                    price at POS checkout.
                        //   voucher        = applying a voucher code at
                        //                    checkout (and previewing one).
                        //   loyalty_redeem = redeeming customer loyalty points
                        //                    against the sale.
                        // Automatic rule discounts (deals, "Spend & Save"
                        // cart rules, bundle pricing) are not gated here — a
                        // cashier cannot choose to give them, they are
                        // configured through their own catalog modules
                        // (isms_deals / isms_cart_discounts / isms_bundles).
                        //   view_till_cash = seeing the drawer's cash at the
                        //                    till (expected cash, cash sales,
                        //                    variance). Opt-in only: no role
                        //                    gets it unless granted on purpose
                        //                    (App\Support\TillCash).
                        //   voucher_encash = cashing a voucher out for its
                        //                    holder (e.g. a school voucher,
                        //                    less commission), paid from the
                        //                    drawer.
                        'actions' => ['access', 'checkout', 'stock_withdrawal', 'edit_price', 'cart_discount', 'line_discount', 'voucher', 'loyalty_redeem', 'view_till_cash', 'voucher_encash'],
                    ],
                    [
                        'name' => 'Card Machines',
                        'icon' => 'credit-card',
                        'route_name' => 'filament.app.resources.card-machines.index',
                        'module_key' => 'pos_card_machines',
                        // The bank card terminals at the counter. Once a branch
                        // has one, a card paid at its tills names the machine,
                        // and each machine keeps an expected balance like a
                        // till's drawer (App\Services\CardMachineService).
                        //   access / view = the machines, their expected
                        //                   balances, statements, settlements.
                        //   create / edit / delete = set the machines up.
                        //   settle = record a batch settled to the bank (or
                        //            money withdrawn) against what was expected.
                        //   adjust = correct a machine's balance by hand.
                        'actions' => ['access', 'view', 'create', 'edit', 'delete', 'settle', 'adjust', 'export'],

                    ],
                    [
                        'name' => 'Sale Sync Issues',
                        'route_name' => 'pos.sync-issues.index',
                        'module_key' => 'pos_sync_issues',
                        // A till can ring up a sale instantly and send it to
                        // the server a moment later. The server stores every
                        // such sale before trying to post it; one it cannot
                        // post (another till sold the last unit, a price moved,
                        // the shift closed) waits here for a manager — it is
                        // never dropped.
                        //   access  = see the queue and the sale behind each row.
                        //   resolve = retry a sale or post it with the fixes the
                        //             screen offers (pick a lot, add missing
                        //             stock, honour the receipt total...). It
                        //             moves stock and money, so it is kept apart
                        //             from merely looking.
                        //   void    = cancel a sale that should not be posted
                        //             (goods came back, duplicate, test sale).
                        'actions' => ['access', 'resolve', 'void'],
                    ],
                    [
                        'name' => 'Day Book',
                        'icon' => 'chart-bar',
                        'route_name' => 'filament.app.pages.reports.sales-accumulation',
                        'module_key' => 'reports_sales_accumulation',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Discount Authorization Codes',
                        'route_name' => 'filament.app.resources.discount-authorizations.index',
                        'module_key' => 'pos_discount_codes',
                        // The generated passwords that let a till sell below
                        // the Cashier Discount Limit (never below the Minimum
                        // Selling Price).
                        //   access = see the codes issued and where each was
                        //            used. The code itself stays hidden.
                        //   create = generate codes - that is, approve going
                        //            below the limit.
                        //   reveal = show a code again after it was generated.
                        //   revoke = cancel one before it is used.
                        'actions' => ['access', 'create', 'reveal', 'revoke'],
                    ],
                ],
            ],
            [
                'name' => 'Sales',
                'icon' => 'clipboard-document-list',
                'children' => [
                    [
                        'name' => 'Sales Orders',
                        'route_name' => 'isms.sales-orders.index',
                        'module_key' => 'isms_sales_orders',
                        // A sales order is now a document in its own right, taken before
                        // any invoice exists, so it carries a full lifecycle of its own:
                        //   view_all      = see every rep's orders (+ filter by rep);
                        //                   without it a user only sees their own.
                        //   update_status = move an order along the board (in progress,
                        //                   ready, delivered), including in place from
                        //                   the listing.
                        //   invoice       = convert an order into a real invoice — the
                        //                   only action that moves stock or money, kept
                        //                   separate so a rep can take orders without
                        //                   being able to commit them.
                        //   cancel        = kill an order that will not be fulfilled.
                        //   discount      = apply the order-level and/or
                        //                   line-level discount when taking or
                        //                   editing an order. Without it no
                        //                   discount can be put on an order —
                        //                   enforced both in the form and by
                        //                   SalesOrderService on save.
                        'actions' => ['access', 'view', 'view_all', 'create', 'edit', 'update_status', 'invoice', 'cancel', 'delete', 'export', 'discount'],
                    ],
                    [
                        'name' => 'Invoices',
                        'route_name' => 'isms.invoices.index',
                        'module_key' => 'isms_invoices',
                        // view_all = see every rep's invoices. Without it a user only sees
                        // invoices for orders they created themselves (matches Sales Orders).
                        // discount = set the order-discount amount on checkout, the "Add
                        //            legacy invoice" form, or the edit form. Without it the
                        //            field is hidden and any submitted value is rejected
                        //            (create) or silently ignored in favour of the record's
                        //            own (edit) — enforced both in the form and server-side.
                        'actions' => ['access', 'view', 'view_all', 'create', 'edit', 'print', 'add_payment', 'delete', 'update_order_status', 'export', 'discount'],
                    ],
                    [
                        'name' => 'Archived Invoices',
                        'route_name' => 'filament.app.resources.t-a-invoices.hidden',
                        'module_key' => 'isms_ta_invoices',
                        'actions' => ['access', 'view', 'view_all', 'create', 'edit', 'print', 'add_payment', 'delete', 'update_order_status', 'export', 'discount'],
                    ],
                    [
                        'name' => 'Open View',
                        'icon' => 'calculator',
                        'route_name' => null,
                        'module_key' => 'pos_till_details',
                        'actions' => ['access', 'close'],
                    ],
                    [
                        'name' => 'Quotations',
                        'route_name' => 'isms.quotations.index',
                        'module_key' => 'isms_quotations',
                        'actions' => ['access', 'view', 'create', 'edit', 'confirm', 'invoice', 'print'],
                    ],
                    [
                        'name' => 'Custom Orders',
                        'route_name' => 'isms.custom-orders.index',
                        'module_key' => 'isms_custom_orders',
                        // The made-to-order work queue: every custom line across every
                        // sales order, flattened. Read-only — custom items are created
                        // and edited on the order they belong to, so there is no
                        // create/edit/delete here. view_all mirrors the sales-order gate.
                        'actions' => ['access', 'view_all', 'export'],
                    ],
                    [
                        'name' => 'Transactions',
                        'route_name' => 'isms.transactions.index',
                        'module_key' => 'isms_transactions',
                        // view_all = see every user's transactions (+ filter). Without it a
                        // user only sees the transactions they personally recorded.
                        'actions' => ['access', 'view', 'view_all', 'create', 'approve', 'reject', 'delete', 'export'],
                    ],
                    [
                        'name' => 'Returns',
                        'route_name' => 'isms.returns.index',
                        'module_key' => 'isms_returns',
                        // view_all = see every user's returns (+ filter). Without it a user
                        // only sees the returns they personally processed. Returns are
                        // auto-credited on creation (no pending→approve/cancel workflow is
                        // ever surfaced to users), so there is no `approve`/`cancel` action.
                        // No `print`: returns have no printable document — the old
                        // `isms_returns.print` was grantable but wired to nothing.
                        // discount = apply a line-level discount when processing a return.
                        //            Without it the discount fields are hidden and a
                        //            discounted line is rejected server-side too.
                        'actions' => ['access', 'view', 'view_all', 'create', 'delete', 'discount'],
                    ],
                    [
                        'name' => 'Repairs',
                        'route_name' => 'isms.repairs.index',
                        'module_key' => 'isms_repairs',
                        'actions' => ['access', 'view', 'view_all', 'create', 'complete', 'print'],
                    ],
                    [
                        'name' => 'Return Box',
                        'route_name' => 'filament.app.pages.return-box',
                        'module_key' => 'isms_return_box',
                        'actions' => ['access'],
                    ],
                    [
                        'name' => 'Credit Notes',
                        'route_name' => 'isms.credit-notes.index',
                        'module_key' => 'isms_credit_notes',
                        // view_all = see every user's credit notes (+ filter). Without it a
                        // user only sees the credit notes issued from their own returns/refunds.
                        // No `print`: credit notes have no printable document either — the
                        // table export (`export`) is the only way data leaves this module.
                        'actions' => ['access', 'view', 'view_all', 'create', 'issue', 'claim', 'void', 'export'],
                    ],
                ],
            ],
            [
                'name' => 'Archived',
                'icon' => 'tag',
                'children' => [
                    [
                        'name' => 'Mark as Arc',
                        'module_key' => 'isms_ta',
                        'actions' => ['mark_as_ta', 'mark_random_as_ta'],
                    ],
                ],
            ],
            [
                'name' => 'Master Data',
                'icon' => 'cube',
                'children' => [
                    [
                        'name' => 'Expense Categories',
                        'route_name' => 'filament.app.resources.expense-categories.index',
                        'module_key' => 'isms_expense_categories',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Other Income Categories',
                        'route_name' => 'filament.app.resources.other-income-categories.index',
                        'module_key' => 'isms_other_income_categories',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Products',
                        'route_name' => 'isms.products.index',
                        'module_key' => 'isms_products',
                        // No standalone product detail page exists — `access` already gates
                        // the list (with inline edit), so there is no separate `view`. Bulk
                        // import is not an implemented feature (would need a new Excel-import
                        // pipeline), so no `bulk_import` placeholder permission either.
                        'actions' => ['access', 'create', 'edit', 'delete', 'export'],
                    ],
                    [
                        'name' => 'Departments',
                        'route_name' => 'isms.departments.index',
                        'module_key' => 'isms_departments',
                        // List-only module with inline edit — `access` already gates
                        // the list, so no separate `view`.
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Main Categories',
                        'route_name' => 'isms.main-categories.index',
                        'module_key' => 'isms_main_categories',
                        // List-only module with inline edit — `access` already gates
                        // the list, so no separate `view`.
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Sub Categories',
                        'route_name' => 'isms.sub-categories.index',
                        'module_key' => 'isms_sub_categories',
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Units of Measure',
                        'route_name' => 'isms.units.index',
                        'module_key' => 'isms_units',
                        // List-only module with inline edit, like the category
                        // modules above — `access` gates the list, so there is
                        // no separate `view`.
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Unlisted Item Codes',
                        'route_name' => 'filament.app.resources.unlisted-item-codes.index',
                        'module_key' => 'isms_unlisted_codes',
                        // Shortcut codes for unlisted items at the till ("*1",
                        // "*2"): each fills the unlisted item in with its name,
                        // unit, categories and price. List + edit, like the
                        // category modules — no separate `view`. `delete` only
                        // reaches codes that were never sold.
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Customers',
                        'icon' => 'users',
                        'route_name' => 'isms.customers.index',
                        'module_key' => 'isms_customers',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete', 'export'],
                    ],
                    [
                        'name' => 'Suppliers',
                        'route_name' => 'isms.suppliers.index',
                        'module_key' => 'isms_suppliers',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete', 'blacklist'],
                    ],
                    [
                        'name' => 'Branches',
                        'icon' => 'building-office-2',
                        'route_name' => 'isms.branches.index',
                        'module_key' => 'isms_branches',
                        // List-only module with edit/delete row actions — no standalone
                        // detail page exists, so no separate `view`.
                        'actions' => ['access', 'create', 'edit', 'delete', 'export'],
                    ],
                ],
            ],
            [
                'name' => 'HRIS',
                'icon' => 'users',
                'children' => [
                    [
                        'name' => 'Employee Master',
                        'route_name' => 'hris.employees.index',
                        'module_key' => 'hris_employees',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete'],
                    ],
                    [
                        // Every sale each employee was on, and the commission
                        // it earned them (Master Control → POS sets the rate).
                        'name' => 'Employee Invoices',
                        'route_name' => 'hris.employee-invoices.index',
                        'module_key' => 'hris_employee_invoices',
                        'actions' => ['access', 'export'],
                    ],
                ],
            ],
            [
                'name' => 'Inventory',
                'icon' => 'archive-box',
                'children' => [
                    [
                        'name' => 'GRN',
                        'route_name' => 'isms.stock.grn.index',
                        'module_key' => 'isms_grn',
                        'actions' => ['access', 'view', 'create', 'confirm', 'delete', 'export'],
                    ],
                    [
                        'name' => 'PRN',
                        'route_name' => 'isms.stock.return-grn.index',
                        'module_key' => 'isms_return_grn',
                        // Goods going back to a supplier — mirror of the GRN
                        // lifecycle (new feature; the source app had no
                        // supplier-return document). Same draft→confirm→delete
                        // flow as GRN itself, posting `return_out` movements on
                        // confirm and reversing them on delete.
                        'actions' => ['access', 'view', 'create', 'confirm', 'delete', 'export'],
                    ],
                    [
                        'name' => 'Stock Withdrawals',
                        'route_name' => 'filament.app.resources.stock-withdrawals.index',
                        'module_key' => 'pos_stock_withdrawals',
                        // The history table is separate from the permission to
                        // confirm a withdrawal (pos.stock_withdrawal).
                        'actions' => ['access'],
                    ],
                    [
                        'name' => 'Stock Adjustments',
                        'route_name' => 'isms.stock.adjustment.index',
                        'module_key' => 'isms_stock_adjustment',
                        // List-only module — `access` already gates it, no separate `view`.
                        'actions' => ['access', 'create', 'delete'],
                    ],
                    [
                        'name' => 'Stock Transfers',
                        'route_name' => 'isms.stock.transfer.index',
                        'module_key' => 'isms_stock_transfer',
                        'actions' => ['access', 'create', 'delete', 'outward_internal', 'outward_external', 'inward_internal', 'inward_external'],
                    ],
                    [
                        'name' => 'Damages',
                        'route_name' => 'isms.stock.damages.index',
                        'module_key' => 'isms_stock_damages',
                        'actions' => ['access', 'create', 'delete', 'export'],
                    ],
                    [
                        'name' => 'Stock Batches',
                        'route_name' => 'isms.stock.batches.index',
                        'module_key' => 'inventory_batches',
                        'actions' => ['access', 'view', 'edit', 'recall', 'deactivate', 'override'],
                    ],
                    [
                        'name' => 'Serial Numbers',
                        'route_name' => 'isms.stock.serials.index',
                        'module_key' => 'inventory_serials',
                        'actions' => ['access', 'view', 'manage', 'repair'],
                    ],
                    [
                        'name' => 'Barcode Labels',
                        'route_name' => 'isms.stock.barcode-labels.index',
                        'module_key' => 'inventory_barcode_labels',
                        // Labels the shop prints itself, each standing for one
                        // exact thing to sell (product + lot + serial +
                        // quantity) so the till never has to ask.
                        //   create = mint a label, which pins a lot/serial and a
                        //            quantity — the decisions the cashier would
                        //            otherwise make at the counter.
                        //   print  = send existing labels to a printer. Split
                        //            from create so shelf staff can reprint a
                        //            torn label without being able to invent a
                        //            new "1 kg for the price of 100 g" one.
                        // There is no `edit`: a printed label's meaning is
                        // already stuck to physical stock, so it is deleted and
                        // reprinted, never quietly re-pointed.
                        'actions' => ['access', 'view', 'create', 'print', 'delete', 'export'],
                    ],
                ],
            ],
            [
                'name' => 'Purchasing',
                'icon' => 'truck',
                'children' => [
                    [
                        'name' => 'Supply Payments',
                        'route_name' => 'filament.app.resources.supplier-payments.index',
                        'module_key' => 'isms_supplier_payments',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete', 'export'],
                    ],
                    [
                        'name' => 'AI Recommendations',
                        'route_name' => 'isms.ai-recommendations.index',
                        'module_key' => 'isms_ai_recommendations',
                        // Vellix AI's standalone reorder hub — read-only
                        // analysis plus a "Create purchase order" handoff, so
                        // just `access` (no view/create/edit — it owns no
                        // records of its own; PO creation itself is still
                        // gated by isms_purchase_orders.create).
                        'actions' => ['access'],
                    ],
                    [
                        'name' => 'Purchase Orders',
                        'route_name' => 'isms.purchase-orders.index',
                        'module_key' => 'isms_purchase_orders',
                        // `confirm` — the new draft→confirmed review step
                        // (PurchaseOrderService::confirm()) — and
                        // `ai_recommend` — permission to use the "AI
                        // Recommendations" button on the create form — are
                        // both new alongside the existing verbs.
                        'actions' => ['access', 'view', 'create', 'confirm', 'send', 'cancel', 'ai_recommend'],
                    ],
                ],
            ],
            [
                // Printing onto the bank's own cheque leaves, and the register
                // of what was printed (docs/cheque-writer.md). It moves no
                // money: supplier payments are recorded in Purchasing.
                'name' => 'Cheque Writer',
                'icon' => 'pencil-square',
                'children' => [
                    [
                        // Write Cheque and Cheque Details share it.
                        //   access  = see the cheques written.
                        //   create  = write a cheque and print it once.
                        //   reprint = print one again, whoever wrote it.
                        //   cancel  = cancel one, which frees its number.
                        'name' => 'Cheques',
                        'route_name' => 'filament.app.resources.cheques.index',
                        'module_key' => 'cheque_writer',
                        'actions' => ['access', 'create', 'reprint', 'cancel', 'export'],
                    ],
                    [
                        // The accounts cheques are drawn on. `edit` includes
                        // lining the printer up (Printer setup).
                        'name' => 'Bank Accounts',
                        'route_name' => 'filament.app.resources.cheque-accounts.index',
                        'module_key' => 'cheque_accounts',
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                ],
            ],
            [
                'name' => 'Reports',
                'icon' => 'chart-bar',
                'children' => [
                    [
                        'name' => 'Invoice Report',
                        'icon' => 'document-text',
                        'route_name' => 'reports.invoices',
                        'module_key' => 'reports_invoices',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Inventory Report',
                        'icon' => 'archive-box',
                        'route_name' => 'reports.inventory',
                        'module_key' => 'reports_inventory',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Payment Collections',
                        'icon' => 'collection',
                        'route_name' => 'reports.payments',
                        'module_key' => 'reports_payments',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Sales Analytics',
                        'icon' => 'chart-line',
                        'route_name' => 'reports.sales-analytics',
                        'module_key' => 'reports_sales_analytics',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Stock & Reorder',
                        'icon' => 'arrow-path',
                        'route_name' => 'reports.stock-reorder',
                        'module_key' => 'reports_stock_reorder',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Stock Movements Report',
                        'icon' => 'arrows-left-right',
                        'route_name' => 'isms.stock.bin-card',
                        'module_key' => 'isms_bin_card',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Cash Movements',
                        'icon' => 'banknotes',
                        'route_name' => 'isms.cash-movements.index',
                        'module_key' => 'pos_cash_movements',
                        'actions' => ['access', 'create', 'export'],
                    ],
                    [
                        'name' => 'Customer Report',
                        'icon' => 'users',
                        'route_name' => 'reports.customers',
                        'module_key' => 'reports_customers',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Employee Sales Report',
                        'icon' => 'user-group',
                        'route_name' => 'reports.cashier-wise-sales',
                        'module_key' => 'reports_cashier_wise_sales',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Payment Method Report',
                        'icon' => 'credit-card',
                        'route_name' => 'reports.payment-method-report',
                        'module_key' => 'reports_payment_method',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Discount Report',
                        'icon' => 'tag',
                        'route_name' => 'reports.discount-report',
                        'module_key' => 'reports_item_discount_wise_sales',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Unlisted Item Sales',
                        'icon' => 'hashtag',
                        'route_name' => 'filament.app.pages.reports.unlisted-item-sales',
                        'module_key' => 'reports_unlisted_sales',
                        // What was sold as unlisted items (no stock moved), by
                        // unlisted item code, by day or line by line.
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Returns Report',
                        'icon' => 'arrow-uturn-left',
                        'route_name' => 'reports.purchases',
                        'module_key' => 'reports_purchases',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Employee KPI Report',
                        'icon' => 'clipboard-document-check',
                        'route_name' => 'reports.employee-kpi',
                        'module_key' => 'reports_employee_kpi',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Gross Profit',
                        'icon' => 'currency-dollar',
                        'route_name' => 'filament.app.pages.reports.gross-profit',
                        'module_key' => 'reports_gross_profit',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Net Profit',
                        'icon' => 'banknotes',
                        'route_name' => 'filament.app.pages.reports.net-profit',
                        'module_key' => 'reports_net_profit',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Supplier Report',
                        'icon' => 'truck',
                        'route_name' => 'reports.suppliers',
                        'module_key' => 'reports_suppliers',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Expiry Report',
                        'icon' => 'clock',
                        'route_name' => 'reports.expiry',
                        'module_key' => 'reports_expiry',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Missing Cost Report',
                        'icon' => 'exclamation-triangle',
                        'route_name' => 'filament.app.pages.reports.missing-cost',
                        'module_key' => 'reports_missing_cost',
                        'actions' => ['access', 'edit', 'export'],
                    ],
                    [
                        'name' => 'Invoice Operations & Audit',
                        'icon' => 'shield-check',
                        'route_name' => 'reports.invoice-operations-audit',
                        'module_key' => 'reports_invoice_operations_audit',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        // Two screens share it: Voucher Sales (every voucher
                        // applied to a sale) and Voucher Cash-outs (vouchers
                        // bought back for cash, with the commission kept).
                        'name' => 'Voucher Reports',
                        'icon' => 'ticket',
                        'route_name' => 'filament.app.pages.reports.vouchers',
                        'module_key' => 'reports_vouchers',
                        'actions' => ['access', 'export'],
                    ],
                    [
                        'name' => 'Other Income',
                        'icon' => 'plus-circle',
                        'route_name' => 'filament.app.resources.other-incomes.index',
                        'module_key' => 'reports_profit_loss',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete', 'export'],
                    ],
                ],
            ],
            [
                'name' => 'Analysis',
                'icon' => 'chart-pie',
                'children' => [
                    [
                        'name' => 'Sales Analysis',
                        'route_name' => 'analysis.sales',
                        'module_key' => 'analysis_sales',
                        'actions' => ['access'],
                    ],
                    [
                        'name' => 'Product Movement Analysis',
                        'route_name' => 'analysis.product-movement',
                        'module_key' => 'analysis_product_movement',
                        'actions' => ['access'],
                    ],
                    [
                        'name' => 'Outstanding Analysis',
                        'route_name' => 'analysis.outstanding',
                        'module_key' => 'analysis_outstanding',
                        'actions' => ['access'],
                    ],
                ],
            ],
            [
                'name' => 'Promotions & Loyalty',
                'icon' => 'gift',
                'children' => [
                    [
                        'name' => 'Vouchers',
                        'route_name' => 'isms.vouchers.index',
                        'module_key' => 'isms_vouchers',
                        // `toggle_active` is the manual kill-switch action behind
                        // the voucher's Activate/Deactivate row actions.
                        'actions' => ['access', 'create', 'edit', 'void', 'export', 'toggle_active'],
                    ],
                    [
                        'name' => 'Voucher Types',
                        'route_name' => 'filament.app.resources.voucher-types.index',
                        'module_key' => 'isms_voucher_types',
                        // The master of voucher kinds the business issues, each
                        // with the defaults a new voucher of that type starts
                        // from (back office and the till's "Issue voucher").
                        // A type in use cannot be deleted, only deactivated.
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Loyalty Programs',
                        'route_name' => 'isms.loyalty.index',
                        'module_key' => 'isms_loyalty',
                        // Covers three surfaces: the program tiers
                        // (LoyaltyProgramResource, gated by `manage`), the
                        // customer balance ledger (LoyaltyBalanceResource) and
                        // the append-only points history
                        // (LoyaltyTransactionResource). Both ledgers are
                        // customer PII, so `export` — shared by the two balance
                        // tables — is gated separately from `manage`.
                        'actions' => ['access', 'manage', 'export'],
                    ],
                    [
                        'name' => 'Cart Discounts',
                        'route_name' => 'isms.cart-discounts.index',
                        'module_key' => 'isms_cart_discounts',
                        // Order-level promotional engine (new feature — the
                        // source Inertia app has no cart-value rules, see
                        // docs/migration-plan.md Decisions Log): while a rule
                        // is live, any checkout whose cart meets the minimum
                        // automatically gets the discount. access/create/edit/
                        // delete mirror the Bundles/Deals catalog actions.
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Bundles',
                        'route_name' => 'isms.bundles.index',
                        'module_key' => 'isms_bundles',
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Deals',
                        'route_name' => 'deals.index',
                        'module_key' => 'isms_deals',
                        // New item-level promotional engine (the source Inertia
                        // app has no deals): access/create/edit/delete mirror the
                        // Bundles module's own catalog actions.
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                ],
            ],
            [
                'name' => 'Administration',
                'icon' => 'shield-check',
                'children' => [
                    [
                        'name' => 'Expenses',
                        'route_name' => 'filament.app.resources.expenses.index',
                        'module_key' => 'reports_expenses',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete', 'export'],
                    ],
                    [
                        'name' => 'Users',
                        'route_name' => 'user-management.users.index',
                        'module_key' => 'user_management_users',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete', 'bulk_delete', 'unlock', 'reset_password', 'set_pin', 'view_sessions', 'view_all_sessions'],
                    ],
                    [
                        'name' => 'Roles',
                        'route_name' => 'user-management.roles.index',
                        'module_key' => 'user_management_roles',
                        'actions' => ['access', 'view', 'create', 'edit', 'delete', 'duplicate', 'toggle_active'],
                    ],
                    [
                        'name' => 'Business Settings',
                        'icon' => 'cog-6-tooth',
                        'route_name' => 'filament.app.pages.site-settings',
                        'module_key' => 'site_settings',
                        // One edit_* per section of the page. Appearance, pos
                        // (Till & checkout), sales_orders and purchasing moved
                        // here from Master Control.
                        'actions' => ['access', 'edit_branding', 'edit_business_details', 'edit_customer_display', 'edit_invoice_footer', 'edit_appearance', 'edit_pos', 'edit_sales_orders', 'edit_purchasing'],
                    ],
                    [
                        'name' => 'Approval Passwords',
                        'route_name' => 'administration.approval-passwords.index',
                        'module_key' => 'approval_passwords',
                        // Each user's own passwords for approving what others
                        // may not do alone, so every approval names its
                        // approver. A password's category decides what it
                        // approves (App\Services\ApprovalPasswords::categories()):
                        // Administrator approves anything, Discount approval
                        // only a till discount beyond the Max. Cashier Discount.
                        //   access = see who has which password, and when used.
                        //   create = give someone a password.
                        //   edit   = change someone's password.
                        //   delete = remove one.
                        'actions' => ['access', 'create', 'edit', 'delete'],
                    ],
                    [
                        'name' => 'Audit Logs',
                        'icon' => 'clock',
                        'route_name' => 'audit-logs.index',
                        'module_key' => 'audit_logs',
                        'actions' => ['access', 'view', 'export'],
                    ],
                    // "Settings" (the tenant's own sales order preferences) used
                    // to sit here. The deadline window, auto-invoice switch and
                    // the WhatsApp destination are landlord-controlled now —
                    // Master Control → tenant → Sales Orders — so there is no
                    // tenant-side page, and no `app_settings` module, left to
                    // link to.
                ],
            ],
        ];
    }

    /**
     * Permission rows follow the actual sidebar, including menus that share a
     * permission module. Keep their existing keys so saved grants still apply.
     * The stored menu can have multiple links per module; additional surfaces are
     * display aliases, not independent grants.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function permissionTree(): array
    {
        $surfaces = [
            'pos' => [Pos::class, TillResource::class],
            'pos_cash_movements' => [CashMovementsReport::class, TillSessionResource::class],
            'reports_vouchers' => [VoucherSalesReport::class, VoucherCashoutReport::class],
            'pos_stock_withdrawals' => [StockWithdrawalResource::class],
            'isms_products' => [ProductResource::class, PackagingProductResource::class],
            'isms_loyalty' => [LoyaltyProgramResource::class, LoyaltyBalanceResource::class, LoyaltyTransactionResource::class],
            'reports_profit_loss' => [OtherIncomeResource::class],
            'reports_expenses' => [ExpenseResource::class],
            'cheque_writer' => [WriteCheque::class, ChequeResource::class],
            'cheque_accounts' => [ChequeAccountResource::class],
        ];

        $sections = [];
        foreach (self::tree() as $section) {
            $sections[$section['name']] = array_merge($section, ['children' => []]);
        }

        foreach (self::tree() as $section) {
            foreach ($section['children'] ?? [$section] as $node) {
                $menus = $surfaces[$node['module_key']] ?? [];
                if ($menus === []) {
                    $sections[$section['name']]['children'][] = $node;

                    continue;
                }

                foreach ($menus as $menu) {
                    $group = $menu::getNavigationGroup() ?? $section['name'];
                    $sections[$group]['children'][] = array_merge($node, [
                        'name' => $menu::getNavigationLabel(),
                        'shared_with' => array_values(array_map(
                            fn (string $other): string => $other::getNavigationLabel(),
                            array_filter($menus, fn (string $other): bool => $other !== $menu),
                        )),
                    ]);
                }
            }
        }

        return array_values($sections);
    }
}
