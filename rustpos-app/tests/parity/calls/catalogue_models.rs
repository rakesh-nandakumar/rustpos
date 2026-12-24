//! The catalogue's models: `Model::create([..])` and their static methods as a step, and their other
//! methods through the container, as in `model_methods`.

use app::models::catalog::{
    BundleItem, MainCategory, Product, ProductBundle, ProductSupplier, ProductUnit, SubCategory, UnlistedItemCode,
};
use app::models::inventory::BarcodeLabel;
use app::models::lookups::UnitOfMeasure;
use app::support::mixed;
use app::support::pricing::PriceLevels;
use app::tenancy::Scoped;
use app::tenancy::soft_deletes::SoftDeletes;
use laravel::db::col;
use laravel::model::{Column, CreateBuilder, Model, UpdateBuilder};
use laravel::numeric::Decimal;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json as value};

use super::json;
use crate::args::{self, Args};
use crate::calls::catalogue::products_of;

/// An attribute as the column's type. PHP takes a number for a decimal, and 1 for true.
trait Attribute: Sized {
    fn read(value: &Value) -> Self;
}

macro_rules! attribute {
    ($($type:ty),*) => { $(
        impl Attribute for $type {
            fn read(value: &Value) -> Self {
                serde_json::from_value(value.clone()).unwrap_or_else(|error| panic!("{value}: {error}"))
            }
        }
    )* };
}

attribute!(
    u64,
    u32,
    u16,
    i32,
    i64,
    bool,
    String,
    laravel::time::civil::Date,
    laravel::time::civil::DateTime
);

impl Attribute for Decimal {
    fn read(value: &Value) -> Self {
        let text = value.as_str().map_or_else(|| value.to_string(), str::to_owned);

        text.parse().unwrap_or_else(|_| panic!("{value} is no decimal"))
    }
}

impl<T: Attribute> Attribute for Option<T> {
    fn read(value: &Value) -> Self {
        (!value.is_null()).then(|| T::read(value))
    }
}

fn read<M, T: Attribute>(_: Column<M, T>, value: &Value) -> T {
    T::read(value)
}

/// A model that a scenario creates or updates, by the columns it may set.
trait Fillable: Scoped + Model<Key = u64> {
    fn draft(builder: CreateBuilder<Self>, attributes: &Map<String, Value>) -> CreateBuilder<Self>;

    fn change<'a>(builder: UpdateBuilder<'a, Self>, attributes: &Map<String, Value>) -> UpdateBuilder<'a, Self>;
}

macro_rules! fillable {
    ($($model:ident: $($column:ident)*;)*) => { $(
        impl Fillable for $model {
            fn draft(mut builder: CreateBuilder<Self>, attributes: &Map<String, Value>) -> CreateBuilder<Self> {
                known(attributes, &[$(stringify!($column)),*]);
                $(if let Some(value) = attributes.get(stringify!($column)) {
                    builder = builder.set($model::$column, read($model::$column, value));
                })*

                builder
            }

            fn change<'a>(
                mut builder: UpdateBuilder<'a, Self>,
                attributes: &Map<String, Value>,
            ) -> UpdateBuilder<'a, Self> {
                known(attributes, &[$(stringify!($column)),*]);
                $(if let Some(value) = attributes.get(stringify!($column)) {
                    builder = builder.set($model::$column, read($model::$column, value));
                })*

                builder
            }
        }
    )* };
}

fillable! {
    Product: uuid name sku barcode supplier_id main_category_id sub_category_id department_id base_unit_id is_active
        is_batch_tracked is_serial_tracked is_expiry_tracked default_supplier_price default_selling_price max_discount
        max_discount_type;
    ProductSupplier: product_id supplier_id supplier_price sale_price max_discount max_discount_type;
    ProductUnit: uuid product_id unit_id conversion_factor is_default_sale_unit barcode sale_price;
    ProductBundle: uuid name sku sale_price branch_id is_active starts_at ends_at;
    BundleItem: uuid bundle_id product_id quantity unit_id;
    MainCategory: name sort_code is_active is_system department_id;
    SubCategory: main_category_id name sort_code is_active department_id default_base_unit_id;
    UnlistedItemCode: code name department_id main_category_id sub_category_id unit_id product_id default_price
        default_discount_type default_discount_value is_active;
    UnitOfMeasure: uuid code name is_fractional is_active sort_order default_is_batch_tracked default_is_serial_tracked
        default_is_expiry_tracked;
}

