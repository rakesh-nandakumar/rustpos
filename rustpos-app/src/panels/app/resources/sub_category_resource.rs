//! `App\Filament\Resources\SubCategoryResource` and its pages.

use admin::prelude::*;
use laravel::db::{self, Condition, col};

use crate::models::Department;
use crate::models::catalog::{MainCategory, SubCategory};
use crate::models::lookups::UnitOfMeasure;
use crate::panels::app::concerns::{changes, standard_record_url, standard_table_defaults, table_info_box};
use crate::services::{audit_log, sort_code_generator};
use crate::support::exceptions;
use crate::tenancy::context;

pub struct SubCategoryResource;

#[async_trait]
impl Resource for SubCategoryResource {
    fn config(&self) -> Config {
        Config {
            model: SubCategory::PHP_CLASS,
            slug: "sub-categories",
            label: "sub category",
            plural_label: "sub categories",
            module: "isms_sub_categories",
            record_title: None,
            navigation: Some(Navigation {
                label: "Sub Categories",
                icon: "heroicon-o-rectangle-group",
                group: Some("Master Data"),
                sort: 20,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListSubCategories),
            route("create", "/create", &CreateSubCategory),
            route("edit", "/{record}/edit", &EditSubCategory),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("Sub Category")
            .description("Sub categories refine a main category (e.g. Beverages > Cold drinks) and are offered when adding or editing a product.")
            .schema([
                Select::make("department_id")
                    .relationship("department", "name")
                    .relationship_query::<Department, _>(active_departments)
                    .searchable()
                    .preload()
                    .label("Department")
                    .required()
                    .helper_text("The highest-level group this sub category belongs to. Picking a department filters the main categories shown below.")
                    .live()
                    .after_state_updated(|cx: Cx| async move {
                        cx.set("main_category_id", Value::Null);
                        Ok(())
                    }),
                main_category_field(),
                TextInput::make("name")
                    .required()
                    .max_length(100)
                    .unique(Unique::default().filter(in_the_main_category)),
                Select::make("default_base_unit_id")
                    .relationship("defaultBaseUnit", "name")
                    .relationship_query::<UnitOfMeasure, _>(active_units)
                    .searchable()
                    .preload()
                    .label("Default Base Unit")
                    .helper_text("A convenience only: when a product is filed under this sub category, its Base Unit and tracking flags are pre-filled. The product form can override them, and stock and pricing always use the product's own settings."),
                Textarea::make("description").max_length(500).column_span_full(),
                Toggle::make("is_active")
                    .default(true)
                    .helper_text("On: offered when picking a sub category for a product. Off: existing products keep it, but it is no longer offered for new ones."),
            ])]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&SubCategoryResource, &cx).await })
            .empty_state_heading("No sub categories yet")
            .empty_state_description("Refine your main categories into sub categories.")
            .description(table_info_box("Every sub category in your catalog, grouped under its main category. Sub categories are created here and then offered when adding or editing a product. Search by name or main category, filter by Active, click a row to edit, or delete one you no longer need - existing products keep it, it is just no longer offered for new ones.")?)
            .columns([
                TextColumn::make("department.name").label("Department").searchable().sortable(),
                TextColumn::make("mainCategory.name").label("Main Category").searchable().sortable(),
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("sort_code").label("Code").badge(),
                TextColumn::make("defaultBaseUnit.name").label("Default Unit").placeholder("—"),
                TextColumn::make("products_count").label("Products").counts("products"),
                IconColumn::make("is_active").label("Active").boolean(),
                TextColumn::make("deleter.name").label("Deleted by").placeholder("—").toggled_hidden_by_default(),
                TextColumn::make("deleted_at").label("Deleted at").date_time().placeholder("—").toggled_hidden_by_default(),
            ])
            .filters([
                SelectFilter::make("department_id")
                    .label("Department")
                    .relationship("department", "name")
                    .searchable()
                    .preload()
                    .modify_form_field_using(|field| {
                        field.live().after_state_updated(|cx: Cx| async move {
                            cx.set("../main_category_id.value", Value::Null);
                            Ok(())
                        })
                    }),
                SelectFilter::make("main_category_id")
                    .label("Main Category")
                    .relationship("mainCategory", "name")
                    .searchable()
                    .preload()
                    .modify_form_field_using(|field| field.options(filter_options).search_results_using(filter_search)),
                TernaryFilter::make("is_active").label("Active"),
                SelectFilter::make("default_base_unit_id")
                    .label("Default Unit")
                    .relationship("defaultBaseUnit", "name")
                    .searchable()
                    .preload(),
                TrashedFilter::make(),
            ])
            .default_sort_desc("is_active")
            .record_actions([
                EditAction::make(),
                DeleteAction::make().after(deleted),
                RestoreAction::make().after(restored),
            ]))
    }
}

