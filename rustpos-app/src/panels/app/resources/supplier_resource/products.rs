//! `ProductsRelationManager`: the products bought from a supplier. They are added one by one or a
//! whole category at a time, moved to another supplier, or taken off, which leaves them without one.

use std::collections::HashMap;

use admin::prelude::*;

use super::SupplierResource;
use crate::models::Department;
use crate::models::catalog::{MainCategory, Product, ProductSupplier, SubCategory};
use crate::models::purchasing::Supplier;
use crate::panels::app::support::{currency_symbol, filters, plural};
use crate::services::supplier_pricing::{self, SubmittedPrices};
use crate::services::{cost_tracking, price_settings, supplier_products};
use crate::support::{php, text};

pub struct ProductsRelationManager;

#[async_trait]
impl RelationManager for ProductsRelationManager {
    fn relationship(&self) -> &'static str {
        "products"
    }

    fn title(&self) -> &'static str {
        "Products"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("name")
    }

    async fn can_view_for_record(&self, owner: &Record, page: PageKind) -> laravel::Result<bool> {
        Ok(matches!(page, PageKind::ViewRecord | PageKind::EditRecord) && SupplierResource.can_view(owner).await?)
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        let prices = |_: Cx| price_settings::cost_calculated();

        Ok(Table::new()
            .record_title_attribute("name")
            .description("The products bought from this supplier. A product has one supplier: if you buy the same goods from another supplier too, add them there as a separate product. Taking a product off leaves it without a supplier.")
            .empty_state_heading("No products from this supplier yet")
            .empty_state_description("Use Add products to pick them one by one or a whole category at a time, or choose this supplier on a product (Master Data → Products).")
            .with(["supplierPrice"])
            .default_sort("name")
            .columns([
                TextColumn::make("sku").label("Code").searchable().sortable(),
                TextColumn::make("name").searchable().sortable().wrap(),
                TextColumn::make("barcode").placeholder("—").searchable().toggled_hidden_by_default(),
                TextColumn::make("department.name").label("Department").placeholder("—").toggled_hidden_by_default(),
                TextColumn::make("mainCategory.name").label("Main Category").placeholder("—").toggleable(),
                TextColumn::make("subCategory.name").label("Sub Category").placeholder("—").toggleable(),
                TextColumn::make("supplierPrice.supplier_price")
                    .label("Supplier Price")
                    .numeric()
                    .decimal_places(2)
                    .placeholder("—")
                    .visible_when(|_: Cx| async {
                        Ok(price_settings::cost_calculated().await? && cost_tracking::enabled().await?)
                    }),
                TextColumn::make("supplierPrice.sale_price")
                    .label("Selling Price")
                    .numeric()
                    .decimal_places(2)
                    .placeholder("—")
                    .visible_when(prices),
                TextColumn::make("max_cashier_discount")
                    .label("Max. Cashier Discount")
                    .state(|cx: Cx| max_cashier_discount(cx.related::<ProductSupplier>("supplierPrice").as_deref()))
                    .placeholder("—")
                    .visible_when(prices),
                IconColumn::make("is_active").label("Active").boolean().toggleable(),
            ])
            .filters([
                filters::barcode::<Product>(),
                SelectFilter::make("sub_category_id")
                    .label("Sub Category")
                    .options(sub_categories)
                    .searchable(),
                TernaryFilter::make("is_active").label("Active"),
            ])
            .header_actions([add_products_action()])
            .record_actions([
                edit_prices_action(),
                Action::make("open")
                    .label("Open")
                    .icon("heroicon-o-arrow-top-right-on-square")
                    .url(|cx: Cx| async move {
                        admin::panel::page_url(&format!("products/{}/edit", cx.record::<Product>().id)).await
                    })
                    // Packaging & Add-ons have their own page, which the product's never opens.
                    .visible_when(|cx: Cx| async move {
                        let packaging = MainCategory::packaging().await?.map(|category| category.id);

                        Ok(cx.record::<Product>().main_category_id != packaging && allows("isms_products.edit").await?)
                    }),
                Action::make("move")
                    .label("Move")
                    .icon("heroicon-o-arrows-right-left")
                    .modal_heading("Move this product to another supplier")
                    .modal_description("Its supplier prices go with it.")
                    .schema([other_supplier_select()])
                    .hidden_when(is_read_only)
                    .action(|cx: Cx| async move { move_products(&cx, &[cx.record::<Product>().id]).await }),
                Action::make("remove")
                    .label("Take off")
                    .icon("heroicon-o-x-mark")
                    .color("danger")
                    .requires_confirmation()
                    .modal_heading("Take this product off the supplier?")
                    .modal_description("The product stays, with no supplier and no supplier prices. Its stock and history are not touched.")
                    .hidden_when(is_read_only)
                    .action(|cx: Cx| async move { remove_products(&cx, &[cx.record::<Product>().id]).await }),
            ])
            .toolbar_actions([BulkActionGroup::make([
                BulkAction::make("move_selected")
                    .label("Move selected to another supplier")
                    .icon("heroicon-o-arrows-right-left")
                    .schema([other_supplier_select()])
                    .hidden_when(is_read_only)
                    .action(|cx: Cx| async move { move_products(&cx, &selected(&cx)).await }),
                BulkAction::make("remove_selected")
                    .label("Take selected off this supplier")
                    .icon("heroicon-o-x-mark")
                    .color("danger")
                    .requires_confirmation()
                    .modal_description("The products stay, with no supplier and no supplier prices.")
                    .hidden_when(is_read_only)
                    .action(|cx: Cx| async move { remove_products(&cx, &selected(&cx)).await }),
            ])]))
    }
}

