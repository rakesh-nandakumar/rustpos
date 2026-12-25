//! The table node of `KIT.md`, and the filters' form.

use std::sync::Arc;

use data::support::exceptions::not_ported;
use laravel::db::col;
use serde_json::{Map, Value, json};

use super::run::{Paging, option_key, relation_query, sort_state};
use super::{Column, ColumnKind, Filter, FilterKind, Table, cell};
use crate::action::Action;
use crate::cx::Cx;
use crate::format as texts;
use crate::query::Query;
use crate::record::Record;
use crate::registry;
use crate::schema::relations;
use crate::schema::{Checkbox, Children, Component, Group, Kind, Schema, Select, Toggle};
use crate::value::{State, html_text, pairs, to_db};

impl Table {
    pub async fn render(&self, cx: &Cx) -> laravel::Result<Value> {
        if !self.groups.is_empty() {
            return not_ported("table groups");
        }
        if self.props.has("content") || self.props.has("contentGrid") {
            return not_ported("Table::content");
        }

        let toggled = cx.property("toggledTableColumns");
        let mut columns = Vec::new();
        let mut toggleable = Vec::new();
        let mut searchable = self.props.flag("searchable", cx).await?;
        for column in &self.columns {
            if self.column_hidden(cx, column).await? {
                continue;
            }
            searchable |= column.search.is_some();
            let shown = toggled.get(&column.name).is_none_or(State::truthy);
            if column.props.flag("toggleable", cx).await? {
                let label = column_label(cx, column).await?;
                toggleable.push(json!({ "name": column.name, "label": label, "visible": shown }));
                if !shown {
                    continue;
                }
            }
            columns.push(column);
        }

        let (records, paging) = self.page_rows(cx).await?;
        let mut rows = Vec::with_capacity(records.len());
        let on_page = cx.with_records(records.clone());
        for (number, record) in (paging.skipped + 1..).zip(&records) {
            let cx = on_page.with_row_number(number);
            rows.push(self.row(&cx, record, &columns).await?);
        }

        let (bulk, beside): (Vec<&Action>, Vec<&Action>) = self
            .toolbar_actions
            .iter()
            .partition(|action| action.kind.is_bulk() || action.kind.is_group());
        let mut header_actions = draw(self.header_actions.iter(), cx, &json!({ "table": true })).await?;
        header_actions.extend(draw(beside.into_iter(), cx, &json!({ "table": true })).await?);
        let bulk_actions = draw(bulk.into_iter(), cx, &json!({ "table": true, "bulk": true })).await?;

        let mut node = Map::new();
        put(&mut node, "heading", self.props.get("heading", cx).await?);
        let description = self.props.get("description", cx).await?;
        match html_text(&description) {
            Some(html) => put(&mut node, "descriptionHtml", html.into()),
            None => {
                let text = description.filled_text().map(|text| escape(&text));
                put(&mut node, "descriptionHtml", json!(text));
            }
        }
        if !header_actions.is_empty() {
            node.insert("headerActions".to_owned(), header_actions.into());
        }
        if searchable {
            let placeholder = self.props.text("searchPlaceholder", cx).await?;
            let placeholder = placeholder.unwrap_or_else(|| "Search".to_owned());
            node.insert("search".to_owned(), json!({ "placeholder": placeholder }));
        }
        put(&mut node, "filters", self.filters_node(cx).await?);
        if !toggleable.is_empty() {
            node.insert("toggleableColumns".to_owned(), toggleable.into());
        }
        node.insert("selectable".to_owned(), (!bulk_actions.is_empty()).into());
        if !bulk_actions.is_empty() {
            node.insert("bulkActions".to_owned(), bulk_actions.into());
        }

        let (sorted, direction) = sort_state(cx);
        let mut headers = Vec::with_capacity(columns.len());
        for column in &columns {
            let is_sorted = column.sort.is_some() && sorted.as_deref() == Some(column.name.as_str());
            let direction = is_sorted.then(|| match direction {
                Some(laravel::db::Direction::Desc) => "desc",
                _ => "asc",
            });
            let alignment = column
                .props
                .text("alignment", cx)
                .await?
                .unwrap_or_else(|| "start".to_owned());
            let mut header = json!({
                "name": column.name,
                "label": column_label(cx, column).await?,
                "sortable": column.sort.is_some(),
                "alignment": alignment,
                "attributes": column.props.get("extraHeaderAttributes", cx).await?,
            });
            if let Some(direction) = direction {
                header["direction"] = direction.into();
            }
            headers.push(header);
        }
        node.insert("columns".to_owned(), headers.into());

        if records.is_empty() {
            node.insert("empty".to_owned(), self.empty_state(cx).await?);
        }
        node.insert("rows".to_owned(), rows.into());
        put(
            &mut node,
            "summaries",
            self.summaries(cx, &columns, &records, &paging).await?,
        );
        if self.props.flag_or("paginated", true, cx).await? {
            node.insert("pagination".to_owned(), self.pagination(cx, paging).await?);
        }
        put(&mut node, "poll", self.props.get("poll", cx).await?);
        put(&mut node, "striped", self.props.flag("striped", cx).await?.into());

        Ok(Value::Object(node))
    }

