//! `App\Filament\Resources\BarcodeLabelResource` and its pages: the barcodes that the shop prints
//! for itself.

use std::collections::BTreeSet;

use admin::prelude::*;
use laravel::db::col;

use crate::models::Branch;
use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::models::inventory::{BarcodeLabel, ProductSerial, StockBatch};
use crate::models::lookups::{Status, UnitOfMeasure};
use crate::panels::app::concerns::{standard_export_bulk_actions, standard_table_defaults, table_info_box};
use crate::panels::app::exports::BarcodeLabelExporter;
use crate::panels::app::support::{currency_symbol, document_number, filters, label_print, selects, tenant_url};
use crate::services::barcode_label_service::{self, LabelData};
use crate::services::bulk_product_barcode_print::{self, Plan};
use crate::services::product_print_label::ProductPrintLabel;
use crate::services::{audit_log, batch_service, product_search};
use crate::support::{exceptions, lazy, php};
use crate::tenancy::scope::Without;

pub struct BarcodeLabelResource;

async fn can_print() -> laravel::Result<bool> {
    allows("inventory_barcode_labels.print").await
}

#[async_trait]
impl Resource for BarcodeLabelResource {
    fn config(&self) -> Config {
        Config {
            model: BarcodeLabel::PHP_CLASS,
            slug: "barcode-labels",
            label: "barcode label",
            plural_label: "barcode labels",
            module: "inventory_barcode_labels",
            record_title: None,
            navigation: Some(Navigation {
                label: "Barcode Labels",
                icon: "heroicon-o-qr-code",
                group: Some("Inventory"),
                sort: 60,
                ..Navigation::default()
            }),
            exporter: Some(&BarcodeLabelExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListBarcodeLabels),
            route("create", "/create", &CreateBarcodeLabel),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([stands_for_section(), quantity_section()]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        let mut toolbar_actions = standard_export_bulk_actions(&BarcodeLabelResource);
        toolbar_actions.push(print_labels_action());

        Ok(standard_table_defaults(Table::new())
            .empty_state_heading("No barcode labels yet")
            .empty_state_description("Print your own labels so a scan at the till carries the lot, the serial and the quantity with it.")
            .description(table_info_box("The barcodes your shop prints for its own stock. Each label bakes in the product, the lot or serial, and the quantity per scan, so one scan at the till completes the sale with nothing to type. Search by label code or product, filter by branch or never-printed labels, and use Print on a row or the bulk Print labels action to reprint. Delete a label that was created by mistake.")?)
            .columns([
                document_number("code").label("Label code").searchable().sortable(),
                ViewColumn::make("barcode")
                    .label("Barcode")
                    .view("filament.tables.columns.barcode-label-image")
                    .view_data(|cx: Cx| async move { barcode_image(&cx.record::<BarcodeLabel>()).await }),
                TextColumn::make("product.name").label("Product").searchable().wrap(),
                TextColumn::make("batch.internal_batch_number")
                    .label("Lot")
                    .placeholder("Unified pool")
                    .toggleable(),
                TextColumn::make("serial.serial_number").label("Serial").placeholder("—").toggleable(),
                TextColumn::make("quantity")
                    .label("Per scan")
                    .format_state_using(|cx: Cx| async move { cx.record::<BarcodeLabel>().quantity_label().await }),
                TextColumn::make("branch.name").label("Branch").placeholder("—").toggleable(),
                TextColumn::make("printed_count")
                    .label("Printed")
                    .badge()
                    .color(|cx: Cx| if cx.state().int() > 0 { "success" } else { "gray" })
                    .format_state_using(|cx: Cx| match cx.state().int() {
                        0 => "Never".to_owned(),
                        count => format!("{count}×"),
                    }),
                TextColumn::make("created_at").date_time().sortable().toggled_hidden_by_default(),
            ])
            .default_sort_desc("created_at")
            .filters([
                label_barcode_filter(),
                SelectFilter::make("branch_id").relationship("branch", "name"),
                Filter::make("product")
                    .schema([TextInput::make("value").label("Product")])
                    .query(|cx: Cx, query: Builder<BarcodeLabel>| async move { of_products_named(&cx, query).await }),
                Filter::make("never_printed")
                    .label("Never printed")
                    .query(|_: Cx, query: Builder<BarcodeLabel>| async move {
                        Ok(query.filter(BarcodeLabel::printed_count.eq(0)))
                    }),
                filters::date::<BarcodeLabel>("created_at", "Created"),
            ])
            .toolbar_actions(toolbar_actions)
            .record_actions([
                print_action(),
                DeleteAction::make().after(|cx: Cx| async move { audit_deleted(&cx).await }),
            ]))
    }
}

/// `route('barcode-labels.image', ..)` for the picture in the list.
async fn barcode_image(label: &BarcodeLabel) -> laravel::Result<Value> {
    let url = tenant_url(&format!("barcode-labels/{}/barcode.svg", label.id)).await?;

    Ok(json!({ "label": { "code": label.code }, "barcode_labels_image_url": url }))
}

/// `TableFilters::barcode('code', 'barcode', 'Label barcode')`.
fn label_barcode_filter() -> Filter {
    Filter::make("barcode")
        .label("Label barcode")
        .schema([TextInput::make("value")
            .label("Label barcode")
            .placeholder("Scan or type a barcode")
            .live_debounce(250)
            // The page's own capture of a scanner's keys must leave this box alone.
            .extra_input_attributes(json!({ "data-scan-ignore": "", "spellcheck": "false" }))])
        .query(|cx: Cx, query: Builder<BarcodeLabel>| async move {
            filters::match_barcode(query, &cx.data().at("value").text(), "code").await
        })
        .indicate_using(|cx: Cx| {
            let value = cx.data().at("value").filled_text()?;

            Some(format!("Label barcode: {}", php::trim(&value)))
        })
}

async fn of_products_named(cx: &Cx, query: Builder<BarcodeLabel>) -> laravel::Result<Builder<BarcodeLabel>> {
    let value = cx.data().at("value");
    if !value.truthy() {
        return Ok(query);
    }
    // PHP's relation also reads deleted products.
    let named = col("name").like(format!("%{}%", value.text()));
    let products = Product::with_trashed().await?.filter(named).select_column(Product::id);

    Ok(query.filter(BarcodeLabel::product_id.is_in(products)))
}

fn print_action() -> Action {
    Action::make("print")
        .label("Print")
        .icon("heroicon-o-printer")
        .authorize(|_: Cx| can_print())
        .schema(label_print::schema())
        .action(|cx: Cx| async move {
            label_print::open(&cx, "barcode-labels/print", &[cx.record::<BarcodeLabel>().id], None).await
        })
}

fn print_labels_action() -> Action {
    BulkAction::make("printLabels")
        .label("Print labels")
        .icon("heroicon-o-printer")
        .authorize(|_: Cx| can_print())
        .schema(label_print::schema())
        .action(|cx: Cx| async move {
            let ids: Vec<u64> = cx.records::<BarcodeLabel>().iter().map(|label| label.id).collect();

            label_print::open(&cx, "barcode-labels/print", &ids, None).await
        })
}

async fn audit_deleted(cx: &Cx) -> laravel::Result<()> {
    let label = cx.record::<BarcodeLabel>();
    let product = product_of(&label).await?.map(|product| product.name);
    let context = json!({ "code": label.code, "product": product });
    audit_log::record("barcode_label.deleted", &*label, context).await?;

    Ok(())
}

/// `$label->product`, a deleted one too.
async fn product_of(label: &BarcodeLabel) -> laravel::Result<Option<Product>> {
    Product::with_trashed().await?.find(label.product_id).await
}

fn stands_for_section() -> Component {
    Section::make("What the label stands for")
        .description("Everything picked here is baked into the barcode, so scanning it at the till asks nothing.")
        .schema([
            selects::lock_sole_branch(
                selects::relation_select("branch_id", "branch", "name").relationship_query::<Branch, _>(active_branches),
            )
            .label("Branch")
            .required()
            .live()
            .helper_text("The label prints against this branch's stock, and only its tills honour it.")
            .after_state_updated(|cx: Cx| async move {
                cx.set("stock_batch_id", Value::Null);
                cx.set("product_serial_id", Value::Null);
                set_unified_price(&cx).await
            }),
            selects::product_select_from("product_id", "product", active_products)
                .label("Product")
                .required()
                .live()
                .helper_text("The product this label is stuck to. The lot, serial number and quantity below all belong to this product.")
                // Another product's lot and its serial don't go with this one.
                .after_state_updated(|cx: Cx| async move {
                    cx.set("stock_batch_id", Value::Null);
                    cx.set("product_serial_id", Value::Null);
                    cx.set("quantity", 1);
                    set_unified_price(&cx).await
                }),
            selects::record_picker_from::<StockBatch, _, _>("stock_batch_id", "internal_batch_number", offered_lots)
                .label("Lot")
                .helper_text("The consignment this label is stuck to. The lot is the price, so a scan sells from this one or refuses.")
                .visible_when(|cx: Cx| async move { takes_a_lot(&cx).await })
                .required_when(|cx: Cx| async move { takes_a_lot(&cx).await }),
            Select::make("product_serial_id")
                .label("Serial number")
                .searchable()
                .helper_text("One physical item, one label — the lot comes with the serial, and the quantity is always 1.")
                .options(free_serials)
                .visible_when(|cx: Cx| async move { is_serial_tracked(&cx.get("product_id")).await })
                .required_when(|cx: Cx| async move { is_serial_tracked(&cx.get("product_id")).await }),
            // Hidden until the branch has received the product: with no lot there's no price yet. A
            // batch-tracked product's price belongs to the lot above.
            TextInput::make("unified_sale_price")
                .label("Selling price")
                .numeric()
                .min_value(0.01)
                .step("0.01")
                .prefix(|_: Cx| currency_symbol())
                .helper_text("A shortcut for this product's own \"Selling price\" field — saving this label updates it immediately, the same as editing it on the product page. Leave blank to keep the current price.")
                .visible_when(|cx: Cx| async move { Ok(unified_lot(&cx).await?.is_some()) })
                .column_span_full(),
        ])
        .columns(2)
}

fn quantity_section() -> Component {
    Section::make("How much one scan adds")
        .description("One unit unless you say otherwise — this is where a 250 g label, a 6-pack or a full box gets its own barcode.")
        .schema([
            TextInput::make("quantity")
                .label("Quantity per scan")
                .numeric()
                .required()
                .default(1)
                .min_value(0.0001)
                .max_value(1_000_000)
                .step("any")
                .disabled_when(|cx: Cx| async move { is_serial_tracked(&cx.get("product_id")).await })
                .helper_text(|cx: Cx| async move { unit_helper_text(&cx).await }),
            TextInput::make("label_name")
                .label("Printed name")
                .max_length(150)
                .placeholder(|cx: Cx| async move { Ok(chosen_product(&cx.get("product_id")).await?.map(|product| product.name)) })
                .helper_text("Optional — overrides the product name on the label itself. The till still shows the product.")
                .column_span_full(),
            Textarea::make("note")
                .max_length(500)
                .rows(2)
                .helper_text("For your own records only — it never appears on the printed label.")
                .column_span_full(),
        ])
        .columns(2)
}

fn active_branches(_cx: Cx, query: Builder<Branch>) -> Builder<Branch> {
    query.filter(Branch::is_active.eq(true))
}

async fn active_products(_cx: Cx, query: Builder<Product>) -> laravel::Result<Builder<Product>> {
    Ok(query.filter(Product::is_active.eq(true)))
}

/// The lots with stock and a price, of the form's own branch and not the one the user works in.
async fn offered_lots(cx: Cx, _query: Builder<StockBatch>) -> laravel::Result<Builder<StockBatch>> {
    let mut query = StockBatch::everywhere()
        .await?
        .filter(col("product_id").eq(cx.get("product_id").id()))
        .filter(StockBatch::active().await?)
        .filter(col("available_quantity").gt(0))
        .filter(col("sale_price").is_not_null());
    if let Some(branch) = cx.get("branch_id").id() {
        query = query.filter(col("branch_id").eq(branch));
    }

    Ok(query)
}

/// The available serials of the product that wear no label yet.
async fn free_serials(cx: Cx) -> laravel::Result<Value> {
    let available = Status::id_of(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE).await?;
    let mut query = ProductSerial::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .filter(col("product_id").eq(cx.get("product_id").id()))
    .filter(col("status_id").eq(available))
    .doesnt_have_where(ProductSerial::barcode_label, BarcodeLabel::visible().await?);
    if let Some(branch) = cx.get("branch_id").id() {
        query = query.filter(col("branch_id").eq(branch));
    }
    let serials = query.order_by(ProductSerial::serial_number.asc()).get().await?;

    Ok(pairs(
        serials.into_iter().map(|serial| (serial.id, serial.serial_number)),
    ))
}

/// `Product::find($productId)`.
async fn chosen_product(product_id: &Value) -> laravel::Result<Option<Product>> {
    match product_id.id() {
        Some(id) => Product::scoped().await?.find(id).await,
        None => Ok(None),
    }
}

async fn is_batch_tracked(product_id: &Value) -> laravel::Result<bool> {
    match product_id.id() {
        Some(id) => batch_service::product_is_batch_tracked(id).await,
        None => Ok(false),
    }
}

async fn is_serial_tracked(product_id: &Value) -> laravel::Result<bool> {
    match chosen_product(product_id).await? {
        Some(product) => product.tracks_serials().await,
        None => Ok(false),
    }
}

/// A serial brings its lot with it.
async fn takes_a_lot(cx: &Cx) -> laravel::Result<bool> {
    let product = cx.get("product_id");

    Ok(is_batch_tracked(&product).await? && !is_serial_tracked(&product).await?)
}

/// The pool of the chosen product at the chosen branch, unless it keeps its lots apart.
async fn unified_lot(cx: &Cx) -> laravel::Result<Option<StockBatch>> {
    let product = cx.get("product_id");
    let (Some(id), Some(branch)) = (product.id(), cx.get("branch_id").id()) else {
        return Ok(None);
    };
    if is_batch_tracked(&product).await? {
        return Ok(None);
    }

    batch_service::unified_batch_for(id, branch).await
}

/// Fills "Selling price" with the pool's price now.
async fn set_unified_price(cx: &Cx) -> laravel::Result<()> {
    let price = unified_lot(cx).await?.and_then(|lot| lot.sale_price).map(php::float);
    cx.set("unified_sale_price", price.map_or(Value::Null, Value::from));

    Ok(())
}

async fn unit_helper_text(cx: &Cx) -> laravel::Result<Option<String>> {
    let Some(product) = chosen_product(&cx.get("product_id")).await? else {
        return Ok(None);
    };
    let unit: Option<UnitOfMeasure> =
        lazy::one_with_trashed(product.base_unit.try_loaded(), product.base_unit_id).await?;

    Ok(unit.map(|unit| format!("Counted in the product's unit: {}.", unit.code)))
}

/// `BarcodeLabelResource::apply($data)`.
async fn apply(cx: &Cx, data: &Value) -> laravel::Result<BarcodeLabel> {
    let text = |name: &str| data[name].as_str().filter(|text| !text.is_empty()).map(str::to_owned);
    let label = barcode_label_service::create(&LabelData {
        product_id: data["product_id"].id().unwrap_or_default(),
        branch_id: data["branch_id"].id(),
        stock_batch_id: data["stock_batch_id"].id(),
        product_serial_id: data["product_serial_id"].id(),
        quantity: Some(if data["quantity"].is_null() {
            1.0
        } else {
            data["quantity"].float()
        }),
        unit_id: data["unit_id"].id(),
        label_name: text("label_name"),
        note: text("note"),
    })
    .await?;
    apply_unified_price(cx, &label, &data["unified_sale_price"]).await?;

    Ok(label)
}

/// Writes "Selling price" to the product's pool at the label's branch.
async fn apply_unified_price(cx: &Cx, label: &BarcodeLabel, price: &Value) -> laravel::Result<()> {
    if !php::is_numeric(&price.text()) || price.float() <= 0.0 {
        return Ok(());
    }
    let (Some(product), Some(branch)) = (product_of(label).await?, label.branch_id) else {
        return Ok(());
    };
    if product.tracks_batches().await? {
        return Ok(());
    }
    let price = price.float();
    if !batch_service::set_unified_sale_price_for_branch(&product, branch, price).await? {
        return Ok(());
    }
    let context = json!({
        "name": product.name,
        "code": product.sku,
        "branch_id": branch,
        "to": price,
        "via": "barcode_label",
    });
    audit_log::record("product.price_updated", &product, context).await?;
    Notification::make()
        .title("Selling price updated")
        .body("The next GRN received for this product will overwrite it with the price on that receipt.".to_owned())
        .success()
        .send(cx);

    Ok(())
}

async fn audit_created(label: &BarcodeLabel) -> laravel::Result<()> {
    let lot = match label.stock_batch_id {
        Some(id) => StockBatch::scoped().await?.find(id).await?,
        None => None,
    };
    let serial = match label.product_serial_id {
        Some(id) => ProductSerial::scoped().await?.find(id).await?,
        None => None,
    };
    let context = json!({
        "code": label.code,
        "product": product_of(label).await?.map(|product| product.name),
        "lot": lot.map(|lot| lot.internal_batch_number),
        "serial": serial.map(|serial| serial.serial_number),
        "base_quantity": php::number_format_with(php::float(label.base_quantity.clone()), 4, ".", ""),
    });
    audit_log::record("barcode_label.created", label, context).await?;

    Ok(())
}

pub struct ListBarcodeLabels;

#[async_trait]
impl Page for ListBarcodeLabels {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&BarcodeLabelResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            CreateAction::make().label("New label"),
            print_product_barcodes_action(),
        ])
    }
}

