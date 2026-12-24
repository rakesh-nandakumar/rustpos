//! What a page, a relation manager or a widget adds to its table: the rows' query, their labels
//! and what a click on one opens.

use std::sync::Arc;

use laravel::db::col;
use serde_json::{Value, json};

use crate::action::Action;
use crate::cx::Cx;
use crate::dynamic::hook;
use crate::page::ListTab;
use crate::props::dynamic;
use crate::query::QueryHook;
use crate::record::Record;
use crate::registry::{self, RelationKind};
use crate::resource::Resource;
use crate::table::Table;
use crate::value::{self, State};

use super::pages::PageScreen;

/// Filament's `#[Url]` properties of a list: `?search=tea&sort=name:asc&filters[is_active][value]=1`.
pub(crate) fn read_address(cx: &Cx) {
    let properties = [
        ("search", "tableSearch"),
        ("sort", "tableSort"),
        ("filters", "tableFilters"),
        ("grouping", "tableGrouping"),
    ];
    for (name, property) in properties {
        let value = cx.param(name);
        if value.filled() {
            cx.set_property(property, value.clone());
        }
    }
}

pub(crate) async fn of_page(
    mut table: Table,
    screen: &PageScreen,
    tabs: Vec<ListTab>,
    cx: &Cx,
) -> laravel::Result<Table> {
    let resource = screen.resource();
    if table.query.is_none()
        && table.records.is_none()
        && let Some(query) = screen.page.table_query(cx).await?
    {
        table.query = Some(hook(move |_| {
            let query = query.clone();
            async move { Ok(query) }
        }));
    }
    if let (None, None, Some(resource)) = (&table.query, &table.records, resource) {
        table.query = Some(hook(move |_| resource.query()));
        table.trashed_query = Some(hook(move |_| resource.query_with_trashed()));
    }
    if let Some(query) = active_tab(tabs, cx) {
        table.modify_query.insert(0, query);
    }

    Ok(with_row_defaults(table, resource, cx))
}

fn active_tab(tabs: Vec<ListTab>, cx: &Cx) -> Option<QueryHook> {
    let active = cx.property("activeTab").text();

    tabs.into_iter().find(|tab| tab.key == active)?.query
}

/// The rows of `$ownerRecord->{$relationship}()`.
pub(crate) fn of_relation(mut table: Table, relation: &'static str, owner: &Record, cx: &Cx) -> laravel::Result<Table> {
    if table.query.is_none() && table.records.is_none() {
        let relation = registry::model(owner.class())?.relation(relation)?;
        let related = registry::model(relation.class)?;
        let RelationKind::HasMany { foreign_key, local_key } = relation.kind else {
            return data::support::exceptions::not_ported("a relation manager of this kind of relationship");
        };
        let column = format!("{}.{foreign_key}", related.table);
        let key = value::to_db(&owner.get(local_key));
        // With `deleted`, the owner's deleted rows are among them: the trashed filter needs them.
        let rows = move |deleted: bool| {
            let condition = col(column.clone()).eq(key.clone());
            hook(move |_| {
                let condition = condition.clone();
                let mut without = relation.without;
                without.soft_deletes |= deleted;
                async move {
                    let query = (related.query)(without).await?.filter(condition);
                    Ok(relation
                        .limit
                        .map_or_else(|| query.clone(), |limit| limit(query.clone())))
                }
            })
        };
        table.query = Some(rows(false));
        if related.soft_deletes {
            table.trashed_query = Some(rows(true));
        }
    }

    Ok(with_row_defaults(table, None, cx))
}

/// The labels of the rows, and what a click on one opens, unless the table says it.
pub(crate) fn with_row_defaults(mut table: Table, resource: Option<&'static dyn Resource>, cx: &Cx) -> Table {
    // `LiveTableFilters`, which point-filament's `AppServiceProvider` applies to every table:
    // filters above it, open, and applied as they change.
    let live_filters = [
        ("deferFilters", json!(false)),
        ("filtersLayout", json!("aboveContentCollapsible")),
        ("extraAttributes", json!({ "x-init": "areFiltersOpen = true" })),
    ];
    for (name, value) in live_filters {
        if !table.props.has(name) {
            table.props.set(name, dynamic(value));
        }
    }
    let host = cx.host();
    let texts = [
        ("modelLabel", Some(&host.label)),
        ("pluralModelLabel", Some(&host.plural_label)),
        ("recordTitleAttribute", host.record_title.as_ref()),
    ];
    for (name, text) in texts {
        if let Some(text) = text.filter(|text| !text.is_empty() && !table.props.has(name)) {
            table.props.set(name, dynamic(text.clone()));
        }
    }
    let actions: Arc<Vec<Action>> = Arc::new(
        ["view", "edit"]
            .iter()
            .filter_map(|name| row_action(&table, name))
            .collect(),
    );
    if !table.props.has("recordUrl") {
        let actions = actions.clone();
        table.props.set(
            "recordUrl",
            dynamic(move |cx: Cx| url_of_row(cx, actions.clone(), resource)),
        );
    }
    if !table.props.has("recordAction") {
        table.props.set(
            "recordAction",
            dynamic(move |cx: Cx| action_of_row(cx, actions.clone())),
        );
    }

    table
}

fn row_action(table: &Table, name: &str) -> Option<Action> {
    fn find(actions: &[Action], name: &str) -> Option<Action> {
        actions.iter().find_map(|action| match action.kind.is_group() {
            true => find(&action.actions, name),
            false => (action.name == name).then(|| action.clone()),
        })
    }

    find(&table.record_actions, name)
}

/// The address of the row's view or edit action, or of the resource's page for it.
async fn url_of_row(
    cx: Cx,
    actions: Arc<Vec<Action>>,
    resource: Option<&'static dyn Resource>,
) -> laravel::Result<Value> {
    for action in actions.iter() {
        if !action.is_hidden(&cx).await?
            && let Some(url) = action.address(&cx).await?
        {
            return Ok(url.into());
        }
    }
    let (Some(resource), Some(record)) = (resource, cx.any_record()) else {
        return Ok(Value::Null);
    };
    if resource.has_page("view") && resource.can_view(&record).await? {
        return resource.url("view", Some(&record)).await.map(Value::from);
    }
    if resource.has_page("edit") && resource.can_edit(&record).await? {
        return resource.url("edit", Some(&record)).await.map(Value::from);
    }

    Ok(Value::Null)
}

/// The row's view or edit action, when it opens a modal.
async fn action_of_row(cx: Cx, actions: Arc<Vec<Action>>) -> laravel::Result<Value> {
    for action in actions.iter() {
        if !action.is_hidden(&cx).await? && action.address(&cx).await?.is_none() {
            return Ok(action.name.clone().into());
        }
    }

    Ok(Value::Null)
}