    async fn row(&self, cx: &Cx, record: &Record, columns: &[&Column]) -> laravel::Result<Value> {
        let row_cx = cx.with_record(record.clone());
        let context = json!({ "table": true, "recordKey": record.key() });

        let mut cells = Vec::with_capacity(columns.len());
        for column in columns {
            let state = match &column.state {
                Some(state) => state.get(&row_cx).await?,
                None => relations::read(record, &column.name).await?,
            };
            let kind = match column.kind {
                ColumnKind::IconColumn => "IconColumn",
                ColumnKind::SelectColumn => "SelectColumn",
                ColumnKind::TextColumn => "TextColumn",
                ColumnKind::ToggleColumn => "ToggleColumn",
                ColumnKind::ViewColumn | ColumnKind::LayoutView => "ViewColumn",
            };
            let state_cx = row_cx.with_state(state);
            cells.push(cell::render(kind, &column.props, column.format.as_ref(), &state_cx).await?);
        }

        let mut row = json!({
            "key": record.key().text(),
            "cells": cells,
            "classes": self.props.get("recordClasses", &row_cx).await?.text(),
        });
        match self.props.get("recordUrl", &row_cx).await?.filled_text() {
            Some(url) => {
                row["url"] = url.into();
                row["newTab"] = self.props.flag("openRecordUrlInNewTab", &row_cx).await?.into();
            }
            None => {
                if let Some(name) = self.props.get("recordAction", &row_cx).await?.filled_text()
                    && self.record_actions.iter().any(|action| action.name == name)
                {
                    row["action"] = json!({ "name": name, "arguments": {}, "context": context });
                }
            }
        }
        let actions = draw(self.record_actions.iter(), &row_cx, &context).await?;
        if !actions.is_empty() {
            row["actions"] = actions.into();
        }

        Ok(row)
    }

    /// `<x-filament-tables::summary>`: the totals of the page, when there are others, and of all
    /// rows that the filters leave.
    async fn summaries(
        &self,
        cx: &Cx,
        columns: &[&Column],
        records: &[Record],
        paging: &Paging,
    ) -> laravel::Result<Value> {
        if records.is_empty() || columns.iter().all(|column| column.summarizers.is_empty()) {
            return Ok(Value::Null);
        }
        if self.records.is_some() {
            return not_ported("summaries of a table without a query");
        }
        let query = self.filtered_query(cx).await?;
        let plural = self.props.text("pluralModelLabel", cx).await?;
        let mut summaries = json!({
            "label": plural.unwrap_or_else(|| "records".to_owned()),
            "all": totals(cx, columns, &query).await?,
        });
        if paging.last_page > 1 {
            let keys: Vec<_> = records.iter().map(|record| to_db(&record.key())).collect();
            let column = col(format!("{}.{}", query.table(), query.key()));
            summaries["page"] = totals(cx, columns, &query.filter(column.is_in(keys))).await?;
        }

        Ok(summaries)
    }

    async fn pagination(&self, cx: &Cx, paging: Paging) -> laravel::Result<Value> {
        Ok(json!({
            "page": paging.page,
            "perPage": paging.per_page,
            "options": paging.options,
            "total": paging.total,
            "lastPage": paging.last_page,
            "extremeLinks": self.props.flag("extremePaginationLinks", cx).await?,
        }))
    }

    async fn empty_state(&self, cx: &Cx) -> laravel::Result<Value> {
        let heading = match self.props.text("emptyStateHeading", cx).await? {
            Some(heading) => heading,
            None => {
                let plural = self.props.text("pluralModelLabel", cx).await?;
                format!("No {}", plural.unwrap_or_else(|| "records".to_owned()))
            }
        };
        let icon = self.props.text("emptyStateIcon", cx).await?;
        let mut empty = json!({
            "heading": heading,
            "icon": icon.unwrap_or_else(|| "heroicon-o-x-mark".to_owned()),
        });
        if let Some(description) = self.props.text("emptyStateDescription", cx).await? {
            empty["description"] = description.into();
        }
        let actions = draw(self.empty_state_actions.iter(), cx, &json!({ "table": true })).await?;
        if !actions.is_empty() {
            empty["actions"] = actions.into();
        }

        Ok(empty)
    }

