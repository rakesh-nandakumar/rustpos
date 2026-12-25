//! `App\Filament\Resources\ProductBundleResource` and its pages.

use admin::prelude::*;
use laravel::str;

use crate::models::Branch;
use crate::models::catalog::{Product, ProductBundle};
use crate::models::lookups::UnitOfMeasure;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::{currency_code, document_number, filters, selects};
use crate::services::{audit_log, batch_service};
use crate::support::{php, quantity};
use crate::tenancy::context;

pub struct ProductBundleResource;

#[async_trait]
impl Resource for ProductBundleResource {
    fn config(&self) -> Config {
        Config {
            model: ProductBundle::PHP_CLASS,
            slug: "product-bundles",
            label: "product bundle",
            plural_label: "product bundles",
            module: "isms_bundles",
            record_title: None,
            navigation: Some(Navigation {
                label: "Bundles",
                icon: "heroicon-o-archive-box",
                group: Some("Promotions & Loyalty"),
                sort: 30,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListProductBundles),
            route("create", "/create", &CreateProductBundle),
            route("edit", "/{record}/edit", &EditProductBundle),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([details_section(), items_section()]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&ProductBundleResource, &cx).await })
            .empty_state_heading("No bundles yet")
            .empty_state_description("Bundles combine products into one sellable unit.")
            .description(table_info_box("Every bundle created here, with its price, branch and number of items. Bundles are created and edited only in this screen and are applied automatically at checkout while active and within their dates. Search by SKU or name, filter by Active, click a row to edit, or delete a bundle you no longer need.")?)
            .columns([
                document_number("sku").label("SKU").searchable().sortable(),
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("branch.name").label("Branch").placeholder("All branches"),
                TextColumn::make("sale_price").money(|_: Cx| currency_code()).sortable(),
                TextColumn::make("items_count").label("Items").counts("items"),
                IconColumn::make("is_active").boolean().label("Active"),
            ])
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                filters::branch("branch_id", "branch"),
            ])
            .default_sort("name")
            .record_actions([
                EditAction::make(),
                DeleteAction::make().after(|cx: Cx| async move { audit(&cx, "product_bundle.deleted").await }),
            ]))
    }
}

fn details_section() -> Component {
    Section::make("Details")
        .description("A bundle is a set of products sold together at one price. The price below is for the whole bundle - the Normal Total Rate on the Items section is what the parts would cost separately.")
        .schema([
            TextInput::make("name").required().max_length(150).column_span_full(),
            TextInput::make("sku")
                .label("SKU")
                .max_length(60)
                .helper_text("The code printed on documents. Leave blank to auto-generate one."),
            TextInput::make("sale_price")
                .label("Bundle Selling Price")
                .required()
                .numeric()
                .min_value(0)
                .prefix("Rs.")
                .helper_text(|cx: Cx| async move { price_help(&cx).await }),
            selects::relation_select("branch_id", "branch", "name")
                .relationship_query::<Branch, _>(|_: Cx, query: Builder<Branch>| {
                    query.filter(Branch::is_active.eq(true))
                })
                .dehydrated()
                .label("Branch (blank = all branches)")
                .helper_text("Leave blank to sell the bundle at every branch; pick one to sell it only there."),
            DatePicker::make("starts_at").helper_text("The first day the bundle is sold. Leave blank for no start date."),
            DatePicker::make("ends_at")
                .helper_text("The last day the bundle is sold. Leave blank for no end date. Must be on or after the start date.")
                .rule(|cx: Cx| async move {
                    let (ends, starts) = (cx.state(), cx.get("starts_at"));
                    let before = !ends.blank() && !starts.blank() && ends.text() < starts.text();

                    Ok(before.then(|| "End date must be on or after the start date.".to_owned()))
                }),
            Toggle::make("is_active")
                .default(true)
                .helper_text("On: the bundle is offered at checkout while it is within its dates. Off: it stays saved but is not applied at the till."),
            Textarea::make("description").max_length(1000).column_span_full(),
        ])
}

fn items_section() -> Component {
    Section::make("Items")
        .description("The products that make up the bundle and how many of each. Prices shown are what each product sells for today; the Normal Total Rate is the sum of the parts at those prices.")
        .schema([
            Repeater::make("items")
                .relationship("items", None)
                .schema([
                    selects::product_select_from("product_id", "product", |_: Cx, query: Builder<Product>| async move {
                        Ok(query.filter(Product::is_active.eq(true)))
                    })
                    .label("Product")
                    .required()
                    .live()
                    .column_span(2),
                    // What the product sells for today, worked out each time: never saved.
                    TextEntry::make("unit_price")
                        .label("Current Selling Price")
                        .state(|cx: Cx| async move { row_price(&cx).await })
                        .money(|_: Cx| currency_code()),
                    TextInput::make("quantity")
                        .required()
                        .numeric()
                        .min_value(0.0001)
                        .step(0.0001)
                        .helper_text("How many of this product are included in one bundle.")
                        .live()
                        .suffix(|cx: Cx| async move { unit_of(&cx).await }),
                    // The label's "Ã—" is what the PHP file holds.
                    TextEntry::make("subtotal")
                        .label("Subtotal (Rate Ã— Qty)")
                        .state(|cx: Cx| async move {
                            let subtotal = row_price(&cx).await? * cx.get("quantity").float();

                            Ok(php::round(subtotal, 2))
                        })
                        .money(|_: Cx| currency_code()),
                ])
                .columns(5)
                .min_items(1)
                .add_action_label("Add item")
                .column_span_full(),
            TextEntry::make("normal_total")
                .label("Normal Total Rate")
                .state(|cx: Cx| async move { normal_total(&cx).await })
                .money(|_: Cx| currency_code())
                .weight("bold")
                .column_span_full(),
        ])
}

