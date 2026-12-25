//! `CreateProduct`: the SKU, the barcode, the product and its opening stock, together or not at all.

use admin::prelude::*;

use super::{image, opening_stock, shape};
use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::services::{
    audit_log, category_sku_service, in_house_barcodes, opening_stock_service, product_attribute_sync,
    product_barcodes, vat_settings,
};
use crate::support::shared;
use crate::tenancy::context;

/// What a run of similar products shares, so that "Create & create another" doesn't ask for it again.
const SHARED: [&str; 12] = [
    "supplier_id",
    "department_id",
    "main_category_id",
    "sub_category_id",
    "base_unit_id",
    "is_active",
    "tracking_profile",
    "is_batch_tracked",
    "is_serial_tracked",
    "is_expiry_tracked",
    "vat_rate",
    "markup_percentage",
];

/// The page of the resource it's given: Packaging & Add-ons has it too.
pub struct CreateProduct(pub &'static dyn Resource);

#[async_trait]
impl Page for CreateProduct {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(self.0)
    }

    async fn before_validate(&self, cx: &Cx) -> laravel::Result<()> {
        if cx.property("data.add_opening_stock").truthy() {
            return laravel::abort_unless(opening_stock::is_allowed().await?, 403);
        }
        // Rows half filled in don't matter while the switch is off.
        cx.set_property("data.opening_stock", json!([]));

        Ok(())
    }

    fn preserve_form_data_when_creating_another(&self, data: &Value) -> Value {
        let data = data.as_object().into_iter().flatten();
        let shared = data.filter(|(name, _)| SHARED.contains(&name.as_str()));

        shared.map(|(name, value)| (name.clone(), value.clone())).collect()
    }

    async fn mutate_form_data_before_create(&self, cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        let Some(fields) = data.as_object_mut() else {
            return Ok(data);
        };
        let has_stock = fields.remove("add_opening_stock").is_some_and(|on| on.truthy());
        let stock = fields.remove("opening_stock").unwrap_or_default();
        if has_stock {
            cx.keep("openingStock", if stock.is_null() { json!({}) } else { stock });
        }
        cx.keep("attributes", fields.remove("attributes").unwrap_or_default());
        image::apply(cx, fields).await?;
        // A field that is hidden while VAT is off could still send a value.
        if !vat_settings::enabled().await? {
            fields.insert("vat_rate".to_owned(), json!(0));
        }
        shape::apply_choice(fields);
        shape::apply_locked(fields, true).await?;
        shape::without_batches(fields);

        Ok(data)
    }

    /// The category stays locked until the product is in, so two quick submits can't both take one
    /// SKU; and a receipt that fails leaves neither the product nor stock.
    async fn handle_record_creation(&self, cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let stock = cx.kept("openingStock");
        let record = shared::transaction(async |_| {
            let mut data = data.clone();
            let main = match data["main_category_id"].id() {
                Some(id) => MainCategory::scoped().await?.find(id).await?,
                None => None,
            };
            let sub = match data["sub_category_id"].id() {
                Some(id) => SubCategory::scoped().await?.find(id).await?,
                None => None,
            };
            let supplier_id = data["supplier_id"].id();
            let sku = category_sku_service::next(sub.as_ref(), main.as_ref()).await?;

            // Every product gets a barcode to scan. Without one of its own it's the next of the series
            // that its category carries, and in a category without a series the SKU, unless a live
            // product has that code already.
            let mut barcode = product_barcodes::normalize(data["barcode"].filled_text().as_deref());
            if barcode.is_none() {
                let (main_id, sub_id) = (main.map(|main| main.id), sub.map(|sub| sub.id));
                barcode = in_house_barcodes::issue(main_id, sub_id, supplier_id).await?;
            }
            if barcode.is_none() {
                barcode = product_barcodes::auto_for(Some(&sku), None).await?;
            }
            data["sku"] = sku.into();
            data["barcode"] = json!(barcode);

            let record = (admin::registry::model(Product::PHP_CLASS)?.create)(data).await?;
            if let Some(product) = record.model::<Product>().filter(|_| !stock.is_null()) {
                let mut stock = match &stock {
                    Value::Object(stock) => stock.clone(),
                    _ => serde_json::Map::new(),
                };
                // It comes from the product's own supplier, if it has one.
                stock.insert("supplier_id".to_owned(), json!(product.supplier_id));
                let user_id = context::current().user_id().unwrap_or_default();
                Box::pin(opening_stock_service::create(&product, &stock.into(), user_id)).await?;
            }

            Ok(record)
        })
        .await?;

        Ok(Some(record))
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        let product = cx.record::<Product>();
        product_attribute_sync::apply(&product, &shape::submitted_attributes(&cx.kept("attributes"))).await?;
        let context = json!({ "name": product.name, "code": product.sku });
        audit_log::record("product.created", &*product, context).await?;

        Ok(())
    }

    async fn created_notification(&self, cx: &Cx) -> laravel::Result<Option<Option<Notification>>> {
        let has_stock = !cx.kept("openingStock").is_null();
        let title = "Product created with opening stock.";

        Ok(has_stock.then(|| Some(Notification::make().success().title(title))))
    }
}