fn print_product_barcodes_action() -> Action {
    Action::make("printProductBarcodes")
        .label("Print product barcodes")
        .icon("heroicon-o-printer")
        .authorize(|_: Cx| async { Ok(can_print().await? && allows("isms_products.access").await?) })
        .modal_heading("Print product barcodes")
        .modal_description("Filter the catalog and select products across categories. Leave products empty to print all products matching the category filters.")
        .modal_submit_action_label("Open print preview")
        .schema(print_run_schema())
        .action(|cx: Cx| async move {
            let plan = product_plan(cx.data()).await?;
            if let Some(error) = plan.error {
                Notification::make().title("Cannot print this run").body(error).warning().send(&cx);

                return Ok(());
            }

            label_print::open(&cx, "products/barcodes/print", &plan.ids, Some(&plan.counts)).await
        })
}

fn print_run_schema() -> Vec<Component> {
    let is_fixed = |cx: Cx| cx.get("quantity_mode") == "fixed";
    let mut fields = vec![
        Select::make("main_categories")
            .label("Main categories")
            .multiple()
            .searchable()
            .options(main_category_options)
            .live()
            .after_state_updated(|cx: Cx| async move {
                cx.set("sub_categories", json!([]));
                Ok(())
            }),
        Select::make("sub_categories")
            .label("Subcategories")
            .multiple()
            .searchable()
            .options(sub_category_options)
            .live(),
        Select::make("products")
            .label("Products")
            .multiple()
            .searchable()
            .search_prompt("Search by product name, SKU or barcode")
            .search_results_using(search_products)
            // What was selected stays when the categories change.
            .option_labels_using(product_labels)
            .helper_text("Search and select products one at a time. Selections stay when you change categories. Leave empty to include all matching products.")
            .live(),
        Select::make("quantity_mode")
            .label("Labels per product")
            .options(pairs([
                ("one", "One per product"),
                ("fixed", "Fixed number per product"),
                ("stock", "Based on active stock"),
            ]))
            .default("one")
            .required()
            .live(),
        TextInput::make("fixed_copies")
            .label("Copies per product")
            .numeric()
            .default(1)
            .min_value(1)
            .max_value(bulk_product_barcode_print::MAX_COPIES)
            .required_when(is_fixed)
            .visible_when(is_fixed)
            .live_on_blur(),
    ];
    // A run of products has its own count of copies.
    fields.extend(
        label_print::schema()
            .into_iter()
            .filter(|field| field.name.as_deref() != Some("copies")),
    );
    fields.push(
        Placeholder::make("print_run_summary")
            .label("Print run")
            .content(print_run_summary),
    );

    fields
}

