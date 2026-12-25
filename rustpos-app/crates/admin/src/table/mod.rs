//! Tables: `Filament\Tables\Table`.

pub mod cell;
mod column;
mod filter;
mod render;
mod run;

pub use column::*;
pub use filter::*;
pub use run::{containing, contains_words, load_relations};

use data::tenancy::Scoped;
use serde_json::Value;

use crate::action::Action;
use crate::cx::Cx;
use crate::dynamic::{Dynamic, Hook, IntoDynamic, hook};
use crate::props::{Props, dynamic, flags, setters};
use crate::query::{IntoQueryHook, Query, QueryHook};
use crate::record::Record;
use crate::schema::{Children, IntoChildren};

/// The rows' groups: `Filament\Tables\Grouping\Group`.
#[derive(Clone)]
pub struct Group {
    pub column: String,
    pub props: Props,
    /// `->getKeyFromRecordUsing(..)`.
    pub key: Option<Dynamic>,
    /// `->getTitleFromRecordUsing(..)`.
    pub title: Option<Dynamic>,
    /// `->orderQueryUsing(..)`; the direction is `cx.state()`.
    pub order: Option<QueryHook>,
}

impl Group {
    pub fn make(column: impl Into<String>) -> Self {
        Self {
            column: column.into(),
            props: Props::default(),
            key: None,
            title: None,
            order: None,
        }
    }

    setters! {
        label => "label";
        title_prefixed_with_label => "titlePrefixedWithLabel";
    }

    flags! {
        collapsible, collapsible_when => "collapsible";
    }

    #[must_use]
    pub fn key_from_record<Marker>(mut self, key: impl IntoDynamic<Marker>) -> Self {
        self.key = Some(dynamic(key));
        self
    }

    #[must_use]
    pub fn title_from_record<Marker>(mut self, title: impl IntoDynamic<Marker>) -> Self {
        self.title = Some(dynamic(title));
        self
    }

    #[must_use]
    pub fn order_query_using<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        self.order = Some(query.into_query_hook());
        self
    }
}

/// Where the default order comes from.
#[derive(Clone)]
pub enum DefaultSort {
    Column(String, laravel::db::Direction),
    Query(QueryHook),
}

/// One table. A resource's starts from its model's visible rows; elsewhere, give it a `query(..)`
/// or `records(..)`.
#[derive(Clone, Default)]
pub struct Table {
    pub props: Props,
    pub query: Option<Hook<Query>>,
    /// Array records in place of a query.
    pub records: Option<Hook<Vec<Record>>>,
    /// The query with soft-deleted rows, for a resource's table: the trashed filter needs it.
    pub(crate) trashed_query: Option<Hook<Query>>,
    pub modify_query: Vec<QueryHook>,
    pub columns: Vec<Column>,
    pub filters: Vec<Filter>,
    pub default_sort: Option<DefaultSort>,
    pub record_actions: Vec<Action>,
    pub header_actions: Vec<Action>,
    /// The bulk actions, and other actions beside the search.
    pub toolbar_actions: Vec<Action>,
    pub empty_state_actions: Vec<Action>,
    pub groups: Vec<Group>,
    pub default_group: Option<String>,
    /// `->filtersFormSchema(..)`: a layout; a filter's fields are `Component`s named after it.
    pub filters_form: Option<Children>,
    /// Relations to load for the closures' `cx.related(..)`, by their PHP names.
    pub with: Vec<String>,
    /// More values of each row, by name: SQL written in the code, which may name the table's columns.
    pub computed: Vec<(String, String)>,
}

impl Table {
    pub fn new() -> Self {
        Self::default()
    }

    #[must_use]
    pub fn prop<Marker>(mut self, name: &'static str, value: impl IntoDynamic<Marker>) -> Self {
        self.props.set(name, dynamic(value));
        self
    }

    setters! {
        heading => "heading";
        /// A text, or the HTML of a view.
        description => "description";
        empty_state_heading => "emptyStateHeading";
        empty_state_description => "emptyStateDescription";
        empty_state_icon => "emptyStateIcon";
        search_placeholder => "searchPlaceholder";
        record_title_attribute => "recordTitleAttribute";
        record_url => "recordUrl";
        /// `->recordAction('edit')`: what a click on the row opens.
        record_action => "recordAction";
        record_classes => "recordClasses";
        default_pagination_page_option => "defaultPaginationPageOption";
        /// `[10, 25, 50, "all"]`.
        pagination_page_options => "paginationPageOptions";
        /// `dropdown`, `aboveContent`, `aboveContentCollapsible`, `belowContent` or `modal`.
        filters_layout => "filtersLayout";
        filters_form_columns => "filtersFormColumns";
        filters_form_width => "filtersFormWidth";
        /// `5s`.
        poll => "poll";
        model_label => "modelLabel";
        plural_model_label => "pluralModelLabel";
        /// A Jinja view that replaces the rows: `->content(view(..))`.
        content => "content";
        content_grid => "contentGrid";
        extra_attributes => "extraAttributes";
        reorderable => "reorderable";
    }

