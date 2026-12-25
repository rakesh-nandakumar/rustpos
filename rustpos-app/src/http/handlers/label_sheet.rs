//! The label sheets: `App\Http\Controllers\BarcodeLabelPrintController`.
//!
//! Also ports `App\Http\Controllers\ProductBarcodePrintController` and `App\Http\Controllers\GrnBarcodePrintController`.

use std::collections::BTreeMap;

use admin::record::Record;
use admin::resource::allows;
use admin::table::load_relations;
use laravel::db::col;
use laravel::prelude::*;
use laravel::view::Html;
use serde_json::{Map, Value, json};

use super::print::{flag, key, query};
use crate::models::catalog::{MainCategory, Product};
use crate::models::inventory::{BarcodeLabel, Grn, GrnItem, StockBatch};
use crate::services::{
    barcode_generator, barcode_label_service, batch_service, bulk_product_barcode_print, label_print,
    product_print_label::ProductPrintLabel,
};
use crate::support::php;
use crate::tenancy::{Scoped, context};

/// Guards the address against a hand-typed list of ids that would time out.
const MAX_LABELS: usize = 500;

struct Run {
    size: &'static label_print::LabelSize,
    copies: i64,
    ids: Vec<u64>,
}

/// `BarcodeLabelPrintController::parse()`.
fn run(query: &BTreeMap<String, String>) -> laravel::Result<Run> {
    let size = query
        .get("size")
        .and_then(|size| label_print::size(size))
        .or_abort(404)?;
    let mut ids: Vec<u64> = Vec::new();
    for text in query.get("ids").map_or("", String::as_str).split(',') {
        let id = php::int(text.trim()).max(0) as u64;
        if id != 0 && !ids.contains(&id) {
            ids.push(id);
        }
    }
    ids.truncate(MAX_LABELS);
    if ids.is_empty() {
        laravel::abort!(404, "No labels to print.");
    }
    let copies = query.get("copies").map_or(1, |copies| php::int(copies));

    Ok(Run {
        size,
        copies: label_print::clamp_copies(copies),
        ids,
    })
}

/// A list of values that goes with the ids, one each.
fn each_of<'a>(
    query: &'a BTreeMap<String, String>,
    name: &str,
    ids: &[u64],
    refusal: &'static str,
) -> laravel::Result<Vec<(u64, &'a str)>> {
    let values: Vec<&str> = query.get(name).map_or("", String::as_str).split(',').collect();
    if values.len() != ids.len() {
        laravel::abort!(404, refusal);
    }

    Ok(ids.iter().copied().zip(values.into_iter().map(str::trim)).collect())
}

/// `ctype_digit` and `(int)`.
fn count(text: &str) -> Option<i64> {
    let is_digits = !text.is_empty() && text.bytes().all(|byte| byte.is_ascii_digit());

    is_digits.then(|| php::int(text))
}

/// What a sheet prints, by the labels' own ids.
#[derive(Default)]
struct Sheet {
    labels: Vec<Value>,
    prices: Map<String, Value>,
    costs: Map<String, Value>,
    /// Each label's own number of copies, when the run has them.
    counts: Option<Map<String, Value>>,
}

/// `BarcodeLabelPrintController::sheet()`: the one place that puts a print run together.
async fn sheet(sheet: Sheet, size: &label_print::LabelSize, copies: i64, show_price: bool) -> laravel::Result<Html> {
    let mut svg_by_code = Map::new();
    for label in &sheet.labels {
        let code = label["code"].as_str().unwrap_or_default();
        if svg_by_code.contains_key(code) {
            continue;
        }
        let svg = match size.dots_per_mm {
            Some(dots) => barcode_generator::svg_for_printer(code, size.barcode_width, size.barcode_height, dots)?,
            None => barcode_generator::svg(code, 6, 30)?,
        };
        svg_by_code.insert(code.to_owned(), svg.into());
    }
    let mut stock = json!({
        "width": size.width,
        "height": size.height,
        "label": size.label,
        "barcode_width": size.barcode_width,
        "barcode_height": size.barcode_height,
    });
    if let Some((width, height)) = size.page {
        stock["page_width"] = json!(width);
        stock["page_height"] = json!(height);
    }
    if let Some(dots) = size.dots_per_mm {
        stock["dots_per_mm"] = json!(dots);
    }

    let view = laravel::view::view(
        "barcode-labels.print".to_owned(),
        json!({
            "labels": sheet.labels,
            "copies": copies,
            "copies_by_label_id": sheet.counts,
            "size": stock,
            "size_key": size.key,
            "currency": context::current().currency_symbol().await?,
            "show_price": show_price,
            "svg_by_code": svg_by_code,
            "price_by_label_id": sheet.prices,
            "cost_by_label_id": sheet.costs,
        }),
    );

    Ok(Html::raw(view.render()?.into_string()))
}

