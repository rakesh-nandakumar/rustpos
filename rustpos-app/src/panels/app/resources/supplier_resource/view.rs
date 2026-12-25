//! `ViewSupplier` and what it shows: the supplier's totals, ledger, GRNs, returns and payments.

use admin::prelude::*;
use laravel::db::col;
use laravel::numeric::Decimal;

use super::SupplierResource;
use crate::models::catalog::Product;
use crate::models::inventory::{Grn, GrnItem};
use crate::models::lookups::{GrnStatus, LedgerEntryType};
use crate::models::purchasing::{Supplier, SupplierInvoice, SupplierLedger, SupplierPayment};
use crate::panels::app::support::{currency_code, currency_symbol, ucfirst};
use crate::services::{supplier_invoice_service, supplier_service};
use crate::support::{clock, php};

pub async fn infolist(_cx: &Cx) -> laravel::Result<Schema> {
    Ok(Schema::components([
        View::make("filament.suppliers.stat-cards")
            .view_data(|cx: Cx| async move { stat_cards(&cx.record::<Supplier>()).await }),
        Section::make("Products")
            .description("Every product has at most one supplier. The same goods from another supplier are a separate product. Add, move, edit and remove this supplier's products in the Products list below.")
            .schema([TextEntry::make("products_count")
                .label("Products from this supplier")
                .state(|cx: Cx| async move {
                    let products = Product::scoped().await?;
                    let products = products.filter(Product::supplier_id.eq(cx.record::<Supplier>().id));

                    Ok(php::number_format(products.count().await? as f64, 0))
                })]),
        Section::make("Ledger Timeline")
            .description("Complete history of all transactions with this supplier, in chronological order.")
            .schema([TextEntry::make("ledgers")
                .view("filament.suppliers.ledger-timeline")
                .view_data(|cx: Cx| async move { ledger(&cx.record::<Supplier>()).await })]),
        Section::make("Supplier invoices")
            .schema([RepeatableEntry::make("invoices")
                .schema([
                    TextEntry::make("invoice_date").date().label("Date"),
                    TextEntry::make("invoice_number").label("Invoice no."),
                    TextEntry::make("total_value")
                        .money(|_: Cx| currency_code())
                        .label("Total value"),
                ])
                .columns(3)
                .placeholder("No supplier invoices recorded.")])
            .visible_when(|cx: Cx| async move {
                let invoices = SupplierInvoice::scoped().await?;

                invoices
                    .filter(SupplierInvoice::supplier_id.eq(cx.record::<Supplier>().id))
                    .exists()
                    .await
            }),
        Section::make("Goods Received Notes (GRNs)")
            .description("GRNs recorded for this supplier, showing goods received and amounts.")
            .visible_when(|_: Cx| async { Ok(allows("isms_grn.access").await? && allows("isms_grn.view").await?) })
            .schema([TextEntry::make("grns")
                .view("filament.suppliers.grn-table")
                .view_data(|cx: Cx| async move { grns(&cx.record::<Supplier>()).await })]),
        Section::make("Purchase Return Notes (PRNs)")
            .description("Returns sent back to this supplier.")
            .visible_when(|_: Cx| async {
                Ok(allows("isms_return_grn.access").await? && allows("isms_return_grn.view").await?)
            })
            .schema([RepeatableEntry::make("returnGrns")
                .schema([
                    TextEntry::make("return_grn_number").label("PRN no."),
                    TextEntry::make("created_at").date().label("Date"),
                    TextEntry::make("total_cost")
                        .money(|_: Cx| currency_code())
                        .label("Amount"),
                    TextEntry::make("reason").label("Reason"),
                    TextEntry::make("returnGrnStatus.name")
                        .label("Status")
                        .badge()
                        .color(|cx: Cx| match cx.state().text().as_str() {
                            "Confirmed" => "success",
                            "Deleted" => "danger",
                            _ => "gray",
                        }),
                ])
                .columns(3)
                .placeholder("No PRNs recorded.")]),
        Section::make("Supplier payments")
            .description("Payments recorded for this supplier, including pending cheques.")
            .visible_when(|_: Cx| async {
                Ok(allows("isms_supplier_payments.access").await? && allows("isms_supplier_payments.view").await?)
            })
            .schema([RepeatableEntry::make("supplierPayments")
                .schema([
                    TextEntry::make("payment_number").label("Payment no."),
                    TextEntry::make("payment_date").date().label("Payment date"),
                    TextEntry::make("paymentMethod.name").label("Method"),
                    TextEntry::make("amount").money(|_: Cx| currency_code()),
                    TextEntry::make("status").badge().format_state_using(|cx: Cx| {
                        let status = cx.state().text();
                        let known = SupplierPayment::STATUSES.iter().find(|(code, _)| *code == status);

                        known.map_or_else(|| ucfirst(&status), |(_, label)| (*label).to_owned())
                    }),
                    TextEntry::make("cheque_date")
                        .date()
                        .label("Cheque maturity")
                        .placeholder("—")
                        .visible_when(|cx: Cx| async move { cx.record::<SupplierPayment>().is_cheque().await }),
                    TextEntry::make("invoice_reference")
                        .label("Purchase reference")
                        .placeholder("—"),
                ])
                .columns(3)
                .placeholder("No payments recorded.")]),
    ])
    .columns(1))
}

