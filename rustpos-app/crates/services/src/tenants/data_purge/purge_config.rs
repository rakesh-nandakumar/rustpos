//! What `config/tenancy-purge.php` says: the categories that an operator picks from, and what the
//! database's own foreign keys can't express.

use crate::models::lookups::Status;

/// A group of data that an operator can delete.
#[derive(Clone, Copy, Debug)]
pub struct Category {
    pub key: &'static str,
    pub module: &'static str,
    pub label: &'static str,
    pub description: &'static str,
    /// Catalogue data, which shows a warning badge.
    pub master: bool,
    /// Whether the "All transactional" shortcuts pick it.
    pub quick_select: bool,
    /// The tables whose rows it selects directly.
    pub roots: &'static [&'static str],
    /// Leaves out the system's own categories and their products, which the till depends on.
    pub keeps_system_categories: bool,
    /// Sets the stock on hand to zero. It deletes nothing.
    pub zeroes_stock: bool,
    pub filters: &'static [Filter],
}

#[derive(Clone, Copy, Debug)]
pub struct Filter {
    pub key: &'static str,
    pub label: &'static str,
    pub kind: FilterKind,
    pub columns: Columns,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum FilterKind {
    /// From and to, both included.
    Date,
    /// The tenant's branches.
    Branch,
    /// The statuses of one context.
    Status(&'static str),
}

#[derive(Clone, Copy, Debug)]
pub enum Columns {
    /// Every root has this column.
    Same(&'static str),
    /// Each root's own columns: a row matches when any of them does. A root without one isn't
    /// selected directly while the filter is set, and loses only what belongs to other deleted rows.
    PerTable(&'static [(&'static str, &'static [&'static str])]),
}

/// A row of `child` that is pulled in takes the row that `column` points at along, so that no
/// document is left in part.
#[derive(Clone, Copy, Debug)]
pub struct Owner {
    pub child: &'static str,
    pub column: &'static str,
}

/// A reference by type and id, which has no foreign key. A child row goes with the row that it
/// points at.
#[derive(Clone, Copy, Debug)]
pub struct LooseEdge {
    pub child: &'static str,
    pub type_column: &'static str,
    pub id_column: &'static str,
    /// The table that each type names.
    pub targets: &'static [(&'static str, &'static str)],
}

/// Warns when rows of `table` go but the row of `parent` that they hang off stays.
#[derive(Clone, Copy, Debug)]
pub struct DetachedWarning {
    pub table: &'static str,
    pub column: &'static str,
    pub parent: &'static str,
    pub message: &'static str,
}

/// A column of document numbers, and the `document_number_service` kind that issues them.
#[derive(Clone, Copy, Debug)]
pub struct DocumentNumber {
    pub table: &'static str,
    pub column: &'static str,
    pub kind: &'static str,
}

/// Below the root of the backup disk.
pub const BACKUP_DIRECTORY: &str = "tenant-data-backups";

/// A request to delete is refused until this long after its preview.
pub const MIN_CONFIRM_SECONDS: i64 = 3;

/// How long a preview stays valid.
pub const TOKEN_TTL_SECONDS: i64 = 900;

pub const MODULES: &[(&str, &str)] = &[
    ("sales", "Sales & POS"),
    ("till", "Till & cash"),
    ("inventory", "Inventory & stock"),
    ("purchasing", "Purchasing & suppliers"),
    ("customers", "Customers & vouchers"),
    ("catalog", "Products & promotions"),
];

/// Tables that a purge never touches. Reaching one stops it.
pub const PROTECTED: &[&str] = &[
    "income_statement_rollback_archive",
    "users",
    "roles",
    "warehouses",
    "tills",
    "card_machines",
    "sales_reps",
    "employees",
    "payment_methods",
    "tenant_settings",
    "tenant_permissions",
    "app_settings",
    "approval_passwords",
    "document_sequences",
    "audit_logs",
    "device_tokens",
    "passkeys",
    "unit_of_measures",
    "statuses",
    "movement_types",
    "return_reasons",
    "invoice_reversal_reasons",
    "damage_reasons",
    "adjustment_reasons",
    "stock_transfer_reasons",
    "cash_movement_reasons",
    "payment_terms",
    "ledger_entry_types",
    "supplier_address_types",
    "discount_types",
    "voucher_types",
    "loyalty_transaction_types",
    "refund_methods",
    "grn_statuses",
    "tenant_data_purges",
    "tenant_database_backups",
];

