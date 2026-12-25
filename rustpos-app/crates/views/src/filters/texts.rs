//! PHP's string functions, `Str`'s methods and dates.

use std::collections::HashMap;
use std::sync::{Arc, LazyLock, Mutex, PoisonError};

use admin::format;
use base64::Engine as _;
use data::support::text::title;
use md5::{Digest as _, Md5};
use minijinja::value::ValueKind;
use minijinja::{Environment, Error, ErrorKind, Value};
use regex::Regex;

use crate::php::{int, is_missing, text};
use crate::tests::Values as _;

/// What PHP's `trim()` removes.
const SPACE: &str = " \n\r\t\u{b}\0";

pub fn add(environment: &mut Environment<'_>) {
    environment.add_filter("trim", |value: &Value, letters: Option<&str>| {
        let trimmed = text(value).trim_matches(among(letters)).to_owned();
        // A slot stays HTML.
        match value.is_safe() {
            true => Value::from_safe_string(trimmed),
            false => Value::from(trimmed),
        }
    });
    environment.add_filter("ltrim", |value: &Value, letters: Option<&str>| {
        text(value).trim_start_matches(among(letters)).to_owned()
    });
    environment.add_filter("rtrim", |value: &Value, letters: Option<&str>| {
        text(value).trim_end_matches(among(letters)).to_owned()
    });

    environment.add_filter("upper", |value: &Value| text(value).to_uppercase());
    environment.add_filter("lower", |value: &Value| text(value).to_lowercase());
    environment.add_filter("strtoupper", |value: &Value| text(value).to_ascii_uppercase());
    environment.add_filter("strtolower", |value: &Value| text(value).to_ascii_lowercase());
    environment.add_filter("ucfirst", |value: &Value| {
        let mut text = text(value);
        if let Some(first) = text.get_mut(..1) {
            first.make_ascii_uppercase();
        }
        text
    });
    environment.add_filter("title", |value: &Value| title(&text(value)));
    environment.add_filter("headline", |value: &Value| headline(&text(value)));

    environment.add_filter("strlen", |value: &Value| text(value).len());
    environment.add_filter("substr", substr);
    environment.add_filter("limit", |value: &Value, width: Option<usize>| {
        format::limit(&text(value), width.unwrap_or(100))
    });
    environment.add_filter("str_pad", str_pad);
    environment.add_filter("str_repeat", |value: &Value, times: usize| text(value).repeat(times));
    environment.add_filter("str_replace", str_replace);
    environment.add_filter("preg_replace", preg_replace);
    environment.add_filter("plural", plural);

    environment.add_filter("md5", |value: &Value| {
        Md5::digest(text(value))
            .iter()
            .map(|byte| format!("{byte:02x}"))
            .collect::<String>()
    });
    environment.add_filter("base64_encode", |value: &Value| {
        base64::engine::general_purpose::STANDARD.encode(text(value))
    });

    environment.add_filter("date_format", |value: &Value, format: &str| {
        dated(value, |date| format::date(format, date))
    });
    environment.add_filter("diff_for_humans", |value: &Value| dated(value, format::since));
}

fn among(letters: Option<&str>) -> impl Fn(char) -> bool + Copy {
    let letters = letters.unwrap_or(SPACE);

    move |letter| letters.contains(letter)
}

/// `Str::headline($text)`.
fn headline(value: &str) -> String {
    let spaced = if value.contains(char::is_whitespace) {
        value.to_owned()
    } else {
        let mut words = String::with_capacity(value.len() + 8);
        for letter in value.chars() {
            if letter.is_uppercase() {
                words.push(' ');
            }
            words.push(letter);
        }
        words
    };

    spaced
        .split_whitespace()
        .map(title)
        .collect::<Vec<_>>()
        .join("_")
        .split(['-', '_', ' '])
        .filter(|word| !matches!(*word, "" | "0"))
        .collect::<Vec<_>>()
        .join(" ")
}

/// `mb_substr($text, $from, $length)`.
fn substr(value: &Value, from: i64, length: Option<i64>) -> String {
    let letters: Vec<char> = text(value).chars().collect();
    let count = letters.len() as i64;
    let place = |at: i64| if at < 0 { (count + at).max(0) } else { at.min(count) };
    let start = place(from);
    let end = match length {
        Some(length) if length < 0 => place(length),
        Some(length) => (start + length).min(count),
        None => count,
    };

    letters
        .get(start as usize..end as usize)
        .unwrap_or_default()
        .iter()
        .collect()
}

