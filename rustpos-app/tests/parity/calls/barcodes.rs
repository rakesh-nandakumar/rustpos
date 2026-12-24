//! The services that make, read and print barcodes.

use app::models::inventory::BarcodeLabel;
use app::services::{
    barcode_generator, barcode_label_service, barcode_slots, bulk_product_barcode_print, in_house_barcodes,
    opening_stock_service,
};
use app::support::mixed;
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};
use crate::calls::catalogue::{http_exception, product_query};

pub async fn generator(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let size = |index, name, default| args.to::<Option<i64>>(index, name).unwrap_or(default);
    let run = || -> laravel::Result<Value> {
        let text = args.text(0, "value");

        Ok(match method {
            "svg" => value!(barcode_generator::svg(
                &text,
                size(1, "widthFactor", 6),
                size(2, "height", 30)
            )?),
            "svgForReceipt" => {
                value!(barcode_generator::svg_for_receipt(
                    &text,
                    size(1, "widthFactor", 6),
                    size(2, "height", 80)
                )?)
            }
            "svgForPrinter" => {
                let (width, height) = (args.float(1, "maxWidth"), args.float(2, "height"));

                value!(barcode_generator::svg_for_printer(
                    &text,
                    width,
                    height,
                    args.to(3, "dotsPerMm")
                )?)
            }
            "render" => {
                let (format, width, height) = (args.text(1, "format"), args.to(2, "widthFactor"), args.to(3, "height"));
                let rendered = barcode_generator::render(&text, &format, width, height)?;

                value!({
                    "content-type": rendered.content_type,
                    "bytes": String::from_utf8_lossy(&rendered.bytes),
                })
            }
            "png" => {
                let png = barcode_generator::png(&text, size(1, "widthFactor", 6), size(2, "height", 40))?;

                value!(String::from_utf8_lossy(&png))
            }
            _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
        })
    };

    json(run())
}

pub async fn in_house(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let (main, sub, supplier) = (
        || args.to(0, "mainCategoryId"),
        || args.to(1, "subCategoryId"),
        || args.to(2, "supplierId"),
    );

    match method {
        "suggest" => json(in_house_barcodes::suggest(main(), sub(), supplier()).await),
        "issue" => json(in_house_barcodes::issue(main(), sub(), supplier()).await),
        "prefixFor" => json(in_house_barcodes::prefix_for(main(), sub(), supplier()).await),
        "parse" => json(Ok(in_house_barcodes::parse(Some(&mixed::text(args.get(0, "code"))))
            .map(
                |code| value!({ "prefix": code.prefix, "separator": code.separator, "number": code.number }),
            ))),
        "reached" => json(Ok(in_house_barcodes::reached(&args.to::<Vec<i64>>(0, "numbers")))),
        _ => None,
    }
}

pub async fn slots(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let text = |name| args.text(0, name);
    let flag = |index, name| args.to::<Option<bool>>(index, name).unwrap_or(true);

    match method {
        "lookup" => {
            let (supplier_id, room_only, by_name) = (args.to(1, "supplierId"), flag(2, "roomOnly"), flag(3, "byName"));

            json(barcode_slots::lookup(&text("search"), supplier_id, room_only, by_name).await)
        }
        "slots" => json(barcode_slots::slots(&text("prefix")).await),
        "series" => {
            let starts_with = args.to::<Option<String>>(0, "startsWith").unwrap_or_default();

            json(barcode_slots::series(&starts_with).await)
        }
        "isFree" => json(barcode_slots::is_free(&text("code")).await),
        _ => None,
    }
}

pub async fn labels(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "create" => {
            let label = barcode_label_service::create(&args.to(0, "data")).await;

            json(label.map(|label| args::model(&label)))
        }
        "resolve" => json(barcode_label_service::resolve(&args.text(0, "code"), args.to(1, "branchId")).await),
        "markPrinted" => {
            // PHP takes a collection, which a scenario makes with `BarcodeLabel::findMany([ids])`.
            let ids: Vec<u64> = args
                .get(0, "labels")
                .as_array()
                .into_iter()
                .flatten()
                .filter_map(|label| label["key"].as_u64())
                .collect();
            let run = async {
                let labels = find_labels(ids).await?;

                barcode_label_service::mark_printed(&labels).await
            };

            json(run.await)
        }
        _ => None,
    }
}

async fn find_labels(ids: Vec<u64>) -> laravel::Result<Vec<BarcodeLabel>> {
    use app::tenancy::Scoped;

    BarcodeLabel::unscoped().filter(BarcodeLabel::id.is_in(ids)).get().await
}

pub async fn bulk_print(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "plan" {
        return None;
    }
    let copies = args.to::<Option<i64>>(2, "fixedCopies").unwrap_or(1);
    let run = async {
        let products = product_query(args.get(0, "filteredQuery")).await?;

        bulk_product_barcode_print::plan(products, &args.text(1, "mode"), copies).await
    };

    json(run.await)
}

pub async fn opening_stock(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "create" {
        return None;
    }
    let run = async {
        let product = args.model(0, "product").await?;
        let grn = opening_stock_service::create(&product, args.get(1, "data"), args.to(2, "confirmedByUserId")).await?;

        Ok(args::model(&grn))
    };

    json(run.await.map_err(http_exception))
}