/// The supplier's ledger in PHP's order of the relation: the newest first.
async fn ledger_of(supplier: &Supplier) -> laravel::Result<Builder<SupplierLedger>> {
    Ok(SupplierLedger::scoped()
        .await?
        .filter(SupplierLedger::supplier_id.eq(supplier.id)))
}

async fn ledger_total(supplier: &Supplier, kind: Option<u64>) -> laravel::Result<f64> {
    let entries = ledger_of(supplier).await?.filter(col("ledger_entry_type_id").eq(kind));
    let total = entries.sum::<Decimal>(SupplierLedger::amount).await?;

    Ok(total.map_or(0.0, php::float))
}

async fn stat_cards(supplier: &Supplier) -> laravel::Result<Value> {
    let currency = currency_code().await?;
    let debit = LedgerEntryType::id_of(LedgerEntryType::DEBIT).await?;
    let credit = LedgerEntryType::id_of(LedgerEntryType::CREDIT).await?;
    let is_return = SupplierLedger::reference_type.like("%ReturnGrn%");
    let payments = ledger_of(supplier)
        .await?
        .filter(col("ledger_entry_type_id").eq(credit))
        .filter(SupplierLedger::reference_type.is_null() | !is_return);
    let recent = payments
        .clone()
        .order_by(SupplierLedger::created_at.desc())
        .limit(10)
        .get()
        .await?;
    let recent: Vec<String> = recent
        .into_iter()
        .map(|payment| {
            let amount = php::number_format(php::float(payment.amount).abs(), 2);
            let note = payment.note.filter(|note| !php::empty(Some(note)));
            let note = note.map(|note| format!(" ({note})")).unwrap_or_default();

            format!("{}: {currency} {amount}{note}", payment.created_at.strftime("%Y-%m-%d"))
        })
        .collect();
    let grns = Grn::scoped().await?.filter(Grn::supplier_id.eq(supplier.id));
    let received = grns.clone().select_column(Grn::id);
    let products = GrnItem::scoped()
        .await?
        .filter(GrnItem::grn_id.is_in(received))
        .filter(GrnItem::product_id.is_not_null())
        .distinct()
        .pluck(GrnItem::product_id)
        .await?;
    let total = payments.sum::<Decimal>(SupplierLedger::amount).await?;

    let words = supplier.name.split(' ').filter(|word| !php::empty(Some(word)));
    let initials: String = words
        .take(2)
        .filter_map(|word| word.chars().next())
        .flat_map(char::to_uppercase)
        .collect();
    let parts = [&supplier.code, &supplier.category, &supplier.city];
    let parts = parts.into_iter().flatten().filter(|part| !php::empty(Some(part)));
    let subtitle: String = parts.map(|part| format!(" · {part}")).collect();

    Ok(json!({
        "currency": currency,
        "debit_total": ledger_total(supplier, debit).await?,
        "credit_total": ledger_total(supplier, credit).await?,
        "payments_total": total.map_or(0.0, php::float),
        "payments_count": payments.count().await?,
        "recent_payments": recent.join("\n"),
        "grn_count": grns.count().await?,
        "product_count": products.len(),
        "initials": initials,
        "subtitle": subtitle,
    }))
}

