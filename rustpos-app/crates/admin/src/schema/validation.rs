//! Validating a schema: `CanBeValidated`, which turns a field's settings into Laravel's rules.

use futures_util::future::BoxFuture;
use laravel::str::Str;
use serde_json::{Map, Value};

use super::rules::{Check, Target, Uniqueness, Validator};
use super::tree::{Branch, Node, Tree};
use super::{Kind, Rule, Schema, Unique, dates};
use crate::cx::Cx;
use crate::record::Record;
use crate::registry;
use crate::value::{self, State};

impl Schema {
    /// `$schema->validate()`: an `InvalidInput` whose fields are state paths, when it isn't valid.
    pub async fn validate(&self, cx: &Cx) -> laravel::Result<()> {
        validate(&Tree::grow(self.root(cx).await?).await?).await?;

        Ok(())
    }
}

/// The part of the screen's state that has rules, once all of them pass.
pub(crate) async fn validate(tree: &Tree) -> laravel::Result<Value> {
    let cx = &tree.container.cx;
    let state = cx.snapshot();
    let validator = validator(tree, state.clone()).await?;
    cx.clear_errors(None);
    let data = ruled(&validator, &state);
    validator.finish().await?;

    Ok(data)
}

/// The part of `state` that [`validate`] returns, whether or not it's valid.
pub(crate) async fn validated(tree: &Tree, state: &Value) -> laravel::Result<Value> {
    Ok(ruled(&validator(tree, state.clone()).await?, state))
}

async fn validator(tree: &Tree, state: Value) -> laravel::Result<Validator> {
    let mut validator = Validator::new(state);
    add_fields(tree, &mut validator).await?;

    Ok(validator)
}

/// `$validator->validated()`.
fn ruled(validator: &Validator, state: &Value) -> Value {
    let mut data = Value::Object(Map::new());
    for target in &validator.targets {
        if !value::has(state, &target.path) {
            continue;
        }
        let value = state.at(&target.path);
        let inside = format!("{}.", target.path);
        // An array whose items have rules of their own keeps only those.
        let has_items = || validator.targets.iter().any(|other| other.path.starts_with(&inside));
        if !(target.has("array") && !value.is_null() && has_items()) {
            value::set(&mut data, &target.path, value.clone());
        }
    }

    data
}

fn add_fields<'a>(tree: &'a Tree, validator: &'a mut Validator) -> BoxFuture<'a, laravel::Result<()>> {
    Box::pin(async move {
        for Branch { node, trees } in &tree.branches {
            if node.skipped().await? {
                continue;
            }
            if node.kind.is_field() {
                add_field(node, validator).await?;
            }
            for tree in trees {
                add_fields(tree, validator).await?;
            }
        }

        Ok(())
    })
}

/// `dehydrateValidationRules()`, with the field's name and messages.
async fn add_field(node: &Node, validator: &mut Validator) -> laravel::Result<()> {
    let path = node.path().to_owned();
    let name = node.validation_attribute().await?;
    for (rule, message) in value::entries(&node.prop("validationMessages").await?) {
        if message.truthy() {
            validator.messages.insert(format!("{path}.{rule}"), message.text());
        }
    }
    let checks = if node.kind == Kind::FileUpload {
        file_checks(node, &name).await?
    } else {
        checks(node).await?
    };

    let accepted = if node.checks_each_value().await? {
        accepted_values(node).await?
    } else {
        None
    };
    if let Some(accepted) = accepted {
        for (key, _) in value::entries(&node.raw()) {
            let item = format!("{path}.{key}");
            validator.names.insert(item.clone(), name.clone());
            validator.targets.push(Target {
                path: item,
                cx: node.cx.clone(),
                checks: vec![Check::rule("in", accepted.clone())],
            });
        }
    }
    validator.names.insert(path.clone(), name);
    validator.targets.push(Target {
        path,
        cx: node.cx.clone(),
        checks,
    });

    Ok(())
}

