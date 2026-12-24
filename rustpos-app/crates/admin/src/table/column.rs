//! Table columns: `Filament\Tables\Columns`.

use laravel::db::Direction;
use serde::Serialize;

use data::tenancy::Scoped;

use crate::cx::Cx;
use crate::dynamic::{Dynamic, Hook, IntoDynamic, hook};
use crate::props::{Props, dynamic, flags, setters};
use crate::query::{IntoQueryHook, QueryHook};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
pub enum ColumnKind {
    IconColumn,
    SelectColumn,
    TextColumn,
    ToggleColumn,
    ViewColumn,
    /// `Layout\View`: one cell for the whole row.
    LayoutView,
}

/// How a column takes part in the search or the sort.
#[derive(Clone)]
pub enum Lookup {
    /// By the column's own name, which may be a relation's: `customer.name`.
    Own,
    Columns(Vec<String>),
    /// The search text or the direction (`asc`, `desc`) is the closure's `cx.state()`.
    Query(QueryHook),
}

/// A total under the column.
#[derive(Clone)]
pub struct Summarizer {
    pub props: Props,
    pub query: Option<QueryHook>,
    pub format: Option<Dynamic>,
}

/// `Filament\Tables\Columns\Summarizers\Sum`.
pub struct Sum;

impl Sum {
    pub fn make() -> Summarizer {
        Summarizer {
            props: Props::default(),
            query: None,
            format: None,
        }
    }
}

impl Summarizer {
    setters! {
        label => "label";
        money => "money";
    }

    #[must_use]
    pub fn query<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        self.query = Some(query.into_query_hook());
        self
    }

    /// The closure's `cx.state()` is the total.
    #[must_use]
    pub fn format_state_using<Marker>(mut self, value: impl IntoDynamic<Marker>) -> Self {
        self.format = Some(dynamic(value));
        self
    }
}

/// One column. In its closures `cx.state()` is the cell's value and `cx.record::<M>()` the row.
#[derive(Clone)]
pub struct Column {
    pub kind: ColumnKind,
    /// A column of the row, a relation's (`customer.name`), or any name with `state(..)`.
    pub name: String,
    pub props: Props,
    pub state: Option<Dynamic>,
    pub format: Option<Dynamic>,
    pub search: Option<Lookup>,
    pub sort: Option<Lookup>,
    /// `->counts('mainCategories')`: the relation whose rows it counts.
    pub counts: Option<(String, Option<QueryHook>)>,
    /// `->sum('items', 'total')`.
    pub sums: Option<(String, String)>,
    pub summarizers: Vec<Summarizer>,
    /// `->updateStateUsing(..)` of a toggle or select column; the new value is `cx.state()`.
    pub update: Option<Hook<()>>,
    pub after_updated: Option<Hook<()>>,
}

macro_rules! columns {
    ($($kind:ident),+) => {$(
        pub struct $kind;

        impl $kind {
            pub fn make(name: impl Into<String>) -> Column {
                Column::new(ColumnKind::$kind, name)
            }
        }
    )+};
}

columns!(IconColumn, SelectColumn, TextColumn, ToggleColumn, ViewColumn);

impl Column {
    pub fn new(kind: ColumnKind, name: impl Into<String>) -> Self {
        Self {
            kind,
            name: name.into(),
            props: Props::default(),
            state: None,
            format: None,
            search: None,
            sort: None,
            counts: None,
            sums: None,
            summarizers: Vec::new(),
            update: None,
            after_updated: None,
        }
    }

    /// `Layout\View::make('filament.tables.card')`.
    pub fn layout(view: &'static str) -> Self {
        Self::new(ColumnKind::LayoutView, view).prop("view", view)
    }

    #[must_use]
    pub fn prop<Marker>(mut self, name: &'static str, value: impl IntoDynamic<Marker>) -> Self {
        self.props.set(name, dynamic(value));
        self
    }

    setters! {
        /// Without one, the label comes from the name: `customer.name` is "Customer".
        label => "label";
        placeholder => "placeholder";
        default => "default";
        color => "color";
        icon => "icon";
        icon_color => "iconColor";
        icon_position => "iconPosition";
        size => "size";
        weight => "weight";
        font_family => "fontFamily";
        tooltip => "tooltip";
        description => "description";
        /// `position: 'above'` of `->description(..)`.
        description_above => "descriptionAbove";
        prefix => "prefix";
        suffix => "suffix";
        limit => "limit";
        line_clamp => "lineClamp";
        words => "words";
        width => "width";
        url => "url";
        copy_message => "copyMessage";
        copyable_state => "copyableState";
        /// The currency code, or a closure for one.
        money => "money";
        decimal_places => "decimalPlaces";
        timezone => "timezone";
        true_icon => "trueIcon";
        false_icon => "falseIcon";
        true_color => "trueColor";
        false_color => "falseColor";
        options => "options";
        /// A Jinja view, by its Blade name.
        view => "view";
        view_data => "viewData";
        extra_attributes => "extraAttributes";
        extra_cell_attributes => "extraCellAttributes";
        extra_header_attributes => "extraHeaderAttributes";
        header_tooltip => "headerTooltip";
        separator => "separator";
    }

