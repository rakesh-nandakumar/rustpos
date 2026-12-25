//! `App\Filament\Exports`: what each list's exports hold.

use std::collections::BTreeMap;
use std::sync::Arc;

use admin::prelude::*;
use tokio::sync::OnceCell;

use crate::models::catalog::Product;
use crate::models::cheques::Cheque;
use crate::models::customers::Customer;
use crate::models::inventory::{BarcodeLabel, Damage, Grn, ReturnGrn};
use crate::models::loyalty::{CustomerLoyaltyBalance, LoyaltyPointTransaction};
use crate::models::purchasing::SupplierPayment;
use crate::models::returns::CreditNote;
use crate::models::sales::{CardMachine, Invoice, PosSession, SalesOrder, SalesOrderItem, Till};
use crate::models::vouchers::Voucher;
use crate::models::{AuditLog, Branch, StockMovement};
use crate::services::{batch_service, cash_movement_service, cost_tracking, till_cash};
use crate::support::php;
use crate::tenancy::context;

fn column(name: &'static str) -> ExportColumn {
    ExportColumn::make(name)
}

macro_rules! exporter {
    ($name:ident, $model:ident, $noun:literal, [$($column:expr),+ $(,)?]) => {
        pub struct $name;

        #[async_trait]
        impl Exporter for $name {
            fn class(&self) -> &'static str {
                concat!("App\\Filament\\Exports\\", stringify!($name))
            }

            fn model(&self) -> &'static str {
                $model::PHP_CLASS
            }

            fn noun(&self) -> &'static str {
                $noun
            }

            async fn columns(&self) -> laravel::Result<Vec<ExportColumn>> {
                Ok(vec![$($column),+])
            }
        }
    };
}

exporter!(
    AuditLogExporter,
    AuditLog,
    "audit log",
    [
        column("created_at").label("When"),
        column("actor.name").label("Actor"),
        column("actor.email").label("Email"),
        column("action"),
        column("description"),
        column("ip").label("IP"),
        column("subject_type").label("Subject"),
    ]
);

exporter!(
    BarcodeLabelExporter,
    BarcodeLabel,
    "barcode label",
    [
        column("code").label("Label code"),
        column("product.name").label("Product"),
        column("label_name").label("Printed name"),
        column("batch.internal_batch_number").label("Lot"),
        column("serial.serial_number").label("Serial"),
        column("quantity"),
        column("unit.code").label("Unit"),
        column("base_quantity").label("Base quantity"),
        column("branch.name").label("Branch"),
        column("printed_count"),
        column("last_printed_at"),
        column("created_at"),
    ]
);

exporter!(
    BranchExporter,
    Branch,
    "branch",
    [
        column("name"),
        column("phone"),
        column("email"),
        column("city"),
        column("is_active").label("Active"),
    ]
);

exporter!(
    CardMachineExporter,
    CardMachine,
    "card machine",
    [
        column("identifier"),
        column("name"),
        column("branch.name").label("Branch"),
        column("provider").label("Bank / provider"),
        column("terminal_id").label("Terminal ID"),
        column("merchant_id").label("Merchant ID"),
        column("expected_balance").label("Expected balance"),
        column("last_settled_at").label("Last settled"),
        column("is_active").label("Active"),
        column("is_ta_machine").label("TA machine"),
    ]
);

exporter!(
    ChequeExporter,
    Cheque,
    "cheque",
    [
        column("cheque_number").label("Cheque no."),
        column("cheque_date").label("Cheque date"),
        column("payee").label("Pay"),
        column("amount"),
        column("bank_name").label("Bank"),
        column("branch_name").label("Branch"),
        column("account_number").label("Account no."),
        column("details"),
        column("status").format_state_using(cheque_status),
        column("cancel_reason"),
        column("creator.name").label("Written by"),
        column("created_at").label("Written at"),
    ]
);

