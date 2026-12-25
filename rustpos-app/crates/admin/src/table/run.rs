//! A table's state and query: search, sort, filters, pages and selection. Filament's
//! `InteractsWithTable` and its concerns, with the app's `LiveTableFilters` defaults.

use std::collections::BTreeMap;

use data::support::exceptions::{self, not_ported};
use data::support::raw_row::{self, TextRow};
use data::support::shared;
use data::tenancy::Scoped;
use data::tenancy::scope::Without;
use futures_util::future::BoxFuture;
use laravel::db::{self, Builder, Condition, Direction, col};
use serde_json::{Map, Value, json};

use super::{Column, ColumnKind, DefaultSort, Filter, FilterKind, Lookup, Table};
use crate::cx::Cx;
use crate::format;
use crate::query::Query;
use crate::record::{Record, Related};
use crate::registry::{self, ModelEntry, Relation, RelationKind};
use crate::schema::validation::lcfirst;
use crate::value::{self, State};

/// Filament's choices of rows per page.
const PAGE_OPTIONS: [u64; 4] = [5, 10, 25, 50];

/// Where a page of rows is, among all of them.
pub(super) struct Paging {
    pub page: u64,
    /// The rows on the pages before.
    pub skipped: u64,
    /// A number, or `"all"`.
    pub per_page: Value,
    pub options: Vec<Value>,
    pub total: u64,
    pub last_page: u64,
}

impl Table {
    /// Sets the table's properties: defaults, and what the address asked for.
    pub async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        if !cx.has_property("tableSearch") {
            cx.set_property("tableSearch", "");
        }
        for name in ["tableSort", "tableGrouping"] {
            if !cx.has_property(name) {
                cx.set_property(name, Value::Null);
            }
        }
        cx.set_property("tableColumnSearches", json!({}));
        let from_address = cx.property("tableFilters");
        self.fill_filters(cx, from_address.filled().then_some(from_address))
            .await?;
        cx.set_property("tableRecordsPerPage", self.default_per_page(cx).await?);
        let page = cx.param("page").int().max(1);
        cx.set_property("paginators", json!({ "page": page }));
        let mut toggled = Map::new();
        for column in self.columns.iter().filter(|column| column.props.has("toggleable")) {
            let hidden = column.props.flag("toggledHiddenByDefault", cx).await?;
            toggled.insert(column.name.clone(), Value::Bool(!hidden));
        }
        cx.set_property("toggledTableColumns", Value::Object(toggled));
        cx.set_property("selectedTableRecords", json!([]));

