//! A product's card in the list, and the filters of its panel.

use std::collections::HashMap;

use admin::prelude::*;
use laravel::db::{self, AssertSqlSafe, col};
use laravel::model::Relation;
use laravel::numeric::Decimal;

use super::ProductResource;
use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::models::inventory::StockBatch;
use crate::models::purchasing::Supplier;
use crate::models::{BranchStock, Department};
use crate::panels::app::support::{filters, tenant_url};
use crate::services::product_tracking_settings as tracking;
use crate::support::{exceptions, stored_image};
use crate::tenancy::context;

/// What the card's view shows.
pub async fn data(cx: Cx) -> laravel::Result<Value> {
    let record = cx
        .any_record()
        .ok_or_else(|| exceptions::logic("a card without a product"))?;
    let product = cx.record::<Product>();
    let page = of_the_page(&cx).await?;
    let id = product.id.to_string();

    let flags = product.tracking().await?;
    let (batch, serial, expiry) = (flags.is_batch_tracked, flags.is_serial_tracked, flags.is_expiry_tracked);
    let mut can_flip = serde_json::Map::new();
    for field in ["is_batch_tracked", "is_serial_tracked", "is_expiry_tracked"] {
        let allowed = tracking::allows_toggling(batch, serial, expiry, field).await?;
        can_flip.insert(field.to_owned(), allowed.into());
    }

    let mut shown = record.to_json();
    shown["stock"] = page["stock"][&id].clone();
    shown["lots"] = match &page["lots"][&id] {
        Value::Null => json!([]),
        lots => lots.clone(),
    };
    shown["trashed"] = product.deleted_at.is_some().into();
    shown["is_batch_tracked"] = batch.into();
    shown["is_serial_tracked"] = serial.into();
    shown["is_expiry_tracked"] = expiry.into();

    Ok(json!({
        "record": shown,
        "row_number": cx.row_number(),
        "tenant": context::current().tenant().await?.map(|tenant| json!({ "name": tenant.name })),
        "product_resolve_stored_image_image_url": stored_image::resolve(product.image_url.as_deref()).await?,
        "product_edit_url": ProductResource.url("edit", Some(&record)).await?,
        "barcode_show_url": tenant_url(&format!("/products/{id}/barcode.svg")).await?,
        "can_edit_product": page["can_edit"],
        "can_delete_product": page["can_delete"],
        "product_tracking_settings_allows_toggling": can_flip,
        "product_tracking_settings_is_flexible": tracking::is_flexible().await?,
    }))
}

/// What the cards of one page need, found once for all of them: the stock at the branches that the
/// user sees, and the lots on sale.
async fn of_the_page(cx: &Cx) -> laravel::Result<Value> {
    let kept = cx.kept("productCards");
    if !kept.is_null() {
        return Ok(kept);
    }

    let ids: Vec<u64> = cx.records::<Product>().iter().map(|product| product.id).collect();
    let stock: Vec<(u64, Option<Decimal>)> = BranchStock::scoped()
        .await?
        .filter(BranchStock::product_id.is_in(ids.clone()))
        .group_by(["branch_stock.product_id"])
        .select_column(BranchStock::product_id)
        .select([col("branch_stock.product_id"), col("branch_stock.quantity").sum()])
        .get()
        .await?;
    let stock: serde_json::Map<String, Value> = stock
        .into_iter()
        .map(|(id, stock)| (id.to_string(), json!(stock.map(|stock| stock.to_string()))))
        .collect();
    let mut lots: HashMap<String, Vec<Value>> = HashMap::new();
    for lot in on_sale(ids).await? {
        lots.entry(lot.product_id.to_string()).or_default().push(json!({
            "sale_price": lot.sale_price.map(|price| price.to_string()),
            "batch_cost": lot.batch_cost.map(|cost| cost.to_string()),
        }));
    }
    let page = json!({
        "stock": stock,
        "lots": lots,
        "can_edit": allows("isms_products.edit").await?,
        "can_delete": allows("isms_products.delete").await?,
    });
    cx.keep("productCards", page.clone());

    Ok(page)
}

/// `sellableLots()`: the lots that the products' prices are read from, the newest receipt first.
async fn on_sale(product_ids: Vec<u64>) -> laravel::Result<Vec<StockBatch>> {
    StockBatch::scoped()
        .await?
        .filter(StockBatch::product_id.is_in(product_ids))
        .filter(StockBatch::active().await?)
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)) & StockBatch::sale_price.is_not_null())
        .order_by(StockBatch::created_at.desc())
        .get()
        .await
}

