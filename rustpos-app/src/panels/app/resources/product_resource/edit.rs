//! `EditProduct`: one Save for the product, its lots' prices, the lots added to it and its image.

use admin::prelude::*;

use super::{image, lots, shape};
use crate::models::catalog::{Product, ProductAttribute};
use crate::panels::app::concerns::changes;
use crate::services::product_tracking_settings::forced_flags;
use crate::services::{audit_log, product_attribute_sync, vat_settings};
use crate::support::{json, shared};

const AUDITED: [&str; 8] = [
    "name",
    "sku",
    "department_id",
    "main_category_id",
    "sub_category_id",
    "supplier_id",
    "base_unit_id",
    "is_active",
];

/// The relation selects put their choice on the record before PHP reads `originalValues`, so its
/// audit never names one of these as changed.
const ASSOCIATED: [&str; 5] = [
    "department_id",
    "main_category_id",
    "sub_category_id",
    "supplier_id",
    "base_unit_id",
];

/// The page of the resource it's given: Packaging & Add-ons has it too.
pub struct EditProduct(pub &'static dyn Resource);

#[async_trait]
impl Page for EditProduct {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(self.0)
    }

    async fn mutate_form_data_before_fill(&self, cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        let product = cx.record::<Product>();
        // A product is read with the shape that Master Control locks it to.
        if let Some(forced) = forced_flags().await? {
            data["is_batch_tracked"] = forced.is_batch_tracked.into();
            data["is_serial_tracked"] = forced.is_serial_tracked.into();
            data["is_expiry_tracked"] = forced.is_expiry_tracked.into();
        }
        let attributes = ProductAttribute::scoped()
            .await?
            .filter(ProductAttribute::product_id.eq(product.id))
            .order_by(ProductAttribute::sort_order.asc())
            .get()
            .await?;
        data["attributes"] = attributes
            .into_iter()
            .map(|attribute| json!({ "key": attribute.key, "value": attribute.value }))
            .collect();
        // The price of stock without batches is its pool's, which the last GRN wrote.
        let price = lots::unified(&product)
            .await?
            .into_iter()
            .next()
            .and_then(|lot| lot.sale_price);
        data["unified_sale_price"] = json!(price.map(|price| price.to_string()));
        data["lot_rows"] = lots::rows(&product).await?;
        data["new_lots"] = json!([]);

        Ok(data)
    }

    async fn mutate_form_data_before_save(&self, cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        let product = cx.record::<Product>();
        let Some(fields) = data.as_object_mut() else {
            return Ok(data);
        };
        let associated = ASSOCIATED.into_iter().filter(|field| fields.contains_key(*field));
        cx.keep("associated", associated.collect::<Value>());
        cx.keep("attributes", fields.remove("attributes").unwrap_or_default());
        cx.keep("lotRows", fields.remove("lot_rows").unwrap_or_default());
        cx.keep("newLots", fields.remove("new_lots").unwrap_or_default());
        cx.keep("unifiedPrice", fields.remove("unified_sale_price").unwrap_or_default());

        image::apply(cx, fields).await?;
        // The old file goes once the save is done, not before one that then fails.
        let replaced = fields
            .get("image_url")
            .is_some_and(|url| url.as_str() != product.image_url.as_deref());
        if replaced {
            cx.keep("replacedImage", json!(product.image_url));
        }
        // A field that is hidden while VAT is off could still send a value.
        if !vat_settings::enabled().await? {
            fields.insert("vat_rate".to_owned(), json!(0));
        }
        shape::apply_choice(fields);
        shape::apply_locked(fields, false).await?;
        // A form without the tracking leaves it as it is.
        if fields.contains_key("is_batch_tracked") {
            shape::without_batches(fields);
        }

        Ok(data)
    }

    /// A lot that is refused leaves the product as it was too.
    async fn handle_record_update(&self, cx: &Cx, record: &Record, data: &Value) -> laravel::Result<Option<Record>> {
        let new_lots: Vec<Value> = admin::value::entries(&cx.kept("newLots"))
            .into_iter()
            .map(|(_, lot)| lot)
            .filter(|lot| lot.is_object() || lot.is_array())
            .collect();
        let saved = shared::transaction(async |_| {
            let update = admin::registry::model(Product::PHP_CLASS)?.update;
            let saved = update(record.clone(), data.clone()).await?;
            if let Some(product) = saved.model::<Product>() {
                Box::pin(lots::save_rows(cx, &product, &cx.kept("lotRows"))).await?;
                Box::pin(lots::add_new(cx, &product, &new_lots)).await?;
            }

            Ok(saved)
        })
        .await?;

        Ok(Some(saved))
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        let product = cx.record::<Product>();
        product_attribute_sync::apply(&product, &shape::submitted_attributes(&cx.kept("attributes"))).await?;
        image::delete(cx.kept("replacedImage").as_str()).await;
        lots::save_unified_price(cx, &product, json::numeric(&cx.kept("unifiedPrice"))).await?;

        // The table shows what is stored now, and the lots just added are lots.
        cx.set_property("data.lot_rows", lots::rows(&product).await?);
        cx.set_property("data.new_lots", json!([]));

        let associated = cx.kept("associated");
        let associated = associated.as_array().cloned().unwrap_or_default();
        let compared: Vec<&str> = AUDITED
            .into_iter()
            .filter(|field| !associated.iter().any(|name| name == field))
            .collect();
        let (changed, changes) = changes(&cx.kept("originalValues"), &audited(&product), &compared);
        let context = json!({
            "name": product.name,
            "code": product.sku,
            "changed": changed,
            "changes": changes,
        });
        audit_log::record("product.updated", &*product, context).await?;

        Ok(())
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        match method {
            "toggleLotStatus" => {
                let lot_id = arguments.first().and_then(State::id);

                lots::toggle_status(cx, &cx.record::<Product>(), lot_id).await
            }
            _ => Plain(PageKind::EditRecord, self.0).call(cx, method, arguments).await,
        }
    }
}

/// `$this->record->only([..])`.
fn audited(product: &Product) -> Value {
    json!({
        "name": product.name,
        "sku": product.sku,
        "department_id": product.department_id,
        "main_category_id": product.main_category_id,
        "sub_category_id": product.sub_category_id,
        "supplier_id": product.supplier_id,
        "base_unit_id": product.base_unit_id,
        "is_active": product.is_active,
    })
}