        Ok(())
    }

    /// After the browser changed `tableSearch`, `tableFilters` or another of its properties.
    pub async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        match path.split('.').next().unwrap_or_default() {
            "tableSearch" | "tableFilters" | "tableColumnSearches" => filtered_changed(cx),
            "tableRecordsPerPage" | "tableGrouping" => reset_page(cx),
            _ => {}
        }

        Ok(())
    }

    /// Answers one of the table's methods in `KIT.md`; `None` when it isn't one.
    pub async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<Option<Value>> {
        let text = |index: usize| arguments.get(index).and_then(Value::as_str).map(str::to_owned);
        match method {
            "sortTable" => sort_table(cx, text(0), text(1)),
            "resetTableSort" => {
                cx.set_property("tableSort", Value::Null);
                reset_page(cx);
            }
            "resetTableSearch" => {
                cx.set_property("tableSearch", "");
                filtered_changed(cx);
            }
            "resetTableFiltersForm" => {
                self.fill_filters(cx, None).await?;
                filtered_changed(cx);
            }
            "applyTableFilters" => {
                cx.set_property("tableFilters", cx.property("tableDeferredFilters"));
                filtered_changed(cx);
            }
            "removeTableFilter" => {
                if let Some(name) = text(0) {
                    self.remove_filter(cx, &name, text(1).as_deref());
                    filtered_changed(cx);
                }
            }
            "removeTableFilters" => {
                for filter in &self.filters {
                    self.remove_filter(cx, &filter.name, None);
                }
                cx.set_property("tableSearch", "");
                filtered_changed(cx);
            }
            "gotoPage" => {
                let page = arguments.first().map_or(1, State::int).max(1);
                cx.set_property("paginators.page", page);
            }
            "toggleTableColumn" => {
                if let Some(column) = text(0).and_then(|name| self.column(&name))
                    && column.props.has("toggleable")
                {
                    // Set as a whole: a column's name may have dots, which a path would split.
                    let mut toggled = cx.property("toggledTableColumns");
                    let shown = toggled.get(&column.name).is_none_or(State::truthy);
                    toggled[column.name.as_str()] = Value::Bool(!shown);
                    cx.set_property("toggledTableColumns", toggled);
                }
            }
            "getAllSelectableTableRecordKeys" => {
                let query = self.filtered_query(cx).await?;
                let keys = query.pluck(query.key()).await?;
                let keys: Vec<String> = keys.iter().map(State::text).collect();

                return Ok(Some(json!(keys)));
            }
            "updateTableColumnState" => {
                let Some(name) = text(0) else {
                    return Ok(Some(Value::Null));
                };
                let key = arguments.get(1).cloned().unwrap_or_default();
                let input = arguments.get(2).cloned().unwrap_or_default();

                return self.update_column_state(cx, &name, &key, input).await.map(Some);
            }
            "reorderTable" => return not_ported("Table::reorderTable"),
            _ => return Ok(None),
        }

        Ok(Some(Value::Null))
    }

    /// `updateTableColumnState($column, $record, $input)`: what a toggle or a select column saves.
    /// Nothing happens for a row that the table doesn't show, or a column that's hidden or
    /// disabled. A value that the column refuses comes back as `{"error": message}`.
    async fn update_column_state(&self, cx: &Cx, name: &str, key: &Value, input: Value) -> laravel::Result<Value> {
        let editable = |column: &&Column| matches!(column.kind, ColumnKind::ToggleColumn | ColumnKind::SelectColumn);
        let Some(column) = self.column(name).filter(editable) else {
            return Ok(Value::Null);
        };
        if self.column_hidden(cx, column).await? {
            return Ok(Value::Null);
        }
        let Some(record) = self.record(cx, key).await? else {
            return Ok(Value::Null);
        };
        let row = cx.with_record(record.clone()).with_state(record.get(name));
        if column.props.flag("disabled", &row).await? {
            return Ok(Value::Null);
        }
        if let Some(error) = refusal(column, &row, &input).await? {
            return Ok(json!({ "error": error }));
        }
        let state = if input.blank() { Value::Null } else { input };
        let record = match &column.update {
            Some(update) => {
                update(row.with_state(state.clone())).await?;
                record
            }
            None if name.contains('.') => return not_ported("an editable column of a related record"),
            None => {
                let mut values = Map::new();
                values.insert(name.to_owned(), state.clone());
                (registry::model(record.class())?.force_update)(record, values.into()).await?
            }
        };
        if let Some(after) = &column.after_updated {
            after(row.with_record(record).with_state(state.clone())).await?;
        }

        Ok(state)
    }

    /// `$livewire->getFilteredSortedTableQuery()`.
    pub async fn filtered_sorted_query(&self, cx: &Cx) -> laravel::Result<Query> {
        let query = self.filtered_query(cx).await?;

        self.sorted(cx, query).await
    }

    /// `$livewire->getFilteredTableQuery()`.
    pub async fn filtered_query(&self, cx: &Cx) -> laravel::Result<Query> {
        let trashed = self.wants_trashed(cx);
        let mut query = self.base_query(cx, trashed).await?;
        for filter in &self.filters {
            if !filter.props.hidden(cx).await? {
                query = self.apply_filter(cx, filter, query).await?;
            }
        }

        self.searched(cx, query).await
    }

    /// `getTableRecord($key)`: a row that the table may show, with what `with(..)` loads.
    pub async fn record(&self, cx: &Cx, key: &Value) -> laravel::Result<Option<Record>> {
        if key.blank() {
            return Ok(None);
        }
        let key = key_value(key);
        if self.records.is_some() {
            let records = self.array_records(cx).await?;
            return Ok(records.into_iter().find(|record| record.key().text() == key.text()));
        }
        // As in Filament: a deleted row is found when the table can show deleted rows, whatever
        // the trashed filter says now, and the other filters still apply.
        let trashed = self
            .filters
            .iter()
            .any(|filter| filter.kind == FilterKind::TrashedFilter);
        let mut query = self.base_query(cx, trashed).await?;
        for filter in &self.filters {
            if filter.kind != FilterKind::TrashedFilter && !filter.props.hidden(cx).await? {
                query = self.apply_filter(cx, filter, query).await?;
            }
        }
        let column = col(format!("{}.{}", query.table(), query.key())).eq(value::to_db(&key));
        let mut records = query.filter(column).rows(0, Some(1)).await?;
        self.load_with(&mut records).await?;

        Ok(records.pop())
    }

    /// `getSelectedTableRecords()`.
    pub async fn selected_records(&self, cx: &Cx) -> laravel::Result<Vec<Record>> {
        let selected = cx.property("selectedTableRecords");
        let keys: Vec<Value> = selected
            .as_array()
            .map(|keys| keys.iter().map(key_value).collect())
            .unwrap_or_default();
        if keys.is_empty() {
            return Ok(Vec::new());
        }
        let query = self.filtered_query(cx).await?;
        let column = col(format!("{}.{}", query.table(), query.key()));
        let keys: Vec<_> = keys.iter().map(value::to_db).collect();
        let mut records = query.filter(column.is_in(keys)).all().await?;
        self.load_with(&mut records).await?;

        Ok(records)
    }

    /// The rows of the current page.
    pub(super) async fn page_rows(&self, cx: &Cx) -> laravel::Result<(Vec<Record>, Paging)> {
        let options = self.page_options(cx).await?;
        let per_page = self.per_page(cx).await?;
        let paginated = self.props.flag_or("paginated", true, cx).await?;
        let size = (paginated && per_page != "all").then(|| per_page.int().max(1).unsigned_abs());
        let (mut records, total, page, skipped) = match &self.records {
            Some(_) => {
                let all = self.array_records(cx).await?;
                let total = all.len() as u64;
                let page = page_of(cx, total, size);
                let skipped = size.map_or(0, |size| (page - 1) * size);
                let rows = all
                    .into_iter()
                    .skip(skipped as usize)
                    .take(size.map_or(usize::MAX, |size| size as usize));
                (rows.collect::<Vec<_>>(), total, page, skipped)
            }
            None => {
                let query = self.filtered_sorted_query(cx).await?;
                let total = query.count().await?;
                let page = page_of(cx, total, size);
                let skipped = size.map_or(0, |size| (page - 1) * size);
                (query.rows(skipped, size).await?, total, page, skipped)
            }
        };
        self.load_with(&mut records).await?;
        let paging = Paging {
            page,
            skipped,
            per_page,
            options,
            total,
            last_page: size.map_or(1, |size| total.div_ceil(size).max(1)),
        };

        Ok((records, paging))
    }

    pub(crate) async fn deferred(&self, cx: &Cx) -> laravel::Result<bool> {
        self.props.flag_or("deferFilters", true, cx).await
    }

    async fn array_records(&self, cx: &Cx) -> laravel::Result<Vec<Record>> {
        match &self.records {
            Some(records) => records(cx.clone()).await,
            None => Ok(Vec::new()),
        }
    }

    async fn page_options(&self, cx: &Cx) -> laravel::Result<Vec<Value>> {
        match self.props.get("paginationPageOptions", cx).await? {
            Value::Array(options) if !options.is_empty() => Ok(options),
            _ => Ok(PAGE_OPTIONS.iter().map(|&size| Value::from(size)).collect()),
        }
    }

    async fn default_per_page(&self, cx: &Cx) -> laravel::Result<Value> {
        let chosen = self.props.get("defaultPaginationPageOption", cx).await?;
        if chosen.filled() {
            return Ok(chosen);
        }
        let options = self.page_options(cx).await?;

        Ok(match options.iter().any(|option| option.int() == 10) {
            true => Value::from(10),
            false => options.first().cloned().unwrap_or_else(|| Value::from(10)),
        })
    }

    /// The browser's choice, when it's one of the offered sizes.
    async fn per_page(&self, cx: &Cx) -> laravel::Result<Value> {
        let chosen = cx.property("tableRecordsPerPage").text();
        let options = self.page_options(cx).await?;

        match options.into_iter().find(|option| option.text() == chosen) {
            Some(option) => Ok(option),
            None => self.default_per_page(cx).await,
        }
    }

    /// Whether the trashed filter asks for deleted rows: with them, or only them.
    fn wants_trashed(&self, cx: &Cx) -> bool {
        self.filters
            .iter()
            .find(|filter| filter.kind == FilterKind::TrashedFilter)
            .is_some_and(|filter| cx.property(&format!("tableFilters.{}.value", filter.name)).filled())
    }

    /// The table's rows before filters, search and order. With `trashed`, soft-deleted rows are
    /// among them.
    pub(super) async fn base_query(&self, cx: &Cx, trashed: bool) -> laravel::Result<Query> {
        let mut query = match (&self.trashed_query, &self.query) {
            (Some(with_trashed), _) if trashed => with_trashed(cx.clone()).await?,
            (_, Some(query)) => query(cx.clone()).await?,
            (_, None) => return Err(exceptions::logic("a table needs a query or records")),
        };
        if trashed && self.trashed_query.is_none() {
            let without = Without {
                soft_deletes: true,
                ..Without::default()
            };
            query = (registry::model(query.class())?.query)(without).await?;
        }
        for modify in &self.modify_query {
            query = modify(cx.clone(), query).await?;
        }

        Ok(query)
    }

    async fn apply_filter(&self, cx: &Cx, filter: &Filter, query: Query) -> laravel::Result<Query> {
        let data = cx.property(&format!("tableFilters.{}", filter.name));
        let value = data.at("value").clone();
        if filter.kind == FilterKind::TrashedFilter {
            // Blank leaves deleted rows out, `1` shows them too, `0` shows only them.
            return Ok(match value.filled() && !value.truthy() {
                true => {
                    let column = col(format!("{}.deleted_at", query.table()));
                    query.filter(column.is_not_null())
                }
                false => query,
            });
        }
        if let Some(custom) = &filter.query {
            let active = data.get("isActive").is_none_or(State::truthy);
            return match active {
                true => custom(cx.with_action(data, Value::Null), query).await,
                false => Ok(query),
            };
        }
        let attribute = filter
            .props
            .text("attribute", cx)
            .await?
            .unwrap_or_else(|| filter.name.clone());
        let column = match attribute.contains('.') {
            true => attribute,
            false => format!("{}.{attribute}", query.table()),
        };
        match filter.kind {
            FilterKind::TernaryFilter if value.filled() => {
                let nullable = filter.props.flag("nullable", cx).await?;
                Ok(match (nullable, value.truthy()) {
                    (true, true) => query.filter(col(column).is_not_null()),
                    (true, false) => query.filter(col(column).is_null()),
                    (false, chosen) => query.filter(col(column).eq(chosen)),
                })
            }
            FilterKind::SelectFilter => {
                let multiple = filter.props.flag("multiple", cx).await?;
                let chosen: Vec<Value> = match multiple {
                    true => data.at("values").as_array().cloned().unwrap_or_default(),
                    false => vec![value],
                };
                let chosen: Vec<Value> = chosen.into_iter().filter(State::filled).collect();
                if chosen.is_empty() {
                    return Ok(query);
                }
                let Some(relationship) = &filter.relationship else {
                    let values: Vec<_> = chosen.iter().map(value::to_db).collect();
                    return Ok(query.filter(col(column).is_in(values)));
                };
                let model = registry::model(query.class())?;
                let relation = model.relation(&relationship.name)?;
                let related = registry::model(relation.class)?;
                let rows = relationship.limit(cx, relation_query(relation, related).await?).await?;
                let keys: Vec<_> = chosen.iter().map(|key| value::to_db(&key_value(key))).collect();
                let key = col(format!("{}.{}", related.table, option_key(relation, related)));
                let rows = rows.filter(correlation(relation, related, model)? & key.is_in(keys));

                Ok(query.filter(rows.exists()))
            }
            _ => Ok(query),
        }
    }

    /// `applyGlobalSearchToTableQuery`: every word must be found in one of the searchable columns.
    async fn searched(&self, cx: &Cx, mut query: Query) -> laravel::Result<Query> {
        let search = cx.property("tableSearch").text();
        if search.trim().is_empty() {
            return Ok(query);
        }
        let mut columns = Vec::new();
        for column in &self.columns {
            if column.search.is_some() && !self.column_hidden(cx, column).await? {
                columns.push(column);
            }
        }
        let model = registry::model(query.class())?;
        for word in search_words(&search) {
            let pattern = format!("%{word}%");
            let mut any: Option<Condition> = None;
            for column in &columns {
                let mut conditions = Vec::new();
                match &column.search {
                    Some(Lookup::Columns(names)) => {
                        for name in names {
                            conditions.push(found_in(model, name, &pattern).await?);
                        }
                    }
                    Some(Lookup::Query(search)) => {
                        let rows = (model.query)(EVERY_ROW).await?;
                        let found = search(cx.with_state(word.as_str().into()), rows).await?;
                        conditions.push(found.contains());
                    }
                    _ => conditions.push(found_in(model, &column.name, &pattern).await?),
                }
                for condition in conditions {
                    any = Some(match any {
                        Some(known) => known | condition,
                        None => condition,
                    });
                }
            }
            if let Some(any) = any {
                query = query.filter(any);
            }
        }

        Ok(query)
    }

    /// `applySortingToTableQuery`: the chosen column, then the default one, then the key.
    async fn sorted(&self, cx: &Cx, mut query: Query) -> laravel::Result<Query> {
        let (chosen, chosen_direction) = sort_state(cx);
        let mut ordered_by_key = false;
        if let Some(column) = self.sortable(cx, chosen.as_deref()).await? {
            let direction = chosen_direction.unwrap_or(Direction::Asc);
            ordered_by_key = column.name == query.key();
            query = self.order_by_column(cx, query, column, direction).await?;
        }
        let default_direction = match &self.default_sort {
            Some(DefaultSort::Column(_, direction)) => Some(*direction),
            _ => None,
        };
        let direction = default_direction.or(chosen_direction).unwrap_or(Direction::Asc);
        match &self.default_sort {
            Some(DefaultSort::Column(name, _)) if Some(name.as_str()) != chosen.as_deref() => {
                ordered_by_key |= name == query.key();
                query = match self.sortable(cx, Some(name)).await? {
                    Some(column) => self.order_by_column(cx, query, column, direction).await?,
                    None => {
                        let column = col(format!("{}.{name}", query.table()));
                        query.order_by(column.order(direction))
                    }
                };
            }
            Some(DefaultSort::Query(order)) => query = order(cx.clone(), query).await?,
            _ => {}
        }
        if !ordered_by_key {
            let key = col(format!("{}.{}", query.table(), query.key()));
            query = query.order_by(key.order(direction));
        }

        Ok(query)
    }

    async fn sortable(&self, cx: &Cx, name: Option<&str>) -> laravel::Result<Option<&Column>> {
        let Some(column) = name.and_then(|name| self.column(name)) else {
            return Ok(None);
        };
        let sortable = column.sort.is_some() && !self.column_hidden(cx, column).await?;

        Ok(sortable.then_some(column))
    }

    async fn order_by_column(
        &self,
        cx: &Cx,
        query: Query,
        column: &Column,
        direction: Direction,
    ) -> laravel::Result<Query> {
        let names = match &column.sort {
            Some(Lookup::Query(order)) => {
                let state = if direction == Direction::Desc { "desc" } else { "asc" };
                return order(cx.with_state(state.into()), query).await;
            }
            // Filament adds them in reverse.
            Some(Lookup::Columns(names)) => names.iter().rev().cloned().collect(),
            _ => vec![column.name.clone()],
        };
        let model = registry::model(query.class())?;
        let mut query = query;
        for name in names {
            if let Some((relation, _)) = column.counts.as_ref().filter(|_| name == column.name) {
                let relation = model.relation(relation)?;
                let related = registry::model(relation.class)?;
                let count = db::table(related.table)
                    .select([col("*").count()])
                    .filter(correlated_rows(relation, related, model)?);
                query = query.order_by(db::expr(count).order(direction));
                continue;
            }
            if let Some((relation, summed)) = column.sums.as_ref().filter(|_| name == column.name) {
                let relation = model.relation(relation)?;
                let related = registry::model(relation.class)?;
                let sum = db::table(related.table)
                    .select([col(format!("{}.{summed}", related.table)).sum()])
                    .filter(correlated_rows(relation, related, model)?);
                query = query.order_by(db::expr(sum).order(direction));
                continue;
            }
            if let Some((_, sql)) = self.computed.iter().find(|(known, _)| *known == name) {
                let value = db::raw!(db::AssertSqlSafe(format!("({sql})")));
                query = query.order_by(db::expr(value).order(direction));
                continue;
            }
            query = match name.split_once('.') {
                Some((relation, attribute)) => {
                    let relation = model.relation(relation)?;
                    let related = registry::model(relation.class)?;
                    let value = db::table(related.table)
                        .select([col(format!("{}.{attribute}", related.table))])
                        .filter(correlated_rows(relation, related, model)?)
                        .limit(1);
                    query.order_by(db::expr(value).order(direction))
                }
                None => {
                    let column = col(format!("{}.{name}", query.table()));
                    query.order_by(column.order(direction))
                }
            };
        }

        Ok(query)
    }

    /// Loads what the columns and `with(..)` read next to the rows, a query for each relation,
    /// and counts what `counts(..)` and `sum(..)` ask for.
    pub(crate) async fn load_with(&self, records: &mut [Record]) -> laravel::Result<()> {
        let Some(first) = records.first() else { return Ok(()) };
        if first.class().is_empty() {
            return Ok(());
        }
        let model = registry::model(first.class())?;
        self.compute(model, records).await?;
        let of_columns = self.columns.iter().filter(|column| column.state.is_none());
        let paths = of_columns
            .filter_map(|column| column.name.rsplit_once('.'))
            .map(|(relations, _)| relations)
            .chain(self.with.iter().map(String::as_str));
        load_paths(records, paths.collect()).await?;
        for column in &self.columns {
            if let Some((name, limit)) = &column.counts {
                if limit.is_some() {
                    return not_ported("Column::counts() with a query");
                }
                let relation = model.relation(name)?;
                let related = registry::model(relation.class)?;
                for record in records.iter_mut() {
                    let count = owned_rows(relation, related, record).await?.count().await?;
                    *record = record
                        .clone()
                        .with_related(column.name.clone(), Related::Value(count.into()));
                }
            }
            if let Some((name, summed)) = &column.sums {
                let relation = model.relation(name)?;
                let related = registry::model(relation.class)?;
                for record in records.iter_mut() {
                    let total = owned_rows(relation, related, record).await?.sum(summed).await?;
                    *record = record
                        .clone()
                        .with_related(column.name.clone(), Related::Value(total.into()));
                }
            }
        }

        Ok(())
    }

    /// Asks for what `computed(..)` adds to these rows, in one query.
    pub(crate) async fn compute(&self, model: &ModelEntry, records: &mut [Record]) -> laravel::Result<()> {
        if self.computed.is_empty() || records.is_empty() {
            return Ok(());
        }
        let key = format!("{}.{}", model.table, model.key);
        let mut columns = vec![raw_row::text(&key)?];
        for (_, sql) in &self.computed {
            columns.push(raw_row::text(&format!("({sql})"))?);
        }
        let keys: Vec<_> = records.iter().map(|record| value::to_db(&record.key())).collect();
        let rows: Vec<TextRow> = shared::table(model.table)
            .filter(col(key).is_in(keys))
            .select(columns)
            .get()
            .await?;
        let mut rows: BTreeMap<String, Vec<Option<String>>> = rows
            .into_iter()
            .map(|mut row| (row.0.remove(0).unwrap_or_default(), row.0))
            .collect();
        for record in records.iter_mut() {
            let Some(values) = rows.remove(&record.key().text()) else {
                continue;
            };
            for ((name, _), value) in self.computed.iter().zip(values) {
                *record = record.clone().with_related(name.clone(), Related::Value(value.into()));
            }
        }

        Ok(())
    }

    /// Whether a column isn't shown at all: hidden, or a cost while the shop doesn't track costs.
    pub(super) async fn column_hidden(&self, cx: &Cx, column: &Column) -> laravel::Result<bool> {
        // What point-filament's `AppServiceProvider` sets on every text column of these names.
        const COSTS: [&str; 6] = [
            "unit_cost",
            "batch_cost",
            "cost_override",
            "total_cost",
            "total_damage_cost",
            "value_at_risk",
        ];
        if column.props.hidden(cx).await? {
            return Ok(true);
        }

        Ok(COSTS.contains(&column.name.as_str()) && !data::services::cost_tracking::enabled().await?)
    }

    /// Fills the filters with `data`, or with their defaults.
    async fn fill_filters(&self, cx: &Cx, data: Option<Value>) -> laravel::Result<()> {
        match self.filters_schema(cx, "tableFilters").await? {
            Some(schema) => schema.fill(cx, data).await?,
            None => cx.set_property("tableFilters", json!({})),
        }
        cx.set_property("tableDeferredFilters", cx.property("tableFilters"));

        Ok(())
    }

    /// `removeTableFilter($name, $field)`: blank again.
    fn remove_filter(&self, cx: &Cx, name: &str, field: Option<&str>) {
        if self.filter(name).is_none() {
            return;
        }
        for property in ["tableFilters", "tableDeferredFilters"] {
            let path = format!("{property}.{name}");
            let Value::Object(mut fields) = cx.property(&path) else {
                continue;
            };
            for (known, state) in &mut fields {
                if field.is_some_and(|field| field != known) {
                    continue;
                }
                *state = match state {
                    Value::Array(_) => json!([]),
                    Value::Bool(_) => Value::Bool(false),
                    _ => Value::Null,
                };
            }
            cx.set_property(&path, Value::Object(fields));
        }
    }
}