/// Tables without a `tenant_id`, and the column whose parent row says which tenant a row belongs to.
pub const ANCHORED: &[(&str, &str)] = &[
    ("product_attributes", "product_id"),
    ("stock_movement_serials", "stock_movement_id"),
];

/// Columns that hold another table's id without a foreign key.
pub const IMPLICIT_FOREIGN_KEYS: &[(&str, &str)] = &[
    ("branch_stock.product_id", "products"),
    ("stock_movements.product_id", "products"),
    ("grn_items.stock_batch_id", "stock_batches"),
    ("product_serials.stock_batch_id", "stock_batches"),
    ("product_serials.current_customer_id", "customers"),
    ("serial_ownership_history.customer_id", "customers"),
    ("serial_ownership_history.invoice_id", "invoices"),
    ("serial_ownership_history.return_id", "returns"),
];

/// Foreign keys that the schema sets to null, but that mean "belongs to".
pub const BELONGS_TO: &[&str] = &[
    "loyalty_point_transactions.invoice_id",
    "vouchers.issued_by_invoice_id",
    "queued_sales.invoice_id",
    "credit_notes.return_id",
];

pub const OWNERS: &[Owner] = &[
    Owner {
        child: "quotation_items",
        column: "quotation_id",
    },
    Owner {
        child: "transaction_claims",
        column: "transaction_id",
    },
    Owner {
        child: "purchase_order_items",
        column: "purchase_order_id",
    },
    Owner {
        child: "bundle_items",
        column: "bundle_id",
    },
];

pub const LOOSE_EDGES: &[LooseEdge] = &[LooseEdge {
    child: "loyalty_earn_rules",
    type_column: "scope_type",
    id_column: "scope_id",
    targets: &[
        ("product", "products"),
        ("sub_category", "sub_categories"),
        ("main_category", "main_categories"),
    ],
}];

pub const DETACHED_WARNINGS: &[DetachedWarning] = &[
    DetachedWarning {
        table: "transaction_claims",
        column: "invoice_id",
        parent: "invoices",
        message: ":rows payment claim(s) will be removed from :parents invoice(s) that are kept. Their paid amount and balance are not recalculated.",
    },
    DetachedWarning {
        table: "voucher_redemptions",
        column: "invoice_id",
        parent: "invoices",
        message: ":rows voucher redemption(s) will be removed from :parents invoice(s) that are kept.",
    },
    DetachedWarning {
        table: "sales_order_payments",
        column: "sales_order_id",
        parent: "sales_orders",
        message: ":rows advance payment(s) will be removed from :parents sales order(s) that are kept.",
    },
];

pub const DOCUMENT_NUMBERS: &[DocumentNumber] = &[
    DocumentNumber {
        table: "quotations",
        column: "quotation_number",
        kind: "quotation",
    },
    DocumentNumber {
        table: "supplier_payments",
        column: "payment_number",
        kind: "supplier_payment",
    },
    DocumentNumber {
        table: "invoices",
        column: "invoice_number",
        kind: "invoice",
    },
    DocumentNumber {
        table: "transactions",
        column: "transaction_number",
        kind: "transaction",
    },
    DocumentNumber {
        table: "transaction_claims",
        column: "claim_number",
        kind: "claim",
    },
    DocumentNumber {
        table: "held_sales",
        column: "reference",
        kind: "held_sale",
    },
    DocumentNumber {
        table: "sales_orders",
        column: "order_number",
        kind: "sales_order",
    },
    DocumentNumber {
        table: "returns",
        column: "return_number",
        kind: "return",
    },
    DocumentNumber {
        table: "repairs",
        column: "repair_number",
        kind: "repair",
    },
    DocumentNumber {
        table: "credit_notes",
        column: "cn_number",
        kind: "credit_note",
    },
    DocumentNumber {
        table: "damages",
        column: "damage_number",
        kind: "damage",
    },
    DocumentNumber {
        table: "grns",
        column: "grn_number",
        kind: "grn",
    },
    DocumentNumber {
        table: "grns",
        column: "reference",
        kind: "grn_reference",
    },
    DocumentNumber {
        table: "return_grns",
        column: "return_grn_number",
        kind: "return_grn",
    },
    DocumentNumber {
        table: "purchase_orders",
        column: "po_number",
        kind: "purchase_order",
    },
    DocumentNumber {
        table: "supplier_documents",
        column: "document_number",
        kind: "supplier_document",
    },
    DocumentNumber {
        table: "stock_batches",
        column: "internal_batch_number",
        kind: "batch",
    },
    DocumentNumber {
        table: "barcode_labels",
        column: "code",
        kind: "barcode_label",
    },
    DocumentNumber {
        table: "suppliers",
        column: "code",
        kind: "supplier",
    },
];

