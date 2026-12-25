//! The form of `ProductResource`.

use admin::prelude::*;
use laravel::db::{Condition, col};
use laravel::model::Relation;

use super::prices::{default_prices, markup};
use super::{free_codes, lots, opening_stock};
use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::models::lookups::UnitOfMeasure;
use crate::models::purchasing::Supplier;
use crate::models::{BranchStock, Department};
use crate::panels::app::support::{currency_symbol, selects};
use crate::services::product_tracking_settings::{self as tracking, TrackingFlags};
use crate::services::{
    ai_brand, category_sku_service, cost_breakdown, cost_tracking, discount_limits, in_house_barcodes, pos_settings,
    price_settings, product_barcodes, sort_code_generator, vat_settings,
};
use crate::support::{php, quantity, stored_image};
use crate::tenancy::context;

pub async fn form(_cx: &Cx) -> laravel::Result<Schema> {
    let defaults = pos_settings::for_current_tenant().await?.default_product_attributes;
    let defaults: Vec<String> = defaults.into_iter().map(|attribute| attribute.key).collect();
    let mut sections = vec![
        details(),
        pricing(),
        default_prices(),
        opening_stock::section(),
        replenishment(),
        image_and_description(),
    ];
    // A workspace that has attributes of its own fills them in early.
    let place = if defaults.is_empty() { sections.len() } else { 1 };
    sections.insert(place, attributes(defaults));

    Ok(Schema::components(sections))
}

/// `Department::unique` and its like: a name in the tenant.
async fn of_the_tenant(_cx: Cx) -> laravel::Result<Condition> {
    Ok(col("tenant_id").eq(context::current().tenant_id()))
}

fn name_and_description(unique: Unique) -> [Component; 2] {
    [
        TextInput::make("name").required().max_length(100).unique(unique),
        Textarea::make("description").max_length(500),
    ]
}

fn details() -> Component {
    Section::make("Details")
        .description("The product's identity, category and how its stock is tracked. The tracking flags start from the base unit and are yours to change - what you save here is what stock, pricing and sales use.")
        .column_span_full()
        .schema([
            TextInput::make("name").required().max_length(200).column_span_full(),
            // The Barcode box comes last, when all of these say which series its code belongs to.
            supplier_field(),
            department_field(),
            main_category_field(),
            sub_category_field(),
            selects::relation_select("base_unit_id", "baseUnit", "name")
                .relationship_query::<UnitOfMeasure, _>(|_: Cx, query: Builder<UnitOfMeasure>| {
                    query.filter(UnitOfMeasure::is_active.eq(true))
                })
                .label("Base Unit")
                .required()
                .helper_text("How this product is counted, weighed or measured (e.g. PCS, KG, BOX). Choosing it pre-fills the tracking toggles below - a starting point you can change.")
                .live()
                .after_state_updated(|cx: Cx| async move { apply_unit_tracking_defaults(&cx, cx.state().id()).await }),
            Toggle::make("is_active")
                .default(true)
                .helper_text("On: the product can be sold and appears in sale lists. Off: it stays here with its stock, but cannot be sold or picked for new sales until switched back on."),
            Placeholder::make("tracking_mode_notice")
                .label("Tracking")
                .content(|_: Cx| tracking::description())
                .visible_when(|_: Cx| async { Ok(!tracking::is_flexible().await?) })
                .column_span_full(),
            tracking_profile_field(),
            Toggle::make("is_batch_tracked")
                .label("Batch-tracked")
                .default(true)
                .helper_text("Prefilled from the base unit, then yours to change - what you save here is what applies. On: stock is tracked per batch/lot with individual batch numbers, manufacture/expiry dates, and batch-specific pricing. Off: stock is a single unified pool with one editable selling price, overwritten on each GRN.")
                .live()
                .visible_when(|_: Cx| tracking::is_unrestricted())
                .after_state_updated(|cx: Cx| async move {
                    if !cx.state().truthy() {
                        cx.set("is_expiry_tracked", false);
                        cx.set("is_serial_tracked", false);
                    }

                    Ok(())
                }),
            Toggle::make("is_serial_tracked")
                .label("Serial-tracked")
                .default(false)
                .live()
                .helper_text("Prefilled from the base unit, then yours to change. On: every unit received on a GRN must carry its own serial number before the receipt can be confirmed. Only available for batch-tracked products — a serial number is a fact about one item inside a lot, so it cannot exist without one.")
                .visible_when(|_: Cx| tracking::is_unrestricted())
                .disabled_when(|cx: Cx| !cx.get("is_batch_tracked").truthy())
                .after_state_hydrated(|cx: Cx| async move { off_without_batches(&cx, "is_serial_tracked") })
                .after_state_updated(|cx: Cx| async move { off_without_batches(&cx, "is_serial_tracked") }),
            Toggle::make("is_expiry_tracked")
                .label("Expiry-tracked")
                .default(false)
                .live()
                .helper_text("On: every GRN line must carry an expiry date, and barcode-driven sales take stock FEFO (soonest expiry first). Off: no expiry field on GRNs, stock sells FIFO (oldest receipt first).")
                .visible_when(|cx: Cx| async move {
                    Ok(tracking::is_unrestricted().await? && cx.get("is_batch_tracked").truthy())
                })
                .after_state_hydrated(|cx: Cx| async move { off_without_batches(&cx, "is_expiry_tracked") })
                .after_state_updated(|cx: Cx| async move { off_without_batches(&cx, "is_expiry_tracked") }),
            barcode_field(),
            TextEntry::make("active_stock")
                .label("Active Stock")
                .state(|cx: Cx| async move { active_stock(cx.find_record::<Product>().as_deref()).await })
                .visible_when(|cx: Cx| cx.any_record().is_some())
                .column_span_full(),
        ])
        .columns(2)
}

