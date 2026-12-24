//! Port of `App\Support\WhatsApp`: wa.me deep links.

/// A phone number as the digits-only international format wa.me expects.
pub fn e164_digits(phone: &str) -> String {
    let digits: String = phone.chars().filter(char::is_ascii_digit).collect();

    if digits.len() == 10 && digits.starts_with('0') {
        return format!("94{}", &digits[1..]);
    }
    if digits.len() == 9 && digits.starts_with('7') {
        return format!("94{digits}");
    }

    digits
}

pub fn link(phone: &str, message: &str) -> String {
    wa_me(&e164_digits(phone), message)
}

fn wa_me(digits: &str, message: &str) -> String {
    format!("https://wa.me/{digits}?text={}", raw_url_encode(message))
}

/// Is this a group invite link (`https://chat.whatsapp.com/…`)?
pub fn is_group_invite(target: &str) -> bool {
    after_scheme(trim(target)).is_some_and(|rest| starts_with_ignoring_case(rest, "chat.whatsapp.com/"))
}

/// A configured destination (number, wa.me link or group invite) as the URL to open.
pub fn link_for_target(target: &str, message: &str) -> Option<String> {
    let target = trim(target);
    if target.is_empty() {
        return None;
    }
    if is_group_invite(target) {
        return Some(target.to_owned());
    }

    let pasted = after_scheme(target).is_some_and(|rest| {
        starts_with_ignoring_case(rest, "api.whatsapp.com/send") || starts_with_ignoring_case(rest, "wa.me")
    });
    if pasted {
        let (path, query) = parse_url(target)?;
        let path = path.trim_end_matches('/');
        let phone =
            query_value(query, "phone").unwrap_or_else(|| path.rsplit('/').next().unwrap_or_default().to_owned());
        let phone = e164_digits(&phone);

        return (!phone.is_empty()).then(|| wa_me(&phone, message));
    }

    let digits = e164_digits(target);

    (digits.len() >= 8).then(|| wa_me(&digits, message))
}

fn trim(text: &str) -> &str {
    text.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
}

fn starts_with_ignoring_case(text: &str, prefix: &str) -> bool {
    text.as_bytes()
        .get(..prefix.len())
        .is_some_and(|start| start.eq_ignore_ascii_case(prefix.as_bytes()))
}

/// What follows `http://` or `https://`, in any case.
fn after_scheme(url: &str) -> Option<&str> {
    ["http://", "https://"]
        .iter()
        .find(|scheme| starts_with_ignoring_case(url, scheme))
        .map(|scheme| &url[scheme.len()..])
}

/// The path and query of `parse_url`, `None` where PHP returns false (a port that isn't one).
fn parse_url(url: &str) -> Option<(&str, &str)> {
    let rest = after_scheme(url)?;
    let end = rest.find(['/', '?', '#']).unwrap_or(rest.len());
    let (authority, rest) = rest.split_at(end);
    let host = authority.rsplit('@').next().unwrap_or_default();
    if let Some((name, port)) = host.rsplit_once(':')
        && !name.ends_with(':')
        && !host.ends_with(']')
        && !port.is_empty()
        && port.parse::<u16>().is_err()
    {
        return None;
    }
    let rest = rest.split('#').next().unwrap_or_default();

    Some(rest.split_once('?').unwrap_or((rest, "")))
}

/// The last value of a name in `parse_str`'s reading of a query string.
fn query_value(query: &str, name: &str) -> Option<String> {
    query
        .split('&')
        .filter(|pair| !pair.is_empty())
        .filter_map(|pair| {
            let (key, value) = pair.split_once('=').unwrap_or((pair, ""));

            (url_decode(key).trim_start_matches(' ') == name).then(|| url_decode(value))
        })
        .last()
}

fn url_decode(text: &str) -> String {
    let bytes = text.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut at = 0;
    while at < bytes.len() {
        let hex = |index: usize| bytes.get(index).and_then(|&byte| (byte as char).to_digit(16));
        match (bytes[at], hex(at + 1), hex(at + 2)) {
            (b'%', Some(high), Some(low)) => {
                out.push((high * 16 + low) as u8);
                at += 3;
                continue;
            }
            (b'+', ..) => out.push(b' '),
            (byte, ..) => out.push(byte),
        }
        at += 1;
    }

    String::from_utf8_lossy(&out).into_owned()
}

/// PHP's `rawurlencode`.
pub(crate) fn raw_url_encode(text: &str) -> String {
    text.bytes()
        .map(|byte| match byte {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' => char::from(byte).to_string(),
            byte => format!("%{byte:02X}"),
        })
        .collect()
}