/// What an operator reads for a table. Any other table shows its own name.
pub const LABELS: &[(&str, &str)] = &[
    ("invoices", "Invoices"),
    ("invoice_items", "Invoice lines"),
    ("invoice_audit_logs", "Invoice change history"),
    ("transactions", "Payments & receipts"),
    ("transaction_claims", "Payment claims"),
    ("held_sales", "Held sales"),
    ("held_sale_items", "Held sale lines"),
    ("queued_sales", "Queued till sales"),
    ("sales_orders", "Sales orders"),
    ("sales_order_items", "Sales order lines"),
    ("sales_order_payments", "Sales order advances"),
    ("returns", "Returns"),
    ("repairs", "Repairs"),
    ("return_items", "Return lines"),
    ("credit_notes", "Credit notes"),
    ("pos_sessions", "Till shifts"),
    ("cash_movements", "Cash movements"),
    ("card_machine_movements", "Card machine movements"),
    ("card_machine_settlements", "Card machine settlements"),
    ("stock_movements", "Bin Card movements"),
    ("stock_movement_serials", "Movement serial links"),
    ("stock_adjustments", "Stock adjustments"),
    ("stock_withdrawals", "Stock withdrawals"),
    ("stock_withdrawal_items", "Stock withdrawal lines"),
    ("stock_transfers", "Stock transfers"),
    ("damages", "Damage records"),
    ("stock_batches", "Stock lots"),
    ("product_serials", "Serial numbers"),
    ("serial_ownership_history", "Serial ownership history"),
    ("serial_repair_history", "Serial repair history"),
    ("branch_stock", "Branch stock figures"),
    ("barcode_labels", "Printed labels"),
    ("grns", "Goods received notes"),
    ("grn_items", "GRN lines"),
    ("purchase_orders", "Purchase orders"),
    ("purchase_order_items", "Purchase order lines"),
    ("return_grns", "Supplier returns"),
    ("return_grn_items", "Supplier return lines"),
    ("supplier_documents", "Supplier documents"),
    ("product_suppliers", "Supplier prices of products"),
    ("discount_authorizations", "Discount authorization codes"),
    ("discount_authorization_uses", "Uses of discount authorization codes"),
    ("suppliers", "Suppliers"),
    ("supplier_contacts", "Supplier contacts"),
    ("supplier_addresses", "Supplier addresses"),
    ("supplier_bank_accounts", "Supplier bank accounts"),
    ("supplier_ledgers", "Supplier ledger entries"),
    ("customers", "Customers"),
    ("customer_contacts", "Customer contacts"),
    ("delivery_addresses", "Delivery addresses"),
    ("customer_credit_balances", "Customer credit balances"),
    ("customer_credit_ledger", "Customer credit ledger entries"),
    ("customer_loyalty_balances", "Loyalty balances"),
    ("loyalty_point_transactions", "Loyalty points history"),
    ("vouchers", "Vouchers"),
    ("voucher_redemptions", "Voucher redemptions"),
    ("voucher_encashments", "Voucher cash-outs"),
    ("products", "Products"),
    ("product_units", "Product units & barcodes"),
    ("product_attributes", "Product attributes"),
    ("main_categories", "Main categories"),
    ("sub_categories", "Sub categories"),
    ("product_bundles", "Bundles"),
    ("unlisted_item_codes", "Unlisted item codes"),
    ("bundle_items", "Bundle components"),
    ("deals", "Deals"),
    ("deal_products", "Deal products"),
    ("deal_groups", "Deal product groups"),
    ("cart_discounts", "Cart discounts"),
    ("loyalty_programs", "Loyalty programs"),
    ("loyalty_tiers", "Loyalty tiers"),
    ("loyalty_earn_rules", "Loyalty earn rules"),
];

