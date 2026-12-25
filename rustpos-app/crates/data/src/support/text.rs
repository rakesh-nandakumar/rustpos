//! Text as PHP and MySQL treat it: Laravel's `Str` helpers, and comparisons that ignore case.
//!
//! The shared MySQL database compares text without regard to case (`utf8mb4_unicode_ci`).
//! PostgreSQL doesn't, so there both sides are put in lower case.

use std::cmp::Ordering;

use laravel::db::{self, AssertSqlSafe, Condition, Driver, col};

use super::shared;

/// `$column = $value`.
pub fn eq(column: &str, value: &str) -> laravel::Result<Condition> {
    Ok(if on_postgres()? {
        lower(column).eq(value.to_lowercase())
    } else {
        col(column).eq(value.to_owned())
    })
}

/// `$column IN ($values)`.
pub fn is_in(column: &str, values: &[String]) -> laravel::Result<Condition> {
    Ok(if on_postgres()? {
        lower(column).is_in(lowercase(values))
    } else {
        col(column).is_in(values.to_vec())
    })
}

/// `$column NOT IN ($values)`.
pub fn is_not_in(column: &str, values: &[String]) -> laravel::Result<Condition> {
    Ok(if on_postgres()? {
        lower(column).is_not_in(lowercase(values))
    } else {
        col(column).is_not_in(values.to_vec())
    })
}

fn on_postgres() -> laravel::Result<bool> {
    Ok(shared::connection()?.driver() == Driver::Postgres)
}

/// `column` is a name in our own code, never text from a request.
fn lower(column: &str) -> db::Expr {
    db::expr(db::raw!(AssertSqlSafe(format!("lower({column})"))))
}

fn lowercase(values: &[String]) -> Vec<String> {
    values.iter().map(|value| value.to_lowercase()).collect()
}

/// `Str::squish($text)`.
pub fn squish(text: &str) -> String {
    let text = text.trim_matches(|c: char| is_space(c) || INVISIBLE.contains(&c));
    let mut squished = String::with_capacity(text.len());
    let mut in_space = false;

    for c in text.chars() {
        if is_space(c) || matches!(c, '\u{3164}' | '\u{1160}') {
            if !in_space {
                squished.push(' ');
            }
            in_space = true;
        } else {
            squished.push(c);
            in_space = false;
        }
    }

    squished
}

/// PCRE's `\s` with the `u` flag, and the NUL that Laravel's `trim` adds.
fn is_space(c: char) -> bool {
    matches!(c, '\t'..='\r' | ' ' | '\u{85}' | '\u{a0}' | '\u{1680}' | '\u{180e}' | '\u{2000}'..='\u{200a}')
        || matches!(c, '\u{2028}' | '\u{2029}' | '\u{202f}' | '\u{205f}' | '\u{3000}')
}

/// The rest of `Str::INVISIBLE_CHARACTERS`, which `Str::trim` strips from both ends.
const INVISIBLE: &[char] = &[
    '\0',
    '\u{ad}',
    '\u{34f}',
    '\u{61c}',
    '\u{115f}',
    '\u{1160}',
    '\u{17b4}',
    '\u{17b5}',
    '\u{200b}',
    '\u{200c}',
    '\u{200d}',
    '\u{200e}',
    '\u{200f}',
    '\u{2060}',
    '\u{2061}',
    '\u{2062}',
    '\u{2063}',
    '\u{2064}',
    '\u{2065}',
    '\u{206a}',
    '\u{206b}',
    '\u{206c}',
    '\u{206d}',
    '\u{206e}',
    '\u{206f}',
    '\u{2800}',
    '\u{3164}',
    '\u{feff}',
    '\u{ffa0}',
    '\u{1d159}',
    '\u{1d173}',
    '\u{1d174}',
    '\u{1d175}',
    '\u{1d176}',
    '\u{1d177}',
    '\u{1d178}',
    '\u{1d179}',
    '\u{1d17a}',
    '\u{e0020}',
];

/// `Str::title($text)`: PHP's `mb_convert_case($text, MB_CASE_TITLE)`. A letter after a digit or a
/// space becomes a capital, but one after an apostrophe or a full stop doesn't: "O'neil", "5Kg".
pub fn title(text: &str) -> String {
    let mut titled = String::with_capacity(text.len());
    let mut in_word = false;

    for c in text.chars() {
        if in_word {
            titled.extend(c.to_lowercase());
        } else {
            title_case(c, &mut titled);
        }
        if !is_case_ignorable(c) {
            in_word = c.is_lowercase() || c.is_uppercase() || is_title_letter(c);
        }
    }

    titled
}

fn title_case(c: char, titled: &mut String) {
    match c {
        'Ǆ' | 'ǅ' | 'ǆ' => titled.push('ǅ'),
        'Ǉ' | 'ǈ' | 'ǉ' => titled.push('ǈ'),
        'Ǌ' | 'ǋ' | 'ǌ' => titled.push('ǋ'),
        'Ǳ' | 'ǲ' | 'ǳ' => titled.push('ǲ'),
        // A capital made of two letters keeps the second small: "ß" is "Ss".
        _ => {
            let mut upper = c.to_uppercase();
            titled.extend(upper.next());
            titled.extend(upper.flat_map(char::to_lowercase));
        }
    }
}

