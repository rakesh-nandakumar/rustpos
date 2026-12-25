//! `App\Filament\Resources\DiscountAuthorizationResource` and its page: the generated discount
//! passwords that a manager issues and a cashier enters at the till.

use admin::prelude::*;
use laravel::db::{Condition, col};
use laravel::time::ToSpan;

use crate::models::User;
use crate::models::catalog::Product;
use crate::models::promotions::{DiscountAuthorization, DiscountAuthorizationUse};
use crate::models::sales::Invoice;
use crate::panels::app::concerns::{standard_table_defaults, table_info_box};
use crate::panels::app::support::{currency_symbol, filters, ucfirst};
use crate::services::{discount_authorization_service, discount_limits};
use crate::support::{clock, php};
use crate::tenancy::context;
use crate::tenancy::scope::Without;

pub struct DiscountAuthorizationResource;

const VALIDITY: [(&str, &str); 8] = [
    ("15", "15 minutes"),
    ("60", "1 hour"),
    ("240", "4 hours"),
    ("today", "The end of today"),
    ("1440", "24 hours"),
    ("10080", "7 days"),
    ("custom", "A date and time…"),
    ("none", "It is used or cancelled"),
];

#[async_trait]
impl Resource for DiscountAuthorizationResource {
    fn config(&self) -> Config {
        Config {
            model: DiscountAuthorization::PHP_CLASS,
            slug: "discount-authorizations",
            label: "discount authorization code",
            plural_label: "Discount Authorization Codes",
            module: DiscountAuthorization::MODULE,
            record_title: None,
            navigation: Some(Navigation {
                label: "Discount Authorization Codes",
                icon: "heroicon-o-key",
                group: Some("Point of Sale"),
                sort: 30,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ManageDiscountAuthorizations)]
    }

    /// Shown to whoever may issue codes, while this workspace's tills ask for them.
    async fn should_register_navigation(&self) -> laravel::Result<bool> {
        Ok(self.can_view_any().await? && discount_limits::enabled().await?)
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components(Vec::<Component>::new()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .empty_state_heading("No codes yet")
            .empty_state_description("Generate a code and give it to the cashier who needs to go below their discount limit.")
            .description(table_info_box("A cashier may discount an item down to its Cashier Discount Limit on their own. Below that the till asks for a code from here, which lets that one sale go as low as the item's Minimum Selling Price (its cost plus markup) - and never lower. Generate a code, give it to the cashier, and it stops working once it is used, expires, or you cancel it. Every use is listed against its invoice.")?)
            .columns([
                TextColumn::make("code_hint")
                    .label("Code")
                    .format_state_using(|cx: Cx| format!("•••• •{}", cx.state().text()))
                    .font_family("mono")
                    .description(|cx: Cx| cx.record::<DiscountAuthorization>().reason.clone()),
                TextColumn::make("status")
                    .state(|cx: Cx| cx.record::<DiscountAuthorization>().status())
                    .badge()
                    .format_state_using(|cx: Cx| {
                        let status = cx.state().text();
                        match status == DiscountAuthorization::REVOKED {
                            true => "Cancelled".to_owned(),
                            false => ucfirst(&status),
                        }
                    })
                    .color(|cx: Cx| match cx.state().text().as_str() {
                        DiscountAuthorization::ACTIVE => "success",
                        DiscountAuthorization::USED => "gray",
                        DiscountAuthorization::EXPIRED => "warning",
                        _ => "danger",
                    }),
                TextColumn::make("used_count")
                    .label("Used")
                    .format_state_using(|cx: Cx| {
                        format!("{} of {}", cx.state().text(), cx.record::<DiscountAuthorization>().max_uses)
                    }),
                TextColumn::make("expires_at")
                    .label("Valid until")
                    .date_format("d M Y, H:i")
                    .placeholder("No expiry")
                    .sortable(),
                TextColumn::make("branch.name").placeholder("Any branch"),
                TextColumn::make("cashier.name").label("Cashier").placeholder("Any cashier"),
                TextColumn::make("product.name")
                    .label("Product")
                    .placeholder("Any product")
                    .toggleable(),
                TextColumn::make("creator.name").label("Issued by").placeholder("—"),
                TextColumn::make("created_at")
                    .label("Issued")
                    .date_format("d M Y, H:i")
                    .sortable(),
            ])
            .with(["branch", "cashier", "product", "creator"])
            .default_sort_desc("created_at")
            .filters([
                filters::date::<DiscountAuthorization>("created_at", "Date"),
                SelectFilter::make("status")
                    .options(pairs([
                        (DiscountAuthorization::ACTIVE, "Active"),
                        (DiscountAuthorization::USED, "Used"),
                        (DiscountAuthorization::EXPIRED, "Expired"),
                        (DiscountAuthorization::REVOKED, "Cancelled"),
                    ]))
                    .query(|cx: Cx, query: Builder<DiscountAuthorization>| async move {
                        Ok(match cx.data().at("value").filled_text() {
                            Some(status) => query.filter(DiscountAuthorization::with_status(&status)),
                            None => query,
                        })
                    }),
                SelectFilter::make("user_id")
                    .label("Cashier")
                    .options(|_: Cx| cashiers())
                    .searchable(),
                filters::branch("branch_id", "branch"),
            ])
            .record_actions([reveal_action(), uses_action(), revoke_action()]))
    }
}

fn reveal_action() -> Action {
    Action::make("reveal")
        .label("Show code")
        .icon("heroicon-o-eye")
        .color("gray")
        .visible_when(|cx: Cx| async move { Ok(cx.record::<DiscountAuthorization>().is_usable()) })
        .authorize(|_: Cx| allows("pos_discount_codes.reveal"))
        .action(|cx: Cx| async move {
            match discount_authorization_service::reveal(&cx.record::<DiscountAuthorization>()).await? {
                None => Notification::make()
                    .title("This code cannot be shown here")
                    .body("It was issued on another installation. Cancel it and generate a new one.".to_owned())
                    .warning()
                    .send(&cx),
                Some(code) => notify_codes(&cx, "Discount authorization code", &[code]),
            }

            Ok(())
        })
}

fn uses_action() -> Action {
    Action::make("uses")
        .label("Uses")
        .icon("heroicon-o-clock")
        .color("gray")
        .visible_when(|cx: Cx| async move { Ok(cx.record::<DiscountAuthorization>().used_count > 0) })
        .modal_heading("Where this code was used")
        .modal_width("3xl")
        .modal_content(|cx: Cx| async move {
            let data = uses(&cx.record::<DiscountAuthorization>()).await?;
            let view = laravel::view::view("filament.partials.discount-authorization-uses", data);

            Ok(view.render()?.into_string())
        })
        .modal_submit_action_when(false)
        .modal_cancel_action_label("Close")
}

fn revoke_action() -> Action {
    Action::make("revoke")
        .label("Cancel code")
        .icon("heroicon-o-x-circle")
        .color("danger")
        .visible_when(|cx: Cx| async move { Ok(cx.record::<DiscountAuthorization>().is_usable()) })
        .authorize(|_: Cx| allows("pos_discount_codes.revoke"))
        .requires_confirmation()
        .modal_heading("Cancel this code?")
        .modal_description("It stops working straight away. Sales it has already been used on are not affected.")
        .schema([TextInput::make("reason").label("Reason (optional)").max_length(200)])
        .action(|cx: Cx| async move {
            let mut code = (*cx.record::<DiscountAuthorization>()).clone();
            let reason = cx.data().at("reason").filled_text();
            discount_authorization_service::revoke(&mut code, reason.as_deref()).await?;
            Notification::make().title("Code cancelled.").success().send(&cx);

            Ok(())
        })
}

/// What the "Uses" window shows: every sale that the code was spent on.
async fn uses(code: &DiscountAuthorization) -> laravel::Result<Value> {
    let spent = DiscountAuthorizationUse::scoped()
        .await?
        .filter(DiscountAuthorizationUse::discount_authorization_id.eq(code.id))
        .order_by(DiscountAuthorizationUse::used_at.desc())
        .get()
        .await?;
    let mut rows = Vec::new();
    for row in spent {
        let invoice = Invoice::scoped_without(Without {
            branch: true,
            soft_deletes: true,
            ..Without::default()
        })
        .await?
        .find(row.invoice_id)
        .await?;
        let cashier = match row.used_by {
            Some(id) => User::with_trashed().await?.find(id).await?,
            None => None,
        };
        let branch = match row.branch_id {
            Some(id) => crate::models::Branch::with_trashed().await?.find(id).await?,
            None => None,
        };
        rows.push(json!({
            "invoice": invoice.map(|invoice| json!({
                "invoice_number": invoice.invoice_number,
                "trashed": invoice.deleted_at.is_some(),
            })),
            "used_at": row.used_at.map(clock::format),
            "cashier": cashier.map(|cashier| json!({ "name": cashier.name })),
            "branch": branch.map(|branch| json!({ "name": branch.name })),
            "details": row.details.map(|details| details.0),
            "below_limit_total": row.below_limit_total,
        }));
    }

    Ok(json!({ "uses": rows, "currency": currency_symbol().await? }))
}

/// `generateAction()`.
fn generate_action() -> Action {
    Action::make("generate")
        .label("Generate code")
        .icon("heroicon-o-plus")
        .authorize(|_: Cx| DiscountAuthorizationResource.can_create())
        .modal_heading("Generate a discount authorization code")
        .modal_description("Lets a cashier sell below their discount limit, down to the minimum selling price. Give it to them however you like; it can be shown again from the list until it is used.")
        .modal_submit_action_label("Generate")
        .modal_width("2xl")
        .schema([
            Select::make("validity")
                .label("Works until")
                .options(pairs(VALIDITY))
                .default("today")
                .required()
                .live()
                .native_when(false),
            DateTimePicker::make("custom_expiry")
                .label("Date and time")
                .seconds_when(false)
                .required()
                .visible_when(|cx: Cx| cx.get("validity") == "custom"),
            TextInput::make("max_uses")
                .label("Number of sales")
                .numeric()
                .integer()
                .min_value(1)
                .max_value(1000)
                .default(1)
                .required()
                .helper_text("How many sales one code may be used on. One is safest."),
            TextInput::make("quantity")
                .label("How many codes")
                .numeric()
                .integer()
                .min_value(1)
                .max_value(50)
                .default(1)
                .required(),
            Select::make("branch_id")
                .label("Branch")
                .options(|_: Cx| async {
                    let branches = context::current().branches().await?;

                    Ok(pairs(branches.into_iter().map(|branch| (branch.id, branch.name))))
                })
                .default(|_: Cx| async { context::current().sole_branch_id().await })
                .placeholder(|_: Cx| async {
                    let unrestricted = context::current().accessible_branch_ids().await?.is_none();

                    Ok(unrestricted.then_some("Any branch"))
                })
                .required_when(|_: Cx| async { Ok(context::current().accessible_branch_ids().await?.is_some()) })
                .native_when(false),
            Select::make("user_id")
                .label("Cashier")
                .options(|_: Cx| cashiers())
                .placeholder("Any cashier")
                .searchable(),
            Select::make("product_id")
                .label("Product")
                .placeholder("Any product")
                .searchable()
                .search_results_using(product_search)
                .option_label_using(product_label)
                .helper_text("Leave blank to cover every item on the sale and a discount on the bill."),
            TextInput::make("reason")
                .label("What it is for")
                .max_length(200)
                .placeholder("e.g. Damaged box, loyal customer"),
        ])
        .action(generate)
}

async fn generate(cx: Cx) -> laravel::Result<()> {
    let data = cx.data();
    let or = |name: &str, default: Value| match data.at(name) {
        Value::Null => default,
        value => value.clone(),
    };
    let validity = or("validity", "today".into()).text();
    let expires_at = expiry(&validity, data.at("custom_expiry"))?;
    let codes = discount_authorization_service::generate(&json!({
        "quantity": or("quantity", 1.into()),
        "max_uses": or("max_uses", 1.into()),
        "expires_at": expires_at,
        "branch_id": data.at("branch_id"),
        "user_id": data.at("user_id"),
        "product_id": data.at("product_id"),
        "reason": data.at("reason"),
    }))
    .await?;
    let codes = discount_authorization_service::issued(&codes);
    let title = match codes.len() {
        1 => "Code generated".to_owned(),
        count => format!("{count} codes generated"),
    };
    notify_codes(&cx, &title, &codes);

    Ok(())
}

/// Shows codes to the person who asked for them, until they dismiss them.
fn notify_codes(cx: &Cx, title: &str, codes: &[String]) {
    Notification::make()
        .title(title)
        .body(format!(
            "<span class=\"font-mono text-lg font-bold tracking-widest\">{}</span>",
            codes.join("<br>")
        ))
        .success()
        .persistent()
        .send(cx);
}

fn expiry(validity: &str, custom: &Value) -> laravel::Result<Option<String>> {
    let now = clock::now();
    let moment = match validity {
        "none" => None,
        "today" => Some(clock::format(now.date().at(23, 59, 59, 0))),
        "custom" => custom.filled_text(),
        minutes => Some(clock::format(now.checked_add(php::int(minutes).max(1).minutes())?)),
    };

    Ok(moment)
}

/// The people who can ring up a sale.
async fn cashiers() -> laravel::Result<Value> {
    let users = User::scoped()
        .await?
        .filter(User::status.eq(User::STATUS_ACTIVE))
        .order_by(User::name.asc())
        .get()
        .await?;
    let mut options = Vec::new();
    for user in users {
        if user.has_permission_to("pos.checkout").await? {
            options.push((user.id, user.name));
        }
    }

    Ok(pairs(options))
}

async fn product_search(cx: Cx) -> laravel::Result<Value> {
    let search = format!("%{}%", cx.state().text());
    let matches: Condition =
        col("name").like(search.clone()) | col("sku").like(search.clone()) | col("barcode").like(search);
    let products = Product::scoped()
        .await?
        .filter(Product::is_active.eq(true))
        .filter(matches)
        .order_by(Product::name.asc())
        .limit(30)
        .get()
        .await?;

    Ok(pairs(products.into_iter().map(|product| (product.id, product.name))))
}

async fn product_label(cx: Cx) -> laravel::Result<Value> {
    let Some(id) = cx.state().id() else {
        return Ok(Value::Null);
    };

    Ok(Product::scoped()
        .await?
        .find(id)
        .await?
        .map(|product| product.name)
        .into())
}

struct ManageDiscountAuthorizations;

#[async_trait]
impl Page for ManageDiscountAuthorizations {
    fn kind(&self) -> PageKind {
        PageKind::ManageRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DiscountAuthorizationResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![generate_action()])
    }
}