fn product_label(product: Product) -> Value {
    let label = ProductPrintLabel::new(product);

    json!({
        "id": label.id,
        "code": label.code,
        "display_name": label.display_name(),
        "serial": null,
        "batch": null,
        "branch": null,
    })
}

/// The labels of the Barcode Labels screen.
pub async fn labels(request: Request) -> laravel::Result<Html> {
    if !allows("inventory_barcode_labels.print").await? {
        laravel::abort!(403);
    }
    let query = query(&request);
    let run = run(&query)?;

    let labels = BarcodeLabel::scoped()
        .await?
        .filter(BarcodeLabel::id.is_in(run.ids))
        .order_by(BarcodeLabel::code)
        .get()
        .await?;
    let labels: Vec<BarcodeLabel> = labels.into_iter().collect();
    if labels.is_empty() {
        laravel::abort!(404, "No labels to print.");
    }
    barcode_label_service::mark_printed(&labels).await?;

    let mut records: Vec<Record> = labels.iter().cloned().map(Record::new).collect();
    load_relations(&mut records, &["product.baseUnit", "batch", "serial", "unit", "branch"]).await?;

    let mut shown = Sheet::default();
    for (label, record) in labels.iter().zip(&records) {
        let mut data = record.to_json();
        let product = record.related("product").and_then(|related| match related {
            admin::record::Related::One(Some(product)) => product.model::<Product>(),
            _ => None,
        });
        let batch = record.related("batch").and_then(|related| match related {
            admin::record::Related::One(Some(batch)) => batch.model::<StockBatch>(),
            _ => None,
        });
        // The lot that an untracked product sells from.
        let unified = match (&product, label.branch_id) {
            (Some(product), Some(branch)) if !product.is_batch_tracked => {
                batch_service::unified_batch_for(product.id, branch).await?
            }
            _ => None,
        };
        let base = php::float(label.base_quantity.clone());
        let id = label.id.to_string();

        let price = batch
            .as_ref()
            .and_then(|batch| batch.sale_price.clone())
            .or_else(|| unified.as_ref().and_then(|batch| batch.sale_price.clone()));
        shown
            .prices
            .insert(id.clone(), json!(price.map(|price| php::float(price) * base)));

        let label_price = product.as_ref().and_then(|product| product.label_price.clone());
        let cost = label_price.or_else(|| {
            batch
                .as_ref()
                .and_then(|batch| batch.batch_cost.clone())
                .or_else(|| unified.as_ref().and_then(|batch| batch.batch_cost.clone()))
                .or_else(|| {
                    product
                        .as_ref()
                        .and_then(|product| product.default_supplier_price.clone())
                })
        });
        shown.costs.insert(id, json!(cost.map(|cost| php::float(cost) * base)));

        data["display_name"] = json!(
            label
                .label_name
                .clone()
                .filter(|name| !php::empty(Some(name)))
                .or_else(|| product.as_ref().map(|product| product.name.clone()))
                .unwrap_or_default()
        );
        shown.labels.push(data);
    }

    sheet(shown, run.size, run.copies, flag(&query, "show_price", true)).await
}