/// One supplier per product: the same goods from another supplier are another product. Whoever may
/// not see suppliers never sends it, so their save keeps the supplier it had.
fn supplier_field() -> Component {
    selects::relation_select("supplier_id", "supplier", "name")
        .relationship_query::<Supplier, _>(|cx: Cx, query: Builder<Supplier>| {
            let current = cx.find_record::<Product>().and_then(|product| product.supplier_id);
            let live = Supplier::deleted_at.is_null();

            query.filter(match current {
                Some(id) => live | Supplier::id.eq(id),
                None => live,
            })
        })
        .label("Supplier")
        .helper_text("Optional. The one supplier this product is bought from. If you buy the same goods from another supplier as well, add them as a separate product for that supplier.")
        .visible_when(|_: Cx| allows("isms_suppliers.access"))
        .live()
}

fn department_field() -> Component {
    let unique = Unique::on::<Department>().column("name").filter(of_the_tenant);

    selects::with_create(
        selects::relation_select("department_id", "department", "name"),
        "isms_departments.create",
        name_and_description(unique.clone()),
    )
    .create_option(name_and_description(unique), |cx: Cx| async move {
        let (name, description) = new_option(&cx);
        let department = laravel::model::create!(Department {
            name,
            description,
            is_active: true,
        })
        .await?;

        Ok(department.id.into())
    })
    .relationship_query::<Department, _>(|_: Cx, query: Builder<Department>| {
        query.filter(Department::is_active.eq(true))
    })
    .label("Department")
    .required()
    .helper_text("The highest-level group this product belongs to. You can create one here; picking it filters the main categories shown below.")
    .live()
    .after_state_updated(|cx: Cx| async move {
        cx.set("main_category_id", Value::Null);

        Ok(())
    })
}