pub const CATEGORIES: &[Category] = &[
    Category {
        key: "supplier_payments",
        module: "purchasing",
        label: "Supply payments",
        description: "Supplier payment reference records, including cheque tracking. Supplier ledger balances are kept.",
        master: false,
        quick_select: true,
        roots: &["supplier_payments"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Payment date",
                kind: FilterKind::Date,
                columns: Columns::Same("payment_date"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
        ],
    },
    Category {
        key: "cheques",
        module: "purchasing",
        label: "Cheque Writer: cheques",
        description: "The register of cheques printed from the Cheque Writer. The bank accounts they were drawn on are kept.",
        master: false,
        quick_select: true,
        roots: &["cheques"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[Filter {
            key: "date",
            label: "Cheque date",
            kind: FilterKind::Date,
            columns: Columns::Same("cheque_date"),
        }],
    },
    Category {
        key: "cheque_accounts",
        module: "purchasing",
        label: "Cheque Writer: bank accounts",
        description: "The bank accounts cheques are drawn on, with their printer setup — and every cheque written on them.",
        master: true,
        quick_select: false,
        roots: &["cheque_accounts"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[],
    },
    Category {
        key: "profit_entries",
        module: "purchasing",
        label: "Expenses & other income",
        description: "Recorded expenses, recurring expense templates and other earned income.",
        master: false,
        quick_select: true,
        roots: &["expenses", "other_incomes"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[Filter {
            key: "branch",
            label: "Branch",
            kind: FilterKind::Branch,
            columns: Columns::Same("branch_id"),
        }],
    },
    Category {
        key: "profit_categories",
        module: "purchasing",
        label: "Expense & other income categories",
        description: "Categories used to classify recorded expenses and other income.",
        master: true,
        quick_select: false,
        roots: &["expense_categories", "other_income_categories"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[],
    },
    Category {
        key: "sales_invoices",
        module: "sales",
        label: "Invoices & POS sales",
        description: "Invoices with their lines, the payments taken for them, voucher redemptions, the loyalty points they earned and the gift vouchers they sold. Stock already sold is not put back.",
        master: false,
        quick_select: true,
        roots: &["invoices"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Invoice date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
            Filter {
                key: "payment_status",
                label: "Payment status",
                kind: FilterKind::Status(Status::CTX_INVOICE_PAYMENT),
                columns: Columns::Same("payment_status_id"),
            },
        ],
    },
    Category {
        key: "sales_payments",
        module: "sales",
        label: "Customer payments & receipts",
        description: "Payments received (cash, card, cheque, bank) with the claims that settle invoices. Invoices that are kept lose those claims; their paid amount is not recalculated.",
        master: false,
        quick_select: true,
        roots: &["transactions"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Received date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
            Filter {
                key: "status",
                label: "Status",
                kind: FilterKind::Status(Status::CTX_TRANSACTION),
                columns: Columns::Same("status_id"),
            },
        ],
    },
    Category {
        key: "sales_pending",
        module: "sales",
        label: "Held sales & sale sync queue",
        description: "Carts parked on the POS, and till sales waiting in Sale Sync Issues that were never turned into invoices.",
        master: false,
        quick_select: true,
        roots: &["held_sales", "queued_sales"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Date",
                kind: FilterKind::Date,
                columns: Columns::PerTable(&[("held_sales", &["held_at"]), ("queued_sales", &["sold_at"])]),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
        ],
    },
    Category {
        key: "discount_codes",
        module: "sales",
        label: "Discount authorization codes",
        description: "Generated discount codes with the record of where each was used. The sales they were used on are kept.",
        master: false,
        quick_select: true,
        roots: &["discount_authorizations"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Issued date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
        ],
    },
    Category {
        key: "sales_orders",
        module: "sales",
        label: "Sales orders",
        description: "Sales orders with their lines and advances. An invoice an order was converted into is kept.",
        master: false,
        quick_select: true,
        roots: &["sales_orders"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Order date",
                kind: FilterKind::Date,
                columns: Columns::Same("order_date"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
            Filter {
                key: "status",
                label: "Status",
                kind: FilterKind::Status(Status::CTX_SALES_ORDER),
                columns: Columns::Same("status_id"),
            },
        ],
    },
    Category {
        key: "quotations",
        module: "sales",
        label: "Quotations",
        description: "Quotations and their product lines. Any converted invoice is kept.",
        master: false,
        quick_select: true,
        roots: &["quotations"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Created date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
        ],
    },
    Category {
        key: "sales_returns",
        module: "sales",
        label: "Returns & credit notes",
        description: "Customer returns with their lines, and credit notes (including those raised from the returns).",
        master: false,
        quick_select: true,
        roots: &["returns", "credit_notes"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::PerTable(&[("returns", &["branch_id"]), ("credit_notes", &[])]),
            },
        ],
    },
    Category {
        key: "sales_repairs",
        module: "sales",
        label: "Repair notes",
        description: "Customer repair notes, their invoice and product snapshots, and completion status.",
        master: false,
        quick_select: true,
        roots: &["repairs"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Received date",
                kind: FilterKind::Date,
                columns: Columns::Same("received_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
            Filter {
                key: "status",
                label: "Status",
                kind: FilterKind::Status(Status::CTX_REPAIR),
                columns: Columns::Same("status_id"),
            },
        ],
    },
    Category {
        key: "till_sessions",
        module: "till",
        label: "Till shifts & cash movements",
        description: "POS shifts with every cash in/out. The tills themselves are kept. Refused while a shift in scope is still open.",
        master: false,
        quick_select: true,
        roots: &["pos_sessions"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Opened date",
                kind: FilterKind::Date,
                columns: Columns::Same("opened_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
        ],
    },
    Category {
        key: "card_machine_ledger",
        module: "till",
        label: "Card machine ledgers & settlements",
        description: "Every card sale, refund, adjustment and settlement recorded against the card machines. The machines themselves are kept; their expected balance restarts from what is left.",
        master: false,
        quick_select: true,
        roots: &["card_machine_movements", "card_machine_settlements"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Date",
                kind: FilterKind::Date,
                columns: Columns::PerTable(&[
                    ("card_machine_movements", &["created_at"]),
                    ("card_machine_settlements", &["settled_at"]),
                ]),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::PerTable(&[
                    ("card_machine_movements", &[]),
                    ("card_machine_settlements", &["branch_id"]),
                ]),
            },
        ],
    },
    Category {
        key: "stock_history",
        module: "inventory",
        label: "Stock movements, adjustments, withdrawals & transfers",
        description: "The Bin Card movement log and the adjustments and transfers behind it. On-hand quantities are not changed.",
        master: false,
        quick_select: true,
        roots: &[
            "stock_movements",
            "stock_adjustments",
            "stock_withdrawals",
            "stock_transfers",
        ],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::PerTable(&[
                    ("stock_movements", &["branch_id"]),
                    ("stock_adjustments", &["branch_id"]),
                    ("stock_withdrawals", &["branch_id"]),
                    ("stock_transfers", &["from_branch_id", "to_branch_id"]),
                ]),
            },
        ],
    },
    Category {
        key: "stock_damages",
        module: "inventory",
        label: "Damage records",
        description: "Recorded damages and write-offs. On-hand quantities are not changed.",
        master: false,
        quick_select: true,
        roots: &["damages"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
        ],
    },
    Category {
        key: "stock_zero",
        module: "inventory",
        label: "Zero on-hand stock (keep lots & prices)",
        description: "Sets every lot's available, reserved and damaged quantity and every branch stock figure to zero. Lots, costs and selling prices are kept — the way to reset counts without losing a non-batch-tracked product's price.",
        master: false,
        quick_select: false,
        roots: &[],
        keeps_system_categories: false,
        zeroes_stock: true,
        filters: &[Filter {
            key: "branch",
            label: "Branch",
            kind: FilterKind::Branch,
            columns: Columns::Same("branch_id"),
        }],
    },
    Category {
        key: "stock_lots",
        module: "inventory",
        label: "Stock lots & serial numbers",
        description: "Deletes stock lots, serial numbers and branch stock figures outright, with the labels printed for them. A product that is not batch-tracked loses its selling price until its next goods receipt.",
        master: false,
        quick_select: false,
        roots: &["stock_batches", "product_serials", "branch_stock"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[Filter {
            key: "branch",
            label: "Branch",
            kind: FilterKind::Branch,
            columns: Columns::Same("branch_id"),
        }],
    },
    Category {
        key: "purchasing_documents",
        module: "purchasing",
        label: "Goods received, purchase orders & supplier returns",
        description: "GRNs with their lines, purchase orders, return-to-supplier notes and uploaded supplier documents. Stock already received is kept; supplier balances are not recalculated.",
        master: false,
        quick_select: true,
        roots: &["grns", "purchase_orders", "return_grns", "supplier_documents"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::PerTable(&[
                    ("grns", &["branch_id"]),
                    ("purchase_orders", &["branch_id"]),
                    ("return_grns", &["branch_id"]),
                    ("supplier_documents", &[]),
                ]),
            },
        ],
    },
    Category {
        key: "suppliers",
        module: "purchasing",
        label: "Suppliers",
        description: "Supplier records with contacts, addresses, bank accounts and ledger, and the supplier prices of their products. Their purchase orders are deleted too; products, GRNs and supplier returns are kept, unlinked.",
        master: true,
        quick_select: false,
        roots: &["suppliers"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[],
    },
    Category {
        key: "customers",
        module: "customers",
        label: "Customers",
        description: "Customer records with contacts, delivery addresses, credit balance and ledger, and loyalty balances and history. Their invoices, orders and returns are kept as walk-in sales.",
        master: false,
        quick_select: true,
        roots: &["customers"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[Filter {
            key: "date",
            label: "Created date",
            kind: FilterKind::Date,
            columns: Columns::Same("created_at"),
        }],
    },
    Category {
        key: "vouchers",
        module: "customers",
        label: "Vouchers",
        description: "Issued vouchers with their redemption and cash-out history. Redemptions are removed from invoices that are kept; the cash paid out for a voucher stays in its till's cash movements.",
        master: false,
        quick_select: true,
        roots: &["vouchers"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[
            Filter {
                key: "date",
                label: "Created date",
                kind: FilterKind::Date,
                columns: Columns::Same("created_at"),
            },
            Filter {
                key: "branch",
                label: "Branch",
                kind: FilterKind::Branch,
                columns: Columns::Same("branch_id"),
            },
            Filter {
                key: "status",
                label: "Status",
                kind: FilterKind::Status(Status::CTX_VOUCHER),
                columns: Columns::Same("status_id"),
            },
        ],
    },
    Category {
        key: "catalog_products",
        module: "catalog",
        label: "Products, categories & bundles",
        description: "The product catalogue with units, barcodes, attributes, labels, stock lots, serials and Bin Card, and the unlisted item codes. Purchase orders containing a deleted product are deleted whole; invoice, GRN and return lines keep their printed name. The system \"Packaging & Add-ons\" category and its products are kept.",
        master: true,
        quick_select: false,
        roots: &[
            "products",
            "main_categories",
            "sub_categories",
            "product_bundles",
            "unlisted_item_codes",
        ],
        keeps_system_categories: true,
        zeroes_stock: false,
        filters: &[],
    },
    Category {
        key: "catalog_promotions",
        module: "catalog",
        label: "Deals & cart discounts",
        description: "Product deals with their product lists, and cart-wide discounts. Invoice lines sold under a deal keep their price.",
        master: true,
        quick_select: false,
        roots: &["deals", "cart_discounts"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[],
    },
    Category {
        key: "catalog_loyalty",
        module: "catalog",
        label: "Loyalty programs",
        description: "Programs with their tiers and earn rules — and every customer's points balance and points history under them.",
        master: true,
        quick_select: false,
        roots: &["loyalty_programs"],
        keeps_system_categories: false,
        zeroes_stock: false,
        filters: &[],
    },
];

/// Categories that no operator is offered: a data task selects them itself.
const INTERNAL: &[Category] = &[Category {
    key: "visvams_refresh_products",
    module: "catalog",
    label: "Products (VISVAM catalogue refresh)",
    description: "Every product except the system Packaging & Add-ons ones. Categories and unlisted item codes are kept.",
    master: true,
    quick_select: false,
    roots: &["products"],
    keeps_system_categories: true,
    zeroes_stock: false,
    filters: &[],
}];

/// `config("tenancy-purge.categories.{$key}")`, the internal ones included.
pub fn category(key: &str) -> Option<&'static Category> {
    CATEGORIES.iter().chain(INTERNAL).find(|category| category.key == key)
}

/// One that an operator may pick.
pub fn offered(key: &str) -> Option<&'static Category> {
    CATEGORIES.iter().find(|category| category.key == key)
}