/// The main category, with "create a new one right here" for who may create them.
fn main_category_field() -> Component {
    Select::make("main_category_id")
        .relationship("mainCategory", "name")
        .relationship_query::<MainCategory, _>(offered_main_categories)
        .options(main_category_options)
        .searchable()
        .preload()
        .label("Main Category")
        .required()
        .disabled_when(|cx: Cx| cx.get("department_id").blank())
        .helper_text("The top-level group this sub category belongs to. Only active main categories are offered; you can create a new one right here.")
        .create_option(
            [
                TextInput::make("name")
                    .required()
                    .max_length(100)
                    .unique(Unique::on::<MainCategory>().column("name").filter(in_the_chosen_department)),
                Textarea::make("description").max_length(500),
                Toggle::make("is_active").default(true),
            ],
            create_main_category,
        )
        .create_option_action(|action| action.visible_when(|_: Cx| async { allows("isms_main_categories.create").await }))
}

fn tenant_id() -> Option<u64> {
    context::current().user().map(|user| user.tenant_id)
}

fn active_departments(_cx: Cx, query: Builder<Department>) -> Builder<Department> {
    query.filter(Department::is_active.eq(true))
}

fn active_units(_cx: Cx, query: Builder<UnitOfMeasure>) -> Builder<UnitOfMeasure> {
    query.filter(UnitOfMeasure::is_active.eq(true))
}

/// The active main categories of the chosen department, and the one already chosen.
fn offered(cx: &Cx) -> Condition {
    let department = cx.get("department_id");
    let offered = match department.blank() {
        true => db::any(Vec::<Condition>::new()),
        false => MainCategory::is_active.eq(true) & MainCategory::department_id.eq(department.id()),
    };

    match cx.get("main_category_id").id() {
        Some(chosen) => offered | MainCategory::id.eq(chosen),
        None => offered,
    }
}

fn offered_main_categories(cx: Cx, query: Builder<MainCategory>) -> Builder<MainCategory> {
    query.filter(offered(&cx))
}

/// `->options(..)`: the offered rows without the soft-deleted ones that the relation also reads.
async fn main_category_options(cx: Cx) -> laravel::Result<Value> {
    let rows = MainCategory::scoped()
        .await?
        .filter(offered(&cx))
        .order_by(MainCategory::name.asc())
        .get()
        .await?;

    Ok(rows.into_iter().map(|row| json!([row.id, row.name])).collect())
}

/// The filter's main categories: those of the department filter's choice, or all.
async fn filter_main_categories(cx: &Cx, search: Option<String>) -> laravel::Result<Value> {
    let mut query = MainCategory::scoped().await?;
    if let Some(department) = cx.get("../department_id.value").id() {
        query = query.filter(MainCategory::department_id.eq(Some(department)));
    }
    if let Some(search) = search {
        if !search.trim().is_empty() {
            query = query.filter(col("name").like(format!("%{search}%")));
        }
        query = query.limit(50);
    }
    let rows = query.order_by(MainCategory::name.asc()).get().await?;

    Ok(rows.into_iter().map(|row| json!([row.id, row.name])).collect())
}

async fn filter_options(cx: Cx) -> laravel::Result<Value> {
    filter_main_categories(&cx, None).await
}

async fn filter_search(cx: Cx) -> laravel::Result<Value> {
    filter_main_categories(&cx, Some(cx.state().text())).await
}