/// `isReadOnly()`: the products change only on the edit page, by who may edit both.
async fn is_read_only(cx: Cx) -> laravel::Result<bool> {
    let edits = cx.page_kind() == Some(PageKind::EditRecord);

    Ok(!edits || !allows("isms_suppliers.edit").await? || !allows("isms_products.edit").await?)
}

fn supplier(cx: &Cx) -> std::sync::Arc<Supplier> {
    cx.owner::<Supplier>()
}

fn selected(cx: &Cx) -> Vec<u64> {
    cx.records::<Product>().iter().map(|product| product.id).collect()
}

fn max_cashier_discount(price: Option<&ProductSupplier>) -> Option<String> {
    let price = price?;
    let amount = php::number_format(php::float(price.max_discount.clone()?), 2);

    Some(match price.max_discount_type == "percentage" {
        true => format!("{}%", amount.trim_end_matches('0').trim_end_matches('.')),
        false => amount,
    })
}

async fn sub_categories(cx: Cx) -> laravel::Result<Value> {
    let used = Product::scoped()
        .await?
        .filter(Product::supplier_id.eq(supplier(&cx).id))
        .filter(Product::sub_category_id.is_not_null())
        .distinct()
        .pluck(Product::sub_category_id)
        .await?;
    let categories = SubCategory::scoped()
        .await?
        .filter(SubCategory::id.is_in(used.into_iter().flatten()))
        .with(SubCategory::main_category)
        .get()
        .await?;
    let mut options: Vec<(u64, String)> = categories
        .iter()
        .map(|category| {
            let parent = category.main_category.as_ref();
            let parent = parent.map(|parent| format!("{} › ", parent.name)).unwrap_or_default();

            (category.id, format!("{parent}{}", category.name))
        })
        .collect();
    options.sort_by(|a, b| text::compare_naturally_ignoring_case(&a.1, &b.1));

    Ok(pairs(options))
}

