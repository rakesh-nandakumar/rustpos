//! `App\Filament\Resources\DealResource`, its pages and `Concerns\ChoosesDealProducts`: the list of
//! the deal's products under the form. Only the products left out are kept in the page; the rest is
//! worked out from the form as it stands.

use admin::prelude::*;
use laravel::db::{Builder, col, values};
use laravel::time::civil::{Date, DateTime};

use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::models::lookups::DiscountType;
use crate::models::promotions::{Deal, DealGroup};
use crate::models::purchasing::Supplier;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::{currency_code, plural, selects};
use crate::services::deal_price_check::DealPriceCheck;
use crate::services::{audit_log, cost_tracking, deal_service};
use crate::support::deals::{DealCoverage, GroupColumns, Listed};
use crate::support::{clock, json, php, shared};

const PER_PAGE: i64 = 25;

pub struct DealResource;

#[async_trait]
impl Resource for DealResource {
    fn config(&self) -> Config {
        Config {
            model: Deal::PHP_CLASS,
            slug: "deals",
            label: "deal",
            plural_label: "deals",
            module: "isms_deals",
            record_title: None,
            navigation: Some(Navigation {
                label: "Deals",
                icon: "heroicon-o-tag",
                group: Some("Promotions & Loyalty"),
                sort: 40,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListDeals),
            route("create", "/create", &CreateDeal),
            route("edit", "/{record}/edit", &EditDeal),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([details_section(), products_section()]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&DealResource, &cx).await })
            .empty_state_heading("No deals yet")
            .empty_state_description("Start a promotion to fill this board.")
            .description(table_info_box("Every deal, running or not. A running deal is taken off its products as they are scanned at the till. If a product is in more than one running deal, only the one created first applies. Click a row to edit it.")?)
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("discount_value")
                    .label("Discount")
                    .sortable()
                    .format_state_using(|cx: Cx| async move {
                        cx.record::<Deal>().discount_label(&currency_code().await?).await
                    }),
                TextColumn::make("covers")
                    .label("For")
                    .wrap()
                    .state(|cx: Cx| async move { coverage_text(&cx.record::<Deal>()).await })
                    .description(|cx: Cx| async move {
                        let left_out = picked_count(cx.record::<Deal>().id, true).await?;

                        Ok((left_out > 0).then(|| format!("{} left out", php::number_format(left_out as f64, 0))))
                    }),
                TextColumn::make("schedule")
                    .label("When")
                    .wrap()
                    .state(|cx: Cx| cx.record::<Deal>().schedule_text()),
                TextColumn::make("status")
                    .badge()
                    .state(|cx: Cx| cx.record::<Deal>().schedule_status())
                    .color(|cx: Cx| match cx.state().text().as_str() {
                        Deal::STATUS_RUNNING => "success",
                        Deal::STATUS_SCHEDULED => "info",
                        Deal::STATUS_PAUSED => "warning",
                        _ => "gray",
                    }),
            ])
            .filters([TernaryFilter::make("is_active").label("Active")])
            .default_sort("name")
            .record_actions([
                EditAction::make(),
                DeleteAction::make().after(|cx: Cx| async move {
                    let deal = cx.record::<Deal>();
                    audit_log::record("deal.deleted", &*deal, json!({ "name": deal.name })).await?;

                    Ok(())
                }),
            ]))
    }
}

