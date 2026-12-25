//! `App\Filament\Resources\LoyaltyProgramResource` and its pages. PHP's create and edit pages crash
//! on a class that doesn't exist (`Filament\Forms\Components\Tabs`): this is the form its code means.

use admin::prelude::*;
use laravel::db::col;
use laravel::str;

use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::models::loyalty::{LoyaltyEarnRule, LoyaltyProgram};
use crate::panels::app::concerns::{
    standard_export_actions, standard_export_bulk_actions, standard_record_url, standard_table_defaults, table_info_box,
};
use crate::panels::app::support::currency_code;
use crate::services::audit_log;
use crate::support::{clock, exceptions, shared};

pub struct LoyaltyProgramResource;

#[async_trait]
impl Resource for LoyaltyProgramResource {
    fn config(&self) -> Config {
        Config {
            model: LoyaltyProgram::PHP_CLASS,
            slug: "loyalty-programs",
            label: "loyalty program",
            plural_label: "loyalty programs",
            module: "isms_loyalty",
            record_title: Some("name"),
            navigation: Some(Navigation {
                label: "Loyalty Programs",
                icon: "heroicon-o-sparkles",
                group: Some("Promotions & Loyalty"),
                sort: 10,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListLoyaltyPrograms),
            route("create", "/create", &CreateLoyaltyProgram),
            route("edit", "/{record}/edit", &EditLoyaltyProgram),
        ]
    }

    async fn can_create(&self) -> laravel::Result<bool> {
        allows("isms_loyalty.manage").await
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        allows("isms_loyalty.manage").await
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Tabs::make("Program Settings")
            .tabs([earning_tab(), redemption_tab(), tiers_tab(), schedule_tab()])
            .column_span_full()]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&LoyaltyProgramResource, &cx).await })
            .empty_state_heading("No loyalty programs yet")
            .empty_state_description("Create a program to start rewarding customers.")
            .description(table_info_box("Every loyalty program set up here is shown in this list with its earn and redemption rates and tier count. Programs are created and edited only in this screen; customers earn and spend points at checkout while a program is active. Search by name, sort by any column, and click a row to edit its settings or tiers.")?)
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("base_earn_rate").label("Earn rate"),
                TextColumn::make("redemption_rate").label("Redemption rate"),
                TextColumn::make("minimum_purchase_to_earn").money(|_: Cx| currency_code()),
                TextColumn::make("minimum_points_to_redeem"),
                TextColumn::make("points_validity_days").label("Validity (days)").placeholder("∞"),
                TextColumn::make("tiers_count").label("Tiers").counts("tiers"),
                IconColumn::make("is_active").boolean(),
            ])
            .filters([TernaryFilter::make("is_active").label("Active")])
            .default_sort_desc("is_active")
            .header_actions(standard_export_actions(&LoyaltyProgramResource))
            .toolbar_actions(standard_export_bulk_actions(&LoyaltyProgramResource))
            .record_actions([EditAction::make()]))
    }
}

fn earning_tab() -> Component {
    Tab::make("Earning").schema([
        Section::make("Base Settings")
            .description("How points are earned by default across all products.")
            .schema([
                TextInput::make("name").required().max_length(100),
                TextInput::make("base_earn_rate")
                    .numeric()
                    .required()
                    .min_value(0)
                    .helper_text("Points a customer earns for each unit of currency spent, e.g. 1 = one point per rupee, 0.5 = one point for every two rupees."),
                TextInput::make("minimum_purchase_to_earn")
                    .numeric()
                    .min_value(0)
                    .default(0)
                    .prefix("Rs.")
                    .helper_text("Optional. A purchase must reach at least this much before it earns points; 0 means every purchase earns."),
                Select::make("earn_trigger")
                    .options(pairs([
                        (LoyaltyProgram::TRIGGER_INVOICED, "When invoiced"),
                        (LoyaltyProgram::TRIGGER_PAID, "When fully paid"),
                    ]))
                    .default(LoyaltyProgram::TRIGGER_PAID)
                    .required()
                    .helper_text("When points are earned. \"When fully paid\" means credit sales only earn points when settled."),
            ])
            .columns(3),
        Section::make("Product & Category Rules")
            .description("Override the base earn rate for specific products or categories. Rules are checked in order: product → sub-category → main-category.")
            .schema([earn_rules()]),
    ])
}

