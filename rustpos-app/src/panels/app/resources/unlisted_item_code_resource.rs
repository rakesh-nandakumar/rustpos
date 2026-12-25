//! `App\Filament\Resources\UnlistedItemCodeResource` and its pages: "*1", "*2", "2", typed in the
//! till's search box, each open the unlisted item already filled in.

use admin::prelude::*;
use laravel::db::Condition;

use crate::models::Department;
use crate::models::catalog::{MainCategory, Product, SubCategory, UnlistedItemCode};
use crate::models::lookups::UnitOfMeasure;
use crate::panels::app::concerns::{changed_columns, standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::filters;
use crate::services::audit_log;
use crate::support::{php, shared};
use crate::tenancy::context;

pub struct UnlistedItemCodeResource;

#[async_trait]
impl Resource for UnlistedItemCodeResource {
    fn config(&self) -> Config {
        Config {
            model: UnlistedItemCode::PHP_CLASS,
            slug: "unlisted-item-codes",
            label: "Unlisted Item Code",
            plural_label: "Unlisted Item Codes",
            module: "isms_unlisted_codes",
            record_title: None,
            navigation: Some(Navigation {
                label: "Unlisted Item Codes",
                icon: "heroicon-o-hashtag",
                group: Some("Master Data"),
                sort: 26,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListUnlistedItemCodes),
            route("create", "/create", &CreateUnlistedItemCode),
            route("edit", "/{record}/edit", &EditUnlistedItemCode),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            code_section(),
            categories_section(),
            defaults_section(),
        ]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .with(["mainCategory", "subCategory", "product"])
            .computed("has_sales", "SELECT COUNT(*) FROM invoice_items WHERE invoice_items.unlisted_item_code_id = unlisted_item_codes.id AND invoice_items.tenant_id = unlisted_item_codes.tenant_id")
            .record_url(|cx: Cx| async move { standard_record_url(&UnlistedItemCodeResource, &cx).await })
            .empty_state_heading("No unlisted item codes yet")
            .empty_state_description("Add a code such as *1 for goods you sell without a product, or use \"Add from products\" to turn existing stand-in products into codes.")
            .description(table_info_box("Shortcut codes for unlisted items. At the POS, type a code (for example *1) in the search box and press Enter: the unlisted item is filled in with the name, unit, categories, price and discount below, and the cursor goes name → quantity → unit price → discount (in the keyboard layout, right in the bill's row). The sale keeps no stock. See what each code sold under Reports → Unlisted Item Sales.")?)
            .columns([
                TextColumn::make("code").badge().font_family("mono").searchable().sortable(),
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("department.name").label("Department").placeholder("—").toggleable(),
                TextColumn::make("category")
                    .label("Category")
                    .state(|cx: Cx| category_label(&cx))
                    .placeholder("—"),
                TextColumn::make("unit.name").label("Unit").placeholder("—"),
                TextColumn::make("default_price")
                    .label("Default price")
                    .numeric()
                    .decimal_places(2)
                    .placeholder("Typed at the till")
                    .sortable(),
                TextColumn::make("default_discount")
                    .label("Default discount")
                    .state(|cx: Cx| cx.record::<UnlistedItemCode>().discount_label())
                    .placeholder("—"),
                TextColumn::make("product.name")
                    .label("Linked product")
                    .description(|cx: Cx| cx.related::<Product>("product").map(|product| product.sku.clone()))
                    .placeholder("—")
                    .toggleable(),
                IconColumn::make("is_active").boolean().label("Active"),
            ])
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                SelectFilter::make("department_id")
                    .label("Department")
                    .relationship("department", "name")
                    .searchable()
                    .preload(),
                SelectFilter::make("unit_id")
                    .label("Unit")
                    .relationship("unit", "name")
                    .searchable()
                    .preload(),
                filters::toggle("linked", "Linked to a product", |query: Builder<UnlistedItemCode>| {
                    query.filter(UnlistedItemCode::product_id.is_not_null())
                }),
            ])
            .default_sort("code")
            .record_actions([
                EditAction::make(),
                // A code that has been sold stays, so its sales keep it in the report.
                DeleteAction::make()
                    .hidden_when(|cx: Cx| cx.any_record().is_some_and(|code| code.get("has_sales").int() > 0))
                    .after(deleted),
            ]))
    }
}