/// The labels of the products list.
pub async fn products(request: Request) -> laravel::Result<Html> {
    if !allows("isms_products.access").await? {
        laravel::abort!(403);
    }
    let query = query(&request);
    let run = run(&query)?;

    let counts = match query.contains_key("counts") {
        true => {
            let mut counts = BTreeMap::new();
            for (id, text) in each_of(&query, "counts", &run.ids, "Invalid label counts.")? {
                match count(text) {
                    Some(count) if (1..=label_print::MAX_COPIES).contains(&count) => counts.insert(id, count),
                    _ => laravel::abort!(404, "Invalid label counts."),
                };
            }
            if counts.values().sum::<i64>() > bulk_product_barcode_print::MAX_TOTAL_LABELS {
                laravel::abort!(404, "Too many labels.");
            }
            Some(counts)
        }
        false => None,
    };

    // The products list's own query: Packaging & Add-ons left out.
    let mut products = Product::scoped().await?;
    if let Some(packaging) = MainCategory::packaging().await? {
        products = products.filter(col("main_category_id").ne(packaging.id));
    }
    let products: Vec<Product> = products
        .filter(Product::id.is_in(run.ids.clone()))
        .order_by(Product::name)
        .get()
        .await?
        .into_iter()
        .filter(ProductPrintLabel::is_printable)
        .collect();
    if products.is_empty() {
        laravel::abort!(404, "No products to print.");
    }
    let total = counts
        .as_ref()
        .map_or(products.len() as i64 * run.copies, |counts| counts.values().sum());
    if total > bulk_product_barcode_print::MAX_TOTAL_LABELS {
        laravel::abort!(404, "Too many labels.");
    }
    // A bulk preview must be exactly the confirmed run.
    if counts.is_some() && products.len() != run.ids.len() {
        laravel::abort!(
            404,
            "The product selection changed. Review the filtered list and try again."
        );
    }

    let mut records: Vec<Record> = products.iter().cloned().map(Record::new).collect();
    load_relations(&mut records, &["supplierPrice"]).await?;

    let mut shown = Sheet {
        counts: counts.map(|counts| {
            counts
                .into_iter()
                .map(|(id, count)| (id.to_string(), json!(count)))
                .collect()
        }),
        ..Sheet::default()
    };
    for (product, record) in products.into_iter().zip(records) {
        let lot = newest_priced_lot(product.id).await?;
        let supplier_sale_price = record.get("supplierPrice.sale_price");
        let id = product.id.to_string();

        let price = product
            .label_price
            .clone()
            .or_else(|| lot.as_ref().and_then(|lot| lot.sale_price.clone()))
            .map(php::float)
            .or_else(|| {
                supplier_sale_price
                    .as_str()
                    .map(php::float_from_str)
                    .or_else(|| supplier_sale_price.as_f64())
            })
            .or_else(|| product.default_selling_price.clone().map(php::float));
        shown.prices.insert(id.clone(), json!(price));

        let cost = product.label_price.clone().or_else(|| {
            lot.as_ref()
                .and_then(|lot| lot.batch_cost.clone())
                .or_else(|| product.default_supplier_price.clone())
        });
        shown.costs.insert(id, json!(cost.map(php::float)));
        shown.labels.push(product_label(product));
    }

    sheet(shown, run.size, run.copies, flag(&query, "show_price", true)).await
}

/// The newest lot with stock and a cost or a selling price.
async fn newest_priced_lot(product_id: u64) -> laravel::Result<Option<StockBatch>> {
    Ok(StockBatch::scoped()
        .await?
        .filter(StockBatch::product_id.eq(product_id))
        .filter(StockBatch::active().await?)
        .filter(col("available_quantity").gt(0))
        .filter(col("batch_cost").is_not_null() | col("sale_price").is_not_null())
        .order_by(StockBatch::created_at.desc())
        .first()
        .await?)
}