fn main_category_field() -> Component {
    let in_the_department = |cx: Cx| async move {
        Ok(of_the_tenant(cx.clone()).await? & col("department_id").eq(cx.get("/data.department_id").id()))
    };
    let unique = Unique::on::<MainCategory>().column("name").filter(in_the_department);

    selects::with_create(
        selects::relation_select("main_category_id", "mainCategory", "name"),
        "isms_main_categories.create",
        name_and_description(unique.clone()),
    )
    .create_option(name_and_description(unique), |cx: Cx| async move {
        let (name, description) = new_option(&cx);
        let category = laravel::model::create!(MainCategory {
            department_id: cx.get("/data.department_id").id(),
            sort_code: Some(sort_code_generator::generate::<MainCategory>(&name, "CAT").await?),
            name,
            description,
            is_active: true,
        })
        .await?;

        Ok(category.id.into())
    })
    // Packaging & Add-ons, the system category, has a screen of its own.
    .relationship_query::<MainCategory, _>(|cx: Cx, query: Builder<MainCategory>| {
        let mut offered = MainCategory::is_active.eq(true) & MainCategory::is_system.eq(false);
        if let Some(department) = cx.get("department_id").id() {
            offered = offered & MainCategory::department_id.eq(Some(department));
        }
        if let Some(current) = cx.find_record::<Product>().and_then(|product| product.main_category_id) {
            offered = offered | MainCategory::id.eq(current);
        }

        query.filter(offered)
    })
    .label("Main Category")
    .required()
    .helper_text("The top-level group this product belongs to. Only active main categories are offered; you can create a new one right here.")
    .disabled_when(|cx: Cx| cx.get("department_id").blank())
    .live()
    .after_state_updated(|cx: Cx| async move {
        cx.set("sub_category_id", Value::Null);

        Ok(())
    })
}

fn sub_category_field() -> Component {
    let in_the_category = |cx: Cx| async move {
        Ok(of_the_tenant(cx.clone()).await?
            & col("main_category_id").eq(cx.get("/data.main_category_id").id())
            & col("deleted_at").is_null())
    };
    let unique = Unique::on::<SubCategory>().column("name").filter(in_the_category);

    selects::with_create(
        selects::relation_select("sub_category_id", "subCategory", "name"),
        "isms_sub_categories.create",
        name_and_description(unique.clone()),
    )
    .create_option(name_and_description(unique), |cx: Cx| async move {
        let (name, description) = new_option(&cx);
        let category = laravel::model::create!(SubCategory {
            main_category_id: cx.get("/data.main_category_id").id().unwrap_or_default(),
            department_id: cx.get("/data.department_id").id(),
            sort_code: sort_code_generator::generate::<SubCategory>(&name, "SUB").await?,
            name,
            description,
            is_active: true,
        })
        .await?;

        Ok(category.id.into())
    })
    .relationship_query::<SubCategory, _>(|cx: Cx, query: Builder<SubCategory>| {
        let current = cx.find_record::<Product>().and_then(|product| product.sub_category_id);
        let active = SubCategory::is_active.eq(true);

        query
            .filter(col("sub_categories.main_category_id").eq(cx.get("main_category_id").id()))
            .filter(match current {
                Some(id) => active | SubCategory::id.eq(id),
                None => active,
            })
    })
    .label("Sub Category")
    .helper_text("The group within the main category, e.g. Beverages > Cold drinks. You can create one here. Picking it can pre-fill the base unit and tracking settings. Required when the main category has sub categories.")
    .required_when(|cx: Cx| async move { has_sub_categories(cx.get("main_category_id").id()).await })
    .disabled_when(|cx: Cx| cx.get("main_category_id").blank())
    .live()
    .after_state_updated(|cx: Cx| async move {
        let Some(id) = cx.state().id() else { return Ok(()) };
        let category = SubCategory::scoped().await?.find(id).await?;
        if let Some(unit) = category.and_then(|category| category.default_base_unit_id).filter(|id| *id != 0) {
            cx.set("base_unit_id", unit);
            apply_unit_tracking_defaults(&cx, Some(unit)).await?;
        }

        Ok(())
    })
    .rule(|cx: Cx| async move {
        let state = cx.state();
        if state.blank() {
            return Ok(None);
        }
        let category = match state.id() {
            Some(id) => SubCategory::scoped().await?.find(id).await?,
            None => None,
        };
        let belongs = category.is_some_and(|category| cx.get("main_category_id").id() == Some(category.main_category_id));

        Ok((!belongs).then(|| "The selected subcategory does not belong to the chosen main category.".to_owned()))
    })
}

