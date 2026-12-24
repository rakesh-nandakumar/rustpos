//! `App\Filament\Central\Resources\CentralAdminResource` and its pages: who can operate Master
//! Control.
//!
//! Operators have no roles: any of them may manage any other. Nobody can deactivate or delete
//! their own account, so that Master Control never locks itself out.

use admin::prelude::*;

use crate::models::central::CentralAdmin;
use crate::panels::central::operator;
use crate::services::device_sessions;
use crate::tenancy::context;

pub struct CentralAdminResource;

#[async_trait]
impl Resource for CentralAdminResource {
    fn config(&self) -> Config {
        Config {
            model: CentralAdmin::PHP_CLASS,
            slug: "central-admins",
            label: "central admin",
            plural_label: "central admins",
            module: "",
            record_title: Some("name"),
            navigation: Some(Navigation {
                label: "Admins",
                icon: "heroicon-o-users",
                sort: 3,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListCentralAdmins),
            route("create", "/create", &CreateCentralAdmin),
            route("edit", "/{record}/edit", &EditCentralAdmin),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            TextInput::make("name").required().max_length(255),
            TextInput::make("email")
                .required()
                .email()
                .max_length(255)
                .unique(Unique::default())
                .dehydrate_state_using(|cx: Cx| cx.state().text().trim().to_lowercase()),
            TextInput::make("password")
                .password()
                .revealable()
                .confirmed()
                .password_rule(Password::min(12).mixed_case().numbers().uncompromised())
                .required_when(is_create)
                .dehydrated_when(|cx: Cx| !cx.state().blank())
                .helper_text(|cx: Cx| match is_create(cx) {
                    true => "Hashed immediately, never stored in plain text.",
                    false => "Leave blank to keep the current password.",
                }),
            TextInput::make("password_confirmation")
                .password()
                .revealable()
                .required_when(is_create)
                .dehydrated_when(false),
            Toggle::make("is_active")
                .label("Active")
                .default(true)
                .helper_text("An inactive admin is blocked from signing in, without deleting the account.")
                .disabled_when(|cx: Cx| is_own(&cx)),
        ])
        .columns(2))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .description("The operator accounts that can sign in to this master control panel. Every admin here can manage tenants and platform settings. Search or sort, open a row to edit, or delete an account — an inactive account keeps its history but can no longer sign in.")
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("email").searchable().sortable(),
                IconColumn::make("is_active").boolean(),
                TextColumn::make("last_login_at").date_time().placeholder("Never").sortable(),
            ])
            .filters([TernaryFilter::make("is_active").label("Active")])
            .default_sort("name")
            .record_actions([EditAction::make(), sessions_action(), DeleteAction::make().before(keep_own_account)]))
    }
}

fn is_create(cx: Cx) -> bool {
    cx.operation() == "create"
}

fn is_own(cx: &Cx) -> bool {
    let own = operator().map(|admin| admin.id);

    cx.find_record::<CentralAdmin>()
        .is_some_and(|admin| Some(admin.id) == own)
}

async fn keep_own_account(cx: Cx) -> laravel::Result<()> {
    if is_own(&cx) {
        Notification::make()
            .title("You cannot delete your own account.")
            .danger()
            .send(&cx);
        return Err(cx.cancel());
    }

    Ok(())
}

/// `DeviceSessionsAction::make('central')`: where the operator is signed in.
fn sessions_action() -> Action {
    Action::make("sessions")
        .label("Sessions")
        .icon("heroicon-o-computer-desktop")
        .authorize(|_: Cx| operator().is_some_and(|admin| admin.is_active))
        .modal_heading(|cx: Cx| format!("Sessions: {}", cx.record::<CentralAdmin>().name))
        .modal_content("filament.users.device-sessions")
        .modal_content_data(|cx: Cx| async move {
            let current = context::current().session_id();
            let admin = cx.record::<CentralAdmin>();

            Ok(json!({
                "sessions": device_sessions::for_user(admin.id, "central", current.as_deref()).await?,
                "available": device_sessions::are_available(),
            }))
        })
        .modal_submit_action_when(false)
        .modal_cancel_action_label("Close")
}

pub struct ListCentralAdmins;

#[async_trait]
impl Page for ListCentralAdmins {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CentralAdminResource)
    }

    async fn subheading(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(Some("Who can operate this master control panel. Every admin here can manage tenants and platform settings — there is no lower permission level — so keep this list to people who need full access.".to_owned()))
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateCentralAdmin;

#[async_trait]
impl Page for CreateCentralAdmin {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CentralAdminResource)
    }

    async fn subheading(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(Some("Creates an operator account that can sign in to this master control panel. There is no lower permission level — every admin can manage tenants and platform settings — so only grant this to people who need full access.".to_owned()))
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        CentralAdminResource.url("index", None).await.map(Some)
    }
}

pub struct EditCentralAdmin;

#[async_trait]
impl Page for EditCentralAdmin {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CentralAdminResource)
    }
}