impl Node {
    /// `getValidationAttribute()`: the label with a small first letter.
    pub async fn validation_attribute(&self) -> laravel::Result<String> {
        if let Some(name) = self.props.text("validationAttribute", &self.cx).await? {
            return Ok(name);
        }
        Ok(lcfirst(&self.label().await?.text()))
    }

    /// `hasInValidationOnMultipleValues()`.
    async fn checks_each_value(&self) -> laravel::Result<bool> {
        match self.kind {
            Kind::CheckboxList => Ok(true),
            Kind::Select | Kind::ToggleButtons | Kind::ViewField => self.flag("multiple").await,
            _ => Ok(false),
        }
    }
}

pub(crate) fn lcfirst(text: &str) -> String {
    let mut characters = text.chars();

    // PHP's `lcfirst` only knows ASCII, but `Str::lcfirst` lowers any letter.
    characters
        .next()
        .map(|first| first.to_lowercase().chain(characters).collect())
        .unwrap_or_default()
}

/// `getValidationRules()`.
async fn checks(node: &Node) -> laravel::Result<Vec<Check>> {
    let mut checks = vec![presence(node).await?];
    if matches!(node.kind, Kind::TextInput | Kind::Textarea) {
        checks.extend(length_checks(node).await?);
    }
    if !node.checks_each_value().await?
        && let Some(accepted) = accepted_values(node).await?
    {
        checks.push(Check::rule("in", accepted));
    }
    if let Some(pattern) = node.props.text("regex", &node.cx).await? {
        checks.push(Check::rule("regex", [pattern]));
    }
    checks.extend(kind_checks(node).await?);
    checks.extend(own_checks(node).await?);

    Ok(checks)
}

async fn presence(node: &Node) -> laravel::Result<Check> {
    Ok(Check::flag(if node.flag("required").await? {
        "required"
    } else {
        "nullable"
    }))
}

async fn length_checks(node: &Node) -> laravel::Result<Vec<Check>> {
    let is_numeric = node.kind == Kind::TextInput && node.flag("numeric").await?;
    let length = |name: &'static str| node.props.text(name, &node.cx);
    if let Some(size) = length("length").await? {
        return Ok(vec![Check::rule(if is_numeric { "digits" } else { "size" }, [size])]);
    }
    let mut checks = Vec::new();
    for (name, rule, digits_rule) in [("maxLength", "max", "max_digits"), ("minLength", "min", "min_digits")] {
        if let Some(size) = length(name).await? {
            checks.push(Check::rule(if is_numeric { digits_rule } else { rule }, [size]));
        }
    }

    Ok(checks)
}

/// The rules that a component's class sets up.
async fn kind_checks(node: &Node) -> laravel::Result<Vec<Check>> {
    Ok(match node.kind {
        Kind::Checkbox | Kind::Toggle => vec![Check::flag("boolean")],
        Kind::DatePicker | Kind::DateTimePicker => vec![Check::flag("date")],
        Kind::OneTimeCodeInput => {
            let length = node
                .props
                .text("length", &node.cx)
                .await?
                .unwrap_or_else(|| "6".to_owned());
            vec![Check::flag("numeric"), Check::rule("digits", [length])]
        }
        _ => Vec::new(),
    })
}

/// `getInValidationRuleValues()`: what the field accepts, or `None` for anything.
async fn accepted_values(node: &Node) -> laravel::Result<Option<Vec<String>>> {
    let own = match node.prop("in").await? {
        Value::Null => None,
        Value::Array(values) => Some(values.iter().map(State::text).collect()),
        values => Some(values.text().split(',').map(|value| value.trim().to_owned()).collect()),
    };
    if own.is_some() {
        return Ok(own);
    }

    match node.kind {
        Kind::Radio | Kind::ToggleButtons | Kind::CheckboxList => {
            let options = node.enabled_options().await?;

            Ok(Some(options.iter().map(|(value, _)| value.text()).collect()))
        }
        Kind::Select => Ok((!node.knows_chosen().await?).then(Vec::new)),
        _ => Ok(None),
    }
}

