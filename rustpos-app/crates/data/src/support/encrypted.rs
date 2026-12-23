//! Eloquent's `encrypted` and `encrypted:array` casts. A column holds the text that PHP's `Crypt`
//! writes, under the `APP_KEY` that both apps share.

use laravel::crypt;
use serde_json::Value;

use super::json;

/// The text to store for `value`. A column that already holds the value keeps its text, since
/// encrypting again would give another one and mark the row as changed.
pub fn replace(current: Option<&str>, value: Option<&str>) -> laravel::Result<Option<String>> {
    let Some(value) = value else {
        return Ok(None);
    };
    if let Some(current) = current
        && crypt::decrypt_string(current)? == value
    {
        return Ok(Some(current.to_owned()));
    }

    crypt::encrypt_string(value).map(Some)
}

/// [`replace`], for an `encrypted:array` column that holds a list of texts.
pub fn replace_list(current: Option<&str>, values: Option<&[String]>) -> laravel::Result<Option<String>> {
    let text = values.map(|values| json::encode(&Value::from(values)));

    replace(current, text.as_deref())
}

/// The texts in an `encrypted:array` column. PHP writes a list with gaps as an object.
pub fn list(column: Option<&str>) -> laravel::Result<Option<Vec<String>>> {
    let Some(column) = column else {
        return Ok(None);
    };
    let texts = |values: Vec<Value>| {
        let texts = values.into_iter().filter_map(|value| match value {
            Value::String(text) => Some(text),
            _ => None,
        });
        Some(texts.collect())
    };

    Ok(match serde_json::from_str(&crypt::decrypt_string(column)?) {
        Ok(Value::Array(values)) => texts(values),
        Ok(Value::Object(map)) => texts(map.into_iter().map(|(_, value)| value).collect()),
        _ => None,
    })
}
