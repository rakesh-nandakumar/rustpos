//! The options of selects, radios, toggle buttons and checkbox lists: `HasOptions`, and the
//! searching and labels of `Select`.

use laravel::db::{Condition, col};
use serde_json::{Value, json};

use super::relations::Link;
use super::tree::Node;
use super::{Kind, casts};
use crate::query::Query;
use crate::record::Record;
use crate::value::{State, entries};

/// Filament's `optionsLimit`.
const LIMIT: i64 = 50;

/// An option's value and label.
pub(crate) type Choice = (Value, String);

impl Node {
    /// `getOptions()` as `[value, label]` pairs, whose groups are `[label, pairs]`. `None` when they
    /// only come from a search.
    pub async fn options(&self) -> laravel::Result<Option<Value>> {
        if self.props.has("options") {
            let options = self.prop("options").await?;

            return Ok(Some(if options.is_null() {
                json!([])
            } else {
                as_pairs(&options)
            }));
        }
        let Some(link) = Link::of(self)? else {
            if self.flag("boolean").await? {
                return Ok(Some(json!([[1, "Yes"], [0, "No"]])));
            }
            return Ok(None);
        };
        let is_searchable = self.is_searchable().await?;
        if is_searchable && self.kind == Kind::Select && !self.flag("preload").await? {
            return Ok(None);
        }
        let limit = (is_searchable && self.kind == Kind::Select).then_some(self.options_limit().await?);
        let query = link.everyone(self).await?;

        self.choices(&link, query, limit).await.map(Some)
    }

    pub async fn is_searchable(&self) -> laravel::Result<bool> {
        match self.prop("searchable").await? {
            Value::Null => Ok(self.kind == Kind::Select && self.flag("multiple").await?),
            value => Ok(value.truthy()),
        }
    }

    pub async fn options_limit(&self) -> laravel::Result<u64> {
        let limit = self.prop("optionsLimit").await?;

        Ok(u64::try_from(if limit.is_null() { LIMIT } else { limit.int() }).unwrap_or_default())
    }

    /// `getSearchResults($search)`.
    pub async fn search(&self, search: &str) -> laravel::Result<Value> {
        if let Some(find) = &self.hooks.search {
            return Ok(as_pairs(&find.get(&self.cx.with_state(search.into())).await?));
        }
        let Some(link) = Link::of(self)? else {
            return Ok(json!([]));
        };
        let query = link.everyone(self).await?;
        let query = match self.search_condition(&link, search).await? {
            Some(condition) => query.filter(condition),
            None => query,
        };

        self.choices(&link, query, Some(self.options_limit().await?)).await
    }

    async fn search_condition(&self, link: &Link<'_>, search: &str) -> laravel::Result<Option<Condition>> {
        let columns = match self.prop("searchColumns").await? {
            Value::Array(columns) => columns.iter().map(State::text).collect(),
            _ => Vec::from_iter(link.relationship.title.clone()),
        };
        let pattern = format!("%{search}%");
        let matches = |column: String| {
            let column = if column.contains('.') {
                column
            } else {
                format!("{}.{column}", link.model.table)
            };
            col(column).like(pattern.clone())
        };

        Ok(columns.into_iter().map(matches).reduce(|one, other| one | other))
    }

    /// The rows as options, by their labels, or in the order of the relationship's own query.
    async fn choices(&self, link: &Link<'_>, query: Query, limit: Option<u64>) -> laravel::Result<Value> {
        let query = match (&self.hooks.record_label, &link.relationship.title) {
            (None, Some(title)) => query.order_by(col(format!("{}.{title}", link.model.table)).asc()),
            _ => query,
        };
        let mut choices = Vec::new();
        for record in query.rows(0, limit).await? {
            choices.push(json!([
                record.get(link.option_key()),
                self.record_label(link, record).await?
            ]));
        }

        Ok(choices.into())
    }

    async fn record_label(&self, link: &Link<'_>, record: Record) -> laravel::Result<Value> {
        match (&self.hooks.record_label, &link.relationship.title) {
            (Some(label), _) => label.get(&self.cx.with_record(record)).await,
            (None, Some(title)) => Ok(record.get(title)),
            (None, None) => Ok(Value::Null),
        }
    }

