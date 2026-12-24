use std::collections::BTreeMap;

use app::models::catalog::Product;
use app::services::product_barcodes;
use app::services::supplier_pricing as service;
use app::support::mixed;
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(run(method, args).await)
}

async fn run(method: &str, args: &Args) -> laravel::Result<Value> {
    let optional_product = || args.optional_model::<Product>(0, "product");

    Ok(match method {
        "listsFor" => {
            let lists = service::lists_for(&args.to::<Vec<u64>>(0, "productIds"), args.to(1, "supplierId")).await?;
            let lists: BTreeMap<u64, Value> = lists.iter().map(|(id, list)| (*id, args::model(list))).collect();

            value!(lists)
        }
        "cashierLimit" => {
            let kind = match args.get(2, "maxDiscountType") {
                Value::Null => Some("fixed".to_owned()),
                kind => Some(mixed::text(kind)),
            };
            let (price, discount) = (args.get(0, "salePrice"), args.get(1, "maxDiscount"));

            value!(service::cashier_limit(
                mixed::numeric(price),
                mixed::numeric(discount),
                kind.as_deref()
            ))
        }
        "formState" => value!(service::form_state(optional_product().await?.as_ref()).await?),
        "errors" => value!(service::errors(&fields(args.get(0, "state"))?)),
        "sync" => {
            let state = fields(args.get(1, "state"))?;
            let mut product = args.model(0, "product").await?;
            match args.to::<Option<bool>>(2, "mirrorToProduct") {
                Some(mirror) => service::sync_with(&mut product, &state, mirror).await?,
                None => service::sync(&mut product, &state).await?,
            }

            Value::Null
        }
        "defaultsState" => value!(service::defaults_state(optional_product().await?.as_ref()).await?),
        "defaultsErrors" => value!(service::defaults_errors(&fields(args.get(0, "state"))?)),
        "mirrorDefaults" => value!(service::mirror_defaults(&args.model(0, "product").await?).await?),
        "recordReceipt" => {
            let supplier_price = mixed::numeric(args.get(1, "supplierPrice"));
            let selling_price = mixed::numeric(args.get(2, "sellingPrice"));

            value!(service::record_receipt(args.to(0, "productId"), supplier_price, selling_price).await?)
        }
        "lastCost" => value!(service::last_cost(optional_product().await?.as_ref(), args.to(1, "supplierId")).await?),
        "prefill" => {
            let product_ids: Vec<u64> = args.to(0, "productIds");

            value!(service::prefill(&product_ids, args.to(1, "supplierId"), args.to(2, "branchId")).await?)
        }
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}

/// PHP takes anything that isn't an array as no fields.
fn fields<T: serde::de::DeserializeOwned + Default>(state: &Value) -> laravel::Result<T> {
    Ok(if state.is_object() {
        serde_json::from_value(state.clone())?
    } else {
        T::default()
    })
}

pub async fn product_barcodes(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(run_barcodes(method, args).await)
}

async fn run_barcodes(method: &str, args: &Args) -> laravel::Result<Value> {
    Ok(match method {
        "normalize" => value!(product_barcodes::normalize(Some(&mixed::text(args.get(0, "code"))))),
        "holder" => product_barcodes::holder(
            &args.text(0, "code"),
            args.to(1, "exceptProductId"),
            args.to(2, "tenantId"),
        )
        .await?
        .as_ref()
        .map_or(Value::Null, args::model),
        "releaseFromDeleted" => {
            let code = args.text(0, "code");

            value!(
                product_barcodes::release_from_deleted(&code, args.to(1, "exceptProductId"), args.to(2, "tenantId"))
                    .await?
            )
        }
        "autoFor" => {
            let sku: Option<String> = args.to(0, "sku");

            value!(product_barcodes::auto_for(sku.as_deref(), args.to(1, "tenantId")).await?)
        }
        "conflictMessage" => {
            let holder = args.model(0, "holder").await?;

            value!(product_barcodes::conflict_message(&holder, &args.text(1, "code")).await?)
        }
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}
