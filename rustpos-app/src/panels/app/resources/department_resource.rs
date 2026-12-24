//! `App\Filament\Resources\DepartmentResource` and its pages.

use admin::prelude::*;
use laravel::db::{Condition, col};

use crate::models::Department;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::services::audit_log;
use crate::tenancy::context;

pub struct DepartmentResource;

#[async_trait]
impl Resource for DepartmentResource {
    fn config(&self) -> Config {
        Config {
            model: Department::PHP_CLASS,
            slug: "departments",
            label: "department",
            plural_label: "departments",
            module: "isms_departments",
            record_title: None,
            navigation: Some(Navigation {
                label: "Departments",
                icon: "heroicon-o-building-office-2",
                group: Some("Master Data"),
                sort: 5,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListDepartments),
            route("create", "/create", &CreateDepartment),
            route("edit", "/{record}/edit", &EditDepartment),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("Department")
            .description("Departments are the highest-level groups of your catalog (e.g. Grocery, Electronics, Pharmacy). Main categories belong to departments.")
            .schema([
                TextInput::make("name")
                    .required()
                    .max_length(100)
                    .unique(Unique::default().filter(in_the_users_tenant))
                    .helper_text("The department name shown in the catalog hierarchy."),
                Textarea::make("description").max_length(500).column_span_full(),
                Toggle::make("is_active")
                    .default(true)
                    .helper_text("On: offered when picking a department for a main category. Off: existing main categories keep it, but it is no longer offered for new ones."),
            ])]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&DepartmentResource, &cx).await })
            .empty_state_heading("No departments yet")
            .empty_state_description("Group your catalog into departments as the highest level.")
            .description(table_info_box("Every highest-level group of your catalog, e.g. Grocery or Electronics. Departments are created here and then main categories are assigned to them. Search by name, filter by Active, click a row to edit, or delete one you no longer need.")?)
            .columns([
                TextColumn::make("name").searchable(),
                TextColumn::make("description").limit(50),
                TextColumn::make("main_categories_count").label("Main Categories").counts("mainCategories").sortable(),
                IconColumn::make("is_active").label("Active").boolean(),
            ])
            .default_sort("name")
            .filters([TernaryFilter::make("is_active").label("Active")])
            .record_actions([DeleteAction::make()
                .authorize(|_: Cx| async { allows("isms_departments.delete").await })]))
    }
}

async fn in_the_users_tenant(_cx: Cx) -> laravel::Result<Condition> {
    Ok(col("tenant_id").eq(context::current().user().map(|user| user.tenant_id)))
}

pub struct ListDepartments;

#[async_trait]
impl Page for ListDepartments {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DepartmentResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateDepartment;

#[async_trait]
impl Page for CreateDepartment {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DepartmentResource)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        let department = cx.record::<Department>();
        let inactive = if department.is_active { "" } else { " (inactive)" };
        let context = json!({
            "name": department.name,
            "description": format!("Created department \"{}\"{inactive}.", department.name),
        });
        audit_log::record("department.created", &*department, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        DepartmentResource.url("index", None).await.map(Some)
    }
}

pub struct EditDepartment;

#[async_trait]
impl Page for EditDepartment {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DepartmentResource)
    }

    async fn mutate_form_data_before_save(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        cx.keep("originalValues", only(&cx.record::<Department>()));

        Ok(data)
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        let department = cx.record::<Department>();
        let (old, new) = (cx.kept("originalValues"), only(&department));
        let mut changes = serde_json::Map::new();
        for field in FIELDS {
            if old[field] != new[field] {
                changes.insert(field.to_owned(), json!({ "from": old[field], "to": new[field] }));
            }
        }
        let changed: Vec<String> = changes.keys().cloned().collect();
        let list = if changed.is_empty() {
            String::new()
        } else {
            format!(" — changed: {}", changed.join(", "))
        };
        let context = json!({
            "name": department.name,
            "changed": changed,
            "changes": if changes.is_empty() { json!([]) } else { changes.into() },
            "description": format!("Updated department \"{}\"{list}.", department.name),
        });
        audit_log::record("department.updated", &*department, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        DepartmentResource.url("index", None).await.map(Some)
    }
}

const FIELDS: [&str; 3] = ["name", "description", "is_active"];

/// `$this->record->only(['name', 'description', 'is_active'])`.
fn only(department: &Department) -> Value {
    json!({
        "name": department.name,
        "description": department.description,
        "is_active": department.is_active,
    })
}