fn reset_page(cx: &Cx) {
    cx.set_property("paginators.page", 1);
}

/// Filament goes back to the first page and drops the selection when the rows change.
fn filtered_changed(cx: &Cx) {
    reset_page(cx);
    cx.set_property("selectedTableRecords", json!([]));
}

/// Why an editable column doesn't take a value: a toggle's is boolean, a select's one of its
/// options.
async fn refusal(column: &Column, cx: &Cx, input: &Value) -> laravel::Result<Option<String>> {
    if input.blank() && !input.is_boolean() {
        return Ok(None);
    }
    let label = column.props.text("label", cx).await?;
    let label = lcfirst(&label.unwrap_or_else(|| format::column_label(&column.name)));
    if column.kind == ColumnKind::ToggleColumn {
        let boolean = input.is_boolean() || matches!(input.text().as_str(), "0" | "1");

        return Ok((!boolean).then(|| format!("The {label} field must be true or false.")));
    }
    let options = column.props.get("options", cx).await?;
    let offered = options.as_array().is_none_or(|pairs| {
        pairs
            .iter()
            .any(|pair| pair.get(0).map(State::text) == Some(input.text()))
    });

    Ok((!offered).then(|| format!("The selected {label} is invalid.")))
}

/// The column and direction of `tableSort`, `"name:desc"`.
pub(super) fn sort_state(cx: &Cx) -> (Option<String>, Option<Direction>) {
    let state = cx.property("tableSort").text();
    if state.is_empty() {
        return (None, None);
    }
    let (column, direction) = state.split_once(':').unwrap_or((&state, "asc"));
    let direction = if direction == "desc" {
        Direction::Desc
    } else {
        Direction::Asc
    };

    (Some(column.to_owned()), Some(direction))
}

