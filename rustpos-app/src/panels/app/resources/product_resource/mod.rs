//! `App\Filament\Resources\ProductResource` and its pages. "Packaging & Add-ons" are products too,
//! but none of these screens shows them: they have their own, `PackagingProductResource`.

mod card;
pub mod create;
pub mod edit;
mod form;
mod free_codes;
mod image;
mod list;
mod lots;
mod opening_stock;
mod prices;
mod shape;

use admin::prelude::*;

use crate::models::catalog::{MainCategory, Product};
use crate::panels::app::concerns::{standard_export_actions, standard_table_defaults, table_info_box};
use crate::panels::app::exports::ProductExporter;

use create::CreateProduct;
use edit::EditProduct;
use list::ListProducts;

pub struct ProductResource;

#[async_trait]
impl Resource for ProductResource {
    fn config(&self) -> Config {
        Config {
            model: Product::PHP_CLASS,
            slug: "products",
            label: "product",
            plural_label: "products",
            module: "isms_products",
            record_title: None,
            navigation: Some(Navigation {
                label: "Products",
                icon: "heroicon-o-cube",
                group: Some("Master Data"),
                sort: 0,
                ..Navigation::default()
            }),
            exporter: Some(&ProductExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListProducts),
            route("create", "/create", &CreateProduct(&ProductResource)),
            route("edit", "/{record}/edit", &EditProduct(&ProductResource)),
        ]
    }

    /// Every page reads this, so the address of a packaging item's edit page is not found here either.
    async fn query(&self) -> laravel::Result<Query> {
        without_packaging(Product::scoped().await?).await
    }

    async fn query_with_trashed(&self) -> laravel::Result<Query> {
        without_packaging(Product::with_trashed().await?).await
    }

    async fn form(&self, cx: &Cx) -> laravel::Result<Schema> {
        form::form(cx).await
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        let mut actions = vec![list::print_filtered_barcodes()];
        actions.extend(standard_export_actions(&ProductResource));

        Ok(standard_table_defaults(Table::new())
            .record_url(Value::Null)
            .with(["baseUnit", "mainCategory.department", "subCategory", "deleter"])
            .empty_state_heading("No products yet")
            .empty_state_description("Products added at the till or in the catalog will appear here.")
            .description(table_info_box("Every product in your catalog except Packaging & Add-ons, which has its own screen. Products added at the till or here appear in this list with their stock and latest price, numbered so you can see how many there are. The Filters panel above the table is open by default: type a Barcode (matching barcodes are suggested as you type, and the moment it is a product's exact barcode only that product is shown) or part of a Name, then narrow by department, category, supplier, unit, stock level, tracking, Active or deleted. Use Print filtered barcodes above the table to preview and print labels for every matching product. Use the Edit, Delete, Restore and tracking toggles on each card. Export the filtered list to Excel, CSV or PDF from the buttons above.")?)
            .columns([ViewColumn::make("product_card")
                .label("")
                .view("filament.tables.products.product-card")
                .extra_attributes(json!({ "class": "p-0 align-top" }))
                .state(Value::Null)
                .view_data(card::data)])
            .filters(card::filters())
            .header_actions(actions)
            .default_sort_desc("is_active"))
    }
}

async fn without_packaging(query: Builder<Product>) -> laravel::Result<Query> {
    Ok(match MainCategory::packaging().await? {
        Some(packaging) => query.filter(Product::main_category_id.ne(packaging.id)).into(),
        None => query.into(),
    })
}