fn code_section() -> Component {
    Section::make("Code")
        .description("What the cashier types in the POS search box, then Enter. The unlisted item is filled in from this code — in the keyboard layout it goes straight onto the bill and is typed in the row, in the touch layout the unlisted item dialog opens. The cashier can still change the name, and goes on to the quantity, unit price and discount. It sells without stock, like any unlisted item.")
        .schema([
            TextInput::make("code")
                .required()
                .max_length(30)
                .default(|_: Cx| UnlistedItemCode::next_suggested_code())
                .regex("/^[A-Za-z0-9*#+.\\/_-]+$/")
                .validation_messages(json!({ "regex": "Use letters, digits and * # + . / _ - only, with no spaces." }))
                .helper_text("By convention codes start with * (*1, *2 …). Plain codes such as 2 work too. A code wins over a product with the same barcode or SKU.")
                .unique(Unique::default().filter(of_the_tenant))
                .live_on_blur()
                .after_state_updated(|cx: Cx| async move {
                    cx.set("code", UnlistedItemCode::normalize(&cx.state().text()));
                    Ok(())
                })
                .hint(product_with_code)
                .hint_color("warning"),
            TextInput::make("name")
                .required()
                .max_length(100)
                .default(UnlistedItemCode::DEFAULT_NAME)
                .helper_text("The line's name on the bill. The cashier can change it on each sale."),
            Toggle::make("is_active")
                .label("Active")
                .default(true)
                .helper_text("Inactive codes are not recognised at the till. Their past sales stay in the report."),
        ])
        .columns(3)
}

fn categories_section() -> Component {
    Section::make("Filed under")
        .description("The department and categories the line is filed under. Leave them empty if the code is not for one kind of goods.")
        .schema([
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
                    cx.set("sub_category_id", Value::Null);
                    Ok(())
                }),
            Select::make("main_category_id")
                .label("Main category")
                .options(|cx: Cx| async move {
                    let mut query = MainCategory::scoped().await?;
                    if cx.get("department_id").truthy() {
                        query = query.filter(MainCategory::department_id.eq(cx.get("department_id").id()));
                    }
                    let categories = query.order_by(MainCategory::name.asc()).get().await?;

                    Ok(pairs(categories.into_iter().map(|row| (row.id, row.name))))
                })
                .searchable()
                .live()
                .after_state_updated(|cx: Cx| async move {
                    cx.set("sub_category_id", Value::Null);
                    Ok(())
                }),
            Select::make("sub_category_id")
                .label("Sub category")
                .options(|cx: Cx| async move {
                    let Some(parent) = cx.get("main_category_id").id() else {
                        return Ok(json!([]));
                    };
                    let children = SubCategory::scoped().await?.filter(SubCategory::main_category_id.eq(parent));
                    let children = children.order_by(SubCategory::name.asc()).get().await?;

                    Ok(pairs(children.into_iter().map(|row| (row.id, row.name))))
                })
                .searchable()
                .disabled_when(|cx: Cx| !cx.get("main_category_id").truthy())
                .placeholder(|cx: Cx| match cx.get("main_category_id").truthy() {
                    true => "Select an option",
                    false => "Pick a main category first",
                }),
        ])
        .columns(3)
}

