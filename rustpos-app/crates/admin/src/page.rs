//! `Filament\Resources\Pages` and `Filament\Pages\Page`, with the hooks that a page can override.

use async_trait::async_trait;
use serde::Serialize;
use serde_json::Value;

use crate::action::Action;
use crate::cx::Cx;
use crate::notification::Notification;
use crate::query::Query;
use crate::record::Record;
use crate::resource::{Navigation, Resource};
use crate::schema::Schema;
use crate::table::Table;
use crate::widget::Widget;

/// The Filament class that a page extends.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
pub enum PageKind {
    ListRecords,
    CreateRecord,
    EditRecord,
    ViewRecord,
    ManageRecords,
    /// `Filament\Pages\Page`, or a resource's own page.
    Page,
    Dashboard,
}

/// A tab above a table: `getTabs()`.
#[derive(Clone)]
pub struct ListTab {
    pub key: String,
    pub label: String,
    pub badge: Option<String>,
    pub badge_color: Option<String>,
    pub icon: Option<String>,
    pub query: Option<crate::query::QueryHook>,
}

/// One page. Every method but the first has Filament's default, by [`PageKind`]; `None` from a
/// method that returns an option also means that default.
#[async_trait]
#[expect(unused_variables, reason = "the names document what an override gets")]
pub trait Page: Send + Sync + 'static {
    fn kind(&self) -> PageKind;

    fn resource(&self) -> Option<&'static dyn Resource> {
        None
    }

    // Every page.

    /// The address of a page that no resource has.
    fn slug(&self) -> &'static str {
        ""
    }

    /// Its item in the menu, or among the record's own pages: `$navigationLabel` and
    /// `$navigationIcon`. An edit or view page has Filament's for what's left empty.
    fn navigation(&self) -> Option<Navigation> {
        None
    }

    /// The Jinja view of a page with its own: `$view`.
    fn view(&self) -> Option<&'static str> {
        None
    }

    async fn view_data(&self, cx: &Cx) -> laravel::Result<Value> {
        Ok(Value::Null)
    }

    /// The screens inside the page's view, `<livewire:quick-customer-create context="return" />`: a
    /// key, the name among the panel's `screens`, and what its `mount` gets. The view has each where
    /// it writes the variable with the key's name, `{{ quick_customer_create|safe }}`.
    async fn embedded_screens(&self, cx: &Cx) -> laravel::Result<Vec<(&'static str, &'static str, Value)>> {
        Ok(Vec::new())
    }

    /// `static::canAccess()`; a resource's page also asks the resource.
    async fn can_access(&self, cx: &Cx) -> laravel::Result<bool> {
        Ok(true)
    }

    async fn should_register_navigation(&self) -> laravel::Result<bool> {
        Ok(self.navigation().is_some())
    }

    /// `mount()`, after Filament's own: fills the page's properties with `cx.set_property(..)`.
    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    /// `updated($path)` and `updatedTableFilters()`: after the browser changed a property.
    async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        Ok(())
    }

    /// A public method that the page's view calls: `wire:click="save"`.
    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        Err(data::support::exceptions::runtime(format!(
            "Public method [{method}] not found on component"
        )))
    }

    async fn title(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(None)
    }

    /// The heading, when it isn't the title.
    async fn heading(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(None)
    }

    async fn subheading(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(None)
    }

    /// `$maxContentWidth`: `full`, `7xl`.
    fn max_content_width(&self) -> Option<&'static str> {
        None
    }

    async fn header_actions(&self, cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(Vec::new())
    }

    /// More actions that the page's view or content opens by name.
    async fn actions(&self, cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(Vec::new())
    }

    async fn header_widgets(&self, cx: &Cx) -> laravel::Result<Vec<&'static dyn Widget>> {
        Ok(Vec::new())
    }

    async fn footer_widgets(&self, cx: &Cx) -> laravel::Result<Vec<&'static dyn Widget>> {
        Ok(Vec::new())
    }

    /// The columns of the header widgets: a number, or `{"md": 2, "xl": 4}`.
    fn header_widgets_columns(&self) -> Value {
        2.into()
    }

    /// `content(Schema $schema)`, when it isn't Filament's.
    async fn content(&self, cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(None)
    }

    /// The page's form, when it isn't the resource's. Its state path is `data`.
    async fn form(&self, cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(None)
    }

    async fn infolist(&self, cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(None)
    }

    /// The page's table, when it isn't the resource's.
    async fn table(&self, cx: &Cx) -> laravel::Result<Option<Table>> {
        Ok(None)
    }

    async fn table_query(&self, cx: &Cx) -> laravel::Result<Option<Query>> {
        Ok(None)
    }

    async fn tabs(&self, cx: &Cx) -> laravel::Result<Vec<ListTab>> {
        Ok(Vec::new())
    }

    /// `getRedirectUrl()`: `None` is Filament's own choice, which on an edit page is to stay.
    async fn redirect_url(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(None)
    }

    async fn before_validate(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    async fn after_validate(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    async fn before_fill(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    async fn after_fill(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    /// `mutateFormDataBeforeFill($data)` of an edit or a view page.
    async fn mutate_form_data_before_fill(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        Ok(data)
    }

    // Create pages. Once the row exists, it's `cx.record::<M>()`.

    async fn mutate_form_data_before_create(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        Ok(data)
    }

    /// `handleRecordCreation($data)`; `None` is `Model::create($data)`.
    async fn handle_record_creation(&self, cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        Ok(None)
    }

    async fn before_create(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    fn can_create_another(&self) -> bool {
        true
    }

    fn preserve_form_data_when_creating_another(&self, data: &Value) -> Value {
        Value::Null
    }

    /// The outer option is an override, the inner one whether to notify at all.
    async fn created_notification(&self, cx: &Cx) -> laravel::Result<Option<Option<Notification>>> {
        Ok(None)
    }

    // Edit pages.

    async fn mutate_form_data_before_save(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        Ok(data)
    }

    /// `handleRecordUpdate($record, $data)`; `None` is `$record->update($data)`.
    async fn handle_record_update(&self, cx: &Cx, record: &Record, data: &Value) -> laravel::Result<Option<Record>> {
        Ok(None)
    }

    async fn before_save(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    async fn saved_notification(&self, cx: &Cx) -> laravel::Result<Option<Option<Notification>>> {
        Ok(None)
    }

    /// `getFormActions()`: create and "create another", or save, and cancel.
    async fn form_actions(&self, cx: &Cx, default: Vec<Action>) -> laravel::Result<Vec<Action>> {
        Ok(default)
    }

    fn form_actions_are_sticky(&self) -> bool {
        false
    }
}

/// A page without overrides: `Plain(PageKind::ListRecords, &DepartmentResource)`.
pub struct Plain(pub PageKind, pub &'static dyn Resource);

impl Page for Plain {
    fn kind(&self) -> PageKind {
        self.0
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(self.1)
    }
}

/// `Filament\Resources\RelationManagers\RelationManager`: a related table on an edit or view page.
#[async_trait]
#[expect(unused_variables, reason = "the names document what an override gets")]
pub trait RelationManager: Send + Sync + 'static {
    /// The relation's PHP name.
    fn relationship(&self) -> &'static str;

    fn title(&self) -> &'static str;

    fn record_title(&self) -> Option<&'static str> {
        None
    }

    fn icon(&self) -> Option<&'static str> {
        None
    }

    async fn badge(&self, owner: &Record) -> laravel::Result<Option<String>> {
        Ok(None)
    }

    async fn can_view_for_record(&self, owner: &Record, page: PageKind) -> laravel::Result<bool> {
        Ok(true)
    }

    /// Whether create, edit and delete are off. The PHP app gives its actions an authorization of their
    /// own, which goes before this, so it changes nothing; it keeps what the PHP class says.
    fn is_read_only(&self, page: PageKind) -> bool {
        page == PageKind::ViewRecord
    }

    /// In both, the owner is `cx.any_record()` outside the rows' own closures.
    async fn form(&self, cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([]))
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Table>;
}