fn add_products_action() -> Action {
    let picks = |cx: Cx| cx.get("mode") == "pick";
    let by_category = |cx: Cx| cx.get("mode") == "category";

    Action::make("add_products")
        .label("Add products")
        .icon("heroicon-o-plus")
        .modal_heading("Add products bought from this supplier")
        .modal_description("A product has one supplier. Products that already have another supplier are only moved here when you switch on \"Move them here\".")
        .hidden_when(is_read_only)
        .schema([
            Select::make("mode")
                .label("Add")
                .options(pairs([
                    ("pick", "Products I pick"),
                    ("category", "Every product in a category"),
                ]))
                .default("pick")
                .required()
                .live(),
            Select::make("product_ids")
                .label("Products")
                .multiple()
                .searchable()
                .search_results_using(|cx: Cx| async move { product_options(&cx).await })
                .option_labels_using(|cx: Cx| async move { product_labels(&cx).await })
                .helper_text("Search by code, name or barcode. A product of another supplier shows that supplier's name.")
                .visible_when(picks)
                .required_when(picks),
            Select::make("department_id")
                .label("Department")
                .options(|_: Cx| async {
                    let departments = Department::scoped().await?.filter(Department::is_active.eq(true));
                    let departments = departments.order_by(Department::name.asc()).get().await?;

                    Ok(pairs(departments.into_iter().map(|row| (row.id, row.name))))
                })
                .searchable()
                .live()
                .after_state_updated(|cx: Cx| async move {
                    cx.set("main_category_id", Value::Null);
                    Ok(())
                })
                .visible_when(by_category)
                .required_when(by_category),
            Select::make("main_category_id")
                .label("Main Category")
                .options(|cx: Cx| async move {
                    let categories = MainCategory::scoped()
                        .await?
                        .filter(MainCategory::is_active.eq(true) & MainCategory::is_system.eq(false))
                        .filter(MainCategory::department_id.eq(cx.get("department_id").id()))
                        .order_by(MainCategory::name.asc())
                        .get()
                        .await?;

                    Ok(pairs(categories.into_iter().map(|row| (row.id, row.name))))
                })
                .searchable()
                .live()
                .after_state_updated(|cx: Cx| async move {
                    cx.set("sub_category_id", Value::Null);
                    Ok(())
                })
                .helper_text("Leave blank for the whole department.")
                .visible_when(move |cx: Cx| by_category(cx.clone()) && cx.get("department_id").filled()),
            Select::make("sub_category_id")
                .label("Sub Category")
                .options(|cx: Cx| async move {
                    let Some(parent) = cx.get("main_category_id").id() else {
                        return Ok(json!([]));
                    };
                    let categories = SubCategory::scoped()
                        .await?
                        .filter(SubCategory::is_active.eq(true) & SubCategory::main_category_id.eq(parent))
                        .order_by(SubCategory::name.asc())
                        .get()
                        .await?;

                    Ok(pairs(categories.into_iter().map(|row| (row.id, row.name))))
                })
                .searchable()
                .live()
                .helper_text("Leave blank for the whole main category.")
                .visible_when(move |cx: Cx| by_category(cx.clone()) && cx.get("main_category_id").filled()),
            Toggle::make("move")
                .label("Move them here if they have another supplier")
                .helper_text("Off: products of another supplier are left with it. On: they become this supplier's, with their supplier prices.")
                .default(false),
        ])
        .action(add_products)
}

async fn add_products(cx: Cx) -> laravel::Result<()> {
    let data = cx.data();
    let ids = match data.at("mode") == "category" {
        true => {
            let id = |name: &str| data.at(name).id();
            let products =
                supplier_products::in_category(id("department_id"), id("main_category_id"), id("sub_category_id"));

            products.await?.pluck::<_, u64>(Product::id).await?
        }
        false => {
            let chosen = data.at("product_ids").as_array().cloned().unwrap_or_default();

            chosen.iter().filter_map(State::id).collect()
        }
    };
    let counts = supplier_products::assign(&supplier(&cx), &ids, data.at("move").truthy()).await?;

    let parts = [
        (counts.added, "added"),
        (counts.moved, "moved from another supplier"),
        (counts.skipped, "left with their own supplier"),
    ];
    let parts: Vec<_> = parts
        .into_iter()
        .filter(|(count, _)| *count != 0)
        .map(|(count, text)| format!("{} {text}", php::number_format(count as f64, 0)))
        .collect();
    Notification::make()
        .title(match counts.added + counts.moved > 0 {
            true => "Products added",
            false => "No products added",
        })
        .body(match parts.is_empty() {
            true => "Nothing matched.".to_owned(),
            false => format!("{}.", parts.join(", ")),
        })
        .success()
        .send(&cx);

    Ok(())
}

fn edit_prices_action() -> Action {
    Action::make("edit_prices")
        .label("Prices")
        .icon("heroicon-o-currency-dollar")
        .modal_heading(|cx: Cx| format!("Supplier prices: {}", cx.record::<Product>().name))
        .modal_description("What this supplier charges for it, what it sells for, and the most a cashier may take off that price on their own. A GRN from this supplier fills these in.")
        .visible_when(|cx: Cx| async move { Ok(price_settings::cost_calculated().await? && !is_read_only(cx).await?) })
        .fill_form(|cx: Cx| async move {
            let prices = supplier_pricing::form_state(Some(&cx.record::<Product>())).await?;

            Ok(serde_json::to_value(prices)?)
        })
        .schema([
            TextInput::make("supplier_price")
                .label("Supplier Price")
                .numeric()
                .min_value(0)
                .prefix(|_: Cx| currency_symbol())
                .visible_when(|_: Cx| cost_tracking::enabled()),
            TextInput::make("sale_price")
                .label("Selling Price")
                .numeric()
                .min_value(0)
                .prefix(|_: Cx| currency_symbol()),
            Select::make("max_discount_type")
                .label("Max. Cashier Discount is")
                .options(pairs([("fixed", "A fixed amount"), ("percentage", "A percentage")]))
                .default("fixed")
                .required(),
            TextInput::make("max_discount")
                .label("Max. Cashier Discount")
                .numeric()
                .min_value(0)
                .helper_text("Required with a Selling Price; 0 for none."),
        ])
        .action(|cx: Cx| async move {
            let prices: SubmittedPrices = serde_json::from_value(cx.data().clone())?;
            let errors = supplier_pricing::errors(&prices);
            if !errors.is_empty() {
                Notification::make()
                    .title("Prices not saved")
                    .body(errors.join(" "))
                    .danger()
                    .send(&cx);

                return Err(cx.halt());
            }
            let mut product = (*cx.record::<Product>()).clone();
            supplier_pricing::sync(&mut product, &prices).await?;
            Notification::make().title("Supplier prices saved").success().send(&cx);

            Ok(())
        })
}