/// `sortTable`: ascending, then descending, then not at all.
fn sort_table(cx: &Cx, column: Option<String>, direction: Option<String>) {
    let Some(column) = column else { return };
    let (current, current_direction) = sort_state(cx);
    let direction = direction.or_else(
        || match (current.as_deref() == Some(column.as_str()), current_direction) {
            (true, Some(Direction::Asc)) => Some("desc".to_owned()),
            (true, Some(Direction::Desc)) => None,
            _ => Some("asc".to_owned()),
        },
    );
    let state = direction.map_or(Value::Null, |direction| Value::from(format!("{column}:{direction}")));
    cx.set_property("tableSort", state);
    reset_page(cx);
}

/// The page that the browser is on, within what there is.
fn page_of(cx: &Cx, total: u64, size: Option<u64>) -> u64 {
    let last = size.map_or(1, |size| total.div_ceil(size).max(1));

    cx.property("paginators.page").int().max(1).unsigned_abs().min(last)
}

/// `extractTableSearchWords`: split by spaces, but not inside double quotes.
fn search_words(search: &str) -> Vec<String> {
    let mut words = Vec::new();
    let mut word = String::new();
    let mut quoted = false;
    for character in search.chars() {
        match character {
            '"' => quoted = !quoted,
            space if space.is_whitespace() && !quoted => words.push(std::mem::take(&mut word)),
            character => word.push(character),
        }
    }
    words.push(word);
    words.retain(|word| !word.trim().is_empty());

    words
}