/// The filters in the order of the panel: the two search boxes, what the catalog is organised by, then
/// stock, tracking and state.
pub fn filters() -> Vec<Filter> {
    vec![
        filters::barcode::<Product>(),
        filters::text::<Product>("name", "Name", &["name"], Some("Part of the product name")),
        SelectFilter::make("department")
            .label("Department")
            .options(|_: Cx| async {
                let departments = Department::scoped()
                    .await?
                    .order_by(Department::name.asc())
                    .get()
                    .await?;

                Ok(pairs(departments.into_iter().map(|row| (row.id, row.name))))
            })
            .searchable()
            .query(|cx: Cx, query: Builder<Product>| async move {
                let chosen = cx.data().at("value");
                if chosen.blank() {
                    return Ok(query);
                }
                let of_category = MainCategory::department_id.eq(chosen.id()) & MainCategory::visible().await?;

                Ok(query
                    .filter(Product::department_id.eq(chosen.id()) | Product::main_category.exists_where(of_category)))
            }),
        SelectFilter::make("main_category_id")
            .label("Main Category")
            .relationship("mainCategory", "name")
            .relationship_query::<MainCategory, _>(|_: Cx, query: Builder<MainCategory>| {
                query.filter(MainCategory::is_system.eq(false))
            })
            .searchable(),
        SelectFilter::make("sub_category_id")
            .label("Subcategory")
            .relationship("subCategory", "name")
            .relationship_query::<SubCategory, _>(|_: Cx, query: Builder<SubCategory>| async move {
                let of_the_catalog = MainCategory::is_system.eq(false) & MainCategory::visible().await?;

                Ok(query.filter(SubCategory::main_category.exists_where(of_the_catalog)))
            })
            .searchable(),
        SelectFilter::make("supplier_id")
            .label("Supplier")
            .relationship("supplier", "name")
            .relationship_query::<Supplier, _>(|_: Cx, query: Builder<Supplier>| {
                query.filter(Supplier::deleted_at.is_null())
            })
            .searchable()
            .preload()
            .visible_when(|_: Cx| allows("isms_suppliers.access")),
        SelectFilter::make("base_unit_id")
            .label("Unit")
            .relationship("baseUnit", "name")
            .searchable(),
        SelectFilter::make("stock_level")
            .label("Stock")
            .options(pairs([
                ("in_stock", "In stock"),
                ("low", "Low - at or below the reorder level"),
                ("out", "Out of stock"),
            ]))
            .query(|cx: Cx, query: Builder<Product>| async move {
                with_stock_level(query, &cx.data().at("value").text()).await
            }),
        // When Master Control locks the tracking, every product has one shape.
        SelectFilter::make("tracking")
            .label("Tracking")
            .options(pairs([
                ("batch", "Batch tracked"),
                ("serial", "Serial tracked"),
                ("expiry", "Expiry tracked"),
                ("none", "Not tracked"),
            ]))
            .query(|cx: Cx, query: Builder<Product>| async move {
                with_tracking(query, &cx.data().at("value").text()).await
            })
            .visible_when(|_: Cx| async { Ok(tracking::forced_flags().await?.is_none()) }),
        TernaryFilter::make("is_active").label("Active"),
        TrashedFilter::make(),
    ]
}

/// By what the branches that the user sees hold in total, which is what the card shows.
async fn with_stock_level(query: Builder<Product>, level: &str) -> laravel::Result<Builder<Product>> {
    let total = BranchStock::scoped()
        .await?
        .filter(col("branch_stock.product_id").eq(col("products.id")))
        .select_column(BranchStock::quantity)
        .select([db::expr(db::raw!("COALESCE(SUM(branch_stock.quantity), 0)"))]);
    let total = db::expr(total);

    Ok(match level {
        "in_stock" => query.filter(total.gt(0)),
        "out" => query.filter(total.le(0)),
        "low" => query
            .filter(col("products.reorder_level").gt(0))
            .filter(total.le(col("products.reorder_level"))),
        _ => query,
    })
}

async fn with_tracking(query: Builder<Product>, kind: &str) -> laravel::Result<Builder<Product>> {
    let (flag, is_on) = match kind {
        "batch" => ("is_batch_tracked", true),
        "serial" => ("is_serial_tracked", true),
        "expiry" => ("is_expiry_tracked", true),
        "none" => ("is_batch_tracked", false),
        _ => return Ok(query),
    };
    let flag = tracking::sql_flag(&format!("products.{flag}"), flag).await?;

    Ok(query.filter(db::expr(db::raw!(AssertSqlSafe(flag))).eq(is_on)))
}