fn earn_rules() -> Component {
    Repeater::make("earnRules")
        .relationship("earnRules", None)
        .schema([
            TextInput::make("name")
                .required()
                .max_length(100)
                .helper_text("Rule name for internal reference, e.g. \"Electronics Double Points\"."),
            Select::make("scope_type")
                .options(pairs([
                    (LoyaltyEarnRule::SCOPE_PRODUCT, "Product"),
                    (LoyaltyEarnRule::SCOPE_SUB_CATEGORY, "Sub-category"),
                    (LoyaltyEarnRule::SCOPE_MAIN_CATEGORY, "Main category"),
                ]))
                .required()
                .live()
                .after_state_updated(|cx: Cx| async move {
                    cx.set("scope_id", Value::Null);

                    Ok(())
                }),
            Select::make("scope_id")
                .label(|cx: Cx| scope_label(&cx.get("scope_type").text()))
                .searchable()
                .required()
                .options(|cx: Cx| async move { scope_options(&cx.get("scope_type").text()).await }),
            Select::make("mode")
                .options(pairs([
                    (LoyaltyEarnRule::MODE_MULTIPLIER, "Multiplier"),
                    (LoyaltyEarnRule::MODE_EXCLUDE, "Exclude (0 points)"),
                ]))
                .required()
                .default(LoyaltyEarnRule::MODE_MULTIPLIER),
            TextInput::make("multiplier")
                .numeric()
                .min_value(0)
                .default(1)
                .visible_when(|cx: Cx| cx.get("mode") == LoyaltyEarnRule::MODE_MULTIPLIER)
                .helper_text("Multiply the base earn rate by this amount, e.g. 2 = double points."),
            DatePicker::make("starts_at").label("Start date"),
            DatePicker::make("ends_at").label("End date").after("starts_at"),
            Toggle::make("is_active").default(true),
        ])
        // PHP's model makes no `uuid` for a rule, and the column has no default: it couldn't be saved.
        .mutate_row_before_create(|cx: Cx| async move {
            let mut row = cx.state();
            row["uuid"] = str::ulid().to_string().into();

            Ok(row)
        })
        .order_column("sort_order")
        .reorderable()
        .columns(3)
        .default_items(0)
        .add_action_label("Add rule")
        .column_span_full()
}

fn scope_label(scope: &str) -> &'static str {
    match scope {
        LoyaltyEarnRule::SCOPE_PRODUCT => "Product",
        LoyaltyEarnRule::SCOPE_SUB_CATEGORY => "Sub-category",
        LoyaltyEarnRule::SCOPE_MAIN_CATEGORY => "Main category",
        _ => "Scope",
    }
}

/// `pluck('name', 'id')` of the products or categories that a rule of this scope can name.
async fn scope_options(scope: &str) -> laravel::Result<Value> {
    match scope {
        LoyaltyEarnRule::SCOPE_PRODUCT => names::<Product>().await,
        LoyaltyEarnRule::SCOPE_SUB_CATEGORY => names::<SubCategory>().await,
        LoyaltyEarnRule::SCOPE_MAIN_CATEGORY => names::<MainCategory>().await,
        _ => Ok(json!([])),
    }
}

async fn names<M: Scoped>() -> laravel::Result<Value> {
    let column = |name: &str| col(format!("{}.{name}", M::META.table));
    let rows: Vec<(u64, Option<String>)> = M::scoped()
        .await?
        .select_column(column("id"))
        .select([column("id"), column("name")])
        .get()
        .await?;

    Ok(pairs(rows))
}

fn redemption_tab() -> Component {
    Tab::make("Redemption").schema([Section::make("Redemption Settings")
        .description("How customers spend their points.")
        .schema([
            TextInput::make("redemption_rate")
                .numeric()
                .required()
                .min_value(0.0001)
                .helper_text("How many points buy one unit of currency off the bill, e.g. 10 = 10 points for Rs. 1 off."),
            TextInput::make("minimum_points_to_redeem")
                .numeric()
                .min_value(0)
                .default(0)
                .helper_text("Optional. The smallest balance a customer needs before they can spend points; 0 means any balance can be redeemed."),
        ])
        .columns(2)])
}

fn tiers_tab() -> Component {
    Tab::make("Tiers").schema([
        // PHP: `Tab::description(..)`, which Filament's tabs don't have either.
        Text::make("Tiers reward customers as they spend more over time. A customer is placed in the highest tier whose lifetime-points threshold they have reached, and earns points at that tier's multiplier."),
        Repeater::make("tiers")
            .relationship("tiers", None)
            .schema([
                TextInput::make("name")
                    .required()
                    .max_length(50)
                    .helper_text("The tier name shown to customers and in reports, e.g. Silver."),
                TextInput::make("code")
                    .required()
                    .max_length(20)
                    .helper_text("Short internal identifier, e.g. SILVER.")
                    .distinct(),
                TextInput::make("min_lifetime_points")
                    .numeric()
                    .required()
                    .min_value(0)
                    .helper_text("Total points a customer must have earned (ever) to reach this tier."),
                TextInput::make("earn_multiplier")
                    .numeric()
                    .min_value(0)
                    .default(1)
                    .helper_text("How many times the base earn rate this tier earns, e.g. 2 = double points, 0 = no points."),
                TextInput::make("color")
                    .max_length(20)
                    .helper_text("Optional. The color used for the tier badge in lists, e.g. a name or hex code."),
            ])
            .order_column("sort_order")
            .reorderable()
            .columns(3)
            .default_items(0)
            .add_action_label("Add tier")
            .column_span_full(),
    ])
}