/// A key as a number when it looks like one, as the browser sends keys as texts.
fn key_value(value: &Value) -> Value {
    match value {
        Value::String(text) => text.parse::<i64>().map_or_else(|_| value.clone(), Value::from),
        _ => value.clone(),
    }
}

pub(super) fn option_key(relation: &Relation, related: &ModelEntry) -> &'static str {
    match relation.kind {
        RelationKind::BelongsTo { owner_key, .. } => owner_key,
        _ => related.key,
    }
}

/// The relation's own rows, whoever they belong to.
pub(super) async fn relation_query(relation: &Relation, related: &ModelEntry) -> laravel::Result<Query> {
    let query = (related.query)(relation.without).await?;

    Ok(match relation.limit {
        Some(limit) => limit(query),
        None => query,
    })
}

/// What joins a related row to the row of the outer query.
fn correlation(relation: &Relation, related: &ModelEntry, owner: &ModelEntry) -> laravel::Result<Condition> {
    if related.table == owner.table {
        return not_ported("a table query through a relation of a model with itself");
    }
    let of_related = |name: &str| col(format!("{}.{name}", related.table));
    let of_owner = |name: &str| col(format!("{}.{name}", owner.table));

    Ok(match relation.kind {
        RelationKind::BelongsTo { foreign_key, owner_key } => of_related(owner_key).eq(of_owner(foreign_key)),
        RelationKind::HasOne { foreign_key, local_key } | RelationKind::HasMany { foreign_key, local_key } => {
            of_related(foreign_key).eq(of_owner(local_key))
        }
        RelationKind::BelongsToMany {
            pivot,
            foreign_key,
            related_key,
        } => {
            let links = shared::table(pivot).filter(col(format!("{pivot}.{foreign_key}")).eq(of_owner(owner.key)));
            of_related(related.key).is_in(links.select([col(format!("{pivot}.{related_key}"))]))
        }
        _ => return not_ported("a table query through this kind of relationship"),
    })
}