    async fn filters_node(&self, cx: &Cx) -> laravel::Result<Value> {
        let deferred = self.deferred(cx).await?;
        let path = if deferred {
            "tableDeferredFilters"
        } else {
            "tableFilters"
        };
        let Some(schema) = self.filters_schema(cx, path).await? else {
            return Ok(Value::Null);
        };
        let layout = self
            .props
            .text("filtersLayout", cx)
            .await?
            .unwrap_or_else(|| "dropdown".to_owned());
        let above = layout.starts_with("aboveContent") || layout == "belowContent";
        let columns = match self.props.get("filtersFormColumns", cx).await? {
            Value::Null if above => json!({ "sm": 2, "lg": 3, "xl": 4, "2xl": 5 }),
            Value::Null => json!(1),
            columns => columns,
        };
        let width = match self.props.text("filtersFormWidth", cx).await? {
            Some(width) => width,
            None => match columns.as_i64() {
                Some(2) => "2xl",
                Some(3) => "4xl",
                Some(4) => "6xl",
                _ => "xs",
            }
            .to_owned(),
        };
        let attributes = self.props.get("extraAttributes", cx).await?;
        let open = attributes.at("x-init").text().contains("areFiltersOpen = true");

        Ok(json!({
            "layout": layout,
            "columns": columns,
            "width": width,
            "deferred": deferred,
            "path": path,
            "open": open,
            "form": schema.render(cx).await?,
            "indicators": self.indicators(cx).await?,
        }))
    }

    /// `getTableFiltersForm()`: a group for each filter, under the filter's name.
    pub(crate) async fn filters_schema(&self, cx: &Cx, path: &str) -> laravel::Result<Option<Schema>> {
        if self.filters_form.is_some() {
            return not_ported("Table::filtersFormSchema");
        }
        let mut groups = Vec::new();
        for filter in &self.filters {
            if filter.props.hidden(cx).await? {
                continue;
            }
            let fields = filter_fields(cx, filter).await?;
            let is_range = is_range(&fields);
            let mut group = Group::make(fields)
                .state_path(filter.name.clone())
                .key(filter.name.clone());
            if let Some(span) = filter.props.fixed("columnSpan") {
                group = group.column_span(span.clone());
            }
            // `columns()` adds to what is there, so a range keeps the `lg` of the filter's own.
            let mut columns = match filter.props.fixed("columns") {
                Some(Value::Object(counts)) => counts.clone(),
                Some(count) => [("lg".to_owned(), count.clone())].into_iter().collect(),
                None => serde_json::Map::new(),
            };
            if is_range {
                group = group.column_span(json!({ "default": 1, "sm": 2, "lg": 2, "xl": 2, "2xl": 2 }));
                columns.insert("default".to_owned(), 1.into());
                columns.insert("sm".to_owned(), 2.into());
            }
            if !columns.is_empty() {
                group = group.columns(Value::Object(columns));
            }
            groups.push(group);
        }
        if groups.is_empty() {
            return Ok(None);
        }
        let mut schema = Schema::components(groups).state_path(path).named("tableFiltersForm");
        if self.records.is_none() {
            schema.model = registry::model(self.base_query(cx, false).await?.class())?.class;
        }
        schema.operation = "";

        Ok(Some(schema))
    }

    async fn indicators(&self, cx: &Cx) -> laravel::Result<Vec<Value>> {
        let mut indicators = Vec::new();
        for filter in &self.filters {
            if filter.props.hidden(cx).await? {
                continue;
            }
            let data = cx.property(&format!("tableFilters.{}", filter.name));
            let value = data.at("value");
            let label = filter_label(cx, filter).await?;
            let texts: Vec<String> = match filter.kind {
                FilterKind::TernaryFilter if value.filled() => {
                    let (yes, no) = answers(cx, filter).await?;
                    vec![format!("{label}: {}", if value.truthy() { yes } else { no })]
                }
                FilterKind::TrashedFilter if value.filled() => {
                    let (yes, no) = answers(cx, filter).await?;
                    vec![if value.truthy() { yes } else { no }]
                }
                FilterKind::SelectFilter => {
                    let chosen = self.chosen_labels(cx, filter, &data).await?;
                    match chosen.split_last() {
                        None => Vec::new(),
                        Some((only, [])) => vec![format!("{label}: {only}")],
                        Some((last, rest)) => vec![format!("{label}: {} & {last}", rest.join(", "))],
                    }
                }
                _ => match &filter.indicate {
                    Some(indicate) => match indicate.get(&cx.with_action(data.clone(), Value::Null)).await? {
                        Value::Array(texts) => texts.iter().filter_map(State::filled_text).collect(),
                        text => text.filled_text().into_iter().collect(),
                    },
                    None if filter.kind == FilterKind::Filter && data.at("isActive").truthy() => vec![label],
                    None => Vec::new(),
                },
            };
            indicators.extend(
                texts
                    .into_iter()
                    .map(|text| json!({ "label": text, "filter": filter.name })),
            );
        }

        Ok(indicators)
    }