    flags! {
        hidden, hidden_when => "hidden";
        visible, visible_when => "visible";
        disabled, disabled_when => "disabled";
        badge, badge_when => "badge";
        numeric, numeric_when => "numeric";
        boolean, boolean_when => "boolean";
        wrap, wrap_when => "wrap";
        copyable, copyable_when => "copyable";
        html, html_when => "html";
        since, since_when => "since";
        row_index, row_index_when => "rowIndex";
        list_with_line_breaks, list_with_line_breaks_when => "listWithLineBreaks";
        bulleted, bulleted_when => "bulleted";
        open_url_in_new_tab, open_url_in_new_tab_when => "openUrlInNewTab";
        selectable_placeholder, selectable_placeholder_when => "selectablePlaceholder";
        /// `->toggleable()`: the user can hide the column.
        toggleable, toggleable_when => "toggleable";
        disabled_click, disabled_click_when => "disabledClick";
    }

    /// `->toggleable(isToggledHiddenByDefault: true)`.
    #[must_use]
    pub fn toggled_hidden_by_default(self) -> Self {
        self.toggleable().prop("toggledHiddenByDefault", true)
    }

    #[must_use]
    pub fn align_end(self) -> Self {
        self.prop("alignment", "end")
    }

    #[must_use]
    pub fn align_center(self) -> Self {
        self.prop("alignment", "center")
    }

    #[must_use]
    pub fn date(self) -> Self {
        self.date_format("M j, Y")
    }

    #[must_use]
    pub fn date_time(self) -> Self {
        self.date_format("M j, Y H:i:s")
    }

    /// `->date('Y-m-d')` and `->dateTime('d M Y H:i')`: a PHP format.
    #[must_use]
    pub fn date_format(self, format: &'static str) -> Self {
        self.prop("date", format)
    }

    /// `->state(..)` and `->getStateUsing(..)`.
    #[must_use]
    pub fn state<Marker>(mut self, value: impl IntoDynamic<Marker>) -> Self {
        self.state = Some(dynamic(value));
        self
    }

    #[must_use]
    pub fn format_state_using<Marker>(mut self, value: impl IntoDynamic<Marker>) -> Self {
        self.format = Some(dynamic(value));
        self
    }

    // Searching and sorting.

    #[must_use]
    pub fn searchable(mut self) -> Self {
        self.search = Some(Lookup::Own);
        self
    }

    /// `->searchable(['first_name', 'last_name'])`.
    #[must_use]
    pub fn searchable_columns(mut self, columns: impl IntoIterator<Item = &'static str>) -> Self {
        self.search = Some(Lookup::Columns(columns.into_iter().map(str::to_owned).collect()));
        self
    }

    /// `->searchable(query: fn (Builder $query, string $search) => ..)`: the text is `cx.state()`.
    /// The conditions it adds are joined to the other columns' with OR.
    #[must_use]
    pub fn searchable_using<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        self.search = Some(Lookup::Query(query.into_query_hook()));
        self
    }

    #[must_use]
    pub fn sortable(mut self) -> Self {
        self.sort = Some(Lookup::Own);
        self
    }

    #[must_use]
    pub fn sortable_columns(mut self, columns: impl IntoIterator<Item = &'static str>) -> Self {
        self.sort = Some(Lookup::Columns(columns.into_iter().map(str::to_owned).collect()));
        self
    }

    /// `->sortable(query: fn (Builder $query, string $direction) => ..)`: see [`direction`].
    #[must_use]
    pub fn sortable_using<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        self.sort = Some(Lookup::Query(query.into_query_hook()));
        self
    }

    /// `->counts('mainCategories')`: the relation's PHP name.
    #[must_use]
    pub fn counts(mut self, relation: impl Into<String>) -> Self {
        self.counts = Some((relation.into(), None));
        self
    }

    /// `->counts(['items' => fn (Builder $query) => ..])`.
    #[must_use]
    pub fn counts_using<M: Scoped, Marker>(
        mut self,
        relation: impl Into<String>,
        query: impl IntoQueryHook<M, Marker>,
    ) -> Self {
        self.counts = Some((relation.into(), Some(query.into_query_hook())));
        self
    }

    /// `->sum('items', 'total')`.
    #[must_use]
    pub fn sum(mut self, relation: impl Into<String>, column: impl Into<String>) -> Self {
        self.sums = Some((relation.into(), column.into()));
        self
    }

    #[must_use]
    pub fn summarize(mut self, summarizers: impl IntoIterator<Item = Summarizer>) -> Self {
        self.summarizers.extend(summarizers);
        self
    }

    // Editable columns.

    #[must_use]
    pub fn update_state_using<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.update = Some(hook(callback));
        self
    }

    #[must_use]
    pub fn after_state_updated<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_updated = Some(hook(callback));
        self
    }
}

/// The direction that a `sortable_using(..)` closure gets.
pub fn direction(cx: &Cx) -> Direction {
    if cx.state() == "desc" {
        Direction::Desc
    } else {
        Direction::Asc
    }
}