/// [`correlation`] for a plain subquery, which has no scopes: deleted rows are left out here.
fn correlated_rows(relation: &Relation, related: &ModelEntry, owner: &ModelEntry) -> laravel::Result<Condition> {
    let joined = correlation(relation, related, owner)?;

    Ok(match related.soft_deletes && !relation.without.soft_deletes {
        true => joined & col(format!("{}.deleted_at", related.table)).is_null(),
        false => joined,
    })
}

/// The related rows of one record.
async fn owned_rows(relation: &Relation, related: &ModelEntry, record: &Record) -> laravel::Result<Query> {
    let of_related = |name: &str| col(format!("{}.{name}", related.table));
    let condition = match relation.kind {
        RelationKind::BelongsTo { foreign_key, owner_key } => {
            of_related(owner_key).eq(value::to_db(&record.get(foreign_key)))
        }
        RelationKind::HasOne { foreign_key, local_key } | RelationKind::HasMany { foreign_key, local_key } => {
            of_related(foreign_key).eq(value::to_db(&record.get(local_key)))
        }
        RelationKind::BelongsToMany {
            pivot,
            foreign_key,
            related_key,
        } => {
            let links = shared::table(pivot).filter(col(foreign_key).eq(value::to_db(&record.key())));
            of_related(related.key).is_in(links.select([related_key]))
        }
        _ => return not_ported("a table column through this kind of relationship"),
    };

    Ok(relation_query(relation, related).await?.filter(condition))
}