fn known(attributes: &Map<String, Value>, columns: &[&str]) {
    if let Some(name) = attributes.keys().find(|name| !columns.contains(&name.as_str())) {
        panic!("catalogue_models.rs doesn't know the column {name}");
    }
}

pub async fn call(class: &str, method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method == "create" {
        let attributes = args.get(0, "attributes").as_object().cloned().unwrap_or_default();

        return json(match class {
            "Product" => create::<Product>(&attributes).await,
            "ProductSupplier" => create::<ProductSupplier>(&attributes).await,
            "ProductUnit" => create::<ProductUnit>(&attributes).await,
            "ProductBundle" => create::<ProductBundle>(&attributes).await,
            "BundleItem" => create::<BundleItem>(&attributes).await,
            "MainCategory" => create::<MainCategory>(&attributes).await,
            "SubCategory" => create::<SubCategory>(&attributes).await,
            "UnlistedItemCode" => create::<UnlistedItemCode>(&attributes).await,
            "UnitOfMeasure" => create::<UnitOfMeasure>(&attributes).await,
            _ => return None,
        });
    }

    match (class, method) {
        // A list's query, for a step that takes one: mask its result.
        ("Product", "where") => {
            let run = async {
                let (column, pattern) = (args.text(0, "column"), args.text(2, "value"));

                products_of(Product::scoped().await?.filter(col(column).like(pattern))).await
            };

            json(run.await)
        }
        ("MainCategory", "packaging") => json(
            MainCategory::packaging()
                .await
                .map(|category| category.as_ref().map(args::model)),
        ),
        ("MainCategory", "terminalOptions") => json(MainCategory::terminal_options().await),
        ("UnlistedItemCode", "normalize") => json(Ok(UnlistedItemCode::normalize(&args.text(0, "code")))),
        ("UnlistedItemCode", "nextSuggestedCode") => json(UnlistedItemCode::next_suggested_code().await),
        ("UnlistedItemCode", "terminalOptions") => json(UnlistedItemCode::terminal_options().await),
        ("UnlistedItemCode", "attributesFromProduct") => {
            let product = args.model::<Product>(0, "product").await;

            json(product.map(|product| UnlistedItemCode::attributes_from_product(&product)))
        }
        ("UnlistedItemCode", "candidateProducts") => match UnlistedItemCode::candidate_products().await {
            Ok(products) => json(products_of(products).await),
            Err(error) => Some(Err(error)),
        },
        ("UnlistedItemCode", "lineColumns") => {
            json(UnlistedItemCode::line_columns(args.to(0, "isUnlisted"), args.get(1, "id")).await)
        }
        ("UnitOfMeasure", "trackingDefaultsFor") => {
            json(UnitOfMeasure::tracking_defaults_for(mixed::id(args.get(0, "id"))).await)
        }
        ("UnitOfMeasure", "terminalOptions") => json(UnitOfMeasure::terminal_options().await),
        ("UnitOfMeasure", "findByCode") => {
            let unit = UnitOfMeasure::find_by_code(&args.text(0, "code")).await;

            json(unit.map(|unit| unit.as_ref().map(args::model)))
        }
        ("UnitOfMeasure", "idOf") => json(UnitOfMeasure::id_of(&args.text(0, "code")).await),
        _ => None,
    }
}

async fn create<M: Fillable>(attributes: &Map<String, Value>) -> laravel::Result<Value> {
    let model = M::draft(CreateBuilder::new(), attributes).await?;

    Ok(args::model(&model))
}