async fn print_run_summary(cx: Cx) -> laravel::Result<String> {
    let data = json!({
        "main_categories": cx.get("main_categories"),
        "sub_categories": cx.get("sub_categories"),
        "products": cx.get("products"),
        "quantity_mode": cx.get("quantity_mode"),
        "fixed_copies": cx.get("fixed_copies"),
    });
    let plan = product_plan(&data).await?;
    let count = |number: f64| php::number_format(number, 0);

    Ok(plan.error.unwrap_or_else(|| {
        format!(
            "{} products · {} barcode labels will print.",
            count(plan.products as f64),
            count(plan.labels as f64)
        )
    }))
}

async fn main_category_options(_cx: Cx) -> laravel::Result<Value> {
    let rows = MainCategory::scoped()
        .await?
        .order_by(MainCategory::name.asc())
        .get()
        .await?;

    Ok(pairs(rows.into_iter().map(|row| (row.id, row.name))))
}

async fn sub_category_options(cx: Cx) -> laravel::Result<Value> {
    let main = ids(&cx.get("main_categories"));
    let mut query = SubCategory::scoped().await?;
    if !main.is_empty() {
        query = query.filter(col("main_category_id").is_in(main));
    }
    let rows = query.order_by(SubCategory::name.asc()).get().await?;

    Ok(pairs(rows.into_iter().map(|row| (row.id, row.name))))
}