/// `str_pad($text, $length, $with, $side)`, where the side is PHP's constant: 0 left, 1 right, 2 both.
fn str_pad(value: &Value, length: usize, with: Option<&str>, side: Option<u8>) -> String {
    let text = text(value);
    let missing = length.saturating_sub(text.len());
    let (left, right) = match side.unwrap_or(1) {
        0 => (missing, 0),
        1 => (0, missing),
        _ => (missing / 2, missing - missing / 2),
    };
    let fill = |count| with.unwrap_or(" ").chars().cycle().take(count).collect::<String>();

    format!("{}{text}{}", fill(left), fill(right))
}

/// `str_replace($from, $to, $text)`, for one text or a list of them.
fn str_replace(value: &Value, from: &Value, to: &Value) -> Result<String, Error> {
    let text_of = text(value);
    if from.kind() != ValueKind::Seq {
        return Ok(if text(from).is_empty() {
            text_of
        } else {
            text_of.replace(&text(from), &text(to))
        });
    }
    let mut to_list = (to.kind() == ValueKind::Seq).then(|| to.values()).transpose()?;
    let mut out = text_of;
    for part in from.values()? {
        let with = to_list.as_mut().map_or_else(
            || text(to),
            |list| list.next().map_or_else(String::new, |with| text(&with)),
        );
        if !text(&part).is_empty() {
            out = out.replace(&text(&part), &with);
        }
    }

    Ok(out)
}

/// `preg_replace($pattern, $with, $text, $limit)`.
fn preg_replace(value: &Value, regex: &str, with: &str, limit: Option<i64>) -> Result<String, Error> {
    static GROUP: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"[$\\](\d+)|\$\{(\d+)\}").expect("a valid pattern"));

    let with = GROUP.replace_all(with, "$${${1}${2}}");
    let limit = limit.map_or(0, |limit| usize::try_from(limit).unwrap_or(0));

    Ok(pattern(regex)?.replacen(&text(value), limit, &*with).into_owned())
}

/// PHP's `/pattern/flags`.
pub fn pattern(regex: &str) -> Result<Arc<Regex>, Error> {
    static READ: LazyLock<Mutex<HashMap<String, Arc<Regex>>>> = LazyLock::new(Mutex::default);

    let mut read = READ.lock().unwrap_or_else(PoisonError::into_inner);
    if let Some(known) = read.get(regex) {
        return Ok(Arc::clone(known));
    }
    let invalid = |detail: String| Error::new(ErrorKind::InvalidOperation, format!("{regex} is no pattern: {detail}"));
    let end = regex.rfind('/').filter(|end| *end > 0 && regex.starts_with('/'));
    let (body, flags) = end
        .map(|end| (&regex[1..end], &regex[end + 1..]))
        .ok_or_else(|| invalid("no slashes".into()))?;
    let flags = flags.replace('u', "");
    let source = if flags.is_empty() {
        body.to_owned()
    } else {
        format!("(?{flags}){body}")
    };
    let compiled = Arc::new(Regex::new(&source.replace("\\/", "/")).map_err(|error| invalid(error.to_string()))?);
    read.insert(regex.to_owned(), Arc::clone(&compiled));

    Ok(compiled)
}

/// `Str::plural($word, $count)`, for the words that the views have.
fn plural(value: &Value, count: Option<Value>) -> String {
    let word = text(value);
    let count = count.map_or(2, |count| count.len().map_or_else(|| int(&count), |len| len as i64));
    if count.abs() == 1 || word.is_empty() {
        return word;
    }
    let before_y = word
        .strip_suffix('y')
        .filter(|stem| !stem.ends_with(['a', 'e', 'i', 'o', 'u']));

    match before_y {
        Some(stem) => format!("{stem}ies"),
        None if word.ends_with(['s', 'x', 'z']) || word.ends_with("ch") || word.ends_with("sh") => word + "es",
        None => word + "s",
    }
}

fn dated(value: &Value, write: impl Fn(&str) -> laravel::Result<String>) -> Result<Value, Error> {
    if is_missing(value) {
        return Ok(Value::from(()));
    }

    write(&text(value))
        .map(Value::from)
        .map_err(|error| Error::new(ErrorKind::InvalidOperation, error.to_string()))
}
