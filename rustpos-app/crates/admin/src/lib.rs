//! The admin kit: Filament's forms, tables, actions and pages, with Filament's names, in Rust.
//! A screen describes itself with builders; the kit runs it and sends the browser JSON that one
//! React renderer turns into Filament's own markup. Read `KIT.md` first.

pub mod action;
pub mod cx;
pub mod download;
pub mod dynamic;
pub mod export;
pub mod format;
pub mod notification;
pub mod page;
pub mod panel;
pub mod props;
pub mod query;
pub mod record;
pub mod registry;
pub mod resource;
pub mod runtime;
pub mod schema;
pub mod screen;
pub mod table;
pub mod upload;
pub mod value;
pub mod widget;

/// What a resource, a page or a widget imports.
pub mod prelude {
    pub use async_trait::async_trait;
    pub use laravel::db::Builder;
    pub use serde_json::{Value, json};

    pub use data::tenancy::Scoped;

    pub use crate::action::*;
    pub use crate::cx::Cx;
    pub use crate::export::{ExportColumn, Exporter};
    pub use crate::notification::Notification;
    pub use crate::page::{ListTab, Page, PageKind, Plain, RelationManager};
    pub use crate::query::Query;
    pub use crate::record::Record;
    pub use crate::resource::{Badge, Config, Navigation, Resource, Route, allows, route};
    pub use crate::schema::*;
    pub use crate::table::{
        Column, Filter, IconColumn, SelectColumn, SelectFilter, Sum, Table, TernaryFilter, TextColumn, ToggleColumn,
        TrashedFilter, ViewColumn, direction, filter_state,
    };
    pub use crate::upload::Upload;
    pub use crate::value::{State, pairs};
    pub use crate::widget::{Chart, Stat, Widget, WidgetKind};
}