/// The chosen keys, each once.
fn ids(values: &Value) -> Vec<u64> {
    let unique: BTreeSet<u64> = values.as_array().into_iter().flatten().filter_map(State::id).collect();

    unique.into_iter().collect()
}

/// `ProductResource::getEloquentQuery()`: without the products of the packaging category.
async fn catalog_products() -> laravel::Result<Builder<Product>> {
    let mut query = Product::scoped().await?;
    if let Some(packaging) = MainCategory::packaging().await? {
        query = query.filter(col("products.main_category_id").ne(packaging.id));
    }

    Ok(query)
}

/// `ListBarcodeLabels::productQuery()`: the selected products, or those of the categories.
async fn product_query(main: Vec<u64>, sub: Vec<u64>, products: Vec<u64>) -> laravel::Result<Builder<Product>> {
    let mut query = catalog_products().await?;
    if !products.is_empty() {
        return Ok(query.filter(Product::id.is_in(products)));
    }
    if !main.is_empty() {
        query = query.filter(col("main_category_id").is_in(main));
    }
    if !sub.is_empty() {
        query = query.filter(col("sub_category_id").is_in(sub));
    }

    Ok(query)
}

async fn search_products(cx: Cx) -> laravel::Result<Value> {
    let query = product_query(
        ids(&cx.get("main_categories")),
        ids(&cx.get("sub_categories")),
        Vec::new(),
    )
    .await?;
    let columns = &product_search::COLUMNS;
    let search = cx.state().text();
    let found = product_search::options_for(query, &search, "name", columns, "id", product_search::LIMIT);

    found.await.map(pairs)
}