    flags! {
        striped, striped_when => "striped";
        paginated, paginated_when => "paginated";
        searchable, searchable_when => "searchable";
        persist_filters_in_session, persist_filters_in_session_when => "persistFiltersInSession";
        persist_search_in_session, persist_search_in_session_when => "persistSearchInSession";
        persist_sort_in_session, persist_sort_in_session_when => "persistSortInSession";
        defer_filters, defer_filters_when => "deferFilters";
        extreme_pagination_links, extreme_pagination_links_when => "extremePaginationLinks";
        select_current_page_only, select_current_page_only_when => "selectCurrentPageOnly";
        open_record_url_in_new_tab, open_record_url_in_new_tab_when => "openRecordUrlInNewTab";
        defer_loading, defer_loading_when => "deferLoading";
    }

    /// `->query(..)`: `|cx: Cx| async move { Ok(Invoice::scoped().await?.into()) }`.
    #[must_use]
    pub fn query<F, Fut>(mut self, query: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Query>> + Send + 'static,
    {
        self.query = Some(hook(query));
        self
    }

    /// `->records(fn () => [..])`: rows that aren't models, as [`crate::record::ArrayRecord`]s.
    #[must_use]
    pub fn records<F, Fut>(mut self, records: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<Record>>> + Send + 'static,
    {
        self.records = Some(hook(records));
        self
    }

    #[must_use]
    pub fn modify_query_using<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        self.modify_query.push(query.into_query_hook());
        self
    }

    /// `$query->with(['customer', 'items'])`, for the closures' `cx.related(..)`.
    #[must_use]
    pub fn with(mut self, relations: impl IntoIterator<Item = &'static str>) -> Self {
        self.with.extend(relations.into_iter().map(str::to_owned));
        self
    }

    /// `$query->selectSub($sql, $name)`: a value of each row, for a column of that name, which may
    /// sort by it, and for the closures. The SQL is written in the code, never input.
    #[must_use]
    pub fn computed(mut self, name: impl Into<String>, sql: impl Into<String>) -> Self {
        self.computed.push((name.into(), sql.into()));
        self
    }

    #[must_use]
    pub fn columns(mut self, columns: impl IntoIterator<Item = Column>) -> Self {
        self.columns.extend(columns);
        self
    }

    #[must_use]
    pub fn filters(mut self, filters: impl IntoIterator<Item = Filter>) -> Self {
        self.filters.extend(filters);
        self
    }

    #[must_use]
    pub fn filters_form_schema<Marker>(mut self, components: impl IntoChildren<Marker>) -> Self {
        self.filters_form = Some(components.into_children());
        self
    }

    /// `->defaultSort('name')`.
    #[must_use]
    pub fn default_sort(mut self, column: impl Into<String>) -> Self {
        self.default_sort = Some(DefaultSort::Column(column.into(), laravel::db::Direction::Asc));
        self
    }

    /// `->defaultSort('created_at', 'desc')`.
    #[must_use]
    pub fn default_sort_desc(mut self, column: impl Into<String>) -> Self {
        self.default_sort = Some(DefaultSort::Column(column.into(), laravel::db::Direction::Desc));
        self
    }

    #[must_use]
    pub fn default_sort_using<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        self.default_sort = Some(DefaultSort::Query(query.into_query_hook()));
        self
    }

    /// `->recordActions([..])` and `->actions([..])`.
    #[must_use]
    pub fn record_actions(mut self, actions: impl IntoIterator<Item = Action>) -> Self {
        self.record_actions.extend(actions);
        self
    }

    #[must_use]
    pub fn header_actions(mut self, actions: impl IntoIterator<Item = Action>) -> Self {
        self.header_actions.extend(actions);
        self
    }

    /// `->toolbarActions([..])` and `->bulkActions([..])`.
    #[must_use]
    pub fn toolbar_actions(mut self, actions: impl IntoIterator<Item = Action>) -> Self {
        self.toolbar_actions.extend(actions);
        self
    }

    #[must_use]
    pub fn empty_state_actions(mut self, actions: impl IntoIterator<Item = Action>) -> Self {
        self.empty_state_actions.extend(actions);
        self
    }

    #[must_use]
    pub fn groups(mut self, groups: impl IntoIterator<Item = Group>) -> Self {
        self.groups.extend(groups);
        self
    }

    #[must_use]
    pub fn default_group(mut self, group: Group) -> Self {
        self.default_group = Some(group.column.clone());
        if !self.groups.iter().any(|known| known.column == group.column) {
            self.groups.push(group);
        }
        self
    }

    /// The column with this name.
    pub fn column(&self, name: &str) -> Option<&Column> {
        self.columns.iter().find(|column| column.name == name)
    }

    pub fn filter(&self, name: &str) -> Option<&Filter> {
        self.filters.iter().find(|filter| filter.name == name)
    }
}

/// `$livewire->getTableFilterState($name)`.
pub fn filter_state(cx: &Cx, name: &str) -> Value {
    cx.property(&format!("tableFilters.{name}"))
}