async fn in_the_main_category(cx: Cx) -> laravel::Result<Condition> {
    Ok(col("tenant_id").eq(tenant_id())
        & col("main_category_id").eq(cx.get("main_category_id").id())
        & col("deleted_at").is_null())
}

/// In the inline-create form, the department is the one of the page's own form.
async fn in_the_chosen_department(cx: Cx) -> laravel::Result<Condition> {
    Ok(col("tenant_id").eq(tenant_id()) & col("department_id").eq(cx.get("/data.department_id").id()))
}

async fn create_main_category(cx: Cx) -> laravel::Result<Value> {
    let data = cx.data();
    let description = data["description"].text();
    let category = laravel::model::create!(MainCategory {
        department_id: cx.get("/data.department_id").id(),
        name: data["name"].text(),
        description: (!description.is_empty()).then_some(description),
        is_active: data["is_active"].truthy(),
    })
    .await?;

    Ok(category.id.into())
}

async fn deleted(cx: Cx) -> laravel::Result<()> {
    let category = cx.record::<SubCategory>();
    let context = json!({
        "name": category.name,
        "description": format!("Deleted sub category \"{}\". Existing products keep it; it is no longer offered for new ones.", category.name),
    });
    audit_log::record("sub_category.deleted", &*category, context).await?;

    Ok(())
}

async fn restored(cx: Cx) -> laravel::Result<()> {
    let category = cx.record::<SubCategory>();
    audit_log::record("sub_category.restored", &*category, json!({ "name": category.name })).await?;

    Ok(())
}

pub struct ListSubCategories;

#[async_trait]
impl Page for ListSubCategories {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SubCategoryResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateSubCategory;

#[async_trait]
impl Page for CreateSubCategory {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SubCategoryResource)
    }

    /// The select offers active parents only; a crafted request could still send another.
    async fn mutate_form_data_before_create(&self, _cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        let chosen = data["main_category_id"].id().unwrap_or_default();
        let active = MainCategory::scoped()
            .await?
            .filter(MainCategory::id.eq(chosen) & MainCategory::is_active.eq(true))
            .exists()
            .await?;
        if !active {
            return Err(exceptions::invalid(
                "main_category_id",
                "The selected main category is inactive.",
            ));
        }
        data["sort_code"] = sort_code_generator::generate::<SubCategory>(&data["name"].text(), "SUB")
            .await?
            .into();

        Ok(data)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        let category = cx.record::<SubCategory>();
        let parent = MainCategory::with_trashed()
            .await?
            .find(category.main_category_id)
            .await?;
        let parent = parent.map_or_else(|| "?".to_owned(), |parent| parent.name);
        let context = json!({
            "name": category.name,
            "description": format!("Created sub category \"{}\" under \"{parent}\".", category.name),
        });
        audit_log::record("sub_category.created", &*category, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        SubCategoryResource.url("index", None).await.map(Some)
    }
}

pub struct EditSubCategory;

#[async_trait]
impl Page for EditSubCategory {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SubCategoryResource)
    }

    async fn mutate_form_data_before_save(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        cx.keep("originalValues", only(&cx.record::<SubCategory>()));

        Ok(data)
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        let category = cx.record::<SubCategory>();
        let fields = ["name", "description", "is_active", "main_category_id"];
        let (changed, changes) = changes(&cx.kept("originalValues"), &only(&category), &fields);
        let list = if changed.is_empty() {
            String::new()
        } else {
            format!(" — changed: {}", changed.join(", "))
        };
        let context = json!({
            "name": category.name,
            "changed": changed,
            "changes": changes,
            "description": format!("Updated sub category \"{}\"{list}.", category.name),
        });
        audit_log::record("sub_category.updated", &*category, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        SubCategoryResource.url("index", None).await.map(Some)
    }
}

/// `$this->record->only(['name', 'description', 'is_active', 'main_category_id'])`.
fn only(category: &SubCategory) -> Value {
    json!({
        "name": category.name,
        "description": category.description,
        "is_active": category.is_active,
        "main_category_id": category.main_category_id,
    })
}