fn new_option(cx: &Cx) -> (String, Option<String>) {
    let data = cx.data();

    (data["name"].text(), data["description"].filled_text())
}

async fn has_sub_categories(main_category_id: Option<u64>) -> laravel::Result<bool> {
    let Some(id) = main_category_id else {
        return Ok(false);
    };

    MainCategory::scoped()
        .await?
        .filter(MainCategory::id.eq(id))
        .filter(MainCategory::sub_categories.exists_where(SubCategory::visible().await?))
        .exists()
        .await
}

/// One choice of the shapes that this business uses, when Master Control ticked only some, in place
/// of three switches that would offer others. It keeps the switches' state in step, since what's
/// below reads `is_batch_tracked`.
fn tracking_profile_field() -> Component {
    Select::make("tracking_profile")
        .label("Tracking")
        .options(|cx: Cx| async move {
            let current = match cx.find_record::<Product>() {
                Some(product) => Some(profile_of(&product).await?),
                None => None,
            };

            Ok(pairs(tracking::choices(current).await?))
        })
        .helper_text("How this product's stock is tracked. Only the types this business uses are listed; the rest are switched off in Master Control.")
        .required()
        .live()
        .native_when(false)
        .after_state_hydrated(|cx: Cx| async move {
            // A product keeps the shape it has, even one that is no longer offered.
            if let Some(product) = cx.find_record::<Product>() {
                cx.set("tracking_profile", profile_of(&product).await?);

                return Ok(());
            }
            let profile = tracking::default_profile().await?;
            cx.set("tracking_profile", profile);
            set_flags(&cx, tracking::fixed_flags(profile));

            Ok(())
        })
        .after_state_updated(|cx: Cx| async move {
            set_flags(&cx, tracking::fixed_flags(&cx.state().text()));

            Ok(())
        })
        .visible_when(|_: Cx| async { Ok(tracking::is_flexible().await? && !tracking::is_unrestricted().await?) })
        .column_span_full()
}

async fn profile_of(product: &Product) -> laravel::Result<&'static str> {
    let flags = product.tracking().await?;

    Ok(tracking::profile_of(
        flags.is_batch_tracked,
        flags.is_serial_tracked,
        flags.is_expiry_tracked,
    ))
}

fn set_flags(cx: &Cx, flags: Option<TrackingFlags>) {
    if let Some(flags) = flags {
        cx.set("is_batch_tracked", flags.is_batch_tracked);
        cx.set("is_serial_tracked", flags.is_serial_tracked);
        cx.set("is_expiry_tracked", flags.is_expiry_tracked);
    }
}

fn off_without_batches(cx: &Cx, flag: &str) -> laravel::Result<()> {
    if !cx.get("is_batch_tracked").truthy() && cx.state().truthy() {
        cx.set(flag, false);
    }

    Ok(())
}

/// Starts the tracking from what the chosen unit suggests. It runs only when someone picks a unit,
/// so opening a product never changes its tracking, and an unknown unit changes nothing.
async fn apply_unit_tracking_defaults(cx: &Cx, unit_id: Option<u64>) -> laravel::Result<()> {
    let Some(defaults) = UnitOfMeasure::tracking_defaults_for(unit_id).await? else {
        return Ok(());
    };
    let mut flags = TrackingFlags {
        is_batch_tracked: defaults.is_batch_tracked,
        is_serial_tracked: defaults.is_serial_tracked,
        is_expiry_tracked: defaults.is_expiry_tracked,
    };
    if tracking::is_flexible().await? && !tracking::is_unrestricted().await? {
        let profile =
            tracking::nearest_allowed(flags.is_batch_tracked, flags.is_serial_tracked, flags.is_expiry_tracked).await?;
        cx.set("tracking_profile", profile);
        flags = tracking::fixed_flags(profile).unwrap_or_default();
    }
    set_flags(cx, Some(flags));

    Ok(())
}

