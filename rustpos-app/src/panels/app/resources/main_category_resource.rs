//! `App\Filament\Resources\MainCategoryResource` and its pages.

use admin::prelude::*;
use laravel::db::{Condition, col};

use crate::models::Department;
use crate::models::catalog::MainCategory;
use crate::panels::app::concerns::{changes, standard_record_url, standard_table_defaults, table_info_box};
use crate::services::{audit_log, sort_code_generator};
use crate::tenancy::context;

pub struct MainCategoryResource;

#[async_trait]
impl Resource for MainCategoryResource {
    fn config(&self) -> Config {
        Config {
            model: MainCategory::PHP_CLASS,
            slug: "main-categories",
            label: "main category",
            plural_label: "main categories",
            module: "isms_main_categories",
            record_title: None,
            navigation: Some(Navigation {
                label: "Main Categories",
                icon: "heroicon-o-rectangle-stack",
                group: Some("Master Data"),
                sort: 10,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListMainCategories),
            route("create", "/create", &CreateMainCategory),
            route("edit", "/{record}/edit", &EditMainCategory),
        ]
    }

    /// A system category is undeletable for everyone; the model refuses it too.
    async fn can_delete(&self, record: &Record) -> laravel::Result<bool> {
        let is_system = record
            .model::<MainCategory>()
            .is_some_and(|category| category.is_system);

        Ok(!is_system && allows("isms_main_categories.delete").await?)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("Category")
            .description("Main categories are the second-level groups of your catalog (e.g. Groceries, Beverages). They belong to departments and are offered when adding or editing a product, so keep names short and clear.")
            .schema([
                Select::make("department_id")
                    .relationship("department", "name")
                    .relationship_query::<Department, _>(active_departments)
                    .searchable()
                    .preload()
                    .label("Department")
                    .required()
                    .helper_text("The department this main category belongs to. Required for all main categories."),
                TextInput::make("name")
                    .required()
                    .max_length(100)
                    .unique(Unique::default().filter(in_the_department))
                    .disabled_when(|cx: Cx| is_system(&cx))
                    .helper_text(|cx: Cx| match is_system(&cx) {
                        true => "System category — its name is fixed.",
                        false => "Shown when picking a main category for a product.",
                    }),
                Textarea::make("description").max_length(500).column_span_full(),
                Toggle::make("is_active")
                    .default(true)
                    .helper_text("On: offered when picking a main category for a product. Off: existing products keep it, but it is no longer offered for new ones."),
            ])]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&MainCategoryResource, &cx).await })
            .empty_state_heading("No main categories yet")
            .empty_state_description("Group your products into categories to keep the catalog tidy.")
            .description(table_info_box("Every second-level group of your catalog, e.g. Groceries or Beverages within a department. Categories are created here and then offered when adding or editing a product. Search by name, filter by Active, click a row to edit, or delete one you no longer need - existing products keep it, it is just no longer offered for new ones.")?)
            .columns([
                TextColumn::make("department.name").label("Department").searchable(),
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("sort_code").label("Code").badge(),
                TextColumn::make("sub_categories_count").label("Sub-categories").counts("subCategories"),
                TextColumn::make("products_count").label("Products").counts("products"),
                IconColumn::make("is_system").label("System").boolean(),
                IconColumn::make("is_active").label("Active").boolean(),
                TextColumn::make("deleter.name").label("Deleted by").placeholder("—").toggled_hidden_by_default(),
                TextColumn::make("deleted_at").label("Deleted at").date_time().placeholder("—").toggled_hidden_by_default(),
            ])
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                TernaryFilter::make("is_system").label("System"),
                TrashedFilter::make(),
                SelectFilter::make("department_id").label("Department").relationship("department", "name").searchable().preload(),
            ])
            .default_sort_desc("is_active")
            .record_actions([
                EditAction::make(),
                DeleteAction::make().hidden_when(|cx: Cx| is_system(&cx)).after(deleted),
                RestoreAction::make().after(restored),
            ]))
    }
}

fn is_system(cx: &Cx) -> bool {
    cx.find_record::<MainCategory>()
        .is_some_and(|category| category.is_system)
}

fn active_departments(_cx: Cx, query: Builder<Department>) -> Builder<Department> {
    query.filter(Department::is_active.eq(true))
}

async fn in_the_department(cx: Cx) -> laravel::Result<Condition> {
    let tenant_id = context::current().user().map(|user| user.tenant_id);

    Ok(col("tenant_id").eq(tenant_id) & col("department_id").eq(cx.get("department_id").id()))
}

async fn deleted(cx: Cx) -> laravel::Result<()> {
    let category = cx.record::<MainCategory>();
    let context = json!({
        "name": category.name,
        "description": format!("Deleted main category \"{}\". Existing products keep it; it is no longer offered for new ones.", category.name),
    });
    audit_log::record("main_category.deleted", &*category, context).await?;

    Ok(())
}

async fn restored(cx: Cx) -> laravel::Result<()> {
    let category = cx.record::<MainCategory>();
    audit_log::record("main_category.restored", &*category, json!({ "name": category.name })).await?;

    Ok(())
}

pub struct ListMainCategories;

#[async_trait]
impl Page for ListMainCategories {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&MainCategoryResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateMainCategory;

#[async_trait]
impl Page for CreateMainCategory {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&MainCategoryResource)
    }

    async fn mutate_form_data_before_create(&self, _cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        data["sort_code"] = sort_code_generator::generate::<MainCategory>(&data["name"].text(), "CAT")
            .await?
            .into();

        Ok(data)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        let category = cx.record::<MainCategory>();
        let inactive = if category.is_active { "" } else { " (inactive)" };
        let context = json!({
            "name": category.name,
            "description": format!("Created main category \"{}\"{inactive}.", category.name),
        });
        audit_log::record("main_category.created", &*category, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        MainCategoryResource.url("index", None).await.map(Some)
    }
}

pub struct EditMainCategory;

#[async_trait]
impl Page for EditMainCategory {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&MainCategoryResource)
    }

    async fn mutate_form_data_before_save(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        cx.keep("originalValues", only(&cx.record::<MainCategory>()));

        Ok(data)
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        let category = cx.record::<MainCategory>();
        let (changed, changes) = changes(
            &cx.kept("originalValues"),
            &only(&category),
            &["name", "description", "is_active"],
        );
        let list = if changed.is_empty() {
            String::new()
        } else {
            format!(" — changed: {}", changed.join(", "))
        };
        let context = json!({
            "name": category.name,
            "changed": changed,
            "changes": changes,
            "description": format!("Updated main category \"{}\"{list}.", category.name),
        });
        audit_log::record("main_category.updated", &*category, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        MainCategoryResource.url("index", None).await.map(Some)
    }
}

/// `$this->record->only(['name', 'description', 'is_active'])`.
fn only(category: &MainCategory) -> Value {
    json!({
        "name": category.name,
        "description": category.description,
        "is_active": category.is_active,
    })
}