/// `Container@call` with `[[model, method], parameters]`.
pub async fn call_method(args: &Args) -> Option<laravel::Result<Value>> {
    let target = args.get(0, "callback");
    let method = target[1].as_str()?;
    let with = args.get(1, "parameters");
    if target[0]["$new"] == "App\\Support\\Pricing\\PriceLevels" && method == "governed" {
        let [selling, limit, minimum] = [0, 1, 2].map(|index| mixed::numeric(&target[0]["args"][index]));
        let levels = PriceLevels {
            selling,
            limit,
            minimum,
        };

        return json(Ok(levels.governed()));
    }

    let key = target[0]["key"].as_u64()?;
    let class = target[0]["$model"].as_str()?;
    if method == "update" {
        let attributes = with["attributes"].as_object().cloned().unwrap_or_default();

        return json(match class {
            Product::PHP_CLASS => update::<Product>(key, &attributes).await,
            ProductSupplier::PHP_CLASS => update::<ProductSupplier>(key, &attributes).await,
            ProductUnit::PHP_CLASS => update::<ProductUnit>(key, &attributes).await,
            ProductBundle::PHP_CLASS => update::<ProductBundle>(key, &attributes).await,
            BundleItem::PHP_CLASS => update::<BundleItem>(key, &attributes).await,
            MainCategory::PHP_CLASS => update::<MainCategory>(key, &attributes).await,
            SubCategory::PHP_CLASS => update::<SubCategory>(key, &attributes).await,
            UnlistedItemCode::PHP_CLASS => update::<UnlistedItemCode>(key, &attributes).await,
            UnitOfMeasure::PHP_CLASS => update::<UnitOfMeasure>(key, &attributes).await,
            _ => return None,
        });
    }
    if method == "delete" {
        return json(match class {
            Product::PHP_CLASS => trash::<Product>(key).await,
            ProductUnit::PHP_CLASS => trash::<ProductUnit>(key).await,
            ProductBundle::PHP_CLASS => trash::<ProductBundle>(key).await,
            MainCategory::PHP_CLASS => trash::<MainCategory>(key).await,
            SubCategory::PHP_CLASS => trash::<SubCategory>(key).await,
            UnitOfMeasure::PHP_CLASS => trash::<UnitOfMeasure>(key).await,
            _ => return None,
        });
    }

    json(match (class, method) {
        (Product::PHP_CLASS, "restore") => match find::<Product>(key).await {
            Ok(mut product) => product.restore().await.map(|()| true.into()),
            Err(error) => Err(error),
        },
        (Product::PHP_CLASS, "ownTracking") => {
            let flag: String = to(&with["flag"]);

            find::<Product>(key)
                .await
                .map(|product| product.own_tracking(&flag).into())
        }
        (Product::PHP_CLASS, "hasDefaultPricing") => find::<Product>(key)
            .await
            .map(|product| product.has_default_pricing().into()),
        (Product::PHP_CLASS, "hasAvailableSerials") => {
            let product = find::<Product>(key).await;
            match product {
                Ok(product) => product
                    .has_available_serials(to(&with["branchId"]))
                    .await
                    .map(Value::from),
                Err(error) => Err(error),
            }
        }
        (ProductBundle::PHP_CLASS, "isCurrentlyActive") => find::<ProductBundle>(key)
            .await
            .map(|bundle| bundle.is_currently_active().into()),
        (UnitOfMeasure::PHP_CLASS, "trackingDefaults") => find::<UnitOfMeasure>(key)
            .await
            .map(|unit| value!(unit.tracking_defaults())),
        (UnlistedItemCode::PHP_CLASS, "hasSales") => match find::<UnlistedItemCode>(key).await {
            Ok(code) => code.has_sales().await.map(Value::from),
            Err(error) => Err(error),
        },
        (UnlistedItemCode::PHP_CLASS, "discountLabel") => find::<UnlistedItemCode>(key)
            .await
            .map(|code| code.discount_label().into()),
        (UnlistedItemCode::PHP_CLASS, "categoryLabel") => UnlistedItemCode::unscoped()
            .filter(UnlistedItemCode::id.eq(key))
            .with(UnlistedItemCode::main_category)
            .with(UnlistedItemCode::sub_category)
            .first_or_fail()
            .await
            .map(|code| code.category_label().into()),
        (BarcodeLabel::PHP_CLASS, "displayName") => BarcodeLabel::unscoped()
            .filter(BarcodeLabel::id.eq(key))
            .with(BarcodeLabel::product)
            .first_or_fail()
            .await
            .map(|label| label.display_name().into()),
        (BarcodeLabel::PHP_CLASS, "quantityLabel") => match find::<BarcodeLabel>(key).await {
            Ok(label) => label.quantity_label().await.map(Value::from),
            Err(error) => Err(error),
        },
        _ => return None,
    })
}

async fn update<M: Fillable>(key: u64, attributes: &Map<String, Value>) -> laravel::Result<Value> {
    let mut model = find::<M>(key).await?;
    M::change(UpdateBuilder::new(&mut model), attributes).await?;

    Ok(true.into())
}

async fn trash<M: SoftDeletes + Model<Key = u64>>(key: u64) -> laravel::Result<Value> {
    find::<M>(key).await?.trash().await?;

    Ok(true.into())
}

async fn find<M: Scoped + Model<Key = u64>>(key: u64) -> laravel::Result<M> {
    M::unscoped().filter(M::META.key.eq(key)).first_or_fail().await
}

fn to<T: DeserializeOwned>(value: &Value) -> T {
    serde_json::from_value(value.clone()).unwrap_or_else(|error| panic!("{value}: {error}"))
}