async fn ledger(supplier: &Supplier) -> laravel::Result<Value> {
    let entries = ledger_of(supplier)
        .await?
        .order_by(SupplierLedger::created_at.asc())
        .order_by(SupplierLedger::id.asc())
        .limit(100)
        .get()
        .await?;
    let debit = LedgerEntryType::id_of(LedgerEntryType::DEBIT).await?;
    let credit = LedgerEntryType::id_of(LedgerEntryType::CREDIT).await?;
    let mut rows = Vec::new();
    for entry in entries {
        let mut row = serde_json::to_value(&entry)?;
        row["balance"] = Value::Null;
        row["created_at"] = clock::format(entry.created_at).into();
        rows.push(row);
    }

    Ok(json!({
        "currency": currency_code().await?,
        "debit_id": debit,
        "credit_id": credit,
        "entries": rows,
        "debit_total": ledger_total(supplier, debit).await?,
        "credit_total": ledger_total(supplier, credit).await?,
    }))
}

/// The confirmed GRNs, with a box to tick for those to pay.
async fn grns(supplier: &Supplier) -> laravel::Result<Value> {
    let confirmed = GrnStatus::scoped().await?.filter(GrnStatus::name.eq("Confirmed"));
    let confirmed = confirmed.select_column(GrnStatus::id);
    let grns = Grn::scoped()
        .await?
        .filter(Grn::supplier_id.eq(supplier.id))
        .filter(Grn::grn_status_id.is_in(confirmed))
        .order_by(Grn::grn_date.desc())
        .get()
        .await?;
    let mut rows = Vec::new();
    for grn in grns {
        let items = GrnItem::scoped().await?.filter(GrnItem::grn_id.eq(grn.id));
        rows.push(json!({
            "id": grn.id,
            "grn_number": grn.grn_number,
            "grn_date": grn.grn_date,
            "net_total": grn.net_total.map_or(0.0, php::float),
            "expense_total": php::float(grn.expense_total),
            "items_count": items.count().await?,
            "grnStatus": { "name": "Confirmed" },
        }));
    }
    let create = admin::panel::page_url("supplier-payments/create").await?;

    Ok(json!({
        "currency": currency_code().await?,
        "grns": rows,
        "filament_app_resources_supplier_payments_create_url": format!("{create}?supplier={}", supplier.id),
    }))
}

pub struct ViewSupplier;

#[async_trait]
impl Page for ViewSupplier {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SupplierResource)
    }

    fn max_content_width(&self) -> Option<&'static str> {
        Some("7xl")
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            EditAction::make(),
            Action::make("create_grn")
                .label("Create GRN")
                .icon("heroicon-o-inbox-arrow-down")
                .color("gray")
                .visible_when(|_: Cx| allows("isms_grn.create"))
                .url(|cx: Cx| for_supplier(cx, "grns/create")),
            Action::make("create_prn")
                .label("Create PRN")
                .icon("heroicon-o-arrow-uturn-left")
                .color("gray")
                .visible_when(|_: Cx| allows("isms_return_grn.create"))
                .url(|cx: Cx| for_supplier(cx, "return-grns/create")),
            invoice_action(),
            reduce_action(),
            Action::make("pay_supplier")
                .label("Pay Supplier")
                .icon("heroicon-o-banknotes")
                .url(|cx: Cx| async move {
                    let owed = cx.record::<Supplier>().outstanding_balance.to_string();
                    let url = for_supplier(cx, "supplier-payments/create").await?;

                    Ok(format!("{url}&amount={owed}"))
                })
                .color("success")
                .visible_when(|_: Cx| allows("isms_supplier_payments.create")),
        ])
    }
}