/// For conditions of a query that has the scopes itself.
const EVERY_ROW: Without = Without {
    tenant: true,
    branch: true,
    soft_deletes: true,
};

/// `TableFilters::containsWords($query, $term, $columns)`: every word of the text is in one of the
/// columns, which may be a relation's: `customer.business_name`.
pub async fn contains_words<M: Scoped>(
    mut query: Builder<M>,
    term: &str,
    columns: &[&str],
) -> laravel::Result<Builder<M>> {
    let model = registry::model(M::PHP_CLASS)?;
    for word in term.split_whitespace() {
        let pattern = format!("%{word}%");
        let mut any: Option<Condition> = None;
        for column in columns {
            let found = found_in(model, column, &pattern).await?;
            any = Some(match any {
                Some(known) => known | found,
                None => found,
            });
        }
        if let Some(any) = any {
            query = query.filter(any);
        }
    }

    Ok(query)
}

/// `whereHas('actor', fn ($q) => $q->where('email', 'like', "%{$text}%"))` for `actor.email`, and a
/// plain `LIKE` for a column.
pub async fn containing<M: Scoped>(query: Builder<M>, text: &str, column: &str) -> laravel::Result<Builder<M>> {
    let model = registry::model(M::PHP_CLASS)?;
    let found = found_in(model, column, &format!("%{text}%")).await?;

    Ok(query.filter(found))
}

