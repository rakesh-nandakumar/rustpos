//! The platform's menu and permission vocabulary: `Database\Seeders\Menu\MenuDefinition`.
//!
//! It is ordered by operational importance: the surfaces people touch every day (POS, sales) come
//! first, reference data ("Master Data") sits mid-list, and low-frequency or campaign-oriented
//! features (promotions, loyalty) sink to the bottom.
//!
//! The order of the sections drives both the permission matrix of
//! [`permission_catalog`](crate::services::permission_catalog) and the order of the groups in the
//! sidebar. Keep the two in lockstep.

/// A group of the menu, or a link in it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct MenuNode {
    pub name: &'static str,
    pub icon: Option<&'static str>,
    pub route_name: Option<&'static str>,
    /// The first part of its permission names. A group has none.
    pub module_key: Option<&'static str>,
    pub actions: &'static [&'static str],
    pub children: &'static [MenuNode],
}

const NODE: MenuNode = MenuNode {
    name: "",
    icon: None,
    route_name: None,
    module_key: None,
    actions: &[],
    children: &[],
};

/// A section of the permission matrix, with every menu that the sidebar shows in it.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct PermissionSection {
    pub name: &'static str,
    pub icon: Option<&'static str>,
    pub children: Vec<PermissionNode>,
}

/// A menu of the sidebar. Menus that share a permission module share its actions.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct PermissionNode {
    pub name: &'static str,
    pub icon: Option<&'static str>,
    pub module_key: Option<&'static str>,
    pub actions: &'static [&'static str],
    /// The other menus of the module.
    pub shared_with: Vec<&'static str>,
}

/// A screen that shows a permission module: the group and the label that its Filament class gives
/// it in the sidebar.
type Surface = (&'static str, &'static str);

/// The modules whose screens differ from the menu's links.
const SURFACES: &[(&str, &[Surface])] = &[
    ("pos", &[("Point of Sale", "POS Terminal"), ("Point of Sale", "Tills")]),
    (
        "pos_cash_movements",
        &[("Reports", "Cash Movements Report"), ("Point of Sale", "Till History")],
    ),
    (
        "reports_vouchers",
        &[
            ("Reports", "Voucher Sales Report"),
            ("Reports", "Voucher Cash-out Report"),
        ],
    ),
    ("pos_stock_withdrawals", &[("Point of Sale", "Stock Withdrawals")]),
    (
        "isms_products",
        &[("Master Data", "Products"), ("Master Data", "Packaging & Add-ons")],
    ),
    (
        "isms_loyalty",
        &[
            ("Promotions & Loyalty", "Loyalty Programs"),
            ("Promotions & Loyalty", "Loyalty Balances"),
            ("Promotions & Loyalty", "Points History"),
        ],
    ),
    ("reports_profit_loss", &[("Administration", "Other Income")]),
    ("reports_expenses", &[("Administration", "Expenses")]),
    (
        "cheque_writer",
        &[("Cheque Writer", "Write Cheque"), ("Cheque Writer", "Cheque Details")],
    ),
    ("cheque_accounts", &[("Cheque Writer", "Bank Accounts")]),
];

/// The menu as it ships.
pub fn tree() -> &'static [MenuNode] {
    TREE
}

/// Permission rows follow the actual sidebar, including menus that share a permission module.
/// They keep their existing keys, so saved grants still apply. The stored menu can have multiple
/// links per module; additional surfaces are display aliases, not independent grants.
pub fn permission_tree() -> Vec<PermissionSection> {
    let mut sections: Vec<PermissionSection> = TREE
        .iter()
        .map(|section| PermissionSection {
            name: section.name,
            icon: section.icon,
            children: Vec::new(),
        })
        .collect();

    for section in TREE {
        let nodes = if section.children.is_empty() {
            std::slice::from_ref(section)
        } else {
            section.children
        };
        for node in nodes {
            let row = |name, shared_with| PermissionNode {
                name,
                icon: node.icon,
                module_key: node.module_key,
                actions: node.actions,
                shared_with,
            };
            let surfaces = SURFACES
                .iter()
                .find(|(module, _)| node.module_key == Some(*module))
                .map(|(_, surfaces)| *surfaces)
                .unwrap_or_default();

            if surfaces.is_empty() {
                add(&mut sections, section.name, row(node.name, Vec::new()));
            }
            for (group, label) in surfaces {
                let others = surfaces.iter().map(|(_, other)| *other).filter(|other| other != label);
                add(&mut sections, group, row(label, others.collect()));
            }
        }
    }

    sections
}