fn is_title_letter(c: char) -> bool {
    matches!(c, 'ǅ' | 'ǈ' | 'ǋ' | 'ǲ')
}

/// Unicode's `Case_Ignorable`, for the characters that names are written with.
fn is_case_ignorable(c: char) -> bool {
    matches!(c, '\'' | '.' | ':' | '^' | '`' | '¨' | '\u{ad}' | '¯' | '´' | '·' | '¸')
        || matches!(c, '\u{2b0}'..='\u{36f}' | '\u{483}'..='\u{489}' | '\u{200b}'..='\u{200f}')
        || matches!(c, '‘' | '’' | '․' | '‧' | '\u{202a}'..='\u{202e}' | '\u{2060}'..='\u{2064}')
        || matches!(c, '\u{20d0}'..='\u{20f0}' | '\u{fe00}'..='\u{fe0f}' | '\u{fe20}'..='\u{fe2f}' | '\u{feff}')
}

/// `Str::limit($text, $width, '')`: cut to a display width, where Chinese and similar characters
/// count for two.
pub fn limit(text: &str, width: usize) -> String {
    if text.chars().map(char_width).sum::<usize>() <= width {
        return text.to_owned();
    }
    let mut used = 0;
    let kept: String = text
        .chars()
        .take_while(|c| {
            used += char_width(*c);
            used <= width
        })
        .collect();

    kept.trim_end_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']).to_owned()
}

/// `mb_strwidth` of one character.
fn char_width(c: char) -> usize {
    match c {
        '\u{1100}'..='\u{115f}'
        | '\u{2329}'..='\u{232a}'
        | '\u{2e80}'..='\u{303e}'
        | '\u{3041}'..='\u{a4cf}'
        | '\u{a960}'..='\u{a97c}'
        | '\u{ac00}'..='\u{d7a3}'
        | '\u{f900}'..='\u{faff}'
        | '\u{fe10}'..='\u{fe19}'
        | '\u{fe30}'..='\u{fe6f}'
        | '\u{ff00}'..='\u{ff60}'
        | '\u{ffe0}'..='\u{ffe6}'
        | '\u{1f300}'..='\u{1f64f}'
        | '\u{1f680}'..='\u{1f6ff}'
        | '\u{1f900}'..='\u{1f9ff}'
        | '\u{20000}'..='\u{3fffd}' => 2,
        _ => 1,
    }
}

/// PHP's `strnatcmp($a, $b)`, which puts SV9 before SV10.
pub fn compare_naturally(a: &[u8], b: &[u8]) -> Ordering {
    let digit = |text: &[u8], at: usize| text.get(at).is_some_and(u8::is_ascii_digit);
    let space = |text: &[u8], at: usize| text.get(at).is_some_and(|byte| matches!(byte, b' ' | b'\t'..=b'\r'));
    if a.is_empty() || b.is_empty() {
        return a.len().cmp(&b.len());
    }

    // Leading zeros count only where both texts start.
    let zeros = |text: &[u8]| (0..).take_while(|&at| text[at] == b'0' && digit(text, at + 1)).count();
    let (mut i, mut j) = (zeros(a), zeros(b));
    loop {
        while space(a, i) {
            i += 1;
        }
        while space(b, j) {
            j += 1;
        }

        if digit(a, i) && digit(b, j) {
            // After a zero the digits are a fraction, so the first difference decides. Otherwise
            // the longer number is the greater one.
            let fraction = a[i] == b'0' || b[j] == b'0';
            let mut difference = Ordering::Equal;
            loop {
                match (digit(a, i), digit(b, j)) {
                    (false, false) => break,
                    (false, true) => return Ordering::Less,
                    (true, false) => return Ordering::Greater,
                    (true, true) => difference = difference.then(a[i].cmp(&b[j])),
                }
                if fraction && difference.is_ne() {
                    break;
                }
                i += 1;
                j += 1;
            }
            if difference.is_ne() {
                return difference;
            }
            if i == a.len() || j == b.len() {
                return (a.len() - i).cmp(&(b.len() - j));
            }
        }

        // A text that ends in spaces is compared by its end.
        match a.get(i).cmp(&b.get(j)) {
            Ordering::Equal => {}
            ordering => return ordering,
        }
        i += 1;
        j += 1;
        if i >= a.len() || j >= b.len() {
            return (i < a.len()).cmp(&(j < b.len()));
        }
    }
}

/// PHP's `strnatcasecmp($a, $b)`, which `sort(SORT_NATURAL | SORT_FLAG_CASE)` uses.
pub fn compare_naturally_ignoring_case(a: &str, b: &str) -> Ordering {
    compare_naturally(a.to_ascii_uppercase().as_bytes(), b.to_ascii_uppercase().as_bytes())
}

/// `addcslashes($text, '%_\\')`: a text that `LIKE` takes as it is.
pub fn escape_like(text: &str) -> String {
    let mut escaped = String::with_capacity(text.len());
    for letter in text.chars() {
        if matches!(letter, '%' | '_' | '\\') {
            escaped.push('\\');
        }
        escaped.push(letter);
    }

    escaped
}