impl Node {
    /// Whether every chosen option has a label and isn't disabled.
    async fn knows_chosen(&self) -> laravel::Result<bool> {
        let state = self.state();
        if state.blank() {
            return Ok(true);
        }
        let chosen = self.chosen().await?;
        let values = match state {
            Value::Array(values) => values,
            value => vec![value],
        };
        let has_label = |value: &Value| chosen.iter().any(|(known, _)| super::options::is_same(known, value));
        if values.len() > chosen.len() || !values.iter().all(has_label) {
            return Ok(false);
        }
        for (value, _) in &chosen {
            if self.is_option_disabled(value).await? {
                return Ok(false);
            }
        }

        Ok(true)
    }
}

/// The rules of the builder's calls, in their order.
async fn own_checks(node: &Node) -> laravel::Result<Vec<Check>> {
    let mut checks = Vec::new();
    for rule in &node.rules {
        match rule {
            Rule::Property(name) => checks.extend(property_checks(node, name).await?),
            Rule::Text(rules) => checks.extend(text_checks(&rules.get(&node.cx).await?)),
            Rule::Password(password) => checks.push(Check::Password(*password)),
            Rule::Check(check) => checks.push(Check::Closure(check.clone())),
            Rule::Unique(unique) => checks.extend(unique_check(node, unique)?),
        }
    }

    Ok(checks)
}

fn text_checks(rules: &Value) -> Vec<Check> {
    match rules {
        Value::Array(rules) => rules
            .iter()
            .filter(|rule| rule.filled())
            .map(|rule| Check::parse(&rule.text()))
            .collect(),
        rules if rules.blank() => Vec::new(),
        rules => {
            let rules = rules.text();
            // Laravel doesn't split a text that is only a pattern, which may hold a `|`.
            if rules.starts_with("regex:") {
                return vec![Check::parse(&rules)];
            }
            rules.split('|').map(Check::parse).collect()
        }
    }
}

fn unique_check(node: &Node, unique: &Unique) -> laravel::Result<Option<Check>> {
    let table = match unique.table {
        Some(table) => table,
        None if node.container.model.is_empty() => return Ok(None),
        None => registry::model(node.container.model)?.table,
    };
    // On a relation manager's create form the screen's record is the owner, which is no row of
    // the table: PHP has no `$record` there.
    let owner = node.cx.host().relation.and_then(|_| node.cx.screen_record());
    let record = node.cx.any_record().filter(|record| {
        let is_owner = |owner: &Record| owner.class() == record.class() && owner.key() == record.key();

        !unique.keep_record && !owner.as_ref().is_some_and(is_owner)
    });

    Ok(Some(Check::Unique(Uniqueness {
        table,
        column: unique.column.clone().or_else(|| node.name.clone()).unwrap_or_default(),
        except: record.map(|record| {
            let key = registry::model(record.class()).map_or("id", |model| model.key);
            (key, record.key())
        }),
        condition: unique.condition.clone(),
    })))
}