fn defaults_section() -> Component {
    let has_discount = |cx: Cx| cx.get("default_discount_type").filled();

    Section::make("Defaults at the till")
        .schema([
            Select::make("unit_id")
                .label("Unit of measure")
                .options(|_: Cx| async {
                    let units = UnitOfMeasure::scoped().await?.filter(UnitOfMeasure::is_active.eq(true));
                    let units = units
                        .order_by(UnitOfMeasure::sort_order.asc())
                        .order_by(UnitOfMeasure::name.asc())
                        .get()
                        .await?;

                    Ok(pairs(units.into_iter().map(|row| (row.id, row.name))))
                })
                .searchable()
                .placeholder("None"),
            TextInput::make("default_price")
                .label("Default unit price")
                .numeric()
                .min_value(0)
                .max_value(99_999_999.99)
                .placeholder("Typed at the till")
                .helper_text("Filled in as the unit price; the cashier can change it. Leave empty to type it each time."),
            Select::make("default_discount_type")
                .label("Default discount")
                .options(pairs([
                    (UnlistedItemCode::DISCOUNT_PERCENTAGE, "Percentage (%)"),
                    (UnlistedItemCode::DISCOUNT_FIXED, "Amount off each unit"),
                ]))
                .placeholder("No discount")
                .helper_text("Put on the line as soon as the code is rung up, even before the price is typed. The cashier can change or clear it."),
            // The browser alone shows and names it; its limits are checked on save.
            TextInput::make("default_discount_value")
                .label_js("$get('default_discount_type') === 'fixed' ? 'Discount per unit' : 'Discount %'")
                .validation_attribute("discount")
                .mark_as_required()
                .visible_js("!! $get('default_discount_type')")
                .numeric()
                .required_with("default_discount_type")
                .rules(move |cx: Cx| match has_discount(cx) {
                    true => "min:0.01",
                    false => "",
                })
                .rules(move |cx: Cx| {
                    let price = cx.get("default_price").float();
                    let most = match cx.get("default_discount_type") == UnlistedItemCode::DISCOUNT_PERCENTAGE {
                        true => 100.0,
                        false if price > 0.0 => price,
                        false => 99_999_999.99,
                    };

                    match has_discount(cx) {
                        true => format!("max:{}", php::float_to_string(most)),
                        false => String::new(),
                    }
                })
                .validation_messages(json!({
                    "max": "At most 100% — or, off each unit, no more than the default unit price.",
                }))
                .dehydrated_when(has_discount),
            Select::make("product_id")
                .label("Linked product (optional)")
                .search_results_using(|cx: Cx| async move {
                    let search = cx.state().text();
                    let pattern = format!("%{search}%");
                    let found = Product::name.like(pattern.as_str())
                        | Product::sku.like(pattern.as_str())
                        | crate::support::text::eq("products.barcode", &search)?;
                    let products = Product::scoped().await?.filter(found);
                    let products = products.order_by(Product::sku.asc()).limit(50).get().await?;

                    Ok(pairs(products.iter().map(|product| (product.id, code_and_name(product)))))
                })
                .option_label_using(|cx: Cx| async move {
                    let Some(id) = cx.state().id() else { return Ok(None) };
                    let product = Product::with_trashed().await?.find(id).await?;

                    Ok(product.map(|product| code_and_name(&product)))
                })
                .live()
                .after_state_updated(fill_from_product)
                .helper_text("A product you used to sell in place of this code (for example \"2 COSMETIC ITEM\" at Rs 1). Its sales are counted under this code in the Unlisted Item Sales report.")
                .column_span_full(),
        ])
        .columns(4)
}

fn code_and_name(product: &Product) -> String {
    php::trim(&format!("{} — {}", product.sku, product.name)).to_owned()
}

async fn of_the_tenant(_cx: Cx) -> laravel::Result<Condition> {
    Ok(laravel::db::col("tenant_id").eq(context::current().tenant_id()))
}

/// A warning when a product already answers to this code.
async fn product_with_code(cx: Cx) -> laravel::Result<Option<String>> {
    let code = UnlistedItemCode::normalize(&cx.get("code").text());
    if code.is_empty() {
        return Ok(None);
    }
    let same = crate::support::text::eq("products.sku", &code)? | crate::support::text::eq("products.barcode", &code)?;
    let product = Product::scoped().await?.filter(same).first().await?;

    Ok(product
        .filter(|product| product.id.to_string() != cx.get("product_id").text())
        .map(|product| {
            format!(
                "Product \"{}\" has this code too. At the till, the unlisted item code is used.",
                product.name
            )
        }))
}