    /// The labels of what a select filter has chosen.
    async fn chosen_labels(&self, cx: &Cx, filter: &Filter, data: &Value) -> laravel::Result<Vec<String>> {
        let multiple = filter.props.flag("multiple", cx).await?;
        let chosen: Vec<Value> = match multiple {
            true => data.at("values").as_array().cloned().unwrap_or_default(),
            false => vec![data.at("value").clone()],
        };
        let chosen: Vec<String> = chosen.iter().filter_map(State::filled_text).collect();
        if chosen.is_empty() {
            return Ok(Vec::new());
        }
        if let Some(relationship) = &filter.relationship {
            let class = self.base_query(cx, false).await?.class();
            let relation = registry::model(class)?.relation(&relationship.name)?;
            let related = registry::model(relation.class)?;
            let rows = relationship.limit(cx, relation_query(relation, related).await?).await?;
            let key = option_key(relation, related);
            let title = relationship.title.clone().unwrap_or_else(|| related.key.to_owned());
            let labels = rows
                .all()
                .await?
                .iter()
                .filter(|row| chosen.contains(&row.get(key).text()))
                .map(|row| row.get(&title).text())
                .collect();

            return Ok(labels);
        }
        let options = filter.props.get("options", cx).await?;
        let options = match options {
            Value::Array(options) => options
                .iter()
                .map(|pair| (pair[0].text(), pair[1].text()))
                .collect::<Vec<_>>(),
            Value::Object(options) => options.iter().map(|(key, label)| (key.clone(), label.text())).collect(),
            _ => Vec::new(),
        };

        Ok(options
            .into_iter()
            .filter(|(key, _)| chosen.contains(key))
            .map(|(_, label)| label)
            .collect())
    }
}

/// Each column's totals of the query's rows.
async fn totals(cx: &Cx, columns: &[&Column], query: &Query) -> laravel::Result<Value> {
    let mut all = Vec::with_capacity(columns.len());
    for column in columns {
        let mut own = Vec::with_capacity(column.summarizers.len());
        for summarizer in &column.summarizers {
            if !query.has_column(&column.name) {
                return not_ported("a summary of a column that isn't the table's own");
            }
            let query = match &summarizer.query {
                Some(modify) => modify(cx.clone(), query.clone()).await?,
                None => query.clone(),
            };
            let total = json!(query.unordered().sum(&column.name).await?);
            let cx = cx.with_state(total.clone());
            let text = if let Some(format) = &summarizer.format {
                format.get(&cx).await?.text()
            } else if summarizer.props.has("money") {
                let currency = summarizer.props.get("money", &cx).await?.text();
                texts::money(total.float(), &currency)
            } else {
                texts::number(&total, None)
            };
            let label = summarizer.props.text("label", &cx).await?;
            own.push(json!({ "label": label.unwrap_or_else(|| "Sum".to_owned()), "text": text }));
        }
        all.push(Value::Array(own));
    }

    Ok(all.into())
}

/// The nodes of the actions that show.
async fn draw<'a>(actions: impl Iterator<Item = &'a Action>, cx: &Cx, context: &Value) -> laravel::Result<Vec<Value>> {
    let mut nodes = Vec::new();
    for action in actions {
        nodes.extend(action.render(cx, context).await?);
    }

    Ok(nodes)
}