fn schedule_tab() -> Component {
    Tab::make("Schedule").schema([Section::make("Program Schedule")
        .description("When this program is active.")
        .schema([
            DatePicker::make("started_at")
                .label("Start date")
                .helper_text("Optional. The program starts on this date; blank means immediately."),
            DatePicker::make("ended_at")
                .label("End date")
                .after("started_at")
                .helper_text("Optional. The program ends on this date; blank means no end date."),
            TextInput::make("points_validity_days")
                .numeric()
                .integer()
                .min_value(1)
                .helper_text("Optional. How long earned points stay usable before they expire; blank means they never expire."),
            Toggle::make("is_active")
                .default(true)
                .helper_text("On: customers earn and redeem points right now. Off: the program is suspended — no points are earned or spent, but existing balances and history are kept."),
        ])
        .columns(2)])
}

/// Only one program can be active at a time. PHP's condition lacks the parentheses it needs:
/// SQL reads it as "no start date, or starts in time and never ends, or ends late enough".
async fn refuse_overlap(data: &Value, own_id: Option<u64>) -> laravel::Result<()> {
    if !data["is_active"].truthy() {
        return Ok(());
    }
    let day = |name: &str| match &data[name] {
        Value::Null => clock::today().to_string(),
        day => day.text(),
    };
    let (starts, ends) = (col("loyalty_programs.started_at"), col("loyalty_programs.ended_at"));

    let mut active = LoyaltyProgram::scoped()
        .await?
        .filter(LoyaltyProgram::is_active.eq(true));
    if let Some(id) = own_id {
        active = active.filter(LoyaltyProgram::id.ne(id));
    }
    let overlapping = active
        .filter(
            starts.clone().is_null()
                | (starts.le(day("ended_at")) & ends.clone().is_null())
                | ends.ge(day("started_at")),
        )
        .exists()
        .await?;

    match overlapping {
        true => Err(exceptions::invalid(
            "is_active",
            "Another active program overlaps with this date range. Only one program can be active at a time.",
        )),
        false => Ok(()),
    }
}

/// The columns that both pages write.
fn columns(data: &Value) -> Value {
    let or = |name: &str, default: Value| match &data[name] {
        Value::Null => default,
        value => value.clone(),
    };

    json!({
        "name": data["name"],
        "base_earn_rate": data["base_earn_rate"],
        "redemption_rate": data["redemption_rate"],
        "minimum_purchase_to_earn": or("minimum_purchase_to_earn", 0.into()),
        "minimum_points_to_redeem": or("minimum_points_to_redeem", 0.into()),
        "points_validity_days": data["points_validity_days"],
        "earn_trigger": or("earn_trigger", LoyaltyProgram::TRIGGER_PAID.into()),
        "started_at": data["started_at"],
        "ended_at": data["ended_at"],
        "is_active": or("is_active", true.into()),
    })
}

async fn audit(record: &Record, action: &str) -> laravel::Result<()> {
    if let Some(program) = record.model::<LoyaltyProgram>() {
        audit_log::record(action, &*program, json!({ "name": program.name })).await?;
    }

    Ok(())
}

pub struct ListLoyaltyPrograms;

#[async_trait]
impl Page for ListLoyaltyPrograms {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&LoyaltyProgramResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateLoyaltyProgram;

#[async_trait]
impl Page for CreateLoyaltyProgram {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&LoyaltyProgramResource)
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        refuse_overlap(data, None).await?;
        let record = shared::transaction(async |_| {
            let record = (admin::registry::model(LoyaltyProgram::PHP_CLASS)?.create)(columns(data)).await?;
            audit(&record, "loyalty_program.created").await?;

            Ok(record)
        })
        .await?;

        Ok(Some(record))
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        LoyaltyProgramResource.url("index", None).await.map(Some)
    }
}

pub struct EditLoyaltyProgram;

#[async_trait]
impl Page for EditLoyaltyProgram {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&LoyaltyProgramResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(Vec::new())
    }

    async fn handle_record_update(&self, _cx: &Cx, record: &Record, data: &Value) -> laravel::Result<Option<Record>> {
        let id = record.model::<LoyaltyProgram>().map(|program| program.id);
        refuse_overlap(data, id).await?;
        let saved = shared::transaction(async |_| {
            let update = admin::registry::model(LoyaltyProgram::PHP_CLASS)?.update;
            let saved = update(record.clone(), columns(data)).await?;
            audit(&saved, "loyalty_program.updated").await?;

            Ok(saved)
        })
        .await?;

        Ok(Some(saved))
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        LoyaltyProgramResource.url("index", None).await.map(Some)
    }
}