fn add(sections: &mut [PermissionSection], name: &str, node: PermissionNode) {
    let section = sections.iter_mut().find(|section| section.name == name);

    section
        .expect("a surface's group is a section of the menu")
        .children
        .push(node);
}

const TREE: &[MenuNode] = &[
    MenuNode {
        name: "Dashboard",
        icon: Some("home"),
        route_name: Some("dashboard"),
        module_key: Some("dashboard"),
        actions: &["access"],
        ..NODE
    },
    MenuNode {
        name: "Point of Sale",
        icon: Some("shopping-cart"),
        children: &[
            MenuNode {
                name: "POS Terminal",
                route_name: Some("pos"),
                module_key: Some("pos"),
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
                actions: &[
                    "access",
                    "checkout",
                    "stock_withdrawal",
                    "edit_price",
                    "cart_discount",
                    "line_discount",
                    "voucher",
                    "loyalty_redeem",
                    "view_till_cash",
                    "voucher_encash",
                ],
                ..NODE
            },
            MenuNode {
                name: "Card Machines",
                icon: Some("credit-card"),
                route_name: Some("filament.app.resources.card-machines.index"),
                module_key: Some("pos_card_machines"),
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
                actions: &[
                    "access", "view", "create", "edit", "delete", "settle", "adjust", "export",
                ],
                ..NODE
            },
            MenuNode {
                name: "Sale Sync Issues",
                route_name: Some("pos.sync-issues.index"),
                module_key: Some("pos_sync_issues"),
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
                actions: &["access", "resolve", "void"],
                ..NODE
            },
            MenuNode {
                name: "Day Book",
                icon: Some("chart-bar"),
                route_name: Some("filament.app.pages.reports.sales-accumulation"),
                module_key: Some("reports_sales_accumulation"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Discount Authorization Codes",
                route_name: Some("filament.app.resources.discount-authorizations.index"),
                module_key: Some("pos_discount_codes"),
                // The generated passwords that let a till sell below
                // the Cashier Discount Limit (never below the Minimum
                // Selling Price).
                //   access = see the codes issued and where each was
                //            used. The code itself stays hidden.
                //   create = generate codes - that is, approve going
                //            below the limit.
                //   reveal = show a code again after it was generated.
                //   revoke = cancel one before it is used.
                actions: &["access", "create", "reveal", "revoke"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "Sales",
        icon: Some("clipboard-document-list"),
        children: &[
            MenuNode {
                name: "Sales Orders",
                route_name: Some("isms.sales-orders.index"),
                module_key: Some("isms_sales_orders"),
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
                actions: &[
                    "access",
                    "view",
                    "view_all",
                    "create",
                    "edit",
                    "update_status",
                    "invoice",
                    "cancel",
                    "delete",
                    "export",
                    "discount",
                ],
                ..NODE
            },
            MenuNode {
                name: "Invoices",
                route_name: Some("isms.invoices.index"),
                module_key: Some("isms_invoices"),
                // view_all = see every rep's invoices. Without it a user only sees
                // invoices for orders they created themselves (matches Sales Orders).
                // discount = set the order-discount amount on checkout, the "Add
                //            legacy invoice" form, or the edit form. Without it the
                //            field is hidden and any submitted value is rejected
                //            (create) or silently ignored in favour of the record's
                //            own (edit) — enforced both in the form and server-side.
                actions: &[
                    "access",
                    "view",
                    "view_all",
                    "create",
                    "edit",
                    "print",
                    "add_payment",
                    "delete",
                    "update_order_status",
                    "export",
                    "discount",
                ],
                ..NODE
            },
            MenuNode {
                name: "Archived Invoices",
                route_name: Some("filament.app.resources.t-a-invoices.hidden"),
                module_key: Some("isms_ta_invoices"),
                actions: &[
                    "access",
                    "view",
                    "view_all",
                    "create",
                    "edit",
                    "print",
                    "add_payment",
                    "delete",
                    "update_order_status",
                    "export",
                    "discount",
                ],
                ..NODE
            },
            MenuNode {
                name: "Open View",
                icon: Some("calculator"),
                module_key: Some("pos_till_details"),
                actions: &["access", "close"],
                ..NODE
            },
            MenuNode {
                name: "Quotations",
                route_name: Some("isms.quotations.index"),
                module_key: Some("isms_quotations"),
                actions: &["access", "view", "create", "edit", "confirm", "invoice", "print"],
                ..NODE
            },
            MenuNode {
                name: "Custom Orders",
                route_name: Some("isms.custom-orders.index"),
                module_key: Some("isms_custom_orders"),
                // The made-to-order work queue: every custom line across every
                // sales order, flattened. Read-only — custom items are created
                // and edited on the order they belong to, so there is no
                // create/edit/delete here. view_all mirrors the sales-order gate.
                actions: &["access", "view_all", "export"],
                ..NODE
            },
            MenuNode {
                name: "Transactions",
                route_name: Some("isms.transactions.index"),
                module_key: Some("isms_transactions"),
                // view_all = see every user's transactions (+ filter). Without it a
                // user only sees the transactions they personally recorded.
                actions: &[
                    "access", "view", "view_all", "create", "approve", "reject", "delete", "export",
                ],
                ..NODE
            },
            MenuNode {
                name: "Returns",
                route_name: Some("isms.returns.index"),
                module_key: Some("isms_returns"),
                // view_all = see every user's returns (+ filter). Without it a user
                // only sees the returns they personally processed. Returns are
                // auto-credited on creation (no pending→approve/cancel workflow is
                // ever surfaced to users), so there is no `approve`/`cancel` action.
                // No `print`: returns have no printable document — the old
                // `isms_returns.print` was grantable but wired to nothing.
                // discount = apply a line-level discount when processing a return.
                //            Without it the discount fields are hidden and a
                //            discounted line is rejected server-side too.
                actions: &["access", "view", "view_all", "create", "delete", "discount"],
                ..NODE
            },
            MenuNode {
                name: "Repairs",
                route_name: Some("isms.repairs.index"),
                module_key: Some("isms_repairs"),
                actions: &["access", "view", "view_all", "create", "complete", "print"],
                ..NODE
            },
            MenuNode {
                name: "Return Box",
                route_name: Some("filament.app.pages.return-box"),
                module_key: Some("isms_return_box"),
                actions: &["access"],
                ..NODE
            },
            MenuNode {
                name: "Credit Notes",
                route_name: Some("isms.credit-notes.index"),
                module_key: Some("isms_credit_notes"),
                // view_all = see every user's credit notes (+ filter). Without it a
                // user only sees the credit notes issued from their own returns/refunds.
                // No `print`: credit notes have no printable document either — the
                // table export (`export`) is the only way data leaves this module.
                actions: &[
                    "access", "view", "view_all", "create", "issue", "claim", "void", "export",
                ],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "Archived",
        icon: Some("tag"),
        children: &[MenuNode {
            name: "Mark as Arc",
            module_key: Some("isms_ta"),
            actions: &["mark_as_ta", "mark_random_as_ta"],
            ..NODE
        }],
        ..NODE
    },
    MenuNode {
        name: "Master Data",
        icon: Some("cube"),
        children: &[
            MenuNode {
                name: "Expense Categories",
                route_name: Some("filament.app.resources.expense-categories.index"),
                module_key: Some("isms_expense_categories"),
                actions: &["access", "view", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Other Income Categories",
                route_name: Some("filament.app.resources.other-income-categories.index"),
                module_key: Some("isms_other_income_categories"),
                actions: &["access", "view", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Products",
                route_name: Some("isms.products.index"),
                module_key: Some("isms_products"),
                // No standalone product detail page exists — `access` already gates
                // the list (with inline edit), so there is no separate `view`. Bulk
                // import is not an implemented feature (would need a new Excel-import
                // pipeline), so no `bulk_import` placeholder permission either.
                actions: &["access", "create", "edit", "delete", "export"],
                ..NODE
            },
            MenuNode {
                name: "Departments",
                route_name: Some("isms.departments.index"),
                module_key: Some("isms_departments"),
                // List-only module with inline edit — `access` already gates
                // the list, so no separate `view`.
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Main Categories",
                route_name: Some("isms.main-categories.index"),
                module_key: Some("isms_main_categories"),
                // List-only module with inline edit — `access` already gates
                // the list, so no separate `view`.
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Sub Categories",
                route_name: Some("isms.sub-categories.index"),
                module_key: Some("isms_sub_categories"),
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Units of Measure",
                route_name: Some("isms.units.index"),
                module_key: Some("isms_units"),
                // List-only module with inline edit, like the category
                // modules above — `access` gates the list, so there is
                // no separate `view`.
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Unlisted Item Codes",
                route_name: Some("filament.app.resources.unlisted-item-codes.index"),
                module_key: Some("isms_unlisted_codes"),
                // Shortcut codes for unlisted items at the till ("*1",
                // "*2"): each fills the unlisted item in with its name,
                // unit, categories and price. List + edit, like the
                // category modules — no separate `view`. `delete` only
                // reaches codes that were never sold.
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Customers",
                icon: Some("users"),
                route_name: Some("isms.customers.index"),
                module_key: Some("isms_customers"),
                actions: &["access", "view", "create", "edit", "delete", "export"],
                ..NODE
            },
            MenuNode {
                name: "Suppliers",
                route_name: Some("isms.suppliers.index"),
                module_key: Some("isms_suppliers"),
                actions: &["access", "view", "create", "edit", "delete", "blacklist"],
                ..NODE
            },
            MenuNode {
                name: "Branches",
                icon: Some("building-office-2"),
                route_name: Some("isms.branches.index"),
                module_key: Some("isms_branches"),
                // List-only module with edit/delete row actions — no standalone
                // detail page exists, so no separate `view`.
                actions: &["access", "create", "edit", "delete", "export"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "HRIS",
        icon: Some("users"),
        children: &[
            MenuNode {
                name: "Employee Master",
                route_name: Some("hris.employees.index"),
                module_key: Some("hris_employees"),
                actions: &["access", "view", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                // Every sale each employee was on, and the commission
                // it earned them (Master Control → POS sets the rate).
                name: "Employee Invoices",
                route_name: Some("hris.employee-invoices.index"),
                module_key: Some("hris_employee_invoices"),
                actions: &["access", "export"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "Inventory",
        icon: Some("archive-box"),
        children: &[
            MenuNode {
                name: "GRN",
                route_name: Some("isms.stock.grn.index"),
                module_key: Some("isms_grn"),
                actions: &["access", "view", "create", "confirm", "delete", "export"],
                ..NODE
            },
            MenuNode {
                name: "PRN",
                route_name: Some("isms.stock.return-grn.index"),
                module_key: Some("isms_return_grn"),
                // Goods going back to a supplier — mirror of the GRN
                // lifecycle (new feature; the source app had no
                // supplier-return document). Same draft→confirm→delete
                // flow as GRN itself, posting `return_out` movements on
                // confirm and reversing them on delete.
                actions: &["access", "view", "create", "confirm", "delete", "export"],
                ..NODE
            },
            MenuNode {
                name: "Stock Withdrawals",
                route_name: Some("filament.app.resources.stock-withdrawals.index"),
                module_key: Some("pos_stock_withdrawals"),
                // The history table is separate from the permission to
                // confirm a withdrawal (pos.stock_withdrawal).
                actions: &["access"],
                ..NODE
            },
            MenuNode {
                name: "Stock Adjustments",
                route_name: Some("isms.stock.adjustment.index"),
                module_key: Some("isms_stock_adjustment"),
                // List-only module — `access` already gates it, no separate `view`.
                actions: &["access", "create", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Stock Transfers",
                route_name: Some("isms.stock.transfer.index"),
                module_key: Some("isms_stock_transfer"),
                actions: &[
                    "access",
                    "create",
                    "delete",
                    "outward_internal",
                    "outward_external",
                    "inward_internal",
                    "inward_external",
                ],
                ..NODE
            },
            MenuNode {
                name: "Damages",
                route_name: Some("isms.stock.damages.index"),
                module_key: Some("isms_stock_damages"),
                actions: &["access", "create", "delete", "export"],
                ..NODE
            },
            MenuNode {
                name: "Stock Batches",
                route_name: Some("isms.stock.batches.index"),
                module_key: Some("inventory_batches"),
                actions: &["access", "view", "edit", "recall", "deactivate", "override"],
                ..NODE
            },
            MenuNode {
                name: "Serial Numbers",
                route_name: Some("isms.stock.serials.index"),
                module_key: Some("inventory_serials"),
                actions: &["access", "view", "manage", "repair"],
                ..NODE
            },
            MenuNode {
                name: "Barcode Labels",
                route_name: Some("isms.stock.barcode-labels.index"),
                module_key: Some("inventory_barcode_labels"),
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
                actions: &["access", "view", "create", "print", "delete", "export"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "Purchasing",
        icon: Some("truck"),
        children: &[
            MenuNode {
                name: "Supply Payments",
                route_name: Some("filament.app.resources.supplier-payments.index"),
                module_key: Some("isms_supplier_payments"),
                actions: &["access", "view", "create", "edit", "delete", "export"],
                ..NODE
            },
            MenuNode {
                name: "AI Recommendations",
                route_name: Some("isms.ai-recommendations.index"),
                module_key: Some("isms_ai_recommendations"),
                // Vellix AI's standalone reorder hub — read-only
                // analysis plus a "Create purchase order" handoff, so
                // just `access` (no view/create/edit — it owns no
                // records of its own; PO creation itself is still
                // gated by isms_purchase_orders.create).
                actions: &["access"],
                ..NODE
            },
            MenuNode {
                name: "Purchase Orders",
                route_name: Some("isms.purchase-orders.index"),
                module_key: Some("isms_purchase_orders"),
                // `confirm` — the new draft→confirmed review step
                // (PurchaseOrderService::confirm()) — and
                // `ai_recommend` — permission to use the "AI
                // Recommendations" button on the create form — are
                // both new alongside the existing verbs.
                actions: &["access", "view", "create", "confirm", "send", "cancel", "ai_recommend"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        // Printing onto the bank's own cheque leaves, and the register
        // of what was printed (docs/cheque-writer.md). It moves no
        // money: supplier payments are recorded in Purchasing.
        name: "Cheque Writer",
        icon: Some("pencil-square"),
        children: &[
            MenuNode {
                // Write Cheque and Cheque Details share it.
                //   access  = see the cheques written.
                //   create  = write a cheque and print it once.
                //   reprint = print one again, whoever wrote it.
                //   cancel  = cancel one, which frees its number.
                name: "Cheques",
                route_name: Some("filament.app.resources.cheques.index"),
                module_key: Some("cheque_writer"),
                actions: &["access", "create", "reprint", "cancel", "export"],
                ..NODE
            },
            MenuNode {
                // The accounts cheques are drawn on. `edit` includes
                // lining the printer up (Printer setup).
                name: "Bank Accounts",
                route_name: Some("filament.app.resources.cheque-accounts.index"),
                module_key: Some("cheque_accounts"),
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "Reports",
        icon: Some("chart-bar"),
        children: &[
            MenuNode {
                name: "Invoice Report",
                icon: Some("document-text"),
                route_name: Some("reports.invoices"),
                module_key: Some("reports_invoices"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Inventory Report",
                icon: Some("archive-box"),
                route_name: Some("reports.inventory"),
                module_key: Some("reports_inventory"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Payment Collections",
                icon: Some("collection"),
                route_name: Some("reports.payments"),
                module_key: Some("reports_payments"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Sales Analytics",
                icon: Some("chart-line"),
                route_name: Some("reports.sales-analytics"),
                module_key: Some("reports_sales_analytics"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Stock & Reorder",
                icon: Some("arrow-path"),
                route_name: Some("reports.stock-reorder"),
                module_key: Some("reports_stock_reorder"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Stock Movements Report",
                icon: Some("arrows-left-right"),
                route_name: Some("isms.stock.bin-card"),
                module_key: Some("isms_bin_card"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Cash Movements",
                icon: Some("banknotes"),
                route_name: Some("isms.cash-movements.index"),
                module_key: Some("pos_cash_movements"),
                actions: &["access", "create", "export"],
                ..NODE
            },
            MenuNode {
                name: "Customer Report",
                icon: Some("users"),
                route_name: Some("reports.customers"),
                module_key: Some("reports_customers"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Employee Sales Report",
                icon: Some("user-group"),
                route_name: Some("reports.cashier-wise-sales"),
                module_key: Some("reports_cashier_wise_sales"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Payment Method Report",
                icon: Some("credit-card"),
                route_name: Some("reports.payment-method-report"),
                module_key: Some("reports_payment_method"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Discount Report",
                icon: Some("tag"),
                route_name: Some("reports.discount-report"),
                module_key: Some("reports_item_discount_wise_sales"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Unlisted Item Sales",
                icon: Some("hashtag"),
                route_name: Some("filament.app.pages.reports.unlisted-item-sales"),
                module_key: Some("reports_unlisted_sales"),
                // What was sold as unlisted items (no stock moved), by
                // unlisted item code, by day or line by line.
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Returns Report",
                icon: Some("arrow-uturn-left"),
                route_name: Some("reports.purchases"),
                module_key: Some("reports_purchases"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Employee KPI Report",
                icon: Some("clipboard-document-check"),
                route_name: Some("reports.employee-kpi"),
                module_key: Some("reports_employee_kpi"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Gross Profit",
                icon: Some("currency-dollar"),
                route_name: Some("filament.app.pages.reports.gross-profit"),
                module_key: Some("reports_gross_profit"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Net Profit",
                icon: Some("banknotes"),
                route_name: Some("filament.app.pages.reports.net-profit"),
                module_key: Some("reports_net_profit"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Supplier Report",
                icon: Some("truck"),
                route_name: Some("reports.suppliers"),
                module_key: Some("reports_suppliers"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Expiry Report",
                icon: Some("clock"),
                route_name: Some("reports.expiry"),
                module_key: Some("reports_expiry"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Missing Cost Report",
                icon: Some("exclamation-triangle"),
                route_name: Some("filament.app.pages.reports.missing-cost"),
                module_key: Some("reports_missing_cost"),
                actions: &["access", "edit", "export"],
                ..NODE
            },
            MenuNode {
                name: "Invoice Operations & Audit",
                icon: Some("shield-check"),
                route_name: Some("reports.invoice-operations-audit"),
                module_key: Some("reports_invoice_operations_audit"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                // Two screens share it: Voucher Sales (every voucher
                // applied to a sale) and Voucher Cash-outs (vouchers
                // bought back for cash, with the commission kept).
                name: "Voucher Reports",
                icon: Some("ticket"),
                route_name: Some("filament.app.pages.reports.vouchers"),
                module_key: Some("reports_vouchers"),
                actions: &["access", "export"],
                ..NODE
            },
            MenuNode {
                name: "Other Income",
                icon: Some("plus-circle"),
                route_name: Some("filament.app.resources.other-incomes.index"),
                module_key: Some("reports_profit_loss"),
                actions: &["access", "view", "create", "edit", "delete", "export"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "Analysis",
        icon: Some("chart-pie"),
        children: &[
            MenuNode {
                name: "Sales Analysis",
                route_name: Some("analysis.sales"),
                module_key: Some("analysis_sales"),
                actions: &["access"],
                ..NODE
            },
            MenuNode {
                name: "Product Movement Analysis",
                route_name: Some("analysis.product-movement"),
                module_key: Some("analysis_product_movement"),
                actions: &["access"],
                ..NODE
            },
            MenuNode {
                name: "Outstanding Analysis",
                route_name: Some("analysis.outstanding"),
                module_key: Some("analysis_outstanding"),
                actions: &["access"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "Promotions & Loyalty",
        icon: Some("gift"),
        children: &[
            MenuNode {
                name: "Vouchers",
                route_name: Some("isms.vouchers.index"),
                module_key: Some("isms_vouchers"),
                // `toggle_active` is the manual kill-switch action behind
                // the voucher's Activate/Deactivate row actions.
                actions: &["access", "create", "edit", "void", "export", "toggle_active"],
                ..NODE
            },
            MenuNode {
                name: "Voucher Types",
                route_name: Some("filament.app.resources.voucher-types.index"),
                module_key: Some("isms_voucher_types"),
                // The master of voucher kinds the business issues, each
                // with the defaults a new voucher of that type starts
                // from (back office and the till's "Issue voucher").
                // A type in use cannot be deleted, only deactivated.
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Loyalty Programs",
                route_name: Some("isms.loyalty.index"),
                module_key: Some("isms_loyalty"),
                // Covers three surfaces: the program tiers
                // (LoyaltyProgramResource, gated by `manage`), the
                // customer balance ledger (LoyaltyBalanceResource) and
                // the append-only points history
                // (LoyaltyTransactionResource). Both ledgers are
                // customer PII, so `export` — shared by the two balance
                // tables — is gated separately from `manage`.
                actions: &["access", "manage", "export"],
                ..NODE
            },
            MenuNode {
                name: "Cart Discounts",
                route_name: Some("isms.cart-discounts.index"),
                module_key: Some("isms_cart_discounts"),
                // Order-level promotional engine (new feature — the
                // source Inertia app has no cart-value rules, see
                // docs/migration-plan.md Decisions Log): while a rule
                // is live, any checkout whose cart meets the minimum
                // automatically gets the discount. access/create/edit/
                // delete mirror the Bundles/Deals catalog actions.
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Bundles",
                route_name: Some("isms.bundles.index"),
                module_key: Some("isms_bundles"),
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Deals",
                route_name: Some("deals.index"),
                module_key: Some("isms_deals"),
                // New item-level promotional engine (the source Inertia
                // app has no deals): access/create/edit/delete mirror the
                // Bundles module's own catalog actions.
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
        ],
        ..NODE
    },
    MenuNode {
        name: "Administration",
        icon: Some("shield-check"),
        children: &[
            MenuNode {
                name: "Expenses",
                route_name: Some("filament.app.resources.expenses.index"),
                module_key: Some("reports_expenses"),
                actions: &["access", "view", "create", "edit", "delete", "export"],
                ..NODE
            },
            MenuNode {
                name: "Users",
                route_name: Some("user-management.users.index"),
                module_key: Some("user_management_users"),
                actions: &[
                    "access",
                    "view",
                    "create",
                    "edit",
                    "delete",
                    "bulk_delete",
                    "unlock",
                    "reset_password",
                    "set_pin",
                    "view_sessions",
                    "view_all_sessions",
                ],
                ..NODE
            },
            MenuNode {
                name: "Roles",
                route_name: Some("user-management.roles.index"),
                module_key: Some("user_management_roles"),
                actions: &[
                    "access",
                    "view",
                    "create",
                    "edit",
                    "delete",
                    "duplicate",
                    "toggle_active",
                ],
                ..NODE
            },
            MenuNode {
                name: "Business Settings",
                icon: Some("cog-6-tooth"),
                route_name: Some("filament.app.pages.site-settings"),
                module_key: Some("site_settings"),
                // One edit_* per section of the page. Appearance, pos
                // (Till & checkout), sales_orders and purchasing moved
                // here from Master Control.
                actions: &[
                    "access",
                    "edit_branding",
                    "edit_business_details",
                    "edit_customer_display",
                    "edit_invoice_footer",
                    "edit_appearance",
                    "edit_pos",
                    "edit_sales_orders",
                    "edit_purchasing",
                ],
                ..NODE
            },
            MenuNode {
                name: "Approval Passwords",
                route_name: Some("administration.approval-passwords.index"),
                module_key: Some("approval_passwords"),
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
                actions: &["access", "create", "edit", "delete"],
                ..NODE
            },
            MenuNode {
                name: "Audit Logs",
                icon: Some("clock"),
                route_name: Some("audit-logs.index"),
                module_key: Some("audit_logs"),
                actions: &["access", "view", "export"],
                ..NODE
            },
            // "Settings" (the tenant's own sales order preferences) used
            // to sit here. The deadline window, auto-invoice switch and
            // the WhatsApp destination are landlord-controlled now —
            // Master Control → tenant → Sales Orders — so there is no
            // tenant-side page, and no `app_settings` module, left to
            // link to.
        ],
        ..NODE
    },
];