fn details_section() -> Component {
    Section::make("Details")
        .description("While a deal is running, its products are discounted automatically as they are scanned. The deal replaces the discount an item normally starts with.")
        .schema([
            TextInput::make("name").required().max_length(150).column_span_full(),
            selects::record_picker::<DiscountType>("discount_type_id", "name")
                .label("Discount type")
                .required()
                .live()
                .helper_text("Percentage takes a % of each item's price. Fixed takes the same amount off each unit sold, e.g. Rs. 20 off every box."),
            TextInput::make("discount_value")
                .label("Discount")
                .required()
                .numeric()
                .min_value(0)
                .max_value(|cx: Cx| async move {
                    Ok((discount_code(&cx.get("discount_type_id")).await?.as_deref() == Some(DiscountType::PERCENTAGE))
                        .then_some(100))
                })
                // The price list below follows it.
                .live_debounce(500)
                .suffix(|cx: Cx| async move {
                    Ok((discount_code(&cx.get("discount_type_id")).await?.as_deref() == Some(DiscountType::PERCENTAGE))
                        .then_some("%"))
                })
                .helper_text(|cx: Cx| async move {
                    Ok(match discount_code(&cx.get("discount_type_id")).await?.as_deref() {
                        Some(DiscountType::FIXED) => "Fixed amount off per unit sold (applied to each unit of the quantity), e.g. Rs. 20 off each item.",
                        _ => "Percentage off the price of each unit sold, e.g. 10 = 10% off every item.",
                    })
                }),
            Toggle::make("is_active")
                .label("Active")
                .live()
                .default(true)
                .helper_text("On: the discount applies to sales right now. Off: the deal is paused and does nothing, but its settings are kept for later."),
            DatePicker::make("starts_at")
                .label("Start date")
                .live()
                .helper_text("Optional. Leave blank to start today."),
            DatePicker::make("ends_at")
                .label("End date")
                .live()
                .rule(|cx: Cx| async move {
                    let Some(end) = day(&cx.state()) else { return Ok(None) };
                    let kept = cx
                        .find_record::<Deal>()
                        .and_then(|deal| deal.ends_at)
                        .is_some_and(|ends| ends.date() == end.date());
                    let message = match day(&cx.get("starts_at")) {
                        Some(start) if end < start => Some("End date must be on or after the start date."),
                        None if end.date() < clock::today() && !kept => {
                            Some("With no start date the deal starts today, so it cannot end before today.")
                        }
                        _ => None,
                    };

                    Ok(message.map(str::to_owned))
                })
                .helper_text("Optional. The deal runs to the end of this day; leave blank for no end date."),
            Text::make(|cx: Cx| {
                let created = cx.find_record::<Deal>().and_then(|deal| deal.created_at);
                let starts = day(&cx.get("starts_at")).or(created);
                let text = Deal::describe_schedule(starts, day(&cx.get("ends_at")));

                match cx.get("is_active").truthy() {
                    true => text,
                    false => format!("{text} It is switched off, so it does nothing until you switch it on."),
                }
            })
            .weight("medium")
            .color(|cx: Cx| if cx.get("is_active").truthy() { "primary" } else { "warning" })
            .column_span_full(),
            Textarea::make("description").max_length(1000).column_span_full(),
        ])
        .columns(3)
        .column_span_full()
}

fn products_section() -> Component {
    let everything = |cx: Cx| cx.get("applies_to_all").truthy();

    Section::make("Products")
        .description("Choose whole groups of products, single products, or everything. Products added to a chosen group later join the deal by themselves.")
        .schema([
            Toggle::make("applies_to_all")
                .label("All products")
                .default(false)
                .live()
                .helper_text("On: the deal is for every product you sell.")
                .column_span_full(),
            groups_repeater().hidden_when(everything),
            selects::product_select("products", "products")
                .multiple()
                .label("Single products")
                .helper_text("Optional. Products to add on top of the groups above.")
                .hidden_when(everything)
                .live()
                .pivot_value("is_exempt", false)
                .pivot_timestamps()
                .column_span_full(),
            View::make("filament.deals.products")
                .view_data(|cx: Cx| async move { product_list(&cx).await })
                .column_span_full(),
        ])
        .column_span_full()
}

fn groups_repeater() -> Component {
    Repeater::make("groups")
        .relationship("groups", None)
        .label("Product groups")
        .helper_text("Each row adds every product that matches all of what is chosen in it. For all of a supplier's products choose only the supplier; for a whole category choose only the category.")
        .schema([
            selects::record_picker_from::<Supplier, _, _>("supplier_id", "name", |_: Cx, query| async move {
                Ok(query.order_by(Supplier::name.asc()))
            })
            .label("Supplier")
            .placeholder("Any supplier")
            .visible_when(|_: Cx| allows("isms_suppliers.access"))
            .live(),
            Select::make("main_category_id")
                .label("Main category")
                .placeholder("Any main category")
                .options(|_: Cx| async { main_category_options().await })
                .searchable()
                .live()
                .after_state_updated(|cx: Cx| async move {
                    let (sub, main) = (cx.get("sub_category_id"), cx.state());
                    if sub.truthy() && main.truthy() {
                        let chosen = SubCategory::scoped().await?.find(sub.int() as u64).await?;
                        if chosen.is_none_or(|chosen| chosen.main_category_id as i64 != main.int()) {
                            cx.set("sub_category_id", Value::Null);
                        }
                    }

                    Ok(())
                }),
            Select::make("sub_category_id")
                .label("Sub category")
                .placeholder("Any sub category")
                .options(|cx: Cx| async move { sub_category_options(cx.get("main_category_id").id()).await })
                .searchable()
                .live(),
        ])
        .columns(3)
        .default_items(1)
        .reorderable_when(false)
        .live()
        .add_action_label("Add another group")
        // A row with nothing chosen isn't saved.
        .mutate_row_before_create(|cx: Cx| async move {
            let row = cx.state();
            let blank = DealGroup::COLUMNS.iter().all(|column| !row[*column].truthy());

            Ok(if blank { Value::Null } else { row })
        })
        .column_span_full()
}