/// A column, or one of a relation's rows, that holds the text: `salesOrder.customer.name`.
fn found_in<'a>(
    model: &'static ModelEntry,
    path: &'a str,
    pattern: &'a str,
) -> BoxFuture<'a, laravel::Result<Condition>> {
    Box::pin(async move {
        let Some((relation, rest)) = path.split_once('.') else {
            return Ok(col(format!("{}.{path}", model.table)).like(pattern));
        };
        let relation = model.relation(relation)?;
        let related = registry::model(relation.class)?;
        let found = found_in(related, rest, pattern).await?;
        let rows = relation_query(relation, related).await?;

        Ok(rows.filter(correlation(relation, related, model)? & found).exists())
    })
}

/// `$query->with(['salesOrder.customer', 'unit'])`: relations, and the relations of their rows.
/// Laravel's `load([..])` for records that are already read: relations by their PHP names, with
/// `a.b` for the relations of a relation.
pub async fn load_relations(records: &mut [Record], paths: &[&str]) -> laravel::Result<()> {
    load_paths(records, paths.to_vec()).await
}

fn load_paths<'a>(records: &'a mut [Record], paths: Vec<&'a str>) -> BoxFuture<'a, laravel::Result<()>> {
    Box::pin(async move {
        let Some(first) = records.first() else { return Ok(()) };
        let model = registry::model(first.class())?;
        let mut names: BTreeMap<&str, Vec<&str>> = BTreeMap::new();
        for path in paths {
            let (name, rest) = path.split_once('.').unwrap_or((path, ""));
            names
                .entry(name)
                .or_default()
                .extend(Some(rest).filter(|rest| !rest.is_empty()));
        }
        for (name, rest) in names {
            // A dot may also lead into a JSON column.
            let Ok(relation) = model.relation(name) else { continue };
            load_relation(records, relation).await?;
            if rest.is_empty() {
                continue;
            }
            let mut children: Vec<Record> = records
                .iter()
                .flat_map(|record| match record.related(name) {
                    Some(Related::One(child)) => child.iter().cloned().collect(),
                    Some(Related::Many(children)) => children.clone(),
                    _ => Vec::new(),
                })
                .collect();
            load_paths(&mut children, rest).await?;
            let mut children = children.into_iter();
            for record in records.iter_mut() {
                let loaded = match record.related(name) {
                    Some(Related::One(Some(_))) => Related::One(children.next()),
                    Some(Related::Many(old)) => Related::Many(children.by_ref().take(old.len()).collect()),
                    _ => continue,
                };
                *record = record.clone().with_related(name, loaded);
            }
        }

        Ok(())
    })
}

/// Eager loads a relation into every row.
async fn load_relation(records: &mut [Record], relation: &Relation) -> laravel::Result<()> {
    let related = registry::model(relation.class)?;
    let (own, theirs) = match relation.kind {
        RelationKind::BelongsTo { foreign_key, owner_key } => (foreign_key, owner_key),
        RelationKind::HasOne { foreign_key, local_key } | RelationKind::HasMany { foreign_key, local_key } => {
            (local_key, foreign_key)
        }
        RelationKind::BelongsToMany { .. } => return load_many_to_many(records, relation, related).await,
        _ => return not_ported("a table column through this kind of relationship"),
    };
    let keys: Vec<_> = records
        .iter()
        .map(|record| record.get(own))
        .filter(State::filled)
        .collect();
    let rows = match keys.is_empty() {
        true => Vec::new(),
        false => {
            let keys: Vec<_> = keys.iter().map(value::to_db).collect();
            let column = col(format!("{}.{theirs}", related.table));
            relation_query(relation, related)
                .await?
                .filter(column.is_in(keys))
                .all()
                .await?
        }
    };
    let single = !matches!(relation.kind, RelationKind::HasMany { .. });
    for record in records.iter_mut() {
        let key = record.get(own);
        let mut matching = rows
            .iter()
            .filter(|row| key.filled() && row.get(theirs) == key)
            .cloned();
        let loaded = match single {
            true => Related::One(matching.next()),
            false => Related::Many(matching.collect()),
        };
        *record = record.clone().with_related(relation.name, loaded);
    }

    Ok(())
}

async fn load_many_to_many(records: &mut [Record], relation: &Relation, related: &ModelEntry) -> laravel::Result<()> {
    let RelationKind::BelongsToMany {
        pivot,
        foreign_key,
        related_key,
    } = relation.kind
    else {
        return Ok(());
    };
    let owners: Vec<_> = records.iter().map(|record| value::to_db(&record.key())).collect();
    let links = shared::table(pivot).filter(col(foreign_key).is_in(owners));
    let key = col(format!("{}.{}", related.table, related.key));
    let rows = relation_query(relation, related)
        .await?
        .filter(key.is_in(links.clone().select([related_key])))
        .all()
        .await?;
    let links: Vec<(u64, u64)> = links.select([foreign_key, related_key]).get().await?;
    for record in records.iter_mut() {
        let owner = record.key();
        let matching = links
            .iter()
            .filter(|(id, _)| owner == Value::from(*id))
            .filter_map(|(_, id)| rows.iter().find(|row| row.key() == Value::from(*id)).cloned())
            .collect();
        *record = record.clone().with_related(relation.name, Related::Many(matching));
    }

    Ok(())
}
