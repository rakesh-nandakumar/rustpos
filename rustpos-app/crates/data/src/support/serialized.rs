//! PHP's `unserialize()`, for the plain values that point-filament stores: null, booleans, numbers,
//! texts and arrays. Text that holds anything else, such as an object, isn't read at all.

use serde_json::{Map, Value};

/// The value, or `None` when the text isn't a whole serialized value.
pub fn parse(text: &str) -> Option<Value> {
    let mut reader = Reader(text.as_bytes());
    let value = reader.value()?;

    reader.0.is_empty().then_some(value)
}

struct Reader<'a>(&'a [u8]);

impl<'a> Reader<'a> {
    fn value(&mut self) -> Option<Value> {
        let kind = self.take(2)?;
        match kind {
            b"N;" => Some(Value::Null),
            b"b:" => Some(Value::Bool(self.until(b';')? == "1")),
            b"i:" => self.until(b';')?.parse::<i64>().ok().map(Value::from),
            b"d:" => self.until(b';')?.parse::<f64>().ok().map(Value::from),
            b"s:" => {
                let text = self.quoted()?;
                self.expect(b";")?;

                Some(Value::String(text))
            }
            b"a:" => self.array(),
            _ => None,
        }
    }

    /// An array whose keys are 0, 1, 2 and so on is a list, as `json_encode` sees it.
    fn array(&mut self) -> Option<Value> {
        let count: usize = self.until(b':')?.parse().ok()?;
        self.expect(b"{")?;
        let mut items = Vec::new();
        for _ in 0..count {
            let key = match self.value()? {
                Value::String(key) => key,
                Value::Number(key) => key.to_string(),
                _ => return None,
            };
            items.push((key, self.value()?));
        }
        self.expect(b"}")?;

        let is_list = items
            .iter()
            .enumerate()
            .all(|(index, (key, _))| *key == index.to_string());

        Some(if is_list {
            items.into_iter().map(|(_, value)| value).collect()
        } else {
            Value::Object(items.into_iter().collect::<Map<_, _>>())
        })
    }

    /// `5:"texts"`: the length is in bytes.
    fn quoted(&mut self) -> Option<String> {
        let length: usize = self.until(b':')?.parse().ok()?;
        self.expect(b"\"")?;
        let text = String::from_utf8(self.take(length)?.to_vec()).ok()?;
        self.expect(b"\"")?;

        Some(text)
    }

    fn until(&mut self, end: u8) -> Option<&'a str> {
        let length = self.0.iter().position(|byte| *byte == end)?;
        let text = std::str::from_utf8(self.take(length)?).ok()?;
        self.take(1)?;

        Some(text)
    }

    fn expect(&mut self, text: &[u8]) -> Option<()> {
        (self.take(text.len())? == text).then_some(())
    }

    fn take(&mut self, length: usize) -> Option<&'a [u8]> {
        let (taken, rest) = self.0.split_at_checked(length)?;
        self.0 = rest;

        Some(taken)
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::parse;

    #[test]
    fn plain_values() {
        assert_eq!(
            parse(r#"a:4:{s:6:"bucket";s:5:"cafés";s:3:"key";N;s:4:"size";i:12;s:2:"on";b:1;}"#),
            None,
            "a length counts bytes, not letters"
        );
        assert_eq!(
            parse(r#"a:4:{s:6:"bucket";s:6:"cafés";s:3:"key";N;s:4:"size";i:12;s:2:"on";b:1;}"#),
            Some(json!({ "bucket": "cafés", "key": null, "size": 12, "on": true }))
        );
        assert_eq!(parse("a:2:{i:0;d:1.5;i:1;a:0:{}}"), Some(json!([1.5, []])));
    }

    #[test]
    fn anything_else_is_refused() {
        for text in [
            "",
            "i:1",
            "i:1;i:2;",
            r#"O:8:"stdClass":0:{}"#,
            r#"s:99:"short";"#,
            "a:1:{i:0;}",
        ] {
            assert_eq!(parse(text), None, "{text}");
        }
    }
}