async fn main_category_options() -> laravel::Result<Value> {
    let categories = MainCategory::scoped()
        .await?
        .order_by(MainCategory::name.asc())
        .get()
        .await?;

    Ok(pairs(
        categories.into_iter().map(|category| (category.id, category.name)),
    ))
}

/// Named with their main category while none is chosen, as two can share a name.
async fn sub_category_options(main_category_id: Option<u64>) -> laravel::Result<Value> {
    let mut query = SubCategory::scoped().await?;
    if let Some(id) = main_category_id.filter(|id| *id != 0) {
        query = query.filter(SubCategory::main_category_id.eq(id));
    }
    let subs = query.order_by(SubCategory::name.asc()).get().await?;
    let mains = MainCategory::with_trashed().await?.get().await?;

    Ok(pairs(subs.into_iter().map(|sub| {
        let main = mains.iter().find(|main| main.id == sub.main_category_id);
        let name = match main.filter(|_| main_category_id.is_none_or(|id| id == 0)) {
            Some(main) => format!("{} ({})", sub.name, main.name),
            None => sub.name,
        };

        (sub.id, name)
    })))
}

/// A date from the form, or none; a half-typed one is none.
fn day(value: &Value) -> Option<DateTime> {
    let text = value.text();
    let date = text.get(..10)?.parse::<Date>().ok()?;

    Some(date.at(0, 0, 0, 0))
}

async fn discount_code(id: &Value) -> laravel::Result<Option<String>> {
    let Some(id) = id.id().filter(|id| *id != 0) else {
        return Ok(None);
    };
    let kind = DiscountType::scoped().await?.find(id).await?;

    Ok(kind.map(|kind| kind.code))
}

/// The keys in a list, or in an object that keeps one.
fn ids(value: &Value) -> Vec<u64> {
    match value {
        Value::Array(items) => items.iter().filter_map(State::id).collect(),
        Value::Object(items) => items.values().filter_map(State::id).collect(),
        _ => Vec::new(),
    }
}

/// The deal's products as the form and the ticks have them.
fn form_coverage(cx: &Cx) -> DealCoverage {
    let rows = cx.property("data.groups");
    let rows: Vec<&Value> = match &rows {
        Value::Object(rows) => rows.values().collect(),
        Value::Array(rows) => rows.iter().collect(),
        _ => Vec::new(),
    };
    let groups: Vec<GroupColumns> = rows
        .into_iter()
        .filter(|row| row.is_object())
        .map(|row| GroupColumns {
            supplier_id: row["supplier_id"].id(),
            main_category_id: row["main_category_id"].id(),
            sub_category_id: row["sub_category_id"].id(),
        })
        .collect();

    DealCoverage::new(
        cx.property("data.applies_to_all").truthy(),
        &groups,
        Listed::Ids(ids(&cx.property("data.products"))),
        Listed::Ids(ids(&cx.property("exemptIds"))),
    )
}

fn form_discount_value(cx: &Cx) -> f64 {
    json::numeric(&cx.property("data.discount_value")).map_or(0.0, |value| value.max(0.0))
}

async fn price_check(cx: &Cx) -> laravel::Result<DealPriceCheck> {
    let kind = discount_code(&cx.property("data.discount_type_id")).await?;
    let value = if kind.is_some() { form_discount_value(cx) } else { 0.0 };

    Ok(DealPriceCheck::new(
        form_coverage(cx),
        ids(&cx.property("exemptIds")),
        kind,
        value,
        cost_tracking::enabled().await?,
    ))
}