/// The labels of what a GRN received.
pub async fn grn(request: Request) -> laravel::Result<Html> {
    let grn = Grn::scoped().await?.find(key(&request, "grn")).await?;
    let grn = grn.ok_or_else(|| laravel::abort_with(404, "GRN not found."))?;
    if !allows("isms_grn.view").await? {
        laravel::abort!(403, "Permission denied.");
    }
    let query = query(&request);
    let run = run(&query)?;
    let mode = query.get("quantity_mode").map_or("grn", String::as_str);
    if !["grn", "one", "fixed", "custom"].contains(&mode) {
        laravel::abort!(404, "Invalid quantity mode.");
    }

    let mut label_prices = BTreeMap::new();
    if query.contains_key("label_prices") {
        for (id, text) in each_of(&query, "label_prices", &run.ids, "Invalid label prices.")? {
            if !php::is_numeric(text) || php::float_from_str(text) < 0.0 {
                laravel::abort!(404, "Invalid label prices.");
            }
            label_prices.insert(id, php::float_from_str(text));
        }
    }

    let items = GrnItem::scoped()
        .await?
        .filter(GrnItem::grn_id.eq(grn.id))
        .filter(GrnItem::id.is_in(run.ids.clone()))
        .order_by(GrnItem::id)
        .get()
        .await?;
    let items: Vec<GrnItem> = items.into_iter().collect();

    let counts: Option<BTreeMap<u64, i64>> = match mode {
        "fixed" => Some(run.ids.iter().map(|id| (*id, run.copies)).collect()),
        "grn" => Some(
            items
                .iter()
                .map(|item| (item.id, php::float(item.quantity.clone()) as i64))
                .collect(),
        ),
        "custom" => {
            let mut counts = BTreeMap::new();
            for (id, text) in each_of(&query, "counts", &run.ids, "Invalid label counts.")? {
                let Some(count) = count(text) else {
                    laravel::abort!(404, "Invalid label counts.");
                };
                counts.insert(id, count);
            }
            Some(counts)
        }
        _ => None,
    };

    // A product in the bin still has its labels: `product()` is `withTrashed()`.
    let mut printed: Vec<(GrnItem, Product)> = Vec::new();
    for item in items {
        let product = match item.product_id {
            Some(id) => Product::with_trashed().await?.find(id).await?,
            None => None,
        };
        if let Some(product) = product.filter(ProductPrintLabel::is_printable) {
            printed.push((item, product));
        }
    }
    if printed.is_empty() {
        laravel::abort!(404, "No items to print.");
    }

    let counts_by_product = counts.map(|counts| {
        printed
            .iter()
            .map(|(item, product)| (product.id.to_string(), counts.get(&item.id).copied().unwrap_or(0)))
            .collect::<BTreeMap<String, i64>>()
    });
    let total = counts_by_product
        .as_ref()
        .map_or(printed.len() as i64 * run.copies, |counts| counts.values().sum());
    if total > 1000 {
        laravel::abort!(404, "Too many labels.");
    }

    let mut shown = Sheet {
        counts: counts_by_product.map(|counts| counts.into_iter().map(|(id, count)| (id, json!(count))).collect()),
        ..Sheet::default()
    };
    for (item, mut product) in printed {
        let id = product.id.to_string();
        let price = item
            .sale_price
            .clone()
            .or_else(|| product.default_selling_price.clone());
        shown.prices.insert(id.clone(), json!(price.map(php::float)));

        let cost = match label_prices.get(&item.id).copied().filter(|price| *price > 0.0) {
            // The price typed in the print window becomes the product's label price.
            Some(price) => {
                // Through the product's own update, for its hooks and audit entry.
                let update = admin::registry::model(Product::PHP_CLASS)?.update;
                update(Record::new(product.clone()), json!({ "label_price": price })).await?;
                product.label_price = Some(php::decimal(price)?);
                Some(price)
            }
            None => product
                .label_price
                .clone()
                .or_else(|| item.unit_cost.clone())
                .or_else(|| product.default_supplier_price.clone())
                .map(php::float),
        };
        shown.costs.insert(id, json!(cost));
        shown.labels.push(product_label(product));
    }

    sheet(shown, run.size, run.copies, flag(&query, "show_price", true)).await
}