/// A create form with this supplier already chosen.
async fn for_supplier(cx: Cx, path: &'static str) -> laravel::Result<String> {
    let url = admin::panel::page_url(path).await?;

    Ok(format!("{url}?supplier={}", cx.record::<Supplier>().id))
}

fn invoice_action() -> Action {
    Action::make("add_supplier_invoice")
        .label("Add Supplier Invoice")
        .icon("heroicon-o-document-plus")
        .color("primary")
        .visible_when(|_: Cx| allows("isms_supplier_payments.create"))
        .modal_heading("Add Supplier Invoice")
        .modal_submit_action_label("Add invoice")
        .schema([
            Placeholder::make("supplier_name")
                .label("Supplier name")
                .content(|cx: Cx| cx.record::<Supplier>().name.clone()),
            DatePicker::make("invoice_date")
                .label("Date")
                .required()
                .default(|_: Cx| clock::today().to_string())
                .max_date(|_: Cx| clock::today().to_string()),
            TextInput::make("invoice_number")
                .label("Supplier invoice no.")
                .required()
                .max_length(200),
            TextInput::make("total_value")
                .label("Total value")
                .required()
                .numeric()
                .min_value(0.01)
                .max_value(999_999_999_999.99)
                .rules("decimal:0,2")
                .prefix(|_: Cx| currency_symbol()),
        ])
        .action(|cx: Cx| async move {
            supplier_invoice_service::record(&cx.record::<Supplier>(), cx.data()).await?;
            Notification::make().success().title("Supplier invoice added").send(&cx);

            Ok(())
        })
}

fn reduce_action() -> Action {
    let is_other = |cx: Cx| cx.get("reason") == "other";

    Action::make("reduce_amount_owed")
        .label("Reduce Amount Owed")
        .icon("heroicon-o-minus-circle")
        .color("warning")
        .visible_when(|cx: Cx| async move {
            Ok(php::float(cx.record::<Supplier>().outstanding_balance.clone()) > 0.0
                && allows("isms_supplier_payments.create").await?)
        })
        .modal_heading("Reduce Amount Owed")
        .modal_description(|cx: Cx| async move {
            let owed = php::float(cx.record::<Supplier>().outstanding_balance.clone());

            Ok(format!(
                "Currently owed: {} {}",
                currency_symbol().await?,
                php::number_format(owed, 2)
            ))
        })
        .modal_submit_action_label("Apply reduction")
        .schema([
            Placeholder::make("supplier_name")
                .label("Supplier")
                .content(|cx: Cx| cx.record::<Supplier>().name.clone()),
            Select::make("reason")
                .label("Reason")
                .options(pairs([
                    ("shortage", "Shortage"),
                    ("return", "Return"),
                    ("damage", "Damage"),
                    ("other", "Other"),
                ]))
                .required()
                .live(),
            TextInput::make("other_reason")
                .label("Specify reason")
                .max_length(200)
                .visible_when(is_other)
                .required_when(is_other),
            TextInput::make("amount")
                .label("Reduction amount")
                .required()
                .numeric()
                .min_value(0.01)
                .max_value(|cx: Cx| async move {
                    let supplier = Supplier::with_trashed().await?.find(cx.record::<Supplier>().id).await?;
                    let owed = supplier.map_or(0.0, |supplier| php::float(supplier.outstanding_balance));

                    Ok(owed.max(0.0))
                })
                .rules("decimal:0,2")
                .prefix(|_: Cx| currency_symbol()),
        ])
        .action(|cx: Cx| async move {
            let (supplier, data) = (cx.record::<Supplier>(), cx.data());
            supplier_service::reduce_owing(
                &supplier,
                data.at("amount").float(),
                &data.at("reason").text(),
                data.at("other_reason").filled_text().as_deref(),
            )
            .await?;
            Notification::make().success().title("Amount owed reduced").send(&cx);

            Ok(())
        })
}