/// What `filament.deals.products` draws.
async fn product_list(cx: &Cx) -> laravel::Result<Value> {
    let coverage = form_coverage(cx);
    let kind = discount_code(&cx.property("data.discount_type_id")).await?;
    let show = cx.property("dealList").text();
    let search = cx.property("dealSearch").text();
    let mut list = json!({
        "costs": cost_tracking::enabled().await?,
        "chosen": !coverage.is_empty(),
        "priced": form_discount_value(cx) > 0.0 && kind.is_some(),
    });
    if coverage.is_empty() {
        return Ok(
            json!({ "list": list, "deal_list": show, "deal_search": search, "deal_page": cx.property("dealPage") }),
        );
    }

    let check = price_check(cx).await?;
    let total = check.count(&show, &search).await?;
    let pages = ((total + PER_PAGE - 1) / PER_PAGE).max(1);
    let page = cx.property("dealPage").int().max(1).min(pages);
    cx.set_property("dealPage", page);
    let rows = check.rows(&show, &search, page, PER_PAGE).await?;

    // Other deals on the same products: only one applies, the older one.
    let mut overlaps = Vec::new();
    let mut elsewhere = serde_json::Map::new();
    let own_id = cx.find_record::<Deal>().map(|deal| deal.id);
    let starts = day(&cx.property("data.starts_at"));
    let ends = day(&cx.property("data.ends_at"));
    let shown: Vec<u64> = rows.iter().map(|row| row.id).collect();
    for other in deal_service::overlapping(starts, ends, own_id).await? {
        let theirs = other.coverage().await?;
        let shared_products = async || -> laravel::Result<Builder<Product>> {
            let ours = coverage.covered().await?.filter(Product::is_active.eq(true));

            Ok(theirs.constrain(ours, false))
        };
        let count = shared_products().await?.count().await?;
        if count == 0 {
            continue;
        }

        let wins = own_id.is_none_or(|own| other.id < own);
        overlaps.push(json!({ "name": other.name, "wins": wins, "count": count }));

        let on_page = shared_products().await?.filter(col("products.id").is_in(shown.clone()));
        for id in on_page.pluck(Product::id).await? {
            elsewhere
                .entry(id.to_string())
                .or_insert_with(|| json!({ "name": other.name, "wins": wins }));
        }
    }

    list["counts"] = json!(check.counts().await?);
    list["rows"] = json!(rows);
    list["total"] = total.into();
    list["pages"] = pages.into();
    list["perPage"] = PER_PAGE.into();
    list["overlaps"] = overlaps.into();
    list["elsewhere"] = elsewhere.into();

    Ok(json!({ "list": list, "deal_list": show, "deal_search": search, "deal_page": page }))
}

/// The page's own properties.
fn mount_list(cx: &Cx, exempt: Vec<u64>) {
    cx.set_property("exemptIds", json!(exempt));
    cx.set_property("dealList", "all");
    cx.set_property("dealSearch", "");
    cx.set_property("dealPage", 1);
}

fn list_updated(cx: &Cx, path: &str) {
    if path == "dealList" || path == "dealSearch" {
        cx.set_property("dealPage", 1);
    }
}