/// The rules of a method such as `min_value(..)`, from the property that it set.
async fn property_checks(node: &Node, name: &str) -> laravel::Result<Vec<Check>> {
    let value = node.prop(name).await?;
    let one = |check: Check| Ok(vec![check]);
    let when = |rule: &'static str| {
        Ok(if value.truthy() {
            vec![Check::flag(rule)]
        } else {
            Vec::new()
        })
    };
    let size = |rule: &'static str| {
        Ok(if value.filled() {
            vec![Check::rule(rule, [value.text()])]
        } else {
            Vec::new()
        })
    };
    let items = |rule: &'static str| {
        let checks = || vec![Check::flag("array"), Check::rule(rule, [value.text()])];
        Ok(if value.is_null() { Vec::new() } else { checks() })
    };

    match name {
        "numeric" | "integer" | "email" | "accepted" | "confirmed" => when(match name {
            "numeric" => "numeric",
            "integer" => "integer",
            "email" => "email",
            "accepted" => "accepted",
            _ => "confirmed",
        }),
        "urlInput" => when("url"),
        "alphaDash" => when("alpha_dash"),
        "alphaNum" => when("alpha_num"),
        // `->currentPassword(guard: 'central')` is `current_password_when("central")`.
        "currentPassword" => match value {
            Value::String(guard) => one(Check::rule("current_password", [guard])),
            _ => when("current_password"),
        },
        "minValue" => size("min"),
        "maxValue" => size("max"),
        "minItems" => items("min"),
        "maxItems" => items("max"),
        "maxSize" => one(Check::rule("max", [value.text()])),
        "acceptedFileTypes" => one(Check::rule("mimetypes", texts(&value))),
        "distinct" if value.truthy() => distinct_check(node).await.map(Vec::from_iter),
        "distinct" => Ok(Vec::new()),
        _ if !value.truthy() => Ok(Vec::new()),
        "minDate" => one(Check::rule("after_or_equal", [value.text()])),
        "maxDate" => one(Check::rule("before_or_equal", [value.text()])),
        "requiredWith" => one(Check::rule("required_with", paths(node, &value))),
        "requiredIf" => {
            let mut parameters = texts(&value);
            if let Some(path) = parameters.first_mut() {
                *path = node.cx.absolute(path);
            }
            one(Check::rule("required_if", parameters))
        }
        "same" | "different" | "gt" | "gte" | "lt" | "lte" => {
            one(Check::rule(&name.snake(), [node.cx.absolute(&value.text())]))
        }
        "after" | "afterOrEqual" | "before" | "beforeOrEqual" => {
            let date = value.text();
            let is_date = dates::seconds(&date).is_some_and(|seconds| seconds != 0);
            one(Check::rule(
                &name.snake(),
                [if is_date { date } else { node.cx.absolute(&date) }],
            ))
        }
        _ => Ok(Vec::new()),
    }
}

fn texts(value: &Value) -> Vec<String> {
    match value {
        Value::Array(values) => values.iter().map(State::text).collect(),
        value => vec![value.text()],
    }
}

fn paths(node: &Node, value: &Value) -> Vec<String> {
    let names = texts(value);

    names
        .iter()
        .flat_map(|names| names.split(','))
        .map(|name| node.cx.absolute(name.trim()))
        .collect()
}

/// `->distinct()`: the field's value in the repeater's other rows.
async fn distinct_check(node: &Node) -> laravel::Result<Option<Check>> {
    let mut container = &node.container;
    let repeater = loop {
        match &container.parent {
            Some(parent) if parent.kind == Kind::Repeater => break parent,
            Some(parent) => container = &parent.container,
            None => return Ok(None),
        }
    };
    let row = container.path();
    let inside = node
        .path()
        .strip_prefix(row)
        .unwrap_or_default()
        .trim_start_matches('.')
        .to_owned();
    let key = row.rsplit('.').next().unwrap_or_default();
    let others = value::entries(&repeater.raw())
        .into_iter()
        .filter(|(other, _)| other != key);

    Ok(Some(Check::Distinct {
        others: others.map(|(_, row)| row.at(&inside).clone()).collect(),
        is_required: node.flag("required").await?,
    }))
}

/// An upload's rules: some are about the list of files, the others about each file.
async fn file_checks(node: &Node, name: &str) -> laravel::Result<Vec<Check>> {
    let mut checks = vec![presence(node).await?, Check::flag("array")];
    for (property, rule) in [("maxFiles", "max"), ("minFiles", "min")] {
        if let Some(count) = node.props.text(property, &node.cx).await? {
            checks.push(Check::rule(rule, [count]));
        }
    }
    let (of_list, of_file): (Vec<_>, Vec<_>) = own_checks(node).await?.into_iter().partition(Check::is_about_presence);
    checks.extend(of_list);
    checks.push(Check::Files {
        name: name.to_owned(),
        checks: of_file,
    });

    Ok(checks)
}
