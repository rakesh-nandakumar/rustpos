//! `Filament\Resources\Resource`: one model's pages, form, table and permissions.

use async_trait::async_trait;
use data::tenancy::context;
use data::tenancy::scope::Without;

use crate::cx::Cx;
use crate::export::Exporter;
use crate::page::{Page, RelationManager};
use crate::query::Query;
use crate::record::Record;
use crate::registry::{self, ModelEntry};
use crate::schema::Schema;
use crate::table::Table;

/// The static properties of a resource's PHP class.
#[derive(Clone, Copy, Debug)]
pub struct Config {
    /// The PHP class of the model: `App\Models\Department`.
    pub model: &'static str,
    pub slug: &'static str,
    /// `$modelLabel` and `$pluralModelLabel`, or Filament's default from the class name:
    /// `department`, `departments`.
    pub label: &'static str,
    pub plural_label: &'static str,
    /// `$permissionModuleKey` of `HasModulePermissions`. An empty one allows everything.
    pub module: &'static str,
    pub record_title: Option<&'static str>,
    pub navigation: Option<Navigation>,
    /// `$exporter`.
    pub exporter: Option<&'static dyn Exporter>,
}

/// An item of the panel's menu.
#[derive(Clone, Copy, Debug)]
pub struct Navigation {
    pub label: &'static str,
    /// `heroicon-o-building-office-2`.
    pub icon: &'static str,
    pub group: Option<&'static str>,
    pub sort: i32,
    pub parent: Option<&'static str>,
}

impl Default for Navigation {
    fn default() -> Self {
        Self {
            label: "",
            icon: "",
            group: None,
            // `getSort()` of an item without one.
            sort: -1,
            parent: None,
        }
    }
}

/// A page of a resource: `ListDepartments::route('/')`.
pub struct Route {
    /// `index`, `create`, `edit`, `view`, or another.
    pub name: &'static str,
    /// `/{record}/edit`.
    pub path: &'static str,
    pub page: &'static dyn Page,
}

pub const fn route(name: &'static str, path: &'static str, page: &'static dyn Page) -> Route {
    Route { name, path, page }
}

/// `$user->hasPermissionTo($permission)`, for whoever is signed in.
pub async fn allows(permission: &str) -> laravel::Result<bool> {
    match context::current().user() {
        Some(user) => user.has_permission_to(permission).await,
        None => Ok(false),
    }
}

#[async_trait]
pub trait Resource: Send + Sync + 'static {
    fn config(&self) -> Config;

    fn pages(&self) -> Vec<Route>;

    fn relations(&self) -> Vec<&'static dyn RelationManager> {
        Vec::new()
    }

    /// `getRecordSubNavigation($page)`, by the routes' names: tabs under the heading of each of these
    /// pages, as with `SubNavigationPosition::Top`.
    fn record_sub_navigation(&self) -> Vec<&'static str> {
        Vec::new()
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([]))
    }

    /// Without one, the view page shows the form, disabled.
    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(None)
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new())
    }

    /// `getEloquentQuery()`.
    async fn query(&self) -> laravel::Result<Query> {
        self.model()?.visible().await
    }

    /// `getEloquentQuery()->withTrashed()`, for a page that opens a deleted record.
    async fn query_with_trashed(&self) -> laravel::Result<Query> {
        let without = Without {
            soft_deletes: true,
            ..Without::default()
        };

        (self.model()?.query)(without).await
    }

    fn model(&self) -> laravel::Result<&'static ModelEntry> {
        registry::model(self.config().model)
    }

    /// `getRecordTitle($record)`.
    async fn record_title(&self, record: &Record) -> laravel::Result<Option<String>> {
        use crate::value::State;

        Ok(self
            .config()
            .record_title
            .and_then(|column| record.get(column).filled_text()))
    }

    // Permissions: `HasModulePermissions`.

    async fn module_allows(&self, action: &str) -> laravel::Result<bool> {
        let module = self.config().module;
        if module.is_empty() {
            return Ok(true);
        }

        allows(&format!("{module}.{action}")).await
    }

    async fn can_view_any(&self) -> laravel::Result<bool> {
        self.module_allows("access").await
    }

    async fn can_create(&self) -> laravel::Result<bool> {
        self.module_allows("create").await
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        self.module_allows("edit").await
    }

    async fn can_view(&self, _record: &Record) -> laravel::Result<bool> {
        self.module_allows("view").await
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        self.module_allows("delete").await
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        self.module_allows("delete").await
    }

    async fn can_restore(&self, _record: &Record) -> laravel::Result<bool> {
        self.module_allows("delete").await
    }

    async fn can_restore_any(&self) -> laravel::Result<bool> {
        self.module_allows("delete").await
    }

    async fn can_force_delete(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(self.config().module.is_empty())
    }

    async fn can_force_delete_any(&self) -> laravel::Result<bool> {
        Ok(self.config().module.is_empty())
    }

    /// `HasStandardTableFeatures::canExport()`.
    async fn can_export(&self) -> laravel::Result<bool> {
        self.module_allows("export").await
    }

    async fn should_register_navigation(&self) -> laravel::Result<bool> {
        self.can_view_any().await
    }

    async fn navigation_badge(&self) -> laravel::Result<Option<Badge>> {
        Ok(None)
    }

    /// `getUrl($page, ['record' => $record])`.
    async fn url(&self, page: &str, record: Option<&Record>) -> laravel::Result<String> {
        crate::panel::resource_url(self.config().slug, &self.pages(), page, record).await
    }

    fn has_page(&self, name: &str) -> bool {
        self.pages().iter().any(|route| route.name == name)
    }
}

/// The number beside a menu item.
#[derive(Clone, Debug, serde::Serialize)]
pub struct Badge {
    pub text: String,
    pub color: Option<String>,
    pub tooltip: Option<String>,
}
