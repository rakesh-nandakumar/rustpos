//! `ListProducts`: the cards' own buttons, and the labels.

use admin::prelude::*;
use laravel::model::update;

use super::ProductResource;
use crate::models::catalog::Product;
use crate::panels::app::support::label_print;
use crate::services::bulk_product_barcode_print::{self as bulk_print, MAX_COPIES, Plan};
use crate::services::product_print_label::ProductPrintLabel;
use crate::services::{audit_log, product_tracking_settings as tracking};
use crate::support::php;
use crate::tenancy::soft_deletes::SoftDeletes;

const LABELS: &str = "/products/barcodes/print";

pub struct ListProducts;

#[async_trait]
impl Page for ListProducts {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ProductResource)
    }

    fn max_content_width(&self) -> Option<&'static str> {
        Some("full")
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }

    async fn actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![print_barcode()])
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        let id = arguments.first().and_then(State::id);
        match method {
            "deleteProduct" => delete(cx, id).await,
            "restoreProduct" => restore(cx, id).await,
            "toggleProductTracking" => {
                let field = arguments.get(1).map(State::text).unwrap_or_default();

                toggle_tracking(cx, id, &field).await
            }
            _ => {
                Plain(PageKind::ListRecords, &ProductResource)
                    .call(cx, method, arguments)
                    .await
            }
        }
    }
}

/// The Barcode Labels "Print" for a product, from a card or its "View barcode" window: both open it
/// as `mountAction('printBarcode', { product: <id> })`.
fn print_barcode() -> Action {
    Action::make("printBarcode")
        .label("Print")
        .icon("heroicon-o-printer")
        .authorize(|_: Cx| ProductResource.can_view_any())
        .schema(label_print::schema())
        .action(|cx: Cx| async move {
            // By the list's own query, so an id that the list wouldn't show isn't found here either.
            let product = match cx.arguments()["product"].id() {
                Some(id) => shown(id, false).await?,
                None => None,
            };
            let reason = match &product {
                Some(product) if ProductPrintLabel::is_printable(product) => {
                    return label_print::open(&cx, LABELS, &[product.id], None).await;
                }
                Some(_) => "This product has neither a barcode nor a SKU to print.",
                None => "That product could not be found.",
            };
            Notification::make()
                .title("Nothing to print")
                .body(reason.to_owned())
                .warning()
                .send(&cx);

            Ok(())
        })
}

/// Labels for every product that the filters leave, on all pages of the list.
pub fn print_filtered_barcodes() -> Action {
    let of_labels = label_print::schema();
    let of_labels = of_labels
        .into_iter()
        .filter(|field| field.name.as_deref() != Some("copies"));
    let is_fixed = |cx: Cx| cx.get("quantity_mode") == "fixed";
    let mut fields = vec![
        Select::make("quantity_mode")
            .label("Labels per product")
            .options(pairs([
                ("stock", "Based on active stock"),
                ("one", "One per product"),
                ("fixed", "Fixed number per product"),
            ]))
            .default("one")
            .required()
            .live(),
        TextInput::make("fixed_copies")
            .label("Copies per product")
            .numeric()
            .default(1)
            .min_value(1)
            .max_value(MAX_COPIES)
            .required_when(is_fixed)
            .visible_when(is_fixed)
            .live_on_blur(),
    ];
    fields.extend(of_labels);
    fields.push(
        Placeholder::make("print_run_summary")
            .label("Print run")
            .content(|cx: Cx| async move { summary(&cx).await }),
    );

    Action::make("printFilteredBarcodes")
        .label("Print filtered barcodes")
        .icon("heroicon-o-printer")
        .authorize(|_: Cx| ProductResource.can_view_any())
        .modal_heading("Confirm bulk barcode printing")
        .modal_icon("heroicon-o-printer")
        .modal_icon_color("warning")
        .modal_description(|cx: Cx| match has_filter(&cx) {
            true => "This includes matching products on every page of the table. Review the label count before opening the print preview.",
            false => "No filter is applied. This will include every printable product in the catalog. Review the label count carefully before continuing.",
        })
        .modal_submit_action_label("Confirm and open print preview")
        .schema(fields)
        .action(|cx: Cx| async move {
            let plan = plan(&cx, cx.data()).await?;
            if let Some(error) = plan.error {
                Notification::make().title("Cannot print this run").body(error).warning().send(&cx);

                return Ok(());
            }

            label_print::open(&cx, LABELS, &plan.ids, Some(&plan.counts)).await
        })
}

async fn plan(cx: &Cx, choices: &Value) -> laravel::Result<Plan> {
    let filtered = admin::runtime::filtered_table_query(cx).await?.typed::<Product>();
    let mode = match &choices["quantity_mode"] {
        Value::Null => "one".to_owned(),
        mode => mode.text(),
    };
    let copies = match &choices["fixed_copies"] {
        Value::Null => 1,
        copies => copies.int(),
    };

    bulk_print::plan(filtered, &mode, copies).await
}

async fn summary(cx: &Cx) -> laravel::Result<String> {
    let choices = json!({ "quantity_mode": cx.get("quantity_mode"), "fixed_copies": cx.get("fixed_copies") });
    let plan = plan(cx, &choices).await?;
    if let Some(error) = plan.error {
        return Ok(error);
    }
    let note = match choices["quantity_mode"] == "stock" {
        true => " Stock quantities are rounded down to whole units; zero-stock products are skipped.",
        false => "",
    };

    Ok(format!(
        "{} products · {} barcode labels will print.{note}",
        php::number_format(plan.products as f64, 0),
        php::number_format(plan.labels as f64, 0)
    ))
}