/// The price of the next lot that the branch sells, and of the current branch when the bundle is for
/// all of them. 0 without one: the sale is what refuses a bundle that has no price.
async fn component_price(product_id: u64, branch_id: Option<u64>) -> laravel::Result<f64> {
    let branch_id = match branch_id {
        Some(id) => Some(id),
        None => context::current().branch_id().await?,
    };
    let Some(branch_id) = branch_id.filter(|id| *id != 0) else {
        return Ok(0.0);
    };
    let lots = batch_service::sellable_for(product_id, branch_id, None, false).await?;
    let price = lots.into_iter().next().and_then(|lot| lot.sale_price);

    Ok(price.map_or(0.0, php::float))
}

async fn row_price(cx: &Cx) -> laravel::Result<f64> {
    let product_id = cx.get("product_id").id().unwrap_or_default();

    component_price(product_id, cx.get("../../branch_id").id()).await
}

/// What the parts would cost bought one by one.
async fn normal_total(cx: &Cx) -> laravel::Result<f64> {
    let branch_id = cx.get("branch_id").id();
    let mut total = 0.0;
    for (_, row) in admin::value::entries(&cx.get("items")) {
        if row["product_id"].blank() {
            continue;
        }
        let product_id = row["product_id"].id().unwrap_or_default();
        total += component_price(product_id, branch_id).await? * row["quantity"].float();
    }

    Ok(total)
}

async fn price_help(cx: &Cx) -> laravel::Result<String> {
    let normal = normal_total(cx).await?;
    if normal <= 0.0 {
        return Ok("What the whole bundle sells at. Normal Total Rate: Rs. 0.00".to_owned());
    }
    let saving = (normal - cx.get("sale_price").float()).max(0.0);

    Ok(format!(
        "What the whole bundle sells at. Normal Total Rate: Rs. {} - bundle price saves Rs. {}",
        php::number_format(normal, 2),
        php::number_format(saving, 2)
    ))
}

async fn unit_of(cx: &Cx) -> laravel::Result<Option<String>> {
    let product = match cx.get("product_id").id() {
        Some(id) => Product::scoped().await?.find(id).await?,
        None => None,
    };
    let unit = match product.and_then(|product| product.base_unit_id) {
        Some(id) => UnitOfMeasure::scoped().await?.find(id).await?,
        None => None,
    };

    Ok(quantity::unit_label(unit.as_ref()).map(str::to_owned))
}

/// `assertBranchAccessible(..)`: the select offers the user's branches only, but a crafted request
/// can name any.
async fn assert_branch_accessible(data: &Value) -> laravel::Result<()> {
    if data["branch_id"].blank() {
        return Ok(());
    }
    let branch_id = data["branch_id"].id().unwrap_or_default();
    if !context::current().can_access_branch(branch_id).await? {
        return Err(laravel::abort_with(403, "You do not have access to this branch."));
    }

    Ok(())
}

async fn audit(cx: &Cx, action: &str) -> laravel::Result<()> {
    let bundle = cx.record::<ProductBundle>();
    audit_log::record(action, &*bundle, json!({ "name": bundle.name })).await?;

    Ok(())
}

pub struct ListProductBundles;

#[async_trait]
impl Page for ListProductBundles {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ProductBundleResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateProductBundle;

#[async_trait]
impl Page for CreateProductBundle {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ProductBundleResource)
    }

    async fn mutate_form_data_before_create(&self, _cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        assert_branch_accessible(&data).await?;
        if data["sku"].blank() {
            data["sku"] = format!("BDL-{}", str::random(8).to_uppercase()).into();
        }

        Ok(data)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        audit(cx, "product_bundle.created").await
    }
}

pub struct EditProductBundle;

#[async_trait]
impl Page for EditProductBundle {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ProductBundleResource)
    }

    async fn mutate_form_data_before_save(&self, _cx: &Cx, data: Value) -> laravel::Result<Value> {
        assert_branch_accessible(&data).await?;

        Ok(data)
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        audit(cx, "product_bundle.updated").await
    }
}
