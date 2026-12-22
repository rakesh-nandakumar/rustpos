<?php

use App\Models\Lookups\Status;

/*
|--------------------------------------------------------------------------
| Tenant data purge catalog (Master Control → tenant → Data)
|--------------------------------------------------------------------------
|
| Drives App\Services\Tenancy\DataPurge\*. The engine does NOT hand-maintain a
| table graph: it reads the real foreign keys from the live schema, so a new
| table or FK is picked up automatically. This file only holds what a schema
| cannot express:
|
|  - the operator-facing categories and their filters;
|  - which tables must never be purged (`protected`);
|  - `anchored`: tables without a tenant_id whose rows belong to the tenant of
|    the row one of their FKs points at (product_attributes → products);
|  - `implicit_foreign_keys`: id columns that reference another table but were
|    never given an FK constraint;
|  - `edge_overrides`: FKs declared SET NULL that in business terms mean
|    "belongs to" (the loyalty points an invoice earned belong to it);
|  - `owners`: child rows that must never be left as a fragment of a
|    document (a purchase order with some of its lines missing);
|  - `loose_edges`: polymorphic (type + id) references that have no FK;
|  - `document_numbers`: unique human-facing codes (renumbering on restore,
|    "restart numbering").
|
| Default policy per FK, taken from its ON DELETE rule:
|    CASCADE / RESTRICT / NO ACTION  → cascade  (dependents are deleted with it,
|                                                 and shown to the operator)
|    SET NULL                        → nullify  (dependents are kept, unlinked)
|
| Ledgers are deliberately not linked: customer_credit_ledger,
| supplier_ledgers, stock_movements (the Bin Card) and damages carry
| polymorphic references to the documents they record, and a ledger line is
| never rewritten because the document it cites is gone — it keeps its
| reference, which points at the same row again after a restore.
|
| tests/Feature/Tenancy/TenantDataPurgeCoverageTest.php fails when a tenant
| table is neither reachable from a category nor listed as protected, so a new
| table cannot silently escape this catalog.
*/