/// Whether any filter of the panel narrows the list.
fn has_filter(cx: &Cx) -> bool {
    let filters = cx.property("tableFilters");
    let filters = filters.as_object().into_iter().flatten();

    filters
        .flat_map(|(_, state)| admin::value::entries(state))
        .any(|(_, value)| !value.blank())
}

/// `ProductResource::getEloquentQuery()->find($id)`.
async fn shown(id: u64, with_trashed: bool) -> laravel::Result<Option<Product>> {
    let query = match with_trashed {
        true => ProductResource.query_with_trashed().await?,
        false => ProductResource.query().await?,
    };

    query.typed::<Product>().filter(Product::id.eq(id)).first().await
}

async fn found(id: Option<u64>, with_trashed: bool) -> laravel::Result<Product> {
    let product = match id {
        Some(id) => shown(id, with_trashed).await?,
        None => None,
    };

    product.ok_or_else(|| laravel::abort(404))
}

/// Documents that name the product still show it, so its history doesn't stop this: it only leaves
/// the catalog and the pickers.
async fn delete(cx: &Cx, id: Option<u64>) -> laravel::Result<()> {
    laravel::abort_unless(allows("isms_products.delete").await?, 403)?;
    let mut product = found(id, false).await?;
    product.trash().await?;
    let context = json!({ "name": product.name, "code": product.sku });
    audit_log::record("product.deleted", &product, context).await?;
    let body = "It no longer appears in the catalog or new-sale pickers. Use the \"Deleted\" filter to recover it.";
    Notification::make()
        .title("Product deleted")
        .body(body.to_owned())
        .success()
        .send(cx);

    Ok(())
}

async fn restore(cx: &Cx, id: Option<u64>) -> laravel::Result<()> {
    laravel::abort_unless(allows("isms_products.delete").await?, 403)?;
    let mut product = found(id, true).await?;
    product.restore().await?;
    let context = json!({ "name": product.name, "code": product.sku });
    audit_log::record("product.restored", &product, context).await?;
    Notification::make().title("Product restored").success().send(cx);

    Ok(())
}

/// A card's quick switch. It's an edit of the product, by the rules of its form.
async fn toggle_tracking(cx: &Cx, id: Option<u64>, field: &str) -> laravel::Result<()> {
    laravel::abort_unless(allows("isms_products.edit").await?, 403)?;
    let label = match field {
        "is_batch_tracked" => "Batch tracking",
        "is_serial_tracked" => "Serial tracking",
        "is_expiry_tracked" => "Expiry tracking",
        _ => return Err(laravel::abort(422)),
    };
    let mut product = found(id, false).await?;
    let warn = |title: String, body: &str| {
        Notification::make()
            .title(title)
            .body(body.to_owned())
            .warning()
            .send(cx);

        Ok(())
    };

    let flags = product.tracking().await?;
    let (batch, serial, expiry) = (flags.is_batch_tracked, flags.is_serial_tracked, flags.is_expiry_tracked);
    if field != "is_batch_tracked" && !batch {
        return warn(
            format!("{label} requires batch tracking"),
            "Enable Batch Tracking first.",
        );
    }
    // The form offers only the shapes that Master Control ticked, and this is no way around it.
    if !tracking::allows_toggling(batch, serial, expiry, field).await? {
        let title = match tracking::is_flexible().await? {
            true => "That tracking type is not offered here",
            false => "Tracking is fixed for this workspace",
        };

        return warn(
            title.to_owned(),
            "Which tracking types products can have is set in Master Control → Inventory.",
        );
    }

    let old = match field {
        "is_batch_tracked" => batch,
        "is_serial_tracked" => serial,
        _ => expiry,
    };
    // Expiry dates belong to batches, so they go off together.
    if field == "is_batch_tracked" && old {
        update!(product {
            is_batch_tracked: false,
            is_expiry_tracked: false,
        })
        .await?;
        let context = json!({
            "name": product.name,
            "code": product.sku,
            "changed": ["is_batch_tracked", "is_expiry_tracked"],
            "changes": {
                "is_batch_tracked": { "from": true, "to": false },
                "is_expiry_tracked": { "from": true, "to": false },
            },
        });
        audit_log::record("product.updated", &product, context).await?;
        Notification::make()
            .title("Batch tracking disabled")
            .body("Expiry tracking was also disabled.".to_owned())
            .success()
            .send(cx);

        return Ok(());
    }

    match field {
        "is_batch_tracked" => update!(product { is_batch_tracked: !old }).await?,
        "is_serial_tracked" => {
            update!(product {
                is_serial_tracked: !old
            })
            .await?
        }
        _ => {
            update!(product {
                is_expiry_tracked: !old
            })
            .await?
        }
    };
    let context = json!({
        "name": product.name,
        "code": product.sku,
        "changed": [field],
        "changes": { field: { "from": old, "to": !old } },
    });
    audit_log::record("product.updated", &product, context).await?;
    let state = if old { "disabled" } else { "enabled" };
    Notification::make()
        .title(format!("{label} {state}"))
        .success()
        .send(cx);

    Ok(())
}