    /// The labels of the chosen values, without those that nothing knows: `getOptionLabel(withDefault:
    /// false)` and `getOptionLabels(withDefaults: false)`.
    pub async fn chosen(&self) -> laravel::Result<Vec<Choice>> {
        let state = self.state();
        let values = match state {
            Value::Array(values) => values,
            state if state.blank() => return Ok(Vec::new()),
            state => vec![state],
        };
        let choices = self.labels_of(&values).await?;

        Ok(choices
            .into_iter()
            .filter(|(_, label)| !label.trim().is_empty())
            .collect())
    }

    async fn labels_of(&self, values: &[Value]) -> laravel::Result<Vec<Choice>> {
        let is_multiple = self.flag("multiple").await?;
        if let Some(labels) = self.hooks.option_labels.as_ref().filter(|_| is_multiple) {
            return Ok(flat(&as_pairs(&labels.get(&self.cx).await?)));
        }
        if let Some(label) = self.hooks.option_label.as_ref().filter(|_| !is_multiple) {
            let label = label.get(&self.cx).await?;

            return Ok(values.iter().map(|value| (value.clone(), label.text())).collect());
        }
        if let Some(link) = Link::of(self)? {
            return self.labels_of_rows(&link, values).await;
        }
        let options = flat(&self.options().await?.unwrap_or_default());
        let label = |value: &Value| options.iter().find(|(known, _)| is_same(known, value)).cloned();

        Ok(values.iter().filter_map(label).collect())
    }

    async fn labels_of_rows(&self, link: &Link<'_>, values: &[Value]) -> laravel::Result<Vec<Choice>> {
        let key = col(format!("{}.{}", link.model.table, link.option_key()));
        let values: Vec<_> = values.iter().map(crate::value::to_db).collect();
        let mut choices = Vec::new();
        for record in link.everyone(self).await?.filter(key.is_in(values)).all().await? {
            choices.push((
                record.get(link.option_key()),
                self.record_label(link, record).await?.text(),
            ));
        }

        Ok(choices)
    }

    /// `isOptionDisabled($value, $label)`: the closure's `cx.state()` is the option's value.
    pub async fn is_option_disabled(&self, value: &Value) -> laravel::Result<bool> {
        self.props
            .flag("disableOptionWhen", &self.cx.with_state(value.clone()))
            .await
    }

    /// `getEnabledOptions()`, without their groups.
    pub async fn enabled_options(&self) -> laravel::Result<Vec<Choice>> {
        let mut choices = flat(&self.options().await?.unwrap_or_default());
        if !self.props.has("disableOptionWhen") {
            return Ok(choices);
        }
        let mut enabled = Vec::new();
        for choice in choices.drain(..) {
            if !self.is_option_disabled(&choice.0).await? {
                enabled.push(choice);
            }
        }

        Ok(enabled)
    }
}

/// Whether PHP finds one value's option by the other: array keys are integers when they look so.
pub(crate) fn is_same(one: &Value, other: &Value) -> bool {
    casts::option(one) == casts::option(other)
}

/// Options as pairs. A closure may also give an object, as PHP's array by key.
fn as_pairs(options: &Value) -> Value {
    match options {
        Value::Object(_) => {
            let pair = |(key, label): (String, Value)| match label {
                Value::Object(_) => json!([key, as_pairs(&label)]),
                label => json!([casts::option(&key.into()), label]),
            };
            entries(options).into_iter().map(pair).collect()
        }
        Value::Null => json!([]),
        options => options.clone(),
    }
}

/// The options without their groups.
pub(crate) fn flat(options: &Value) -> Vec<Choice> {
    let pairs = options.as_array().into_iter().flatten();

    pairs
        .flat_map(|pair| match (pair.get(0), pair.get(1)) {
            (_, Some(group @ Value::Array(_))) => flat(group),
            (Some(value), Some(label)) => vec![(value.clone(), label.text())],
            _ => Vec::new(),
        })
        .collect()
}