fn other_supplier_select() -> Component {
    Select::make("supplier_id")
        .label("Supplier")
        .options(|cx: Cx| async move {
            let others = Supplier::scoped().await?.filter(Supplier::id.ne(supplier(&cx).id));
            let others = others.order_by(Supplier::name.asc()).get().await?;

            Ok(pairs(others.into_iter().map(|row| (row.id, row.name))))
        })
        .searchable()
        .required()
}

async fn move_products(cx: &Cx, product_ids: &[u64]) -> laravel::Result<()> {
    let from = supplier(cx);
    let others = Supplier::scoped().await?.filter(Supplier::id.ne(from.id));
    let target = match cx.data().at("supplier_id").id() {
        Some(id) => others.find(id).await?,
        None => None,
    };
    let target = target.ok_or_else(|| laravel::abort(404))?;
    let mine = Product::scoped()
        .await?
        .filter(Product::supplier_id.eq(from.id))
        .filter(Product::id.is_in(product_ids.iter().copied()))
        .pluck::<_, u64>(Product::id)
        .await?;
    let counts = supplier_products::assign(&target, &mine, true).await?;
    let moved = php::number_format(counts.moved as f64, 0);
    Notification::make()
        .title(format!(
            "{moved} {} moved to {}",
            plural("product", counts.moved),
            target.name
        ))
        .success()
        .send(cx);

    Ok(())
}

async fn remove_products(cx: &Cx, product_ids: &[u64]) -> laravel::Result<()> {
    let count = supplier_products::remove(&supplier(cx), product_ids).await?;
    let removed = php::number_format(count as f64, 0);
    Notification::make()
        .title(format!(
            "{removed} {} taken off this supplier",
            plural("product", count)
        ))
        .success()
        .send(cx);

    Ok(())
}

async fn product_options(cx: &Cx) -> laravel::Result<Value> {
    let search: String = php::trim(&cx.state().text()).chars().take(100).collect();
    let mut products = Product::scoped()
        .await?
        .filter(Product::supplier_id.is_null() | Product::supplier_id.ne(supplier(cx).id));
    if !search.is_empty() {
        let pattern = format!("%{}%", text::escape_like(&search));
        products = products.filter(
            Product::name.like(pattern.as_str())
                | Product::sku.like(pattern.as_str())
                | Product::barcode.like(pattern.as_str()),
        );
    }

    labelled(products.order_by(Product::name.asc()).limit(50)).await
}

async fn product_labels(cx: &Cx) -> laravel::Result<Value> {
    let chosen = cx.state().as_array().cloned().unwrap_or_default();
    let ids: Vec<u64> = chosen.iter().filter_map(State::id).collect();

    labelled(Product::scoped().await?.filter(Product::id.is_in(ids))).await
}

/// "SKU — name", and the supplier that a product has now.
async fn labelled(products: Builder<Product>) -> laravel::Result<Value> {
    let products = products.get().await?;
    let ids: Vec<u64> = products.iter().filter_map(|product| product.supplier_id).collect();
    let suppliers = Supplier::with_trashed()
        .await?
        .filter(Supplier::id.is_in(ids))
        .get()
        .await?;
    let names: HashMap<u64, String> = suppliers.into_iter().map(|row| (row.id, row.name)).collect();

    Ok(pairs(products.into_iter().map(|product| {
        let now = product.supplier_id.and_then(|id| names.get(&id));
        let now = now.map(|name| format!(" (now: {name})")).unwrap_or_default();

        (product.id, format!("{} — {}{now}", product.sku, product.name))
    })))
}