fn barcode_field() -> Component {
    TextInput::make("barcode")
        .max_length(100)
        // Only on create: an edit never fills a blank barcode in.
        .placeholder(|cx: Cx| async move {
            match cx.operation() {
                "create" => suggested_barcode(&cx).await,
                _ => Ok(None),
            }
        })
        .helper_text(|cx: Cx| match cx.operation() {
            "create" => "The code scanned at the till: scan the one printed on the product, if it has one. Left blank, it gets the code shown - the next in the series this category (and supplier) already uses, or its SKU when there is none yet. Free codes shows each supplier's slot in a series and the codes still free in it. No two products share a barcode.",
            _ => "The code scanned at the till. Leave blank to auto-generate from the SKU. Free codes shows the codes still free in each series.",
        })
        .suffix_action(free_codes::action())
        // The page's own capture of a scanner's keys must leave this box alone.
        .extra_input_attributes(json!({ "data-scan-ignore": true }))
        // A scanner types the code and an Enter. A blank is "none", never an empty text that the
        // unique index would take for a code.
        .dehydrate_state_using(|cx: Cx| product_barcodes::normalize(cx.state().filled_text().as_deref()))
        // Only live products count: a deleted one lets its barcode go.
        .rule(|cx: Cx| async move {
            let Some(code) = product_barcodes::normalize(cx.state().filled_text().as_deref()) else {
                return Ok(None);
            };
            let own = cx.find_record::<Product>().map(|product| product.id);

            match product_barcodes::holder(&code, own, None).await? {
                Some(holder) => product_barcodes::conflict_message(&holder, &code).await.map(Some),
                None => Ok(None),
            }
        })
        .column_span_full()
}

/// The barcode that a new product with this category and supplier gets if saved without one. Another
/// product may take it first: the save issues one afresh.
async fn suggested_barcode(cx: &Cx) -> laravel::Result<Option<String>> {
    let Some(main_id) = cx.get("main_category_id").id() else {
        return Ok(None);
    };
    let sub_id = cx.get("sub_category_id").id();
    let supplier_id = cx.get("supplier_id").id();
    if let Some(suggested) = in_house_barcodes::suggest(Some(main_id), sub_id, supplier_id).await? {
        return Ok(Some(suggested));
    }

    let sub = match sub_id {
        Some(id) => SubCategory::scoped().await?.find(id).await?,
        None => None,
    };
    let main = MainCategory::scoped().await?.find(main_id).await?;
    let sku = category_sku_service::preview(sub.as_ref(), main.as_ref()).await?;

    product_barcodes::auto_for(Some(&sku), None).await
}

async fn active_stock(product: Option<&Product>) -> laravel::Result<String> {
    let Some(product) = product else {
        return Ok("—".to_owned());
    };
    let context = context::current();
    let stock = BranchStock::scoped()
        .await?
        .filter(BranchStock::product_id.eq(product.id))
        .sum(BranchStock::quantity)
        .await?;
    let place = match context.branch_id().await? {
        Some(id) => {
            let branch = context.branches().await?.into_iter().find(|branch| branch.id == id);
            branch.map_or_else(|| format!("Branch #{id}"), |branch| branch.name)
        }
        None => "All accessible branches".to_owned(),
    };
    let unit = unit(product.base_unit_id).await?;

    Ok(format!(
        "{} — {place}",
        quantity::format(stock.map_or(0.0, php::float), unit.as_ref())
    ))
}

