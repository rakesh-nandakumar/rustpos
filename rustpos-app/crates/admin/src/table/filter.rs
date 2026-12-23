//! Table filters: `Filament\Tables\Filters`.

use serde::Serialize;

use data::tenancy::Scoped;

use crate::dynamic::{Dynamic, IntoDynamic};
use crate::props::{Props, dynamic, flags, setters};
use crate::query::{IntoQueryHook, QueryHook};
use crate::schema::{Children, Component, IntoChildren, Relationship};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
pub enum FilterKind {
    /// A checkbox, a toggle, or a form of its own.
    Filter,
    SelectFilter,
    TernaryFilter,
    TrashedFilter,
}

/// One filter. Its form's data is `cx.data()` in its closures: a select filter's choice is
/// `cx.data()["value"]`, or `["values"]` when it's `multiple()`.
#[derive(Clone)]
pub struct Filter {
    pub kind: FilterKind,
    pub name: String,
    pub props: Props,
    pub form: Option<Children>,
    pub query: Option<QueryHook>,
    pub relationship: Option<Relationship>,
    pub default: Option<Dynamic>,
    /// `->indicateUsing(..)`: a text, a list of texts, or null.
    pub indicate: Option<Dynamic>,
    /// `->modifyFormFieldUsing(..)`.
    pub modify_field: Option<fn(Component) -> Component>,
    /// `->getOptionLabelFromRecordUsing(..)` of a relationship; the row is the record.
    pub option_label: Option<Dynamic>,
}

pub struct SelectFilter;

impl SelectFilter {
    pub fn make(name: impl Into<String>) -> Filter {
        Filter::of(FilterKind::SelectFilter, name)
    }
}

pub struct TernaryFilter;

impl TernaryFilter {
    pub fn make(name: impl Into<String>) -> Filter {
        Filter::of(FilterKind::TernaryFilter, name)
    }
}

pub struct TrashedFilter;

impl TrashedFilter {
    pub fn make() -> Filter {
        Filter::of(FilterKind::TrashedFilter, "trashed")
    }
}

impl Filter {
    pub fn make(name: impl Into<String>) -> Self {
        Self::of(FilterKind::Filter, name)
    }

    pub fn of(kind: FilterKind, name: impl Into<String>) -> Self {
        Self {
            kind,
            name: name.into(),
            props: Props::default(),
            form: None,
            query: None,
            relationship: None,
            default: None,
            indicate: None,
            modify_field: None,
            option_label: None,
        }
    }

    #[must_use]
    pub fn prop<Marker>(mut self, name: &'static str, value: impl IntoDynamic<Marker>) -> Self {
        self.props.set(name, dynamic(value));
        self
    }

    setters! {
        label => "label";
        placeholder => "placeholder";
        /// `[value, label]` pairs: see [`crate::value::pairs`].
        options => "options";
        /// The column to compare, when it isn't the filter's name.
        attribute => "attribute";
        true_label => "trueLabel";
        false_label => "falseLabel";
        columns => "columns";
        column_span => "columnSpan";
        options_limit => "optionsLimit";
    }

    flags! {
        hidden, hidden_when => "hidden";
        visible, visible_when => "visible";
        multiple, multiple_when => "multiple";
        searchable, searchable_when => "searchable";
        preload, preload_when => "preload";
        native, native_when => "native";
        toggle, toggle_when => "toggle";
        /// `->nullable()` of a ternary filter: filled or empty.
        nullable, nullable_when => "nullable";
        selectable_placeholder, selectable_placeholder_when => "selectablePlaceholder";
    }

    #[must_use]
    pub fn column_span_full(self) -> Self {
        self.column_span("full")
    }

    #[must_use]
    pub fn default<Marker>(mut self, value: impl IntoDynamic<Marker>) -> Self {
        self.default = Some(dynamic(value));
        self
    }

    /// `->schema([..])` and `->form([..])`.
    #[must_use]
    pub fn schema<Marker>(mut self, components: impl IntoChildren<Marker>) -> Self {
        self.form = Some(components.into_children());
        self
    }

    /// `->query(fn (Builder $query, array $data) => ..)`: the data is `cx.data()`.
    #[must_use]
    pub fn query<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        self.query = Some(query.into_query_hook());
        self
    }

    #[must_use]
    pub fn relationship(mut self, name: impl Into<String>, title: impl Into<String>) -> Self {
        self.relationship = Some(Relationship {
            name: name.into(),
            title: Some(title.into()),
            query: None,
        });
        self
    }

    /// `->relationship(.., modifyQueryUsing: ..)`, after `relationship(..)`.
    #[must_use]
    pub fn relationship_query<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        if let Some(relationship) = &mut self.relationship {
            relationship.query = Some(query.into_query_hook());
        }
        self
    }

    #[must_use]
    pub fn option_label_from_record<Marker>(mut self, label: impl IntoDynamic<Marker>) -> Self {
        self.option_label = Some(dynamic(label));
        self
    }

    #[must_use]
    pub fn indicate_using<Marker>(mut self, indicator: impl IntoDynamic<Marker>) -> Self {
        self.indicate = Some(dynamic(indicator));
        self
    }

    #[must_use]
    pub fn modify_form_field_using(mut self, modify: fn(Component) -> Component) -> Self {
        self.modify_field = Some(modify);
        self
    }
}
