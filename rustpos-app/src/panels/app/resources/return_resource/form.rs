//! The form of a new return: find the invoice, say what comes back, and choose the refund. The page
//! shows the till's return panel in its place, but still fills, checks and saves this one.

use admin::prelude::*;
use admin::value;

use crate::models::catalog::Product;
use crate::models::customers::Customer;
use crate::models::lookups::{PaymentMethod, ReturnReason};
use crate::models::sales::{CardMachine, Invoice};
use crate::panels::app::support::return_flow::{Wanted, invoice_label, returnable_invoices, sold_at};
use crate::panels::app::support::selects;
use crate::services::returns::{open_invoices, refund_options, returnable_sale};
use crate::services::{pos_settings, product_search};
use crate::support::{php, quantity};

use super::create;

pub const BY_INVOICE: &str = "invoice";
pub const BY_CUSTOMER: &str = "customer";
pub const BY_PRODUCT: &str = "product";

const HAS_INVOICE: &str = r#"Boolean($get("sale_invoice_id"))"#;
const NO_MATCH: &str = "No returnable invoices match these filters.";

pub fn schema() -> Schema {
    Schema::components([
        Hidden::make("request_key").default(|_: Cx| laravel::str::uuid().to_string()),
        Hidden::make("customer_id"),
        Hidden::make("branch_id"),
        Hidden::make("invoice_summary").dehydrated_when(false),
        Section::make("Find the invoice")
            .schema([
                basis(),
                code_input("invoice_code", BY_INVOICE, "findInvoice")
                    .label("Scan or enter invoice number")
                    .placeholder("Invoice number or receipt reference")
                    .suffix_action(
                        Action::make("findInvoice")
                            .label("Find")
                            .button()
                            .icon("heroicon-o-magnifying-glass")
                            .action(|cx: Cx| async move { create::find_invoice(&cx).await }),
                    ),
                selects::record_picker::<Customer>("search_customer_id", "business_name")
                    .searchable()
                    .search_results_using(|cx: Cx| async move {
                        let customers = Customer::scoped().await?;
                        let columns = ["business_name", "phone"];
                        let search = cx.state().text();
                        let found =
                            product_search::options_for(customers, &search, "business_name", &columns, "id", 50);

                        found.await.map(pairs)
                    })
                    .label("Customer")
                    .placeholder("Search by name or phone")
                    .visible_js(r#"$get("return_basis") === "customer""#)
                    .required_when(|cx: Cx| cx.get("return_basis") == BY_CUSTOMER)
                    .live()
                    .after_state_updated(|cx: Cx| async move { clear_invoice(&cx).await })
                    .column_span_full(),
                code_input("product_code", BY_PRODUCT, "findProduct")
                    .label("Scan product QR code or barcode")
                    .placeholder("Scan or enter a product code")
                    .suffix_action(
                        Action::make("findProduct")
                            .label("Find product")
                            .button()
                            .icon("heroicon-o-qr-code")
                            .action(|cx: Cx| async move { create::find_product(&cx).await }),
                    ),
                product_picker(),
                date_time("invoice_from").label("Invoice date and time from"),
                date_time("invoice_until")
                    .label("Invoice date and time to")
                    .helper_text("Includes the selected minute.")
                    .after_or_equal("invoice_from"),
                Select::make("sale_invoice_id")
                    .label("Select invoice")
                    .placeholder("Choose a matching invoice")
                    .searchable()
                    .visible_js(r#"$get("return_basis") !== "invoice""#)
                    .dehydrated_when_hidden()
                    .required()
                    .disabled_when(|cx: Cx| !lookup_ready(&cx))
                    .options(|cx: Cx| async move { matching_invoices(&cx, "").await })
                    .search_results_using(|cx: Cx| async move { matching_invoices(&cx, &cx.state().text()).await })
                    .option_label_using(|cx: Cx| async move {
                        let invoice = match cx.state().id() {
                            Some(id) => Invoice::scoped().await?.find(id).await?,
                            None => None,
                        };

                        Ok(invoice.map(|invoice| invoice.invoice_number))
                    })
                    .no_options_message(NO_MATCH)
                    .no_search_results_message(NO_MATCH)
                    .live()
                    .after_state_updated(|cx: Cx| async move { load_invoice(&cx, cx.state().id()).await })
                    .column_span_full(),
            ])
            .columns(2)
            .column_span_full(),
        Section::make("Invoice")
            .schema([Placeholder::make("selected_invoice")
                .hidden_label()
                .content(|cx: Cx| cx.get("invoice_summary").text())
                .column_span_full()])
            .visible_when(has_invoice)
            .visible_js(HAS_INVOICE)
            .column_span_full(),
        items_section(),
        refund_section(),
    ])
}

fn has_invoice(cx: Cx) -> bool {
    cx.get("sale_invoice_id").filled()
}

fn basis() -> Component {
    ToggleButtons::make("return_basis")
        .label("Find by")
        .options(pairs([
            (BY_INVOICE, "Invoice number"),
            (BY_PRODUCT, "Product and date"),
            (BY_CUSTOMER, "Customer"),
        ]))
        .icons(json!({
            BY_INVOICE: "heroicon-o-document-text",
            BY_CUSTOMER: "heroicon-o-user",
            BY_PRODUCT: "heroicon-o-magnifying-glass",
        }))
        .inline()
        .default(BY_INVOICE)
        .required()
        .after_state_updated_js(|_: Cx| async {
            let refund = json!(refund_options::default(false).await?);

            Ok(format!(
                r#"
                            for (const field of ["sale_invoice_id", "customer_id", "branch_id", "name_customer_id", "invoice_summary",
                                "search_customer_id", "product_id", "product_code", "invoice_from", "invoice_until", "invoice_code"]) {{
                                $set(field, null);
                            }}
                            $set("items", []);
                            $set("add_back_to_stock", true);
                            $set("stock_reason", null);
                            $set("refund_method", {refund});
                        "#
            ))
        })
        .column_span_full()
}

/// A box for a scanner, which has the focus while its way of searching is the chosen one.
fn code_input(name: &str, basis: &str, method: &str) -> Component {
    TextInput::make(name)
        .max_length(255)
        .dehydrated_when(false)
        .visible_js(format!(r#"$get("return_basis") === "{basis}""#))
        .extra_input_attributes(json!({
            "data-scan-ignore": true,
            "x-on:keydown.enter.prevent": format!("$wire.{method}()"),
            "x-effect": format!(r#"if ($wire.data.return_basis === "{basis}") $nextTick(() => $el.focus())"#),
        }))
        .column_span_full()
}

/// The products that were ever sold, deleted ones too.
fn product_picker() -> Component {
    selects::product_picker_from("product_id", |_: Cx, _: Builder<Product>| returnable_sale::sold())
        .label("Product")
        .searchable()
        .search_results_using(|cx: Cx| async move {
            let search = cx.state().text();
            if let Some(product) = returnable_sale::product_by_code(&search).await? {
                return Ok(pairs([(product.id, product.name)]));
            }
            let columns = &product_search::COLUMNS;
            let products = returnable_sale::sold().await?;

            product_search::options_for(products, &search, "name", columns, "id", 50)
                .await
                .map(pairs)
        })
        .option_label_using(|cx: Cx| async move {
            let product = match cx.state().id() {
                Some(id) => Product::with_trashed().await?.find(id).await?,
                None => None,
            };

            Ok(product.map(|product| product.name))
        })
        .placeholder("Search by product name, SKU or barcode")
        .visible_js(r#"$get("return_basis") === "product""#)
        .required_when(|cx: Cx| cx.get("return_basis") == BY_PRODUCT)
        .live()
        .after_state_updated(|cx: Cx| async move { clear_invoice(&cx).await })
        .column_span_full()
}

fn date_time(name: &str) -> Component {
    DateTimePicker::make(name)
        .seconds_when(false)
        .native_when(false)
        .display_format("d M Y H:i")
        .visible_js(r#"$get("return_basis") === "product""#)
        .live()
        .after_state_updated(|cx: Cx| async move { clear_invoice(&cx).await })
}

fn items_section() -> Component {
    Section::make("Items to return")
        .description("Enter a quantity for each item coming back. Leave the others at zero.")
        .schema([
            Placeholder::make("nothing_returnable")
                .hidden_label()
                .content("All items on this invoice have already been returned.")
                .visible_when(|cx: Cx| {
                    let items = value::entries(&cx.get("items"));

                    !items.iter().any(|(_, item)| item["returnable"].float() > 0.0)
                }),
            Actions::make([
                Action::make("returnAll")
                    .label("Return all remaining items")
                    .link()
                    .action(|cx: Cx| async move { create::set_quantities(&cx, true) }),
                Action::make("clearQuantities")
                    .label("Clear quantities")
                    .link()
                    .color("gray")
                    .action(|cx: Cx| async move { create::set_quantities(&cx, false) }),
            ]),
            Repeater::make("items")
                .hidden_label()
                .default_items(0)
                .addable_when(false)
                .deletable_when(false)
                .reorderable_when(false)
                .table_columns(json!([
                    { "label": "Item", "width": "30%" },
                    { "label": "Sold" },
                    { "label": "Returned" },
                    { "label": "Available" },
                    { "label": "Return quantity", "width": "140px" },
                    { "label": "Return amount" },
                ]))
                .schema([
                    Hidden::make("invoice_item_id"),
                    Hidden::make("product_id"),
                    Hidden::make("unit_id"),
                    Hidden::make("unit_price"),
                    Hidden::make("name").dehydrated_when(false),
                    Hidden::make("unit").dehydrated_when(false),
                    Hidden::make("sold").dehydrated_when(false),
                    Hidden::make("returned").dehydrated_when(false),
                    Hidden::make("returnable").dehydrated_when(false),
                    Group::make([item_name(), item_discount()]),
                    amount_of("sold_quantity", "sold"),
                    amount_of("returned_quantity", "returned"),
                    amount_of("available_quantity", "returnable"),
                    TextInput::make("quantity")
                        .hidden_label()
                        .numeric()
                        .required()
                        .default(0)
                        .min_value(0)
                        .max_value(|cx: Cx| cx.get("returnable").float())
                        .step(0.0001)
                        .suffix(|cx: Cx| cx.get("unit").filled_text())
                        .disabled_when(|cx: Cx| cx.get("returnable").float() <= 0.0)
                        .dehydrated()
                        .live_debounce(400),
                    Placeholder::make("line_total").hidden_label().content(|cx: Cx| {
                        let fields = ["quantity", "unit_price", "discount_type", "discount_value"];
                        let line: Value = fields
                            .into_iter()
                            .map(|field| (field.to_owned(), cx.get(field)))
                            .collect::<serde_json::Map<_, _>>()
                            .into();

                        rupees(item_total(&line))
                    }),
                ])
                .column_span_full(),
            Placeholder::make("return_total")
                .label("Return total")
                .content(|cx: Cx| {
                    let items = value::entries(&cx.get("items"));

                    rupees(items.iter().map(|(_, item)| item_total(item)).sum())
                }),
        ])
        .visible_when(has_invoice)
        .visible_js(HAS_INVOICE)
        .column_span_full()
}

fn item_name() -> Component {
    Placeholder::make("product").hidden_label().content(|cx: Cx| {
        let name = match cx.get("name") {
            Value::Null => "Item".to_owned(),
            name => name.text(),
        };

        format!("{name} / {}", rupees(cx.get("unit_price").float()))
    })
}

fn item_discount() -> Component {
    Section::make("Discount")
        .compact()
        .collapsible()
        .collapsed()
        .visible_when(
            |cx: Cx| async move { Ok(allows("isms_returns.discount").await? && cx.get("quantity").float() > 0.0) },
        )
        .schema([
            Select::make("discount_type")
                .label("Discount type")
                .options(pairs([("fixed", "Fixed per unit"), ("percentage", "Percentage")]))
                .live(),
            TextInput::make("discount_value")
                .label("Discount")
                .numeric()
                .min_value(0)
                .max_value(|cx: Cx| match cx.get("discount_type") == "percentage" {
                    true => 100.0,
                    false => cx.get("unit_price").float(),
                })
                .default(0)
                .live_on_blur(),
        ])
}

fn amount_of(name: &str, field: &'static str) -> Component {
    Placeholder::make(name)
        .hidden_label()
        .content(move |cx: Cx| quantity::format(cx.get(field).float(), None))
}

fn refund_section() -> Component {
    Section::make("Refund details")
        .description("Saving the return processes the refund and stock movement immediately.")
        .schema([
            Select::make("return_reason_id")
                .label("Return reason")
                .options(|_: Cx| async {
                    let reasons = ReturnReason::scoped().await?.get().await?;

                    Ok(pairs(reasons.into_iter().map(|reason| (reason.id, reason.name))))
                })
                .required()
                .live()
                .after_state_updated(|cx: Cx| async move {
                    if let Some(reason) = reason(&cx.state()).await?.filter(|reason| reason.triggers_damage) {
                        cx.set("add_back_to_stock", false);
                        cx.set("stock_reason", reason.name);
                    }

                    Ok(())
                }),
            Checkbox::make("add_back_to_stock")
                .label("Add back to stock")
                .default(true)
                .disabled_when(is_damage)
                .dehydrated()
                .helper_text(|cx: Cx| async move {
                    let is_damage = is_damage(cx).await?;

                    Ok(is_damage.then_some("Damaged goods are recorded as damage and kept out of saleable stock."))
                }),
            Textarea::make("stock_reason")
                .label("Why are these goods not being added back to stock?")
                .visible_js(r#"! $get("add_back_to_stock")"#)
                .required_when(|cx: Cx| !cx.get("add_back_to_stock").truthy())
                .max_length(500)
                .rows(2)
                .extra_input_attributes(json!({ "x-bind:required": "! $wire.data.add_back_to_stock" }))
                .helper_text("The goods and this reason will appear in Return Box.")
                .column_span_full(),
            selects::record_picker_from(
                "name_customer_id",
                "business_name",
                |_: Cx, query: Builder<Customer>| async { Ok(query.filter(Customer::is_active.eq(true))) },
            )
            .searchable()
            .label("Customer for this walk-in invoice (optional)")
            .visible_when(
                |cx: Cx| async move { Ok(!cx.get("customer_id").truthy() && !pos_settings::walkin_only().await?) },
            )
            .live()
            .after_state_updated(|cx: Cx| async move {
                let knows = knows_customer(&cx);
                if !refund_options::allows(&cx.get("refund_method").text(), knows).await? {
                    cx.set("refund_method", json!(refund_options::default(knows).await?));
                }

                Ok(())
            })
            .helper_text("Assigning a customer also makes a credit note available."),
            Select::make("refund_method")
                .label("Refund with")
                .options(|cx: Cx| async move { refund_options::select_options(knows_customer(&cx)).await.map(pairs) })
                .default(|_: Cx| refund_options::default(false))
                .live()
                .required(),
            // A refund to a card goes back through one of the branch's machines, where it has any.
            Select::make("card_machine_id")
                .label("Card machine")
                .options(|cx: Cx| async move {
                    let machines = machines(&cx).await?;

                    Ok(pairs(machines.iter().map(|machine| (machine.id, machine.label()))))
                })
                .visible_when(|cx: Cx| async move {
                    Ok(cx.get("refund_method") == PaymentMethod::CARD && !machines(&cx).await?.is_empty())
                })
                .required()
                .helper_text("The machine the refund was given back on."),
            Textarea::make("note")
                .label(|cx: Cx| async move {
                    Ok(match needs_note(cx).await? {
                        true => "Reason details",
                        false => "Note",
                    })
                })
                .required_when(needs_note)
                .max_length(500)
                .rows(2)
                .column_span_full(),
        ])
        .columns(2)
        .visible_when(has_invoice)
        .visible_js(HAS_INVOICE)
        .column_span_full()
}

async fn reason(id: &Value) -> laravel::Result<Option<ReturnReason>> {
    match id.id() {
        Some(id) => ReturnReason::scoped().await?.find(id).await,
        None => Ok(None),
    }
}

async fn is_damage(cx: Cx) -> laravel::Result<bool> {
    let reason = reason(&cx.get("return_reason_id")).await?;

    Ok(reason.is_some_and(|reason| reason.triggers_damage))
}

async fn needs_note(cx: Cx) -> laravel::Result<bool> {
    let reason = reason(&cx.get("return_reason_id")).await?;

    Ok(reason.is_some_and(|reason| reason.requires_note))
}

async fn machines(cx: &Cx) -> laravel::Result<Vec<CardMachine>> {
    match cx.get("branch_id").id() {
        Some(branch) => CardMachine::active_for_branch(branch).await,
        None => Ok(Vec::new()),
    }
}

fn knows_customer(cx: &Cx) -> bool {
    cx.get("customer_id").filled() || cx.get("name_customer_id").filled()
}

fn lookup_ready(cx: &Cx) -> bool {
    match cx.get("return_basis").text().as_str() {
        BY_CUSTOMER => cx.get("search_customer_id").filled(),
        BY_PRODUCT => cx.get("product_id").filled(),
        _ => true,
    }
}

async fn matching_invoices(cx: &Cx, search: &str) -> laravel::Result<Value> {
    if !lookup_ready(cx) {
        return Ok(json!([]));
    }
    let search = search.to_owned();
    let wanted = match cx.get("return_basis").text().as_str() {
        BY_PRODUCT => Wanted {
            product_id: cx.get("product_id").id(),
            from: cx.get("invoice_from").filled_text(),
            until: cx.get("invoice_until").filled_text(),
            search,
            ..Wanted::default()
        },
        BY_CUSTOMER => Wanted {
            customer_id: cx.get("search_customer_id").id(),
            search,
            ..Wanted::default()
        },
        _ => Wanted {
            search,
            ..Wanted::default()
        },
    };
    let invoices = returnable_invoices(&wanted).await?;

    Ok(pairs(
        invoices.iter().map(|invoice| (invoice.id, invoice_label(invoice))),
    ))
}

/// `clearInvoice($set)`: the form as it is before an invoice is chosen.
pub async fn clear_invoice(cx: &Cx) -> laravel::Result<()> {
    let nothing = [
        "sale_invoice_id",
        "customer_id",
        "branch_id",
        "name_customer_id",
        "invoice_summary",
    ];
    for field in nothing {
        cx.set_property(&format!("data.{field}"), Value::Null);
    }
    cx.set_property("data.items", json!([]));
    cx.set_property("data.refund_method", json!(refund_options::default(false).await?));
    cx.set_property("data.add_back_to_stock", true);
    cx.set_property("data.stock_reason", Value::Null);

    Ok(())
}

/// `loadInvoice($set, $invoiceId)`: the invoice's customer, and its lines with what is left of each.
pub async fn load_invoice(cx: &Cx, invoice_id: Option<u64>) -> laravel::Result<()> {
    clear_invoice(cx).await?;
    let invoice = match invoice_id {
        Some(id) => open_invoices().await?.find(id).await?,
        None => None,
    };
    let Some(invoice) = invoice else {
        return Ok(());
    };

    let sale = returnable_sale::payload(&invoice).await?;
    let summary = format!(
        "{} | {} | {} | Paid {} | Refundable {}",
        invoice.invoice_number,
        sold_at(&invoice),
        sale.customer.as_deref().unwrap_or("Walk-in"),
        rupees(sale.paid_amount),
        rupees(sale.refundable),
    );
    let refund = refund_options::default(invoice.customer_id.is_some()).await?;
    let items: Vec<Value> = sale
        .lines
        .iter()
        .map(|line| {
            json!({
                "invoice_item_id": line.invoice_item_id,
                "product_id": line.product_id,
                "unit_id": line.unit_id,
                "name": line.name,
                "unit": line.unit,
                "sold": line.quantity,
                "returned": line.returned,
                "returnable": line.returnable,
                "quantity": 0,
                "unit_price": line.unit_price,
                "discount_type": null,
                "discount_value": 0,
            })
        })
        .collect();

    cx.set_property("data.sale_invoice_id", invoice.id);
    cx.set_property("data.customer_id", json!(invoice.customer_id));
    cx.set_property("data.branch_id", json!(invoice.branch_id));
    cx.set_property("data.invoice_summary", summary);
    cx.set_property("data.refund_method", json!(refund));
    cx.set_property("data.items", items);

    Ok(())
}

/// What a line's goods are worth, less its discount.
fn item_total(item: &Value) -> f64 {
    let quantity = item["quantity"].float();
    let total = quantity * item["unit_price"].float();
    let discount = item["discount_value"].float();
    let discount = match item["discount_type"].text().as_str() {
        "percentage" => php::round(total * discount / 100.0, 2),
        "fixed" => total.min(discount * quantity),
        _ => 0.0,
    };

    php::round(total - discount, 2)
}

fn rupees(amount: f64) -> String {
    format!("Rs. {}", php::number_format(amount, 2))
}
