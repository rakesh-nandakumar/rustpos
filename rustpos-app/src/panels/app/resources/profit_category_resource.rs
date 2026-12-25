//! `App\Filament\Resources\ProfitCategoryResource`, and on it `ExpenseCategoryResource` and
//! `OtherIncomeCategoryResource` with their pages.

use admin::prelude::*;
use laravel::db::{Condition, col};
use laravel::validation::InvalidInput;

use crate::models::finance::{ExpenseCategory, OtherIncomeCategory};
use crate::panels::app::concerns::standard_table_defaults;
use crate::services::profit_category_service::{self, ProfitCategory};
use crate::tenancy::context;

macro_rules! category_resource {
    ($resource:ident, $page:ident, $model:ident, $slug:literal, $label:literal, $plural:literal, $navigation:literal) => {
        pub struct $resource;

        #[async_trait]
        impl Resource for $resource {
            fn config(&self) -> Config {
                config::<$model>($slug, $label, $plural, $navigation)
            }

            fn pages(&self) -> Vec<Route> {
                vec![route("index", "/", &$page)]
            }

            async fn module_allows(&self, action: &str) -> laravel::Result<bool> {
                module_allows(<$model>::MODULE, action).await
            }

            async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
                Ok(form::<$model>())
            }

            async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
                Ok(table::<$model>())
            }
        }

        struct $page;

        #[async_trait]
        impl Page for $page {
            fn kind(&self) -> PageKind {
                PageKind::ManageRecords
            }

            fn resource(&self) -> Option<&'static dyn Resource> {
                Some(&$resource)
            }

            async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
                Ok(vec![CreateAction::make().using(create::<$model>)])
            }
        }
    };
}

category_resource!(
    ExpenseCategoryResource,
    ManageExpenseCategories,
    ExpenseCategory,
    "expense-categories",
    "expense category",
    "expense categories",
    "Expense Categories"
);

category_resource!(
    OtherIncomeCategoryResource,
    ManageOtherIncomeCategories,
    OtherIncomeCategory,
    "other-income-categories",
    "other income category",
    "other income categories",
    "Other Income Categories"
);

fn config<C: ProfitCategory>(
    slug: &'static str,
    label: &'static str,
    plural_label: &'static str,
    navigation: &'static str,
) -> Config {
    Config {
        model: C::PHP_CLASS,
        slug,
        label,
        plural_label,
        module: C::MODULE,
        record_title: None,
        navigation: Some(Navigation {
            label: navigation,
            icon: "heroicon-o-tag",
            group: Some("Master Data"),
            ..Navigation::default()
        }),
        exporter: None,
    }
}

/// `hasModulePermission()` of the categories and of the entries: the module's `access` as well as
/// the action's own permission.
pub(super) async fn module_allows(module: &str, action: &str) -> laravel::Result<bool> {
    Ok(allows(&format!("{module}.access")).await? && allows(&format!("{module}.{action}")).await?)
}

/// The label that a `CLASSIFICATIONS` or `PAYMENT_STATUSES` list has for a stored value.
pub(super) fn label_of(options: &[(&str, &str)], value: &Value) -> String {
    let value = value.text();

    options
        .iter()
        .find(|(key, _)| *key == value)
        .map(|(_, label)| (*label).to_owned())
        .unwrap_or_default()
}

/// `collect($error->errors())->flatten()->implode(' ')`.
pub(super) fn messages(invalid: &InvalidInput) -> String {
    let messages: Vec<&str> = invalid.errors().values().flatten().map(String::as_str).collect();

    messages.join(" ")
}

fn form<C: ProfitCategory>() -> Schema {
    Schema::components([
        TextInput::make("name")
            .required()
            .max_length(100)
            .unique(Unique::default().filter(of_the_tenant)),
        TextInput::make("code")
            .max_length(30)
            .unique(Unique::default().filter(of_the_tenant)),
        Select::make("classification")
            .options(pairs(C::CLASSIFICATIONS.iter().copied()))
            .required(),
        Toggle::make("is_active")
            .label("Active")
            .default(true)
            .helper_text("Deactivate a category to stop using it on new entries while keeping past records intact."),
    ])
    .columns(2)
}

fn table<C: ProfitCategory>() -> Table {
    standard_table_defaults(Table::new())
        .description("Add, view, edit, or deactivate categories. Unused categories can be deleted; categories referenced by saved entries must be deactivated instead.")
        .columns([
            TextColumn::make("name").searchable().sortable(),
            TextColumn::make("code").searchable(),
            TextColumn::make("classification")
                .format_state_using(|cx: Cx| label_of(C::CLASSIFICATIONS, &cx.state())),
            IconColumn::make("is_active").label("Active").boolean(),
        ])
        .filters([
            SelectFilter::make("classification").options(pairs(C::CLASSIFICATIONS.iter().copied())),
            TernaryFilter::make("is_active").label("Active"),
        ])
        .record_actions([
            ViewAction::make(),
            EditAction::make().using(edit::<C>),
            DeleteAction::make()
                .disabled_when(in_use::<C>)
                .tooltip(in_use_tooltip::<C>)
                .using(delete::<C>),
        ])
}

async fn of_the_tenant(_cx: Cx) -> laravel::Result<Condition> {
    Ok(col("tenant_id").eq(context::current().tenant_id()))
}

async fn in_use<C: ProfitCategory>(cx: Cx) -> laravel::Result<bool> {
    cx.record::<C>().is_in_use().await
}

async fn in_use_tooltip<C: ProfitCategory>(cx: Cx) -> laravel::Result<Option<&'static str>> {
    Ok(in_use::<C>(cx)
        .await?
        .then_some("This category is in use. Deactivate it instead."))
}

async fn create<C: ProfitCategory>(cx: Cx) -> laravel::Result<Option<Record>> {
    let category = profit_category_service::save::<C>(None, cx.data()).await?;

    Ok(Some(Record::new(category)))
}

async fn edit<C: ProfitCategory>(cx: Cx) -> laravel::Result<Option<Record>> {
    let category = profit_category_service::save(Some(&*cx.record::<C>()), cx.data()).await?;

    Ok(Some(Record::new(category)))
}

async fn delete<C: ProfitCategory>(cx: Cx) -> laravel::Result<Option<Record>> {
    let category = cx.record::<C>();
    let Err(error) = profit_category_service::delete(&*category).await else {
        return Ok(Some(Record::shared(category)));
    };
    let Some(invalid) = error.downcast_ref::<InvalidInput>() else {
        return Err(error);
    };
    Notification::make()
        .title("Category cannot be deleted")
        .body(messages(invalid))
        .danger()
        .send(&cx);

    Ok(None)
}
