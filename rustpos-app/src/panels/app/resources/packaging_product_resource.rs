//! `App\Filament\Resources\PackagingProductResource`: the product screen, cut down, for the system
//! category "Packaging & Add-ons". Its create and edit pages are the product's.

use admin::prelude::*;
use laravel::db::{self, Condition, col};

use super::product_resource::{create::CreateProduct, edit::EditProduct};
use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::models::lookups::UnitOfMeasure;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::exports::ProductExporter;
use crate::panels::app::support::{document_number, selects};
use crate::services::audit_log;

pub struct PackagingProductResource;

#[async_trait]
impl Resource for PackagingProductResource {
    fn config(&self) -> Config {
        Config {
            model: Product::PHP_CLASS,
            slug: "packaging-products",
            label: "packaging item",
            plural_label: "Packaging & Add-ons",
            module: "isms_products",
            record_title: None,
            navigation: Some(Navigation {
                label: "Packaging & Add-ons",
                icon: "heroicon-o-gift-top",
                group: Some("Master Data"),
                sort: 40,
                ..Navigation::default()
            }),
            exporter: Some(&ProductExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListPackagingProducts),
            route("create", "/create", &CreateProduct(&PackagingProductResource)),
            route("edit", "/{record}/edit", &EditProduct(&PackagingProductResource)),
        ]
    }

    /// Packaging only, so the address of an ordinary product's edit page is not found here.
    async fn query(&self) -> laravel::Result<Query> {
        only_packaging(Product::scoped().await?).await
    }

    async fn query_with_trashed(&self) -> laravel::Result<Query> {
        only_packaging(Product::with_trashed().await?).await
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            Section::make("Details")
                .description("Details for a packaging or add-on item (bags, boxes, wrapping). These are ordinary products under the \"Packaging & Add-ons\" category, kept simple - no photo or barcode.")
                .schema([
                    // Whatever the browser sends, the item is saved as packaging.
                    Hidden::make("main_category_id")
                        .dehydrate_state_using(|_: Cx| async { packaging_id().await })
                        .dehydrated(),
                    TextInput::make("name").required().max_length(200).column_span_full(),
                    type_field(),
                    selects::relation_select("base_unit_id", "baseUnit", "name")
                        .relationship_query::<UnitOfMeasure, _>(|_: Cx, query: Builder<UnitOfMeasure>| {
                            query.filter(UnitOfMeasure::is_active.eq(true))
                        })
                        .label("Base Unit")
                        .required()
                        .helper_text("How the item is counted, weighed or measured (e.g. PCS, KG, BOX)."),
                    Toggle::make("is_active")
                        .default(true)
                        .helper_text("On: the item can be sold and appears in sale lists. Off: it stays here with its stock, but cannot be sold or picked for new sales until switched back on."),
                ])
                .columns(2),
            Section::make("Description").schema([Textarea::make("description").column_span_full()]),
        ]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&PackagingProductResource, &cx).await })
            .empty_state_heading("No packaging products yet")
            .empty_state_description("Bags and packaging sold at the till will appear here.")
            .description(table_info_box("Every packaging and add-on item (bags, boxes, wrapping) in your catalog. Items are added here or when sold at the till. Search by SKU or name, filter by Type or Active, click a row to edit, delete or restore it, and export the filtered list to Excel, CSV or PDF.")?)
            .columns([
                document_number("sku").label("SKU").searchable().sortable(),
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("subCategory.name").label("Type").searchable(),
                IconColumn::make("is_active").boolean().label("Active"),
                TextColumn::make("deleter.name").label("Deleted by").placeholder("—").toggled_hidden_by_default(),
                TextColumn::make("deleted_at").label("Deleted at").date_time().placeholder("—").toggled_hidden_by_default(),
            ])
            .filters([
                Filter::make("name")
                    .schema([TextInput::make("value").label("Name")])
                    .query(|cx: Cx, query: Builder<Product>| async move {
                        let value = cx.data().at("value");

                        Ok(match value.truthy() {
                            true => query.filter(Product::name.like(format!("%{}%", value.text()))),
                            false => query,
                        })
                    }),
                SelectFilter::make("sub_category_id")
                    .label("Type")
                    .relationship("subCategory", "name")
                    .relationship_query::<SubCategory, _>(|_: Cx, query: Builder<SubCategory>| async move {
                        Ok(query.filter(col("sub_categories.main_category_id").eq(packaging_id().await?)))
                    }),
                TernaryFilter::make("is_active").label("Active"),
                TrashedFilter::make(),
            ])
            .default_sort_desc("is_active")
            .record_actions([
                EditAction::make(),
                DeleteAction::make().after(|cx: Cx| async move { audit(&cx, "product.deleted").await }),
                RestoreAction::make()
                    .using(restore)
                    .after(|cx: Cx| async move { audit(&cx, "product.restored").await }),
            ]))
    }
}

/// The "Type": packaging's own sub categories, and the one the item already has.
fn type_field() -> Component {
    selects::relation_select("sub_category_id", "subCategory", "name")
        .relationship_query::<SubCategory, _>(|cx: Cx, query: Builder<SubCategory>| async move {
            let current = cx.find_record::<Product>().and_then(|product| product.sub_category_id);
            let active = SubCategory::is_active.eq(true);

            Ok(query
                .filter(col("sub_categories.main_category_id").eq(packaging_id().await?))
                .filter(match current {
                    Some(id) => active | SubCategory::id.eq(id),
                    None => active,
                }))
        })
        .label("Type")
        .helper_text("The kind of item, e.g. Shopping Bags or Gift Boxes. Only packaging types are offered; you can create a new one right here.")
        .required_when(|_: Cx| async { has_types().await })
        .rule(|cx: Cx| async move {
            let state = cx.state();
            if state.blank() {
                return Ok(None);
            }
            let category = match state.id() {
                Some(id) => SubCategory::scoped().await?.find(id).await?,
                None => None,
            };
            let main = category.map_or(0, |category| category.main_category_id);
            let belongs = main == packaging_id().await?.unwrap_or_default();

            Ok((!belongs).then(|| "The selected type does not belong to Packaging & Add-ons.".to_owned()))
        })
}

async fn packaging_id() -> laravel::Result<Option<u64>> {
    Ok(MainCategory::packaging().await?.map(|category| category.id))
}

async fn has_types() -> laravel::Result<bool> {
    let Some(packaging) = packaging_id().await? else {
        return Ok(false);
    };

    SubCategory::scoped()
        .await?
        .filter(SubCategory::main_category_id.eq(packaging))
        .exists()
        .await
}

async fn only_packaging(query: Builder<Product>) -> laravel::Result<Query> {
    Ok(match packaging_id().await? {
        Some(packaging) => query.filter(Product::main_category_id.eq(packaging)).into(),
        // `whereRaw('1 = 0')`.
        None => query.filter(db::any(Vec::<Condition>::new())).into(),
    })
}

/// The product's own restore, which gives the item its barcode again.
async fn restore(cx: Cx) -> laravel::Result<Option<Record>> {
    let mut product = Product::clone(&cx.record::<Product>());
    product.restore().await?;

    Ok(Some(Record::new(product)))
}

async fn audit(cx: &Cx, action: &str) -> laravel::Result<()> {
    let product = cx.record::<Product>();
    let context = json!({ "name": product.name, "code": product.sku });
    audit_log::record(action, &*product, context).await?;

    Ok(())
}

pub struct ListPackagingProducts;

#[async_trait]
impl Page for ListPackagingProducts {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&PackagingProductResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}