/// The buttons of the list; `false` for a method that isn't one of them.
async fn list_call(cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<bool> {
    let mut exempt = ids(&cx.property("exemptIds"));
    match method {
        "toggleDealProduct" => {
            let id = arguments.first().map_or(0, State::int).max(0) as u64;
            if exempt.contains(&id) {
                exempt.retain(|other| *other != id);
            } else {
                exempt.push(id);
            }
        }
        "exemptDealList" | "includeDealList" => {
            let show = cx.property("dealList").text();
            let search = cx.property("dealSearch").text();
            let listed = price_check(cx).await?.ids(&show, &search).await?;
            if method == "exemptDealList" {
                for id in listed {
                    if !exempt.contains(&id) {
                        exempt.push(id);
                    }
                }
            } else {
                exempt.retain(|id| !listed.contains(id));
            }
            cx.set_property("dealPage", 1);
        }
        _ => return Ok(false),
    }
    cx.set_property("exemptIds", json!(exempt));

    Ok(true)
}

/// The rows of `deal_products` that are picked into the deal, or left out of it.
fn pivot_rows(deal_id: u64, exempt: bool) -> Builder {
    shared::table("deal_products")
        .filter(col("deal_id").eq(deal_id))
        .filter(col("is_exempt").eq(exempt))
}

async fn picked_count(deal_id: u64, exempt: bool) -> laravel::Result<u64> {
    let listed = pivot_rows(deal_id, exempt).select(["product_id"]);

    Ok(Product::scoped()
        .await?
        .filter(col("products.id").is_in(listed))
        .count()
        .await?)
}

/// "Acme Ltd; Biscuits · Cream; 3 single products".
async fn coverage_text(deal: &Deal) -> laravel::Result<String> {
    if deal.applies_to_all {
        return Ok("All products".to_owned());
    }
    let groups = DealGroup::scoped()
        .await?
        .filter(DealGroup::deal_id.eq(deal.id))
        .order_by(DealGroup::id.asc())
        .get()
        .await?;
    let mut parts = Vec::new();
    for group in &groups {
        let label = group.label().await?;
        if !label.is_empty() {
            parts.push(label);
        }
    }
    let single = picked_count(deal.id, false).await?;
    if single > 0 {
        parts.push(format!("{single} single {}", plural("product", single as i64)));
    }

    Ok(match parts.is_empty() {
        true => "No products".to_owned(),
        false => parts.join("; "),
    })
}

/// Runs after the groups and picked products are written.
async fn save_deal_products(cx: &Cx, audit_action: &str) -> laravel::Result<()> {
    let id = cx.record::<Deal>().id;

    // A group left blank covers nothing: not worth keeping.
    DealGroup::scoped()
        .await?
        .filter(DealGroup::deal_id.eq(id))
        .filter(col("supplier_id").is_null() & col("main_category_id").is_null() & col("sub_category_id").is_null())
        .delete()
        .await?;
    let mut deal = Deal::scoped().await?.find_or_fail(id).await?;

    // Only products the deal is pointed at can be left out of it.
    let ticked = ids(&cx.property("exemptIds"));
    let exempt: Vec<u64> = match ticked.is_empty() {
        true => Vec::new(),
        false => {
            deal.coverage()
                .await?
                .matched()
                .await?
                .filter(col("products.id").is_in(ticked))
                .order_by(Product::id.asc())
                .pluck(Product::id)
                .await?
        }
    };
    pivot_rows(id, true).delete().await?;
    for product_id in &exempt {
        let row = values! {}
            .set("deal_id", id)
            .set("product_id", *product_id)
            .set("is_exempt", true)
            .set("created_at", clock::now())
            .set("updated_at", clock::now());
        shared::table("deal_products").insert(row).await?;
    }
    cx.set_property("exemptIds", json!(exempt));

    // The groups are rows of their own, so the tills are told by this that the deal has changed.
    deal.update().updated_at(Some(clock::now())).await?;

    let counts = price_check(cx).await?.counts().await?;
    let context = json!({
        "name": deal.name,
        "products": counts.covered,
        "left_out": counts.exempt,
        "below_cost": counts.below,
    });
    audit_log::record(audit_action, &deal, context).await?;

    if counts.below > 0 && deal.schedule_status() != Deal::STATUS_ENDED {
        let sells = if counts.below == 1 {
            "product sells"
        } else {
            "products sell"
        };
        Notification::make()
            .title(format!(
                "{} {sells} below cost in this deal",
                php::number_format(counts.below as f64, 0)
            ))
            .body(
                "Open the deal and choose “Below cost” above the product list to see them, or to leave them out."
                    .to_owned(),
            )
            .warning()
            .persistent()
            .send(cx);
    }

    Ok(())
}

pub struct ListDeals;

#[async_trait]
impl Page for ListDeals {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DealResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateDeal;

#[async_trait]
impl Page for CreateDeal {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DealResource)
    }

    // The list of products left out belongs to one deal.
    fn can_create_another(&self) -> bool {
        false
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        mount_list(cx, Vec::new());

        Ok(())
    }

    async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        list_updated(cx, path);

        Ok(())
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        match list_call(cx, method, arguments).await? {
            true => Ok(()),
            false => {
                Plain(PageKind::CreateRecord, &DealResource)
                    .call(cx, method, arguments)
                    .await
            }
        }
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        save_deal_products(cx, "deal.created").await
    }
}

pub struct EditDeal;

#[async_trait]
impl Page for EditDeal {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DealResource)
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        let listed = pivot_rows(cx.record::<Deal>().id, true).select(["product_id"]);
        let exempt = Product::scoped()
            .await?
            .filter(col("products.id").is_in(listed))
            .order_by(Product::id.asc())
            .pluck(Product::id)
            .await?;
        mount_list(cx, exempt);

        Ok(())
    }

    async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        list_updated(cx, path);

        Ok(())
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        match list_call(cx, method, arguments).await? {
            true => Ok(()),
            false => {
                Plain(PageKind::EditRecord, &DealResource)
                    .call(cx, method, arguments)
                    .await
            }
        }
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        save_deal_products(cx, "deal.updated").await
    }
}