exporter!(
    CreditNoteExporter,
    CreditNote,
    "credit note",
    [
        column("cn_number").label("CN #"),
        column("customer.business_name").label("Customer"),
        column("status.name").label("Status"),
        column("amount"),
        column("applied_amount").label("Applied"),
        column("return.return_number").label("From return"),
        column("claimedInvoice.invoice_number").label("Claimed on"),
        column("creator.name").label("Issued by"),
        column("created_at"),
    ]
);

exporter!(
    CustomOrderExporter,
    SalesOrderItem,
    "custom order",
    [
        column("salesOrder.order_number").label("Order #"),
        column("product_name").label("Item"),
        column("custom_description").label("Description"),
        column("custom_specification").label("Exact details"),
        column("salesOrder.customer.business_name").label("Customer"),
        column("salesOrder.customer.phone").label("Phone"),
        column("salesOrder.branch.name").label("Branch"),
        column("quantity"),
        column("unit.code").label("Unit"),
        column("unit_price").label("Unit price"),
        column("line_total").label("Line total"),
        column("salesOrder.status.name").label("Order status"),
        column("salesOrder.order_date").label("Ordered"),
        column("salesOrder.deadline_date").label("Deadline"),
    ]
);

exporter!(
    CustomerExporter,
    Customer,
    "customer",
    [
        column("business_name").label("Customer"),
        column("phone"),
        column("nic").label("NIC"),
        column("email"),
        column("city.name").label("City"),
        column("contacts_count").label("Contacts"),
        column("total_invoiced").label("Total invoiced"),
        column("total_paid").label("Total paid"),
        column("creditBalance.balance").label("Credit"),
        column("is_active").label("Active"),
    ]
);

exporter!(
    CustomerLoyaltyBalanceExporter,
    CustomerLoyaltyBalance,
    "customer loyalty balance",
    [
        column("customer.business_name").label("Customer"),
        column("customer.phone").label("Phone"),
        column("points_balance").label("Points"),
        column("lifetime_points").label("Lifetime"),
        column("tier.name").label("Tier"),
    ]
);

exporter!(
    DamageExporter,
    Damage,
    "damage",
    [
        column("damage_number"),
        column("branch.name").label("Branch"),
        column("product.name").label("Product"),
        column("reason.name").label("Reason"),
        column("quantity_damaged"),
        column("unit.code").label("Unit"),
        column("total_damage_cost"),
        column("created_at"),
    ]
);

exporter!(
    InvoiceExporter,
    Invoice,
    "invoice",
    [
        column("invoice_number").label("Invoice #"),
        column("customer.business_name").label("Customer"),
        column("branch.name").label("Branch"),
        column("channel"),
        column("orderStatus.name").label("Order status"),
        column("paymentStatus.name").label("Payment status"),
        column("net_total").label("Net total"),
        column("paid_amount").label("Paid amount"),
        column("balance"),
        column("creator.name").label("Created by"),
        column("created_at").label("Created at"),
    ]
);

exporter!(
    LoyaltyPointTransactionExporter,
    LoyaltyPointTransaction,
    "loyalty points history",
    [
        column("created_at").label("Date"),
        column("customer.business_name").label("Customer"),
        column("type.name").label("Type"),
        column("points").label("Points"),
        column("balance_after").label("Balance after"),
        column("expires_at").label("Expires"),
        column("invoice.invoice_number").label("Invoice"),
        column("description").label("Description"),
        column("is_reversed").label("Reversed"),
    ]
);

exporter!(
    ReturnGrnExporter,
    ReturnGrn,
    "PRN",
    [
        column("return_grn_number").label("PRN #"),
        column("branch.name").label("Branch"),
        column("supplier.name").label("Supplier"),
        column("reference"),
        column("items_count").label("Items").counts("items"),
        column("total_cost").label("Total"),
        column("returnGrnStatus.name").label("Status"),
        column("created_at"),
    ]
);

