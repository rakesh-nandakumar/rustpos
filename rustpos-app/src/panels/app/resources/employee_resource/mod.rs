//! `App\Filament\Resources\EmployeeResource` and its pages.

mod commission;
mod invoices;
mod view;

use admin::prelude::*;
use laravel::db::{Condition, col};

use crate::models::people::Employee;
use crate::models::sales::Invoice;
use crate::panels::app::concerns::standard_record_url;
use crate::panels::app::support::filters;
use crate::support::{clock, php, shared};
use crate::tenancy::context;
use crate::tenancy::scope::Without;

use commission::commission_settings_action;
use invoices::InvoicesRelationManager;
use view::ViewEmployee;

pub struct EmployeeResource;

const GENDERS: [(&str, &str); 4] = [
    ("male", "Male"),
    ("female", "Female"),
    ("other", "Other"),
    ("prefer_not_to_say", "Prefer not to say"),
];

const MARITAL_STATUSES: [(&str, &str); 4] = [
    ("single", "Single"),
    ("married", "Married"),
    ("divorced", "Divorced"),
    ("widowed", "Widowed"),
];

const BLOOD_GROUPS: [&str; 8] = ["A+", "A-", "B+", "B-", "AB+", "AB-", "O+", "O-"];

#[async_trait]
impl Resource for EmployeeResource {
    fn config(&self) -> Config {
        Config {
            model: Employee::PHP_CLASS,
            slug: "hris/employees",
            label: "employee",
            plural_label: "employees",
            module: "hris_employees",
            record_title: None,
            navigation: Some(Navigation {
                label: "Employee Master",
                icon: "heroicon-o-user-group",
                group: Some("HRIS"),
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListEmployees),
            route("create", "/create", &CreateEmployee),
            route("view", "/{record}", &ViewEmployee),
            route("edit", "/{record}/edit", &EditEmployee),
        ]
    }

    fn relations(&self) -> Vec<&'static dyn RelationManager> {
        vec![&InvoicesRelationManager]
    }

    async fn can_delete(&self, record: &Record) -> laravel::Result<bool> {
        let employee = record.key().id().unwrap_or_default();

        Ok(self.module_allows("delete").await? && !has_invoices(employee).await?)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("Identity and personal details")
            .schema([
                TextInput::make("employee_id")
                    .label("Employee ID")
                    .required()
                    .max_length(30)
                    .default(|_: Cx| Employee::next_employee_id())
                    .helper_text(|cx: Cx| match cx.find_record::<Employee>() {
                        Some(_) => Value::Null,
                        None => "Suggested: the biggest code in use plus one.".into(),
                    })
                    .disabled_when(|cx: Cx| async move {
                        match cx.find_record::<Employee>() {
                            Some(employee) => has_invoices(employee.id).await,
                            None => Ok(false),
                        }
                    })
                    .unique(Unique::default().filter(of_the_tenant)),
                TextInput::make("first_name").required().max_length(100),
                TextInput::make("middle_name").max_length(100),
                TextInput::make("last_name").max_length(100),
                DatePicker::make("date_of_birth").max_date(|_: Cx| format!("{} 00:00:00", clock::today())),
                Select::make("gender").options(pairs(GENDERS)),
                Select::make("marital_status").options(pairs(MARITAL_STATUSES)),
                TextInput::make("nic").label("NIC").max_length(30),
                TextInput::make("nationality").max_length(100),
                TextInput::make("religion").max_length(100),
                Select::make("blood_group").options(pairs(BLOOD_GROUPS.map(|group| (group, group)))),
                Toggle::make("is_active").label("Active").default(true),
            ])
            .columns(2)]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .columns([
                TextColumn::make("employee_id")
                    .label("Employee ID")
                    .searchable()
                    .sortable(),
                TextColumn::make("full_name")
                    .label("Name")
                    .searchable_columns(["first_name", "middle_name", "last_name"])
                    .state(|cx: Cx| cx.record::<Employee>().full_name()),
                TextColumn::make("nic").label("NIC").searchable().placeholder("—"),
                TextColumn::make("kpi_points")
                    .label("Sale points")
                    .state(|cx: Cx| async move { sale_points(&cx.record::<Employee>()).await }),
                TextColumn::make("commission_balance")
                    .label("Commission")
                    .state(|cx: Cx| async move { Ok(money(cx.record::<Employee>().commission_balance().await?)) })
                    .align_end(),
                IconColumn::make("is_active").label("Active").boolean(),
            ])
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                SelectFilter::make("gender").options(pairs(GENDERS)),
                SelectFilter::make("marital_status").options(pairs(MARITAL_STATUSES)),
                // The table has no such column, in PHP too: turning this on fails.
                filters::toggle("commission_owed", "Commission owed", |query: Builder<Employee>| {
                    query.filter(col("commission_balance").gt(0))
                }),
            ])
            .record_actions([ViewAction::make(), EditAction::make(), DeleteAction::make()])
            .record_url(|cx: Cx| async move { standard_record_url(&EmployeeResource, &cx).await }))
    }
}

async fn of_the_tenant(_cx: Cx) -> laravel::Result<Condition> {
    Ok(col("tenant_id").eq(context::current().tenant_id()))
}

/// The invoices that an employee is on, whatever scopes the query they limit has.
fn invoices_of(employee: u64) -> Condition {
    let invoices = shared::table("invoice_employees")
        .filter(col("employee_id").eq(employee))
        .select([col("invoice_id")]);

    col("invoices.id").is_in(invoices)
}

/// `$record->invoices()->withoutGlobalScope(BranchScope::class)->exists()`.
async fn has_invoices(employee: u64) -> laravel::Result<bool> {
    const ANY_BRANCH: Without = Without {
        tenant: false,
        branch: true,
        soft_deletes: false,
    };

    Invoice::scoped_without(ANY_BRANCH)
        .await?
        .filter(invoices_of(employee))
        .exists()
        .await
}

async fn sale_points(employee: &Employee) -> laravel::Result<String> {
    Ok(php::number_format(employee.kpi_points().await?, 2))
}

/// `EmployeeInvoices::money()`: to the cent, or to 4 places when there is more to say.
fn money(amount: f64) -> String {
    let places = if php::round(amount, 2) == php::round(amount, 4) {
        2
    } else {
        4
    };

    php::number_format(amount, places)
}

/// `EmployeeInvoices::percent()`: without trailing zeros past two places (0.01%, 0.0125%).
fn percent(rate: f64) -> String {
    let text = php::number_format_with(rate, 4, ".", "");
    let text = text.trim_end_matches('0').trim_end_matches('.');
    let decimals = if text.contains('.') { "" } else { ".00" };

    format!("{text}{decimals}%")
}

struct ListEmployees;

#[async_trait]
impl Page for ListEmployees {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&EmployeeResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![commission_settings_action(), CreateAction::make()])
    }
}

struct CreateEmployee;

#[async_trait]
impl Page for CreateEmployee {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&EmployeeResource)
    }
}

struct EditEmployee;

#[async_trait]
impl Page for EditEmployee {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&EmployeeResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![DeleteAction::make()])
    }
}