/// Fills in only what is still empty: a product picked to link its sales never overwrites what was
/// already set up here.
async fn fill_from_product(cx: Cx) -> laravel::Result<()> {
    let Some(id) = cx.state().id() else { return Ok(()) };
    let Some(product) = Product::scoped().await?.find(id).await? else {
        return Ok(());
    };
    let attributes = serde_json::to_value(UnlistedItemCode::attributes_from_product(&product))?;
    for (field, value) in admin::value::entries(&attributes) {
        if ["product_id", "code"].contains(&field.as_str()) || value.is_null() {
            continue;
        }
        let current = cx.get(&field);
        let is_empty = current.is_null() || current == "";
        if is_empty || (field == "name" && current == UnlistedItemCode::DEFAULT_NAME) {
            cx.set(&field, value);
        }
    }

    Ok(())
}

fn category_label(cx: &Cx) -> String {
    let names = [
        cx.related::<MainCategory>("mainCategory")
            .map(|category| category.name.clone()),
        cx.related::<SubCategory>("subCategory")
            .map(|category| category.name.clone()),
    ];
    let names: Vec<_> = names
        .into_iter()
        .flatten()
        .filter(|name| !php::empty(Some(name)))
        .collect();

    names.join(" › ")
}

async fn deleted(cx: Cx) -> laravel::Result<()> {
    let code = cx.record::<UnlistedItemCode>();
    let context = json!({
        "code": code.code,
        "name": code.name,
        "description": format!("Deleted unlisted item code {} (\"{}\").", code.code, code.name),
    });
    audit_log::record("unlisted_item_code.deleted", &*code, context).await?;

    Ok(())
}

pub struct ListUnlistedItemCodes;

#[async_trait]
impl Page for ListUnlistedItemCodes {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&UnlistedItemCodeResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            Action::make("salesReport")
                .label("Sales report")
                .icon("heroicon-o-chart-bar")
                .color("gray")
                .url(|_: Cx| admin::panel::page_url("reports/unlisted-item-sales"))
                .visible_when(|_: Cx| allows("reports_unlisted_sales.access")),
            from_products_action(),
            CreateAction::make(),
        ])
    }
}

/// Turns the products that stand in for "type the price" goods into codes. The products stay as
/// they are, and are linked, so that their past sales count under the code.
fn from_products_action() -> Action {
    Action::make("fromProducts")
        .label("Add from products")
        .icon("heroicon-o-squares-plus")
        .color("gray")
        .visible_when(|_: Cx| async { UnlistedItemCodeResource.can_create().await })
        .modal_heading("Add codes from products")
        .modal_description("Products with a short code (up to three characters, such as *1, 2 or 3) or a code starting with *. Each one you tick becomes an unlisted item code with the product's code, name, categories and unit. A selling price of Rs 1 or less is treated as \"typed at the till\". The product is linked, so its past sales show under the code in the Unlisted Item Sales report.")
        .modal_submit_action_label("Add codes")
        .schema([CheckboxList::make("product_ids")
            .label("Products")
            .options(candidates)
            .no_search_results_message("No products match.")
            .searchable()
            .bulk_toggleable()
            .columns(1)
            .required()
            .validation_messages(json!({
                "required": "Tick at least one product. If the list is empty, no product has a short code that is not a code already.",
            }))])
        .action(add_from_products)
}

async fn candidates(_cx: Cx) -> laravel::Result<Value> {
    let products = UnlistedItemCode::candidate_products()
        .await?
        .with(Product::main_category)
        .with(Product::sub_category)
        .limit(200)
        .get()
        .await?;

    Ok(pairs(
        products.iter().map(|product| (product.id, candidate_label(product))),
    ))
}

fn candidate_label(product: &Product) -> String {
    let names = [
        product.main_category.as_ref().map(|category| category.name.as_str()),
        product.sub_category.as_ref().map(|category| category.name.as_str()),
    ];
    let names: Vec<_> = names
        .into_iter()
        .flatten()
        .filter(|name| !php::empty(Some(name)))
        .collect();
    let category = match names.is_empty() {
        true => String::new(),
        false => format!(" · {}", names.join(" › ")),
    };
    let price = product.default_selling_price.clone().map_or(0.0, php::float);
    let price = match price > 1.0 {
        true => php::number_format(price, 2),
        false => "price at the till".to_owned(),
    };

    format!("{} — {}{category} · {price}", product.sku, product.name)
}