async fn product_labels(cx: Cx) -> laravel::Result<Value> {
    let chosen = ids(&cx.state());
    let products = catalog_products()
        .await?
        .filter(Product::id.is_in(chosen))
        .get()
        .await?;

    Ok(pairs(products.into_iter().map(|product| (product.id, product.name))))
}

/// `ListBarcodeLabels::productPlan()`: what the run prints, if the selection still holds.
async fn product_plan(data: &Value) -> laravel::Result<Plan> {
    let (main, sub) = (ids(data.at("main_categories")), ids(data.at("sub_categories")));
    let selected = ids(data.at("products"));
    let unavailable = || Plan {
        error: Some("The selection changed or is unavailable. Review the filters and products.".to_owned()),
        ..Plan::default()
    };

    let mains = MainCategory::scoped()
        .await?
        .filter(MainCategory::id.is_in(main.clone()));
    let mut subs = SubCategory::scoped().await?.filter(SubCategory::id.is_in(sub.clone()));
    if !main.is_empty() {
        subs = subs.filter(col("main_category_id").is_in(main.clone()));
    }
    if mains.count().await? as usize != main.len() || subs.count().await? as usize != sub.len() {
        return Ok(unavailable());
    }
    if !selected.is_empty() {
        let found = catalog_products()
            .await?
            .filter(Product::id.is_in(selected.clone()))
            .get()
            .await?;
        if found.len() != selected.len() || found.iter().any(|product| !ProductPrintLabel::is_printable(product)) {
            return Ok(unavailable());
        }
    }
    let mode = match data.at("quantity_mode") {
        Value::Null => "one".to_owned(),
        mode => mode.text(),
    };
    let copies = match data.at("fixed_copies") {
        Value::Null => 1,
        copies => copies.int(),
    };

    bulk_product_barcode_print::plan(product_query(main, sub, selected).await?, &mode, copies).await
}

pub struct CreateBarcodeLabel;

#[async_trait]
impl Page for CreateBarcodeLabel {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&BarcodeLabelResource)
    }

    async fn handle_record_creation(&self, cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let label = match apply(cx, data).await {
            Ok(label) => label,
            // The service's refusals are each about one field that's wrong for the product.
            Err(error) if exceptions::is(&error, "RuntimeException") => {
                return Err(exceptions::invalid("data.product_id", error.to_string()));
            }
            Err(error) => return Err(error),
        };
        audit_created(&label).await?;

        Ok(Some(Record::new(label)))
    }
}