pub async fn unit(id: Option<u64>) -> laravel::Result<Option<UnitOfMeasure>> {
    match id {
        Some(id) => UnitOfMeasure::scoped().await?.find(id).await,
        None => Ok(None),
    }
}

/// A price belongs to a receipt's lot, not to the product: the table edits each lot's own.
fn pricing() -> Component {
    Section::make("Pricing & lots")
        .description(|_: Cx| async {
            Ok(match price_settings::cost_calculated().await? {
                true => "Edit Cost Price, Selling Price and Cashier Discount Limit for each lot in the table, or add a new lot with its stock, then save the product - everything here is saved with it. A new lot is recorded as a stock adjustment. Unified stock shares pricing within each branch. Existing sales keep their original costs.",
                false => "Edit Cost Price and Selling Price for each lot in the table, or add a new lot with its stock, then save the product - everything here is saved with it. A new lot is recorded as a stock adjustment. Unified stock shares pricing within each branch. Existing sales keep their original costs.",
            })
        })
        .schema([
            TextInput::make("label_price")
                .label("Label price")
                .numeric()
                .min_value(0.01)
                .max_value(9_999_999_999.99)
                .step("0.01")
                .prefix(|_: Cx| currency_symbol())
                .helper_text("Printed on this product’s barcode label when Show price on label is enabled. This does not change the selling price. Leave blank to use the current selling price."),
            // Stock in one pool has one lot per branch, so there is a price to show. Switching batches
            // on hides it at once, since it would write one price over prices that are to differ;
            // switching them off shows it only once that is saved.
            TextInput::make("unified_sale_price")
                .label("Selling price")
                .numeric()
                .min_value(0.01)
                .step("0.01")
                .prefix(|_: Cx| currency_symbol())
                .helper_text("What this product sells at today. Every GRN overwrites it with the selling price on that receipt — edit here to correct it in between, and the next receipt takes over again. Leave blank to keep the current price.")
                .visible_when(|cx: Cx| async move {
                    Ok(!cx.get("is_batch_tracked").truthy()
                        && lots::has_unified(cx.find_record::<Product>().as_deref()).await?)
                })
                .column_span_full(),
            // The table's boxes, and the lots added below it: the product's own save writes them.
            Hidden::make("lot_rows").dehydrated(),
            Hidden::make("new_lots").dehydrated(),
            View::make("filament.products.lots-table")
                .view_data(|cx: Cx| async move { lots::table(&cx).await })
                .visible_when(|cx: Cx| cx.any_record().is_some())
                .column_span_full(),
            // Hidden while the landlord hasn't switched VAT on; saving then writes 0.
            TextInput::make("vat_rate")
                .label("VAT Rate")
                .numeric()
                .min_value(0)
                .max_value(100)
                .default(0)
                .suffix("%")
                .visible_when(|_: Cx| vat_settings::enabled())
                .helper_text("The tax rate charged on this product at checkout and on invoices, e.g. 18. Only shown when VAT is switched on for your shop."),
            markup(),
            View::make("filament.products.cost-breakdowns")
                .view_data(|cx: Cx| async move { cost_breakdowns(cx.find_record::<Product>().as_deref()).await })
                .visible_when(|cx: Cx| async move {
                    Ok(cx.any_record().is_some()
                        && cost_tracking::enabled().await?
                        && price_settings::cost_calculated().await?)
                })
                .column_span_full(),
        ])
        .columns(2)
        .column_span_full()
}

async fn cost_breakdowns(product: Option<&Product>) -> laravel::Result<Value> {
    let currency = currency_symbol().await?;
    let mut receipts = Vec::new();
    let mut pools = Vec::new();
    if let Some(product) = product {
        receipts = cost_breakdown::recent_for(product, 5).await?;
        // Lots with batches keep a cost of their own each.
        if !product.tracks_batches().await? {
            for branch in context::current().branches().await? {
                if let Some(cost) = discount_limits::pool_costs(&[product.id], branch.id)
                    .await?
                    .remove(&product.id)
                {
                    let cost = cost.map_or_else(
                        || "Unknown".to_owned(),
                        |cost| format!("{currency} {}", php::number_format(cost, 2)),
                    );
                    pools.push(format!("{} {cost}", branch.name));
                }
            }
        }
    }

    Ok(json!({ "receipts": receipts, "pool_costs": pools.join(", "), "currency": currency }))
}

