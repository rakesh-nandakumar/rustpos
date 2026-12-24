//! How a field keeps its state and reads it back: Filament's `StateCasts`.

use std::collections::{HashMap, HashSet};

use laravel::str::uuid;
use laravel::time::civil::DateTime;
use serde_json::{Map, Value};

use super::dates;
use super::{Children, Component, Kind};
use crate::props::Props;
use crate::value::State;

/// The dates and times of a picker.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum Moment {
    Date,
    Time { seconds: bool },
    DateTime { seconds: bool },
}

impl Moment {
    fn write(self, at: DateTime) -> Value {
        let format = match self {
            Self::Date => "%Y-%m-%d",
            Self::Time { seconds: false } => "%H:%M",
            Self::Time { seconds: true } => "%H:%M:%S",
            Self::DateTime { seconds: false } => "%Y-%m-%d %H:%M",
            Self::DateTime { seconds: true } => "%Y-%m-%d %H:%M:%S",
        };

        at.strftime(format).to_string().into()
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum Cast {
    /// A field that only reads an empty text as null.
    Text,
    Boolean,
    /// A `boolean()` radio, which holds 1 or 0.
    BooleanOption,
    Number,
    Option,
    Options,
    /// A picker, by what it saves. `native(false)` ones hold a whole date and time.
    Moment {
        saved: Moment,
        held: Moment,
    },
    File,
    Files,
}

impl Cast {
    /// A field's cast, by its class and the properties that never depend on the state.
    pub fn of(component: &Component) -> Self {
        let props = &component.props;
        let moment = |saved| Self::Moment {
            saved,
            held: if props.is("native", true) {
                saved
            } else {
                Moment::DateTime { seconds: true }
            },
        };
        let seconds = props.is("seconds", true);

        match component.kind {
            Kind::Checkbox | Kind::Toggle => Self::Boolean,
            Kind::TextInput if props.is("numeric", false) || props.is("integer", false) => Self::Number,
            Kind::Radio | Kind::ToggleButtons if props.is("boolean", false) => Self::BooleanOption,
            Kind::Select | Kind::ToggleButtons if props.is("multiple", false) => Self::Options,
            Kind::CheckboxList => Self::Options,
            Kind::Radio | Kind::Select | Kind::ToggleButtons => Self::Option,
            Kind::DatePicker => moment(Moment::Date),
            Kind::TimePicker => moment(Moment::Time { seconds }),
            Kind::DateTimePicker => moment(Moment::DateTime { seconds }),
            Kind::FileUpload if props.is("multiple", false) => Self::Files,
            Kind::FileUpload => Self::File,
            _ => Self::Text,
        }
    }

    /// The state as closures and the saved data see it.
    pub fn get(self, state: Value) -> Value {
        let state = if state.blank() && !is_list(&state) {
            Value::Null
        } else {
            state
        };
        match self {
            Self::Text => state,
            Self::Boolean => state.truthy().into(),
            Self::BooleanOption if state.blank() => Value::Null,
            Self::BooleanOption => state.truthy().into(),
            Self::Number if state.blank() => Value::Null,
            Self::Number => state.float().into(),
            Self::Option => option(&state),
            Self::Options => chosen(&state).map(|item| option(&item)).collect(),
            Self::Moment { .. } if state.blank() => Value::Null,
            // PHP's `Carbon::parse` throws on a text that isn't a date. Here validation rejects it.
            Self::Moment { saved, .. } => dates::parse(&state.text()).map_or(state, |at| saved.write(at.wall)),
            Self::File => match state {
                Value::Array(files) => files.into_iter().next().unwrap_or_default(),
                Value::Object(files) => files.into_iter().next().map(|(_, file)| file).unwrap_or_default(),
                file => file,
            },
            Self::Files => files(state).map(|(_, file)| file).collect(),
        }
    }

    /// The state as the browser gets it.
    pub fn set(self, state: Value) -> Value {
        match self {
            Self::Text => state,
            Self::Boolean => state.truthy().into(),
            Self::BooleanOption if state.blank() => Value::Null,
            Self::BooleanOption => i32::from(state.truthy()).into(),
            Self::Number if state.blank() => Value::Null,
            Self::Number => state.float().into(),
            Self::Option if state.blank() || is_list(&state) => Value::Null,
            Self::Option => state.text().into(),
            Self::Options => chosen(&state).map(|item| Value::from(item.text())).collect(),
            Self::Moment { .. } if state.blank() => Value::Null,
            Self::Moment { held, .. } => dates::parse(&state.text()).map_or(Value::Null, |at| held.write(at.local())),
            Self::File | Self::Files => {
                let files = files(state).filter(|(_, file)| file.filled());

                files
                    .map(|(key, file)| {
                        let is_position = key.parse::<f64>().is_ok();
                        (if is_position { uuid().to_string() } else { key }, file)
                    })
                    .collect::<Map<_, _>>()
                    .into()
            }
        }
    }
}

fn is_list(state: &Value) -> bool {
    matches!(state, Value::Array(_) | Value::Object(_))
}

/// An option's key: PHP turns a text like "7" into an integer when it's an array key.
pub(crate) fn option(state: &Value) -> Value {
    if state.blank() || is_list(state) {
        return Value::Null;
    }
    let text = state.text();
    let is_integer = text == "0" || (!text.starts_with('0') && text.bytes().all(|byte| byte.is_ascii_digit()));
    match text.parse::<i64>() {
        Ok(key) if is_integer || state.is_i64() => key.into(),
        _ => text.into(),
    }
}

/// The scalar items of a list that aren't blank. A text is read as JSON.
fn chosen(state: &Value) -> impl Iterator<Item = Value> + use<> {
    let state = match state {
        state if state.blank() || is_list(state) => state.clone(),
        state => serde_json::from_str(&state.text()).unwrap_or_default(),
    };
    let items = match state {
        Value::Array(items) => items,
        Value::Object(items) => items.into_iter().map(|(_, item)| item).collect(),
        Value::Null => Vec::new(),
        item => vec![item],
    };

    items.into_iter().filter(|item| item.filled() && !is_list(item))
}

/// The files by key. A single one is at position 0, as `Arr::wrap()` puts it.
fn files(state: Value) -> impl Iterator<Item = (String, Value)> {
    let files: Vec<_> = match state {
        Value::Null => Vec::new(),
        Value::Array(files) => files
            .into_iter()
            .enumerate()
            .map(|(index, file)| (index.to_string(), file))
            .collect(),
        Value::Object(files) => files.into_iter().collect(),
        file => vec![("0".to_owned(), file)],
    };

    files.into_iter()
}

/// The casts of the fields that a request came across, by state path. A repeater's rows share
/// theirs: their keys are `*` here.
#[derive(Debug, Default)]
pub(crate) struct Casts {
    fields: HashMap<String, Cast>,
    repeaters: HashSet<String>,
}

impl Casts {
    pub fn get(&self, path: &str, state: Value) -> Value {
        self.find(path)
            .map_or_else(|| state.clone(), |cast| cast.get(state.clone()))
    }

    pub fn set(&self, path: &str, state: Value) -> Value {
        match self.find(path) {
            Some(cast) => cast.set(state),
            None => state,
        }
    }

    fn find(&self, path: &str) -> Option<Cast> {
        self.fields.get(&self.pattern(path)).copied()
    }

    /// The path with `*` for the rows' keys.
    fn pattern(&self, path: &str) -> String {
        path.split('.').fold(String::new(), |pattern, part| {
            let part = if self.repeaters.contains(&pattern) { "*" } else { part };
            if pattern.is_empty() {
                part.to_owned()
            } else {
                format!("{pattern}.{part}")
            }
        })
    }

    /// Learns the fields of a schema at `container`, but for those that only a closure knows.
    pub fn learn(&mut self, container: &str, components: &[Component]) {
        for component in components {
            let path = match component.relative_path() {
                Some(name) if container.is_empty() => name.to_owned(),
                Some(name) => format!("{container}.{name}"),
                None => container.to_owned(),
            };
            let is_repeater = component.kind == Kind::Repeater;
            if component.kind.is_field() && component.relative_path().is_some() {
                let pattern = self.pattern(&path);
                self.fields.insert(pattern.clone(), Cast::of(component));
                if is_repeater {
                    self.repeaters.insert(pattern);
                }
            }
            if let Children::Fixed(children) = &component.children {
                self.learn(&if is_repeater { format!("{path}.*") } else { path }, children);
            }
        }
    }
}

impl Props {
    /// A flag that's set directly. One that a closure decides counts as `default`.
    pub(crate) fn is(&self, name: &str, default: bool) -> bool {
        self.fixed(name).map_or(default, State::truthy)
    }
}
