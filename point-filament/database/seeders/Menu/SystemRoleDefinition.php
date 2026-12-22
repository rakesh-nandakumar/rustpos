<?php

namespace Database\Seeders\Menu;

class SystemRoleDefinition
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function roles(): array
    {
        return [
            'Full Administrator' => [
                'description' => 'Technical support users',
                'is_full_admin' => true,
                'permissions' => 'all',
            ],
            'Manager' => [
                'description' => 'Operational manager with broad access.',
                'is_full_admin' => false,
                'permissions' => [
                    'dashboard' => ['access'],
                    'pos' => ['access', 'checkout', 'stock_withdrawal', 'edit_price', 'cart_discount', 'line_discount', 'voucher', 'loyalty_redeem', 'voucher_encash'],
                    'pos_stock_withdrawals' => ['access'],
                    'reports_vouchers' => ['access', 'export'],
                    'pos_cash_movements' => ['access', 'create'],
                    // Sets up the card machines and settles them.
                    'pos_card_machines' => ['access', 'view', 'create', 'edit', 'settle', 'adjust', 'export'],
                    // Fixes the till sales the server could not post by itself.
                    'pos_sync_issues' => ['access', 'resolve', 'void'],
                    // Approves discounts beyond what a cashier may give.
                    'pos_discount_codes' => ['access', 'create', 'reveal', 'revoke'],
                    // Sets the passwords that approve going past a user's own limits.
                    'approval_passwords' => ['access', 'create', 'edit', 'delete'],
                    'site_settings' => ['access', 'edit_branding', 'edit_business_details', 'edit_customer_display', 'edit_invoice_footer'],
                    // Runs the order board end to end, including committing an
                    // order to an invoice — the one step that moves stock.
                    // `discount` lets the order desk put discounts on orders.
                    'isms_sales_orders' => ['access', 'view', 'view_all', 'create', 'edit', 'update_status', 'invoice', 'cancel', 'discount'],
                    'isms_invoices' => ['access', 'view', 'view_all', 'create', 'edit', 'print', 'add_payment', 'delete', 'update_order_status', 'export', 'discount'],
                    'isms_ta_invoices' => ['access', 'view', 'view_all', 'create', 'edit', 'print', 'add_payment', 'delete', 'update_order_status', 'export', 'discount'],
                    'isms_ta' => ['mark_as_ta', 'mark_random_as_ta'],
                    'isms_quotations' => ['access', 'view', 'create', 'edit', 'confirm', 'invoice', 'print'],
                    'isms_custom_orders' => ['access', 'view_all'],
                    // Prints the shelf/stock labels their own tills scan.
                    'inventory_barcode_labels' => ['access', 'view', 'create', 'print'],
                    'isms_stock_transfer' => ['access', 'create', 'delete', 'outward_external'],
                    'reports_sales_analytics' => ['access', 'export'],
                    'reports_cashier_wise_sales' => ['access', 'export'],
                    'reports_payment_method' => ['access', 'export'],
                    'reports_item_discount_wise_sales' => ['access', 'export'],
                    // Unlisted item sales, to reconcile stock against.
                    'reports_unlisted_sales' => ['access', 'export'],
                    'reports_employee_kpi' => ['access', 'export'],
                    'reports_purchases' => ['access', 'export'],
                    'reports_inventory' => ['access', 'export'],
                    'reports_stock_reorder' => ['access', 'export'],
                    'reports_expiry' => ['access', 'export'],

                    'reports_suppliers' => ['access', 'export'],
                    'analysis_sales' => ['access'],
                    'analysis_product_movement' => ['access'],
                    'analysis_outstanding' => ['access'],
                ],
            ],
            'Auditor' => [
                'description' => 'Read-only access to reports and audit logs.',
                'is_full_admin' => false,
                'permissions' => [
                    'dashboard' => ['access'],
                    'reports_bill_summary' => ['access', 'export'],
                    'reports_bill_details' => ['access', 'export'],
                    'reports_cashier_wise_sales' => ['access', 'export'],
                    'reports_payment_method' => ['access', 'export'],
                    'reports_item_discount_wise_sales' => ['access', 'export'],
                    // Unlisted item sales, to reconcile stock against.
                    'reports_unlisted_sales' => ['access', 'export'],
                    'reports_employee_kpi' => ['access', 'export'],
                    'reports_purchases' => ['access', 'export'],
                    'reports_inventory' => ['access', 'export'],
                    'reports_expiry' => ['access', 'export'],

                    'reports_suppliers' => ['access', 'export'],
                    'analysis_sales' => ['access'],
                    'analysis_product_movement' => ['access'],
                    'analysis_outstanding' => ['access'],
                ],
            ],
            'Auditor' => [
                'description' => 'Read-only access to reports and audit logs.',
                'is_full_admin' => false,
                'permissions' => [
                    'dashboard' => ['access'],
                    'reports_sales_analytics' => ['access', 'export'],
                    'reports_cashier_wise_sales' => ['access', 'export'],
                    'reports_payment_method' => ['access', 'export'],
                    'reports_item_discount_wise_sales' => ['access', 'export'],
                    // Unlisted item sales, to reconcile stock against.
                    'reports_unlisted_sales' => ['access', 'export'],
                    'reports_employee_kpi' => ['access', 'export'],
                    'reports_purchases' => ['access', 'export'],
                    'reports_inventory' => ['access', 'export'],
                    'reports_stock_reorder' => ['access', 'export'],
                    'reports_expiry' => ['access', 'export'],
                    'reports_invoices' => ['access', 'export'],
                    'reports_payments' => ['access', 'export'],
                    'reports_customers' => ['access', 'export'],

                    'reports_suppliers' => ['access', 'export'],
                    'reports_invoice_operations_audit' => ['access', 'export'],
                    'analysis_sales' => ['access'],
                    'analysis_product_movement' => ['access'],
                    'analysis_outstanding' => ['access'],
                    'audit_logs' => ['access', 'view', 'export'],
                ],
            ],
            // Field sales rep (mobile). No dashboard access on purpose — they are
            // redirected straight to Sales Orders, the first module they can reach.
            'Sales Person' => [
                'description' => 'Field sales representative — Sales Orders workflow only (mobile).',
                'is_full_admin' => false,
                'permissions' => [
                    // Takes and works their own orders, but cannot invoice one:
                    // committing stock and money stays a manager's call.
                    'isms_sales_orders' => ['access', 'view', 'create', 'edit', 'update_status'],
                    'isms_custom_orders' => ['access'],
                    'isms_customers' => ['access', 'view', 'create', 'edit'],
                    'isms_invoices' => ['access', 'view', 'create', 'add_payment', 'print'],
                    'isms_ta_invoices' => ['access', 'view', 'create', 'add_payment', 'print'],
                    'isms_ta' => ['mark_as_ta', 'mark_random_as_ta'],
                    'isms_quotations' => ['access', 'view', 'create', 'edit', 'print'],
                ],
            ],
        ];
    }
}
