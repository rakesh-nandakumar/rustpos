//! The catalogue's smaller services and support classes.

use app::models::catalog::{MainCategory, Product, SubCategory};
use app::models::inventory::Grn;
use app::models::purchasing::{PurchaseOrder, Supplier};
use app::services::supplier_service::SupplierReference;
use app::services::{
    bundle_service, category_sku_service, line_category, lot_pricing, lot_pricing_service, product_attribute_sync,
    product_search, sort_code_generator, supplier_products, supplier_service, unit_conversion_service,
};
use app::support::pricing::PriceLevels;
use app::support::{exceptions, mixed};
use app::tenancy::Scoped;
use laravel::db::Builder;
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

fn no_adapter(method: &str) -> laravel::Error {
    laravel::Error::msg(format!("{method} has no adapter"))
}

pub async fn price_levels(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let number = |index, name| mixed::numeric(args.get(index, name));

    json(Ok(match method {
        "minimumPrice" => value!(PriceLevels::minimum_price(number(0, "cost"), number(1, "markup"))),
        "markup" => value!(PriceLevels::markup(number(0, "markup"))),
        "resolve" => value!(PriceLevels::resolve(
            number(0, "selling"),
            number(1, "cost"),
            number(2, "markup"),
            number(3, "limit"),
            args.float(4, "cashierShare"),
            number(5, "minimum"),
        )),
        _ => return None,
    }))
}

pub async fn lot_pricing(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "latest" => json(lot_pricing::latest(args.to(0, "productId"), args.to(1, "branchId")).await),
        _ => None,
    }
}

pub async fn lot_pricing_service(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "update" {
        return None;
    }
    let update = async {
        let lot = args.model(0, "lot").await?;
        let (cost, price) = (args.get(1, "cost"), args.get(2, "sellingPrice"));
        // PHP's `false`, which a scenario must name: the price isn't on the form.
        let given = |index, name| Some(args.get(index, name)).filter(|value| **value != false);

        lot_pricing_service::update(
            &lot,
            cost,
            price,
            args.to::<Option<bool>>(3, "fromProduct").unwrap_or(false),
            given(4, "discountLimit"),
            given(5, "minimum"),
        )
        .await
    };

    json(update.await.map_err(http_exception))
}

/// `abort(403)`, as PHP's exception.
pub fn http_exception(error: laravel::Error) -> laravel::Error {
    if error.status() == 403 {
        let message = error.to_string();
        let message = if message == "This action is unauthorized." || message == "Forbidden" {
            String::new()
        } else {
            message
        };

        return exceptions::exception("Symfony\\Component\\HttpKernel\\Exception\\HttpException", message);
    }

    error
}

pub async fn unit_conversion(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let run = async {
        let product = args.model(0, "product").await?;

        Ok(match method {
            "toBaseUnit" => {
                let (unit_id, quantity) = (args.to(1, "unitId"), args.float(2, "quantity"));

                value!(unit_conversion_service::to_base_unit(&product, unit_id, quantity).await?)
            }
            "defaultSaleUnit" => {
                let unit = unit_conversion_service::default_sale_unit(&product).await?;

                unit.as_ref().map_or(Value::Null, args::model)
            }
            _ => return Err(no_adapter(method)),
        })
    };

    json(run.await)
}

pub async fn bundle_service(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let run = async {
        let bundle = args.model(0, "bundle").await?;
        let negative = |index| args.to::<Option<bool>>(index, "allowNegativeStock").unwrap_or(false);

        Ok(match method {
            "expand" => {
                let (qty, branch_id) = (args.float(1, "qty"), args.to(2, "branchId"));

                value!(bundle_service::expand(&bundle, qty, branch_id, negative(3)).await?)
            }
            "componentsRetailTotal" => {
                value!(bundle_service::components_retail_total(&bundle, args.to(1, "branchId"), negative(2)).await?)
            }
            "validateStock" => {
                let (branch_id, qty) = (args.to(1, "branchId"), args.float(2, "qty"));

                value!(bundle_service::validate_stock(&bundle, branch_id, qty, negative(3)).await?)
            }
            _ => return Err(no_adapter(method)),
        })
    };

    json(run.await)
}

pub async fn category_sku_service(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let run = async {
        let sub: Option<SubCategory> = args.optional_model(0, "sub").await?;
        let main: Option<MainCategory> = args.optional_model(1, "main").await?;

        match method {
            "next" => category_sku_service::next(sub.as_ref(), main.as_ref()).await,
            "preview" => category_sku_service::preview(sub.as_ref(), main.as_ref()).await,
            _ => Err(no_adapter(method)),
        }
    };

    json(run.await)
}

pub async fn supplier_products(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let run = async {
        if method == "inCategory" {
            let (department, main, sub) = (
                args.to(0, "departmentId"),
                args.to(1, "mainCategoryId"),
                args.to(2, "subCategoryId"),
            );

            return products_of(supplier_products::in_category(department, main, sub).await?).await;
        }
        let supplier = args.model(0, "supplier").await?;
        // PHP leaves out what isn't a positive number.
        let ids: Vec<u64> = args
            .get(1, "productIds")
            .as_array()
            .into_iter()
            .flatten()
            .filter_map(mixed::id)
            .collect();

        Ok(match method {
            "assign" => value!(supplier_products::assign(&supplier, &ids, args.to(2, "move")).await?),
            "remove" => value!(supplier_products::remove(&supplier, &ids).await?),
            _ => return Err(no_adapter(method)),
        })
    };

    json(run.await)
}