exporter!(
    SalesOrderExporter,
    SalesOrder,
    "sales order",
    [
        column("order_number").label("Order #"),
        column("customer.business_name").label("Customer"),
        column("customer.phone").label("Phone"),
        column("branch.name").label("Branch"),
        column("order_date").label("Ordered"),
        column("deadline_date").label("Deadline"),
        column("status.name").label("Status"),
        column("paymentStatus.name").label("Payment status"),
        column("net_total").label("Order value"),
        column("advance_paid").label("Paid"),
        column("balance"),
        column("items_count").label("Lines").counts("items"),
        column("custom_items_count").label("Custom lines").counts("customItems"),
        column("invoice.invoice_number").label("Invoice"),
        column("creator.name").label("Rep"),
        column("created_at").label("Created at"),
    ]
);

exporter!(
    StockMovementExporter,
    StockMovement,
    "stock movement",
    [
        column("created_at").label("Date"),
        column("product.name").label("Product"),
        column("product.sku").label("SKU"),
        column("branch.name").label("Branch"),
        column("movementType.name").label("Type"),
        column("movementType.direction").label("Direction"),
        column("quantity_change").label("Qty change"),
        column("quantity_after").label("Qty after"),
        column("unit.code").label("Unit"),
        column("reference_number").label("Reference"),
        column("creator.name").label("Recorded by"),
    ]
);

exporter!(
    SupplierPaymentExporter,
    SupplierPayment,
    "supplier payment",
    [
        column("payment_number"),
        column("supplier.name"),
        column("branch.name"),
        column("payment_date"),
        column("amount"),
        column("paymentMethod.name"),
        column("status"),
        column("settled_date"),
        column("reference"),
        column("invoice_reference"),
        column("payee"),
        column("bank_name"),
        column("bank_account"),
        column("cheque_number"),
        column("cheque_bank"),
        column("cheque_branch"),
        column("cheque_date"),
        column("status_reason"),
        column("notes"),
        column("creator.name"),
        column("created_at"),
    ]
);

exporter!(
    TillExporter,
    Till,
    "till",
    [
        column("identifier"),
        column("name"),
        column("branch.name").label("Branch"),
        column("is_active").label("Active"),
    ]
);

exporter!(
    TillSessionExporter,
    PosSession,
    "till history",
    [
        column("id").label("Session #"),
        column("till.name").label("Till"),
        column("branch.name").label("Branch"),
        column("state")
            .label("Status")
            .state(|cx: Cx| match cx.record::<PosSession>().closed_at {
                None => "Open",
                Some(_) => "Closed",
            }),
        column("opened_at").label("Opened at"),
        column("openedBy.name").label("Opened by"),
        column("closed_at").label("Closed at"),
        column("closedBy.name").label("Closed by"),
        column("opening_balance").label("Opening float"),
        column("sales_cash_total").label("Cash sales"),
        column("refunds_total").label("Cash refunds"),
        column("cash_in_total").label("Manual cash in"),
        column("cash_out_total").label("Manual cash out"),
        column("voucher_payout_total").label("Voucher cash-outs"),
        column("expected")
            .label("Expected")
            .state(|cx: Cx| async move { expected_for(&cx.record::<PosSession>()).await }),
        column("closing_balance").label("Counted"),
        column("variance"),
        column("invoice_count").label("Invoices"),
        column("sales_total").label("Total sales"),
        column("opening_note").label("Opening note"),
        column("close_note").label("Close note"),
    ]
);

exporter!(
    VoucherExporter,
    Voucher,
    "voucher",
    [
        column("code"),
        column("name"),
        column("type.name").label("Type"),
        column("discountType.name").label("Discount"),
        column("discount_value"),
        column("remaining_balance"),
        column("used_count").label("Used"),
        column("usage_limit").label("Limit"),
        column("status.name").label("Status"),
        column("customer.business_name").label("Customer"),
        column("is_stackable"),
        column("valid_until"),
        column("created_at"),
    ]
);

pub struct GrnExporter;