async fn add_from_products(cx: Cx) -> laravel::Result<()> {
    let chosen = cx.data().at("product_ids").clone();
    let chosen: Vec<u64> = chosen.as_array().into_iter().flatten().filter_map(State::id).collect();
    let (created, skipped) = shared::transaction(async |_| {
        let (mut created, mut skipped) = (Vec::new(), Vec::new());
        for product in Product::scoped().await?.filter(Product::id.is_in(chosen.clone())).get().await? {
            let attributes = UnlistedItemCode::attributes_from_product(&product);
            let is_taken = crate::support::text::eq("unlisted_item_codes.code", &attributes.code)?;
            if attributes.code.is_empty() || UnlistedItemCode::scoped().await?.filter(is_taken).exists().await? {
                skipped.push(match php::empty(Some(&product.sku)) {
                    true => product.name.clone(),
                    false => product.sku.clone(),
                });
                continue;
            }
            let mut attributes = serde_json::to_value(attributes)?;
            attributes["is_active"] = true.into();
            let model = admin::registry::model(UnlistedItemCode::PHP_CLASS)?;
            let code = (model.create)(attributes).await?;
            let code = code.model::<UnlistedItemCode>().expect("the row is a code");
            let context = json!({
                "code": code.code,
                "name": code.name,
                "product_id": product.id,
                "description": format!("Created unlisted item code {} (\"{}\") from product {}.", code.code, code.name, product.sku),
            });
            audit_log::record("unlisted_item_code.created", &*code, context).await?;
            created.push(code.code.clone());
        }

        Ok((created, skipped))
    })
    .await?;

    let title = match created.len() {
        0 => "No codes added".to_owned(),
        1 => format!("1 code added: {}", created[0]),
        count => format!("{count} codes added: {}", created.join(", ")),
    };
    let notice = Notification::make().title(title);
    let notice = match skipped.is_empty() {
        true => notice,
        false => notice.body(format!("Already a code, so skipped: {}.", skipped.join(", "))),
    };
    match created.is_empty() {
        true => notice.warning().send(&cx),
        false => notice.success().send(&cx),
    }

    Ok(())
}

pub struct CreateUnlistedItemCode;

#[async_trait]
impl Page for CreateUnlistedItemCode {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&UnlistedItemCodeResource)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        let code = cx.record::<UnlistedItemCode>();
        let context = json!({
            "code": code.code,
            "name": code.name,
            "description": format!("Created unlisted item code {} (\"{}\").", code.code, code.name),
        });
        audit_log::record("unlisted_item_code.created", &*code, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        UnlistedItemCodeResource.url("index", None).await.map(Some)
    }
}

pub struct EditUnlistedItemCode;

#[async_trait]
impl Page for EditUnlistedItemCode {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&UnlistedItemCodeResource)
    }

    async fn before_save(&self, cx: &Cx) -> laravel::Result<()> {
        cx.keep(
            "before",
            cx.any_record().map(|code| code.attributes()).unwrap_or_default(),
        );

        Ok(())
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        let code = cx.record::<UnlistedItemCode>();
        let after = cx.any_record().map(|code| code.attributes()).unwrap_or_default();
        let changed = changed_columns(&cx.kept("before"), &after);
        let list = match changed.is_empty() {
            true => String::new(),
            false => format!(" — changed: {}", changed.join(", ")),
        };
        let context = json!({
            "code": code.code,
            "name": code.name,
            "changed": changed,
            "description": format!("Updated unlisted item code {} (\"{}\"){list}.", code.code, code.name),
        });
        audit_log::record("unlisted_item_code.updated", &*code, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        UnlistedItemCodeResource.url("index", None).await.map(Some)
    }
}