/// A query on products that a scenario hands to a later step. The scenario masks it, because PHP
/// records the builder itself; here it's the ids of its rows.
pub async fn products_of(query: Builder<Product>) -> laravel::Result<Value> {
    Ok(value!({ "$products": query.pluck(Product::id).await? }))
}

/// The query that [`products_of`] stands for.
pub async fn product_query(value: &Value) -> laravel::Result<Builder<Product>> {
    let ids: Vec<u64> = serde_json::from_value(value["$products"].clone())?;

    Ok(Product::scoped().await?.filter(Product::id.is_in(ids)))
}

pub async fn supplier_service(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let run = async {
        let mut supplier: Supplier = args.model(0, "supplier").await?;
        let amount = || args.float(1, "amount");
        let text = |index, name| args.to::<Option<String>>(index, name);

        Ok(match method {
            "debit" => {
                let (reference, note) = (supplier_reference(args).await?, text(3, "note"));

                args::model(&supplier_service::debit(&supplier, amount(), reference, note.as_deref()).await?)
            }
            "credit" => {
                let (reference, note) = (supplier_reference(args).await?, text(3, "note"));

                args::model(&supplier_service::credit(&supplier, amount(), reference, note.as_deref()).await?)
            }
            "reduceOwing" => {
                let (reason, other) = (args.text(2, "reason"), text(3, "otherReason"));

                args::model(&supplier_service::reduce_owing(&supplier, amount(), &reason, other.as_deref()).await?)
            }
            "setOpeningBalance" => {
                let kind = text(2, "type").unwrap_or_else(|| "debit".to_owned());

                value!(supplier_service::set_opening_balance(&supplier, amount(), &kind).await?)
            }
            "isOverLimit" => value!(supplier_service::is_over_limit(
                &supplier,
                args.float(1, "additionalAmount")
            )),
            "blacklist" => value!(supplier_service::blacklist(&mut supplier, &args.text(1, "reason")).await?),
            "unblacklist" => value!(supplier_service::unblacklist(&mut supplier).await?),
            _ => return Err(no_adapter(method)),
        })
    };

    json(run.await)
}

async fn supplier_reference(args: &Args) -> laravel::Result<SupplierReference> {
    Ok(match args.get(2, "reference")["$model"].as_str() {
        None => SupplierReference::NONE,
        Some(Grn::PHP_CLASS) => (&args.model::<Grn>(2, "reference").await?).into(),
        Some(PurchaseOrder::PHP_CLASS) => (&args.model::<PurchaseOrder>(2, "reference").await?).into(),
        Some(class) => return Err(laravel::Error::msg(format!("{class} has no adapter"))),
    })
}

pub async fn line_category(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let from = if method == "resolve" { 0 } else { 1 };
    let (main, sub) = (args.get(from, "mainCategoryId"), args.get(from + 1, "subCategoryId"));

    match method {
        "resolve" => json(line_category::resolve(main, sub).await),
        "forLine" => json(line_category::for_line(args.to(0, "isUnlisted"), main, sub).await),
        "columns" => json(line_category::columns(args.to(0, "isUnlisted"), main, sub).await),
        _ => None,
    }
}

pub async fn product_attribute_sync(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "apply" {
        return None;
    }
    let run = async {
        let attributes: Vec<_> = args.to(1, "attributes");

        product_attribute_sync::apply(&args.model(0, "product").await?, &attributes).await
    };

    json(run.await)
}

pub async fn sort_code_generator(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "generate" {
        return None;
    }
    let (name, default) = (args.text(1, "name"), args.text(2, "default"));

    json(match args.text(0, "modelClass").as_str() {
        MainCategory::PHP_CLASS => sort_code_generator::generate::<MainCategory>(&name, &default).await,
        SubCategory::PHP_CLASS => sort_code_generator::generate::<SubCategory>(&name, &default).await,
        class => Err(laravel::Error::msg(format!("{class} has no adapter"))),
    })
}

pub async fn product_search(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let run = async {
        let query = product_query(args.get(0, "query")).await?;
        let search = args.text(1, "search");
        let title = args
            .to::<Option<String>>(2, "titleAttribute")
            .unwrap_or_else(|| "name".to_owned());
        let columns: Option<Vec<String>> = args.to(3, "columns");
        let columns: Vec<&str> = match &columns {
            Some(columns) => columns.iter().map(String::as_str).collect(),
            None => product_search::COLUMNS.to_vec(),
        };

        match method {
            "optionsFor" => {
                let key = args
                    .to::<Option<String>>(4, "keyName")
                    .unwrap_or_else(|| "id".to_owned());
                let limit = args.to::<Option<u64>>(5, "limit").unwrap_or(product_search::LIMIT);
                let options = product_search::options_for(query, &search, &title, &columns, &key, limit).await?;
                let options: serde_json::Map<_, _> = options
                    .into_iter()
                    .map(|(key, title)| (key.to_string(), title.into()))
                    .collect();

                Ok(options.into())
            }
            "applyRankedSearch" => {
                products_of(product_search::apply_ranked_search(query, &search, &title, &columns)?).await
            }
            "applyRankedOrder" => {
                products_of(product_search::apply_ranked_order(query, &search, &title, &columns)?).await
            }
            _ => Err(no_adapter(method)),
        }
    };

    json(run.await)
}
