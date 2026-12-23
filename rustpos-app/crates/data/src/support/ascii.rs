//! Laravel's `Str::ascii()` and `Str::slug()`, with the spellings that PHP gives each letter.
//!
//! `ascii.txt` lists them, as PHP's `ASCII::to_ascii($text, 'en')` answers: a spelling, and the
//! code points that have it. `dbb+dd4` is a pair of letters that is spelled as a whole. What
//! isn't listed, such as every other Sinhala letter, is left out of the result.

use std::collections::HashMap;
use std::sync::LazyLock;

/// The most characters that are spelled as a whole.
const LONGEST: usize = 5;

static SPELLINGS: LazyLock<HashMap<String, &str>> = LazyLock::new(|| {
    let mut spellings = HashMap::from([("\r\n".to_owned(), " ")]);
    for line in include_str!("ascii.txt").lines() {
        let mut words = line.split(' ');
        let spelling = words.next().map_or("", |word| if word == "SPACE" { " " } else { word });
        for codes in words {
            let letters = codes.split('+').filter_map(|code| u32::from_str_radix(code, 16).ok());
            spellings.insert(letters.filter_map(char::from_u32).collect(), spelling);
        }
    }

    spellings
});

/// `Str::ascii($text)`.
pub fn ascii(text: &str) -> String {
    let mut spelled = String::with_capacity(text.len());
    let mut rest = text;
    while let Some(character) = rest.chars().next() {
        let known = (1..=LONGEST).rev().find_map(|count| {
            let end = rest.char_indices().map(|(at, c)| at + c.len_utf8()).nth(count - 1)?;

            SPELLINGS.get(&rest[..end]).map(|spelling| (*spelling, end))
        });
        let end = match (known, character) {
            (Some((spelling, end)), _) => {
                spelled.push_str(spelling);
                end
            }
            (None, '\t' | '\n' | '\r') => {
                spelled.push(' ');
                1
            }
            // PHP's table leaves these two control characters in.
            (None, ' '..='~' | '\u{10}' | '\u{13}') => {
                spelled.push(character);
                1
            }
            (None, _) => character.len_utf8(),
        };
        rest = &rest[end..];
    }

    spelled
}

/// `Str::slug($title, $separator)`, for the separators `-` and `_`.
pub fn slug(title: &str, separator: char) -> String {
    let words = ascii(title).replace(['-', '_'], " ").replace('@', " at ");
    let words = words
        .split(' ')
        .map(|word| word.chars().filter(char::is_ascii_alphanumeric).collect::<String>());
    let words: Vec<String> = words.filter(|word| !word.is_empty()).collect();

    words.join(separator.encode_utf8(&mut [0; 4])).to_ascii_lowercase()
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The answers are PHP's.
    #[test]
    fn slugs_are_spelled_as_in_php() {
        for (title, expected) in [
            ("Café Crème 10%", "cafe_creme_10"),
            ("10% off — new!", "10_off_new"),
            ("Straße №5", "strasse_5"),
            ("Привет мир", "privet_mir"),
            ("€5 off", "eur5_off"),
            ("½ price", "price"),
            ("x@y", "x_at_y"),
            ("a’b--c_d", "ab_c_d"),
            ("තෑගි பரிசு", ""),
            ("රු 500", "lkr_500"),
        ] {
            assert_eq!(slug(title, '_'), expected, "{title}");
        }
    }
}