return [

    'retention_days' => (int) env('TENANT_PURGE_RETENTION_DAYS', 90),

    // A destructive request is refused unless this many seconds passed since the
    // preview that produced its token (the modal enforces the countdown itself).
    'min_confirm_seconds' => 3,

    // A preview/restore token is only honoured for this long.
    'token_ttl_seconds' => 900,

    'backup_disk' => 'local',

    'backup_directory' => 'tenant-data-backups',

    'modules' => [
        'sales' => 'Sales & POS',
        'till' => 'Till & cash',
        'inventory' => 'Inventory & stock',
        'purchasing' => 'Purchasing & suppliers',
        'customers' => 'Customers & vouchers',
        'catalog' => 'Products & promotions',
    ],

    /*
    | Tables that can never be purged, whatever the operator selects: identity
    | and access, branches and tills, configuration and lookups, the audit
    | trail, numbering counters, and the purge machinery's own bookkeeping.
    | Reaching one of these aborts the purge.
    */

    'protected' => [
        // Evidence retained by the income-statement retirement migration.
        'income_statement_rollback_archive',
        'users',
        'roles',
        'warehouses',
        'tills',
        // The card terminals themselves, like the tills: their ledgers and
        // settlements are purgeable (card_machine_ledger), the machines are not.
        'card_machines',
        'sales_reps',
        'employees',
        'payment_methods',
        'tenant_settings',
        'tenant_permissions',
        'app_settings',
        'approval_passwords',
        'document_sequences',
        'audit_logs',
        'device_tokens',
        'passkeys',
        'unit_of_measures',
        'statuses',
        'movement_types',
        'return_reasons',
        'invoice_reversal_reasons',
        'damage_reasons',
        'adjustment_reasons',
        'stock_transfer_reasons',
        'cash_movement_reasons',
        'payment_terms',
        'ledger_entry_types',
        'supplier_address_types',
        'discount_types',
        'voucher_types',
        'loyalty_transaction_types',
        'refund_methods',
        'grn_statuses',
        'tenant_data_purges',
        'tenant_database_backups',
    ],

    /*
    | Tables with no tenant_id of their own: table => the column whose parent
    | row decides which tenant a row belongs to.
    */

    'anchored' => [
        'product_attributes' => 'product_id',
        'stock_movement_serials' => 'stock_movement_id',
    ],

    /*
    | Id columns that reference another table without an FK constraint. They
    | are treated exactly like a real FK: a nullable column is unlinked when
    | its row is purged, a NOT NULL one goes with it.
    */

    'implicit_foreign_keys' => [
        'branch_stock.product_id' => 'products',
        'stock_movements.product_id' => 'products',
        'grn_items.stock_batch_id' => 'stock_batches',
        'product_serials.stock_batch_id' => 'stock_batches',
        'product_serials.current_customer_id' => 'customers',
        'serial_ownership_history.customer_id' => 'customers',
        'serial_ownership_history.invoice_id' => 'invoices',
        'serial_ownership_history.return_id' => 'returns',
    ],

    /*
    | Filter specs: `column` is one column for every root of the category, or a
    | [table => column] map when the roots name it differently. A map value may
    | be a list (a row matches when ANY of them does) or `false` — that root has
    | no such column, so while the filter is set it is not selected directly
    | and only loses the rows that belong to something else being deleted.
    |
    | Types: date (from/to, inclusive) | branch (the tenant's branches) |
    |        status (statuses of one `context`).
    |
    | `master` categories are catalogue data and show a warning badge;
    | `quick_select` => false keeps a category out of the "All transactional"
    | shortcuts. `keep` names a seed scope (PurgeSeedScopes) that excludes rows
    | the app cannot run without. `reconcile` names a state repair the category
    | performs instead of (or as well as) deleting rows.
    */

    'categories' => [
        'supplier_payments' => [
            'module' => 'purchasing',
            'label' => 'Supply payments',
            'description' => 'Supplier payment reference records, including cheque tracking. Supplier ledger balances are kept.',
            'roots' => ['supplier_payments'],
            'filters' => [
                ['key' => 'date', 'label' => 'Payment date', 'type' => 'date', 'column' => 'payment_date'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
            ],
        ],
        'cheques' => [
            'module' => 'purchasing',
            'label' => 'Cheque Writer: cheques',
            'description' => 'The register of cheques printed from the Cheque Writer. The bank accounts they were drawn on are kept.',
            'roots' => ['cheques'],
            'filters' => [['key' => 'date', 'label' => 'Cheque date', 'type' => 'date', 'column' => 'cheque_date']],
        ],
        'cheque_accounts' => [
            'module' => 'purchasing',
            'label' => 'Cheque Writer: bank accounts',
            'description' => 'The bank accounts cheques are drawn on, with their printer setup — and every cheque written on them.',
            'master' => true,
            'roots' => ['cheque_accounts'],
            'filters' => [],
        ],
        'profit_entries' => [
            'module' => 'purchasing',
            'label' => 'Expenses & other income',
            'description' => 'Recorded expenses, recurring expense templates and other earned income.',
            'roots' => ['expenses', 'other_incomes'],
            'filters' => [['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id']],
        ],
        'profit_categories' => [
            'module' => 'purchasing',
            'label' => 'Expense & other income categories',
            'description' => 'Categories used to classify recorded expenses and other income.',
            'roots' => ['expense_categories', 'other_income_categories'],
            'master' => true,
            'filters' => [],
        ],

        // ── Sales ──────────────────────────────────────────────────────────
        'sales_invoices' => [
            'module' => 'sales',
            'label' => 'Invoices & POS sales',
            'description' => 'Invoices with their lines, the payments taken for them, voucher redemptions, the loyalty points they earned and the gift vouchers they sold. Stock already sold is not put back.',
            'roots' => ['invoices'],
            'filters' => [
                ['key' => 'date', 'label' => 'Invoice date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
                ['key' => 'payment_status', 'label' => 'Payment status', 'type' => 'status', 'context' => Status::CTX_INVOICE_PAYMENT, 'column' => 'payment_status_id'],
            ],
        ],
        'sales_payments' => [
            'module' => 'sales',
            'label' => 'Customer payments & receipts',
            'description' => 'Payments received (cash, card, cheque, bank) with the claims that settle invoices. Invoices that are kept lose those claims; their paid amount is not recalculated.',
            'roots' => ['transactions'],
            'filters' => [
                ['key' => 'date', 'label' => 'Received date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status', 'context' => Status::CTX_TRANSACTION, 'column' => 'status_id'],
            ],
        ],
        'sales_pending' => [
            'module' => 'sales',
            'label' => 'Held sales & sale sync queue',
            'description' => 'Carts parked on the POS, and till sales waiting in Sale Sync Issues that were never turned into invoices.',
            'roots' => ['held_sales', 'queued_sales'],
            'filters' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'column' => [
                    'held_sales' => 'held_at',
                    'queued_sales' => 'sold_at',
                ]],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
            ],
        ],
        'discount_codes' => [
            'module' => 'sales',
            'label' => 'Discount authorization codes',
            'description' => 'Generated discount codes with the record of where each was used. The sales they were used on are kept.',
            'roots' => ['discount_authorizations'],
            'filters' => [
                ['key' => 'date', 'label' => 'Issued date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
            ],
        ],
        'sales_orders' => [
            'module' => 'sales',
            'label' => 'Sales orders',
            'description' => 'Sales orders with their lines and advances. An invoice an order was converted into is kept.',
            'roots' => ['sales_orders'],
            'filters' => [
                ['key' => 'date', 'label' => 'Order date', 'type' => 'date', 'column' => 'order_date'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status', 'context' => Status::CTX_SALES_ORDER, 'column' => 'status_id'],
            ],
        ],
        'quotations' => [
            'module' => 'sales',
            'label' => 'Quotations',
            'description' => 'Quotations and their product lines. Any converted invoice is kept.',
            'roots' => ['quotations'],
            'filters' => [
                ['key' => 'date', 'label' => 'Created date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
            ],
        ],
        'sales_returns' => [
            'module' => 'sales',
            'label' => 'Returns & credit notes',
            'description' => 'Customer returns with their lines, and credit notes (including those raised from the returns).',
            'roots' => ['returns', 'credit_notes'],
            'filters' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => [
                    'returns' => 'branch_id',
                    'credit_notes' => false,
                ]],
            ],
        ],
        'sales_repairs' => [
            'module' => 'sales',
            'label' => 'Repair notes',
            'description' => 'Customer repair notes, their invoice and product snapshots, and completion status.',
            'roots' => ['repairs'],
            'filters' => [
                ['key' => 'date', 'label' => 'Received date', 'type' => 'date', 'column' => 'received_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status', 'context' => Status::CTX_REPAIR, 'column' => 'status_id'],
            ],
        ],

        // ── Till ───────────────────────────────────────────────────────────
        'till_sessions' => [
            'module' => 'till',
            'label' => 'Till shifts & cash movements',
            'description' => 'POS shifts with every cash in/out. The tills themselves are kept. Refused while a shift in scope is still open.',
            'roots' => ['pos_sessions'],
            'filters' => [
                ['key' => 'date', 'label' => 'Opened date', 'type' => 'date', 'column' => 'opened_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
            ],
        ],

        'card_machine_ledger' => [
            'module' => 'till',
            'label' => 'Card machine ledgers & settlements',
            'description' => 'Every card sale, refund, adjustment and settlement recorded against the card machines. The machines themselves are kept; their expected balance restarts from what is left.',
            'roots' => ['card_machine_movements', 'card_machine_settlements'],
            'filters' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'column' => [
                    'card_machine_movements' => 'created_at',
                    'card_machine_settlements' => 'settled_at',
                ]],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => [
                    'card_machine_movements' => false,
                    'card_machine_settlements' => 'branch_id',
                ]],
            ],
        ],

        // ── Inventory ──────────────────────────────────────────────────────
        'stock_history' => [
            'module' => 'inventory',
            'label' => 'Stock movements, adjustments, withdrawals & transfers',
            'description' => 'The Bin Card movement log and the adjustments and transfers behind it. On-hand quantities are not changed.',
            'roots' => ['stock_movements', 'stock_adjustments', 'stock_withdrawals', 'stock_transfers'],
            'filters' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => [
                    'stock_movements' => 'branch_id',
                    'stock_adjustments' => 'branch_id',
                    'stock_withdrawals' => 'branch_id',
                    'stock_transfers' => ['from_branch_id', 'to_branch_id'],
                ]],
            ],
        ],
        'stock_damages' => [
            'module' => 'inventory',
            'label' => 'Damage records',
            'description' => 'Recorded damages and write-offs. On-hand quantities are not changed.',
            'roots' => ['damages'],
            'filters' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
            ],
        ],
        'stock_zero' => [
            'module' => 'inventory',
            'label' => 'Zero on-hand stock (keep lots & prices)',
            'description' => 'Sets every lot\'s available, reserved and damaged quantity and every branch stock figure to zero. Lots, costs and selling prices are kept — the way to reset counts without losing a non-batch-tracked product\'s price.',
            'roots' => [],
            'reconcile' => ['zero_stock'],
            'quick_select' => false,
            'filters' => [
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
            ],
        ],
        'stock_lots' => [
            'module' => 'inventory',
            'label' => 'Stock lots & serial numbers',
            'description' => 'Deletes stock lots, serial numbers and branch stock figures outright, with the labels printed for them. A product that is not batch-tracked loses its selling price until its next goods receipt.',
            'roots' => ['stock_batches', 'product_serials', 'branch_stock'],
            'quick_select' => false,
            'filters' => [
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
            ],
        ],

        // ── Purchasing ─────────────────────────────────────────────────────
        'purchasing_documents' => [
            'module' => 'purchasing',
            'label' => 'Goods received, purchase orders & supplier returns',
            'description' => 'GRNs with their lines, purchase orders, return-to-supplier notes and uploaded supplier documents. Stock already received is kept; supplier balances are not recalculated.',
            'roots' => ['grns', 'purchase_orders', 'return_grns', 'supplier_documents'],
            'filters' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => [
                    'grns' => 'branch_id',
                    'purchase_orders' => 'branch_id',
                    'return_grns' => 'branch_id',
                    'supplier_documents' => false,
                ]],
            ],
        ],
        'suppliers' => [
            'module' => 'purchasing',
            'label' => 'Suppliers',
            'description' => 'Supplier records with contacts, addresses, bank accounts and ledger, and the supplier prices of their products. Their purchase orders are deleted too; products, GRNs and supplier returns are kept, unlinked.',
            'master' => true,
            'roots' => ['suppliers'],
            'filters' => [],
        ],

        // ── Customers ──────────────────────────────────────────────────────
        'customers' => [
            'module' => 'customers',
            'label' => 'Customers',
            'description' => 'Customer records with contacts, delivery addresses, credit balance and ledger, and loyalty balances and history. Their invoices, orders and returns are kept as walk-in sales.',
            'roots' => ['customers'],
            'filters' => [
                ['key' => 'date', 'label' => 'Created date', 'type' => 'date', 'column' => 'created_at'],
            ],
        ],
        'vouchers' => [
            'module' => 'customers',
            'label' => 'Vouchers',
            'description' => 'Issued vouchers with their redemption and cash-out history. Redemptions are removed from invoices that are kept; the cash paid out for a voucher stays in its till\'s cash movements.',
            'roots' => ['vouchers'],
            'filters' => [
                ['key' => 'date', 'label' => 'Created date', 'type' => 'date', 'column' => 'created_at'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'branch', 'column' => 'branch_id'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status', 'context' => Status::CTX_VOUCHER, 'column' => 'status_id'],
            ],
        ],

        // ── Catalog ────────────────────────────────────────────────────────
        'catalog_products' => [
            'module' => 'catalog',
            'label' => 'Products, categories & bundles',
            'description' => 'The product catalogue with units, barcodes, attributes, labels, stock lots, serials and Bin Card, and the unlisted item codes. Purchase orders containing a deleted product are deleted whole; invoice, GRN and return lines keep their printed name. The system "Packaging & Add-ons" category and its products are kept.',
            'master' => true,
            'roots' => ['products', 'main_categories', 'sub_categories', 'product_bundles', 'unlisted_item_codes'],
            'keep' => 'system_categories',
            'filters' => [],
        ],
        'catalog_promotions' => [
            'module' => 'catalog',
            'label' => 'Deals & cart discounts',
            'description' => 'Product deals with their product lists, and cart-wide discounts. Invoice lines sold under a deal keep their price.',
            'master' => true,
            'roots' => ['deals', 'cart_discounts'],
            'filters' => [],
        ],
        'catalog_loyalty' => [
            'module' => 'catalog',
            'label' => 'Loyalty programs',
            'description' => 'Programs with their tiers and earn rules — and every customer\'s points balance and points history under them.',
            'master' => true,
            'roots' => ['loyalty_programs'],
            'filters' => [],
        ],
    ],

    /*
    | FKs that the schema declares SET NULL (or RESTRICT) but that mean
    | "belongs to". Keyed "child_table.column".
    */

    'edge_overrides' => [
        'loyalty_point_transactions.invoice_id' => 'cascade',
        'vouchers.issued_by_invoice_id' => 'cascade',
        'queued_sales.invoice_id' => 'cascade',
        'credit_notes.return_id' => 'cascade',
    ],

    /*
    | When a row of `child` is pulled into a purge through ANY parent, the row
    | its `column` points at is pulled in as well — otherwise the tenant is
    | left with a fragment of a document (or a payment with no sale).
    */

    'owners' => [
        ['child' => 'quotation_items', 'column' => 'quotation_id'],
        ['child' => 'transaction_claims', 'column' => 'transaction_id'],
        ['child' => 'purchase_order_items', 'column' => 'purchase_order_id'],
        ['child' => 'bundle_items', 'column' => 'bundle_id'],
    ],

    /*
    | Polymorphic references (no FK). `policy` applies to the child row when the
    | row it points at is purged: cascade = delete it, nullify = keep it and
    | clear both columns.
    */

    'loose_edges' => [
        [
            'child' => 'loyalty_earn_rules',
            'type_column' => 'scope_type',
            'id_column' => 'scope_id',
            'policy' => 'cascade',
            'targets' => [
                'product' => 'products',
                'sub_category' => 'sub_categories',
                'main_category' => 'main_categories',
            ],
        ],
    ],

    /*
    | Shown as a warning when rows of `table` that hang off `parent` (via
    | `column`) are deleted while the parent itself is kept.
    */

    'detached_warnings' => [
        ['table' => 'transaction_claims', 'column' => 'invoice_id', 'parent' => 'invoices', 'message' => ':rows payment claim(s) will be removed from :parents invoice(s) that are kept. Their paid amount and balance are not recalculated.'],
        ['table' => 'voucher_redemptions', 'column' => 'invoice_id', 'parent' => 'invoices', 'message' => ':rows voucher redemption(s) will be removed from :parents invoice(s) that are kept.'],
        ['table' => 'sales_order_payments', 'column' => 'sales_order_id', 'parent' => 'sales_orders', 'message' => ':rows advance payment(s) will be removed from :parents sales order(s) that are kept.'],
    ],

    /*
    | Per-tenant document codes, with the DocumentNumberService kind that
    | issues them. A purge without "continue numbering" deletes the counters
    | of every kind whose table lost rows (numbering then re-seeds from the
    | highest number left). A restore renumbers a code that was reissued since
    | the purge; `renumber` => false leaves a column alone (free text the
    | numbering only fills in by default).
    */

    'document_numbers' => [
        ['table' => 'quotations', 'column' => 'quotation_number', 'kind' => 'quotation'],
        ['table' => 'supplier_payments', 'column' => 'payment_number', 'kind' => 'supplier_payment'],
        ['table' => 'invoices', 'column' => 'invoice_number', 'kind' => 'invoice'],
        ['table' => 'transactions', 'column' => 'transaction_number', 'kind' => 'transaction'],
        ['table' => 'transaction_claims', 'column' => 'claim_number', 'kind' => 'claim'],
        ['table' => 'held_sales', 'column' => 'reference', 'kind' => 'held_sale'],
        ['table' => 'sales_orders', 'column' => 'order_number', 'kind' => 'sales_order'],
        ['table' => 'returns', 'column' => 'return_number', 'kind' => 'return'],
        ['table' => 'repairs', 'column' => 'repair_number', 'kind' => 'repair'],
        ['table' => 'credit_notes', 'column' => 'cn_number', 'kind' => 'credit_note'],
        ['table' => 'damages', 'column' => 'damage_number', 'kind' => 'damage'],
        ['table' => 'grns', 'column' => 'grn_number', 'kind' => 'grn'],
        // Unique within a workspace since 2026-11-28, so a restore renumbers a clash.
        ['table' => 'grns', 'column' => 'reference', 'kind' => 'grn_reference'],
        ['table' => 'return_grns', 'column' => 'return_grn_number', 'kind' => 'return_grn'],
        ['table' => 'purchase_orders', 'column' => 'po_number', 'kind' => 'purchase_order'],
        ['table' => 'supplier_documents', 'column' => 'document_number', 'kind' => 'supplier_document'],
        ['table' => 'stock_batches', 'column' => 'internal_batch_number', 'kind' => 'batch'],
        ['table' => 'barcode_labels', 'column' => 'code', 'kind' => 'barcode_label'],
        ['table' => 'suppliers', 'column' => 'code', 'kind' => 'supplier'],
    ],

    /*
    | Friendly names for the tables an operator sees in a preview.
    */

    'labels' => [
        'invoices' => 'Invoices',
        'invoice_items' => 'Invoice lines',
        'invoice_audit_logs' => 'Invoice change history',
        'transactions' => 'Payments & receipts',
        'transaction_claims' => 'Payment claims',
        'held_sales' => 'Held sales',
        'held_sale_items' => 'Held sale lines',
        'queued_sales' => 'Queued till sales',
        'sales_orders' => 'Sales orders',
        'sales_order_items' => 'Sales order lines',
        'sales_order_payments' => 'Sales order advances',
        'returns' => 'Returns',
        'repairs' => 'Repairs',
        'return_items' => 'Return lines',
        'credit_notes' => 'Credit notes',
        'pos_sessions' => 'Till shifts',
        'cash_movements' => 'Cash movements',
        'card_machine_movements' => 'Card machine movements',
        'card_machine_settlements' => 'Card machine settlements',
        'stock_movements' => 'Bin Card movements',
        'stock_movement_serials' => 'Movement serial links',
        'stock_adjustments' => 'Stock adjustments',
        'stock_withdrawals' => 'Stock withdrawals',
        'stock_withdrawal_items' => 'Stock withdrawal lines',
        'stock_transfers' => 'Stock transfers',
        'damages' => 'Damage records',
        'stock_batches' => 'Stock lots',
        'product_serials' => 'Serial numbers',
        'serial_ownership_history' => 'Serial ownership history',
        'serial_repair_history' => 'Serial repair history',
        'branch_stock' => 'Branch stock figures',
        'barcode_labels' => 'Printed labels',
        'grns' => 'Goods received notes',
        'grn_items' => 'GRN lines',
        'purchase_orders' => 'Purchase orders',
        'purchase_order_items' => 'Purchase order lines',
        'return_grns' => 'Supplier returns',
        'return_grn_items' => 'Supplier return lines',
        'supplier_documents' => 'Supplier documents',
        'product_suppliers' => 'Supplier prices of products',
        'discount_authorizations' => 'Discount authorization codes',
        'discount_authorization_uses' => 'Uses of discount authorization codes',
        'suppliers' => 'Suppliers',
        'supplier_contacts' => 'Supplier contacts',
        'supplier_addresses' => 'Supplier addresses',
        'supplier_bank_accounts' => 'Supplier bank accounts',
        'supplier_ledgers' => 'Supplier ledger entries',
        'customers' => 'Customers',
        'customer_contacts' => 'Customer contacts',
        'delivery_addresses' => 'Delivery addresses',
        'customer_credit_balances' => 'Customer credit balances',
        'customer_credit_ledger' => 'Customer credit ledger entries',
        'customer_loyalty_balances' => 'Loyalty balances',
        'loyalty_point_transactions' => 'Loyalty points history',
        'vouchers' => 'Vouchers',
        'voucher_redemptions' => 'Voucher redemptions',
        'voucher_encashments' => 'Voucher cash-outs',
        'products' => 'Products',
        'product_units' => 'Product units & barcodes',
        'product_attributes' => 'Product attributes',
        'main_categories' => 'Main categories',
        'sub_categories' => 'Sub categories',
        'product_bundles' => 'Bundles',
        'unlisted_item_codes' => 'Unlisted item codes',
        'bundle_items' => 'Bundle components',
        'deals' => 'Deals',
        'deal_products' => 'Deal products',
        'deal_groups' => 'Deal product groups',
        'cart_discounts' => 'Cart discounts',
        'loyalty_programs' => 'Loyalty programs',
        'loyalty_tiers' => 'Loyalty tiers',
        'loyalty_earn_rules' => 'Loyalty earn rules',
    ],
];