fn replenishment() -> Component {
    let quantity_field = |name: &str| {
        TextInput::make(name)
            .numeric()
            .min_value(0)
            .suffix(|cx: Cx| async move {
                let unit = unit(cx.get("base_unit_id").id()).await?;

                Ok(quantity::unit_label(unit.as_ref()).map(str::to_owned))
            })
    };

    Section::make(format!("Replenishment & {}", ai_brand::NAME))
        .description(format!("{}. {} The reorder level also flags this product on the dashboard and Inventory report when branch stock falls to it.", ai_brand::POWERED_BY, ai_brand::TAGLINE))
        .schema([
            quantity_field("reorder_level")
                .label("Reorder level")
                .helper_text(format!("When stock at a branch falls to this level or below, the product is flagged as low stock and {} always includes it in order recommendations — regardless of sales history.", ai_brand::NAME)),
            quantity_field("reorder_quantity")
                .label("Reorder quantity")
                .helper_text(format!("Optional — how much to order once it hits the reorder level. Leave blank and {} calculates it from sales velocity and the supplier's lead time instead.", ai_brand::NAME)),
        ])
        .columns(2)
}

/// The current image is a plain preview and the upload an empty box: the file is on another host,
/// which the upload box couldn't read.
fn image_and_description() -> Component {
    let has_image = |cx: Cx| stored(&cx).is_some();

    Section::make("Image & description")
        .description("The photo shown at the till and in listings, plus the description.")
        .schema([
            View::make("filament.products.image-preview")
                .view_data(|cx: Cx| async move {
                    let url = stored_image::resolve(stored(&cx).as_deref()).await?;

                    Ok(json!({ "url": url, "removing": cx.get("remove_image").truthy() }))
                })
                .visible_when(has_image)
                .column_span_full(),
            FileUpload::make("image_upload")
                .label(move |cx: Cx| if has_image(cx) { "Replace image" } else { "Image" })
                .image()
                .max_size(10240)
                .accepted_file_types(json!(["image/jpeg", "image/png", "image/gif", "image/webp"]))
                .store_files_when(false)
                .helper_text("JPEG, PNG, GIF or WEBP, up to 10MB. Shown at the till and in listings.")
                .column_span_full(),
            Toggle::make("remove_image")
                .label("Remove the current image")
                .live()
                .visible_when(has_image)
                .helper_text("The product will show the no-image placeholder until a new one is uploaded.")
                .column_span_full(),
            Textarea::make("description").column_span_full(),
        ])
}

fn stored(cx: &Cx) -> Option<String> {
    let image = cx.find_record::<Product>()?.image_url.clone();

    image.filter(|image| !php::blank(Some(image)))
}

/// Not a relationship: each save deletes the rows and inserts them again, as `product_attribute_sync`
/// does.
fn attributes(defaults: Vec<String>) -> Component {
    Section::make("Attributes")
        .description(
            "Free-form extra details about this product, e.g. colour, size or brand, saved as name/value pairs.",
        )
        .column_span_full()
        .schema([Repeater::make("attributes")
            .schema([
                TextInput::make("key").required().max_length(100),
                TextInput::make("value").max_length(255),
            ])
            .columns(2)
            .default(move |cx: Cx| {
                let rows = defaults.iter().filter(|_| cx.operation() == "create");

                rows.map(|key| json!({ "key": key, "value": null })).collect::<Value>()
            })
            .add_action_label("Add attribute")
            .column_span_full()])
}