/// The fields of one filter's group.
async fn filter_fields(cx: &Cx, filter: &Filter) -> laravel::Result<Vec<Component>> {
    let label = filter_label(cx, filter).await?;
    if filter.option_label.is_some() {
        return not_ported("Filter::getOptionLabelFromRecordUsing");
    }

    Ok(match filter.kind {
        FilterKind::TernaryFilter | FilterKind::TrashedFilter => {
            let (yes, no) = answers(cx, filter).await?;
            let placeholder = match filter.props.text("placeholder", cx).await? {
                Some(placeholder) => placeholder,
                None if filter.kind == FilterKind::TrashedFilter => "Without deleted records".to_owned(),
                None => "-".to_owned(),
            };
            vec![
                Select::make("value")
                    .label(label)
                    .options(pairs([(1, yes), (0, no)]))
                    .placeholder(placeholder)
                    .live(),
            ]
        }
        FilterKind::SelectFilter => {
            let multiple = filter.props.flag("multiple", cx).await?;
            let placeholder = filter.props.text("placeholder", cx).await?;
            let mut select = Select::make(if multiple { "values" } else { "value" })
                .label(label)
                .placeholder(placeholder.unwrap_or_else(|| "All".to_owned()))
                .live();
            for name in ["options", "searchable", "preload", "multiple", "native", "optionsLimit"] {
                if let Some(value) = filter.props.dynamic_of(name) {
                    select.props.set(name, value.clone());
                }
            }
            select.relationship = filter.relationship.clone();
            if let Some(default) = &filter.default {
                select = select.default(default.get(cx).await?);
            }
            vec![
                filter
                    .modify_field
                    .map_or_else(|| select.clone(), |modify| modify(select.clone())),
            ]
        }
        FilterKind::Filter => match &filter.form {
            Some(form) => {
                let fields = form.get(cx).await?;
                let pause = fields.iter().any(|field| is_typed(field.kind)).then_some(500);

                fields.into_iter().map(|field| live(field, pause)).collect()
            }
            None => {
                let field = match filter.props.flag("toggle", cx).await? {
                    true => Toggle::make("isActive"),
                    false => Checkbox::make("isActive"),
                };
                let mut field = field.label(label).live();
                if let Some(default) = &filter.default {
                    field = field.default(default.get(cx).await?);
                }
                vec![field]
            }
        },
    })
}

/// `LiveTableFilters`: a filter that's typed into waits for a pause.
fn is_typed(kind: Kind) -> bool {
    matches!(
        kind,
        Kind::TextInput | Kind::Textarea | Kind::DatePicker | Kind::DateTimePicker | Kind::TimePicker
    )
}

/// A "from - to" pair has two columns of the panel, side by side.
fn is_range(fields: &[Component]) -> bool {
    let boxes = fields
        .iter()
        .filter(|field| is_typed(field.kind) && field.kind != Kind::Textarea);

    fields.iter().all(|field| field.kind != Kind::Select) && boxes.count() >= 2
}

/// What the filter's group says about `live()` holds for every field in it, also inside a grid,
/// that doesn't say more itself.
fn live(mut field: Component, pause: Option<u32>) -> Component {
    if let Children::Fixed(children) = &field.children
        && !children.is_empty()
    {
        let children: Vec<_> = children.iter().cloned().map(|child| live(child, pause)).collect();
        field.children = Children::Fixed(Arc::new(children));
    }
    let own = field.props.fixed("live");
    if !field.kind.is_field() || own.is_some_and(|own| own != "change") {
        return field;
    }

    match pause {
        Some(pause) => field.live_debounce(pause),
        None => field.live(),
    }
}

async fn filter_label(cx: &Cx, filter: &Filter) -> laravel::Result<String> {
    Ok(match filter.props.text("label", cx).await? {
        Some(label) => label,
        None if filter.kind == FilterKind::TrashedFilter => "Deleted records".to_owned(),
        None => texts::action_label(&filter.name),
    })
}

/// The labels of yes and no.
async fn answers(cx: &Cx, filter: &Filter) -> laravel::Result<(String, String)> {
    let (yes, no) = match filter.kind {
        FilterKind::TrashedFilter => ("With deleted records", "Only deleted records"),
        _ => ("Yes", "No"),
    };

    Ok((
        filter
            .props
            .text("trueLabel", cx)
            .await?
            .unwrap_or_else(|| yes.to_owned()),
        filter
            .props
            .text("falseLabel", cx)
            .await?
            .unwrap_or_else(|| no.to_owned()),
    ))
}

async fn column_label(cx: &Cx, column: &Column) -> laravel::Result<String> {
    // An empty label is one: the column has no heading.
    let label = column.props.get("label", cx).await?;

    Ok(match label {
        Value::Null => texts::column_label(&column.name),
        label => label.text(),
    })
}

/// Sets a property that has a value.
fn put(node: &mut Map<String, Value>, name: &str, value: Value) {
    if !value.is_null() {
        node.insert(name.to_owned(), value);
    }
}

/// Laravel's `e($text)`.
fn escape(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&#039;")
}
