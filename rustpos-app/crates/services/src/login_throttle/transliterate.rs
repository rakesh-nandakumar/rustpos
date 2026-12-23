//! Laravel's `Str::transliterate()`. MySQL finds `admin@shop.lk` for `ádmin@shop.lk` too, so without
//! this every accent on a letter would give an attacker another set of guesses.
//!
//! `transliterated.txt` lists PHP's answers: a spelling, and the code points that have it. It leaves
//! out Chinese, Japanese and Korean words, and those become `?`, as every unknown letter does in PHP.

use std::collections::HashMap;
use std::sync::LazyLock;

static SPELLINGS: LazyLock<HashMap<char, String>> = LazyLock::new(|| {
    let mut spellings = HashMap::new();
    for line in include_str!("transliterated.txt").lines() {
        let mut words = line.split(' ');
        let spelling = match words.next().unwrap_or_default() {
            "NOTHING" => String::new(),
            "SPACE" => " ".to_owned(),
            word => word.replace("_SP_", " "),
        };
        let letters = words.filter_map(|code| char::from_u32(u32::from_str_radix(code, 16).ok()?));
        spellings.extend(letters.map(|letter| (letter, spelling.clone())));
    }

    spellings
});

pub fn transliterate(text: &str) -> String {
    let mut spelled = String::with_capacity(text.len());
    for letter in text.chars() {
        match SPELLINGS.get(&letter) {
            Some(spelling) => spelled.push_str(spelling),
            None if letter.is_ascii() => spelled.push(letter),
            None => spelled.push('?'),
        }
    }

    spelled
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The answers are PHP's.
    #[test]
    fn letters_are_spelled_as_in_php() {
        for (text, expected) in [
            ("admin@shop.lk", "admin@shop.lk"),
            ("ádmin@shop.lk", "admin@shop.lk"),
            ("ａdmin", "admin"),
            ("ⓐdmin", "admin"),
            ("𝐚dmin", "admin"),
            ("ɑdmin", "admin"),
            ("аdmin", "admin"),
            ("a\u{301}dmin", "admin"),
            ("a\u{200b}dmin", "a dmin"),
            ("a\u{ad}b", "ab"),
            ("ß", "ss"),
        ] {
            assert_eq!(transliterate(text), expected, "{text}");
        }
    }
}
