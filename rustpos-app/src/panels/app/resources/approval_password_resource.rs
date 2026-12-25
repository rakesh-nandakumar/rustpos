//! `App\Filament\Resources\ApprovalPasswordResource` and its page: every user's approval passwords.
//! They are created, changed and removed through `approval_passwords`, which checks the same
//! permissions this screen does.

use admin::prelude::*;
use laravel::db::col;

use crate::models::User;
use crate::models::sales::Till;
use crate::models::settings::ApprovalPassword;
use crate::panels::app::concerns::{standard_table_defaults, table_info_box};
use crate::panels::app::support::filters;
use crate::services::approval_passwords;
use crate::support::shared;
use crate::tenancy::context;

pub struct ApprovalPasswordResource;

#[async_trait]
impl Resource for ApprovalPasswordResource {
    fn config(&self) -> Config {
        Config {
            model: ApprovalPassword::PHP_CLASS,
            slug: "administration/approval-passwords",
            label: "approval password",
            plural_label: "Approval Passwords",
            module: approval_passwords::MODULE,
            record_title: None,
            navigation: Some(Navigation {
                label: "Approval Passwords",
                icon: "heroicon-o-lock-closed",
                group: Some("Administration"),
                sort: 15,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ManageApprovalPasswords)]
    }

    /// In the menu only for a business that uses approval passwords.
    async fn should_register_navigation(&self) -> laravel::Result<bool> {
        Ok(self.can_view_any().await? && approval_passwords::enabled().await?)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components(Vec::<Component>::new()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .empty_state_heading("No approval passwords yet")
            .empty_state_description("Create a password for each person who may approve what others cannot do alone.")
            .description(table_info_box("Each password belongs to one person, so every approval is recorded against them. Assign each password to the active tills where it may be used. Administrator passwords approve all operations except opening or closing a till; only a Till management password assigned to that till can do that. Till management and Administrator passwords can approve cash and stock withdrawals. Passwords are 4 digits and must be unique within their category, but the same digits may be reused in another category. Passwords cannot be shown again: change one if it has been forgotten.")?)
            .columns([
                TextColumn::make("user.name").label("Person").searchable().sortable(),
                TextColumn::make("category")
                    .badge()
                    .format_state_using(|cx: Cx| approval_passwords::category_label(&cx.state().text()).to_owned())
                    .color(|cx: Cx| match cx.state() == approval_passwords::ADMINISTRATOR {
                        true => "danger",
                        false => "primary",
                    }),
                TextColumn::make("works_for")
                    .label("Approves")
                    .state(|cx: Cx| approval_passwords::works_for(&cx.record::<ApprovalPassword>().category))
                    .wrap(),
                TextColumn::make("tills.name")
                    .label("Active tills")
                    .state(|cx: Cx| async move {
                        let tills = active_tills_of(&cx.record::<ApprovalPassword>()).await?;
                        let names: Vec<String> = tills.into_iter().map(|till| till.name).collect();

                        Ok(names)
                    })
                    .list_with_line_breaks()
                    .placeholder("None assigned"),
                TextColumn::make("setter.name").label("Set by").placeholder("—"),
                TextColumn::make("updated_at").label("Set").date_format("d M Y, H:i").sortable(),
                TextColumn::make("last_used_at")
                    .label("Last used")
                    .date_format("d M Y, H:i")
                    .placeholder("Never")
                    .sortable(),
            ])
            .with(["user", "setter"])
            .default_sort_desc("updated_at")
            .filters([
                SelectFilter::make("category").options(category_options()),
                filters::user("user_id", "user", "Belongs to"),
                filters::toggle::<ApprovalPassword>("never_used", "Never used", |query| {
                    query.filter(ApprovalPassword::last_used_at.is_null())
                }),
            ])
            .record_actions([set_tills_action(), change_password_action(), remove_action()]))
    }
}

fn category_options() -> Value {
    pairs(
        approval_passwords::categories()
            .iter()
            .map(|category| (category.key, category.label)),
    )
}

/// The active tills that a password works on, among those the signed-in user can see.
async fn active_tills_of(password: &ApprovalPassword) -> laravel::Result<Vec<Till>> {
    let links = shared::table("approval_password_tills")
        .filter(col("approval_password_id").eq(password.id))
        .filter(col("tenant_id").eq(context::current().tenant_id()))
        .select([col("till_id")]);

    Till::scoped()
        .await?
        .filter(Till::id.is_in(links))
        .filter(Till::is_active.eq(true))
        .get()
        .await
}

async fn may_edit(cx: Cx) -> laravel::Result<bool> {
    match cx.any_record() {
        Some(record) => ApprovalPasswordResource.can_edit(&record).await,
        None => Ok(false),
    }
}

async fn may_delete(cx: Cx) -> laravel::Result<bool> {
    match cx.any_record() {
        Some(record) => ApprovalPasswordResource.can_delete(&record).await,
        None => Ok(false),
    }
}

/// `$record->categoryLabel()` and `$record->user?->name`, in a modal's heading.
async fn holder(cx: &Cx) -> laravel::Result<(String, String)> {
    let password = cx.record::<ApprovalPassword>();
    let user = User::with_trashed().await?.find(password.user_id).await?;

    Ok((
        password.category_label().to_owned(),
        user.map(|user| user.name).unwrap_or_default(),
    ))
}

fn set_tills_action() -> Action {
    Action::make("setTills")
        .label("Set active tills")
        .icon("heroicon-o-calculator")
        .color("gray")
        .authorize(may_edit)
        .modal_heading(|cx: Cx| async move {
            let password = cx.record::<ApprovalPassword>();

            Ok(format!("Set active tills for {} password", password.category_label()))
        })
        .modal_submit_action_label("Save tills")
        .schema([till_field()])
        .fill_form(|cx: Cx| async move {
            let tills = active_tills_of(&cx.record::<ApprovalPassword>()).await?;
            let ids: Vec<u64> = tills.into_iter().map(|till| till.id).collect();

            Ok(json!({ "till_ids": ids }))
        })
        .action(|cx: Cx| async move {
            let till_ids = match cx.data().at("till_ids") {
                Value::Null => json!([]),
                ids => ids.clone(),
            };
            approval_passwords::set_tills(&cx.record::<ApprovalPassword>(), &till_ids).await?;
            Notification::make().title("Active tills updated").success().send(&cx);

            Ok(())
        })
}

fn change_password_action() -> Action {
    Action::make("changePassword")
        .label("Change password")
        .icon("heroicon-o-key")
        .color("gray")
        .authorize(may_edit)
        .modal_heading(|cx: Cx| async move {
            let (category, name) = holder(&cx).await?;

            Ok(format!("Change the {category} password of {name}"))
        })
        .modal_submit_action_label("Save password")
        .schema(password_fields())
        .action(|cx: Cx| async move {
            let mut password = (*cx.record::<ApprovalPassword>()).clone();
            approval_passwords::change_password(&mut password, &cx.data().at("password").text()).await?;
            Notification::make().title("Password changed").success().send(&cx);

            Ok(())
        })
}

fn remove_action() -> Action {
    Action::make("remove")
        .label("Remove")
        .icon("heroicon-o-trash")
        .color("danger")
        .authorize(may_delete)
        .requires_confirmation()
        .modal_heading(|cx: Cx| async move {
            let (category, name) = holder(&cx).await?;

            Ok(format!("Remove the {category} password of {name}?"))
        })
        .modal_description("It stops working at once.")
        .modal_submit_action_label("Remove")
        .action(|cx: Cx| async move {
            approval_passwords::remove(&cx.record::<ApprovalPassword>()).await?;
            Notification::make().title("Password removed").success().send(&cx);

            Ok(())
        })
}

/// `createAction()`.
fn create_action() -> Action {
    let mut fields = vec![
        Select::make("user_id")
            .label("Person")
            .options(|_: Cx| async {
                let users = User::scoped()
                    .await?
                    .filter(User::status.eq(User::STATUS_ACTIVE))
                    .order_by(User::name.asc())
                    .get()
                    .await?;

                Ok(pairs(users.into_iter().map(|user| (user.id, user.name))))
            })
            .searchable()
            .required(),
        Select::make("category")
            .options(category_options())
            .default(approval_passwords::DISCOUNT)
            .native_when(false)
            .live()
            .required()
            .helper_text(|cx: Cx| {
                let chosen = cx.get("category").text();
                let categories = approval_passwords::categories();

                categories
                    .iter()
                    .find(|category| category.key == chosen)
                    .map(|category| category.description)
            }),
        till_field().default(|_: Cx| async {
            let tills = approval_passwords::available_active_tills().await?;

            Ok(tills.into_iter().map(|till| till.id.to_string()).collect::<Vec<_>>())
        }),
    ];
    fields.extend(password_fields());

    Action::make("createPassword")
        .label("Create password")
        .icon("heroicon-o-plus")
        .authorize(|_: Cx| ApprovalPasswordResource.can_create())
        .modal_heading("Create an approval password")
        .modal_description(
            "Give it only to the person it is for. Every approval made with it is recorded against them.",
        )
        .modal_submit_action_label("Create password")
        .schema(fields)
        .action(|cx: Cx| async move {
            approval_passwords::create(cx.data()).await?;
            Notification::make().title("Password created").success().send(&cx);

            Ok(())
        })
}

fn password_fields() -> Vec<Component> {
    let length = match approval_passwords::MIN_LENGTH == approval_passwords::MAX_LENGTH {
        true => format!("{} digits", approval_passwords::MAX_LENGTH),
        false => format!(
            "{} to {} digits",
            approval_passwords::MIN_LENGTH,
            approval_passwords::MAX_LENGTH
        ),
    };

    vec![
        TextInput::make("password")
            .label("Password")
            .password()
            .revealable()
            .autocomplete("new-password")
            .input_mode("numeric")
            .max_length(approval_passwords::MAX_LENGTH as u32)
            .required()
            .regex(format!(
                "/^\\d{{{},{}}}$/",
                approval_passwords::MIN_LENGTH,
                approval_passwords::MAX_LENGTH
            ))
            .validation_messages(json!({ "regex": format!("Use {length}, so it can be keyed on the till.") }))
            .helper_text(format!("{length}.")),
        TextInput::make("password_confirmation")
            .label("Repeat it")
            .password()
            .revealable()
            .autocomplete("new-password")
            .input_mode("numeric")
            .required()
            .same("password")
            .validation_messages(json!({ "same": "The two passwords are not the same." })),
    ]
}

fn till_field() -> Component {
    Select::make("till_ids")
        .label("Active tills")
        .multiple()
        .searchable()
        .options(|_: Cx| async {
            let tills = approval_passwords::available_active_tills().await?;

            Ok(pairs(
                tills
                    .into_iter()
                    .map(|till| (till.id, format!("{} — {}", till.identifier, till.name))),
            ))
        })
        .helper_text(
            "Choose the active tills where this password may be used. Leave none selected to disable it at every till.",
        )
}

struct ManageApprovalPasswords;

#[async_trait]
impl Page for ManageApprovalPasswords {
    fn kind(&self) -> PageKind {
        PageKind::ManageRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ApprovalPasswordResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![create_action()])
    }
}