#[async_trait]
impl Exporter for GrnExporter {
    fn class(&self) -> &'static str {
        "App\\Filament\\Exports\\GrnExporter"
    }

    fn model(&self) -> &'static str {
        Grn::PHP_CLASS
    }

    fn noun(&self) -> &'static str {
        "grn"
    }

    async fn columns(&self) -> laravel::Result<Vec<ExportColumn>> {
        let mut columns = vec![
            column("reference").label("GRN Number"),
            // Without the time that the other dates have.
            column("grn_date")
                .label("GRN Date")
                .format_state_using(|cx: Cx| cx.state()),
            column("grn_number").label("Doc #"),
            column("branch.name").label("Branch"),
            column("items_count").label("Items").counts("items"),
            column("grnStatus.name").label("Status"),
        ];
        if cost_tracking::enabled().await? {
            columns.extend([
                column("gross_total").label("Before discounts"),
                column("free_discount_total").label("Free quantity saving"),
                column("line_discount_total").label("Unit and line discounts"),
                column("bill_discount_total").label("Bill discounts"),
                column("expense_total").label("Expenses"),
                column("net_total").label("Net purchase total"),
            ]);
        }
        columns.push(column("created_at"));

        Ok(columns)
    }
}

pub struct ProductExporter;

#[async_trait]
impl Exporter for ProductExporter {
    fn class(&self) -> &'static str {
        "App\\Filament\\Exports\\ProductExporter"
    }

    fn model(&self) -> &'static str {
        Product::PHP_CLASS
    }

    fn noun(&self) -> &'static str {
        "product"
    }

    async fn columns(&self) -> laravel::Result<Vec<ExportColumn>> {
        let (prices, costs) = (Ranges::default(), Ranges::default());

        Ok(vec![
            column("sku").label("SKU"),
            column("name"),
            column("mainCategory.name").label("Category"),
            column("supplier.name").label("Supplier"),
            column("price").label("Sale price").state(move |cx: Cx| {
                let prices = prices.clone();
                async move { Ok(range_of(&cx, prices.get_or_try_init(price_ranges).await?)) }
            }),
            column("cost").label("Cost price").state(move |cx: Cx| {
                let costs = costs.clone();
                async move { Ok(range_of(&cx, costs.get_or_try_init(cost_ranges).await?)) }
            }),
            column("is_active").label("Active"),
        ])
    }
}

/// The lots' lowest and highest price or cost, by product, asked for once per export.
type Ranges = Arc<OnceCell<BTreeMap<u64, (f64, f64)>>>;

async fn price_ranges() -> laravel::Result<BTreeMap<u64, (f64, f64)>> {
    let ids = Product::scoped().await?.pluck(Product::id).await?;
    let ranges = batch_service::price_ranges_for(&ids, context::current().branch_id().await?).await?;

    Ok(ranges
        .into_iter()
        .map(|(id, range)| (id, (range.price_min, range.price_max)))
        .collect())
}

async fn cost_ranges() -> laravel::Result<BTreeMap<u64, (f64, f64)>> {
    let ids = Product::scoped().await?.pluck(Product::id).await?;
    let ranges = batch_service::cost_ranges_for(&ids, context::current().branch_id().await?).await?;

    Ok(ranges
        .into_iter()
        .map(|(id, range)| (id, (range.cost_min, range.cost_max)))
        .collect())
}

/// `1,250.00`, or `1,250.00 – 1,400.00` when the lots differ.
fn range_of(cx: &Cx, ranges: &BTreeMap<u64, (f64, f64)>) -> Option<String> {
    let (min, max) = *ranges.get(&cx.record::<Product>().id)?;
    let text = |amount| php::number_format(amount, 2);

    Some(match min == max {
        true => text(min),
        false => format!("{} – {}", text(min), text(max)),
    })
}

fn cheque_status(cx: Cx) -> String {
    let status = cx.state().text();
    let label = Cheque::STATUSES.iter().find(|(known, _)| *known == status);

    label.map_or(status, |(_, label)| (*label).to_owned())
}

/// `TillSessionResource::expectedFor($session)`: what the drawer should hold. Nothing for an account
/// that is limited to normal invoices.
pub async fn expected_for(session: &PosSession) -> laravel::Result<Option<f64>> {
    if till_cash::normal_only(None).await? {
        return Ok(None);
    }

    match session.expected_balance.clone() {
        Some(expected) => Ok(Some(php::round(php::float(expected), 2))),
        None => cash_movement_service::expected_balance(session).await.map(Some),
    }
}
