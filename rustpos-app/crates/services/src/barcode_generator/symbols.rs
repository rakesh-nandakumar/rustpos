//! The bars of a code, as picqer/php-barcode-generator works them out.

use crate::documents::invoice_barcode::PATTERNS;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Bar {
    /// In modules. PHP ends a Code 128 with bars of no width, which show in a printer's path.
    pub width: i64,
    pub is_black: bool,
}

const SHIFT: u8 = 98;
const TO_C: u8 = 99;
const TO_B: u8 = 100;
const TO_A: u8 = 101;
const START_A: u8 = 103;
const START_B: u8 = 104;
const START_C: u8 = 105;
const STOP: [&str; 2] = ["233111", "200000"];

#[derive(Clone, Copy, PartialEq, Eq)]
enum Set {
    A,
    B,
    C,
}

/// A part of the code that one character set writes.
struct Run<'a> {
    set: Set,
    text: &'a [u8],
    /// Written with a shift from the run before it, which stays in force after it.
    shifted: bool,
}

pub fn code128(code: &str) -> Vec<Bar> {
    let (start, data) = code128_values(code.as_bytes());
    let sum: usize = data
        .iter()
        .zip(1..)
        .map(|(value, place)| usize::from(*value) * place)
        .sum();
    let check = (usize::from(start) + sum) % 103;

    let symbols = std::iter::once(usize::from(start))
        .chain(data.iter().map(|value| usize::from(*value)))
        .chain([check])
        .map(|value| PATTERNS[value]);

    symbols
        .chain(STOP)
        .flat_map(|pattern| pattern.bytes().zip([true, false].into_iter().cycle()))
        .map(|(width, is_black)| Bar {
            width: i64::from(width - b'0'),
            is_black,
        })
        .collect()
}

fn code128_values(code: &[u8]) -> (u8, Vec<u8>) {
    let mut runs = runs_of(code);
    let mut start = START_B;
    let mut data = Vec::new();

    for index in 0..runs.len() {
        let Run { set, text, .. } = runs[index];
        let previous = index.checked_sub(1).map(|index| (runs[index].set, runs[index].shifted));

        // A lone function character takes the set of what follows it.
        if index == 0
            && set == Set::B
            && let [character @ 241..=244] = text
            && let Some(next) = runs.get(1).map(|next| next.set).filter(|next| *next != Set::B)
        {
            start = if next == Set::A { START_A } else { START_C };
            runs[0].set = next;
            data.push(function(*character, TO_A));

            continue;
        }

        match (set, previous) {
            (Set::A, None) => start = START_A,
            (Set::B, None) => start = START_B,
            (Set::C, None) => start = START_C,
            (_, Some((before, _))) if before == set => {}
            (Set::C, Some(_)) => data.push(TO_C),
            (_, Some((Set::A | Set::B, false))) if text.len() == 1 => {
                data.push(SHIFT);
                runs[index].shifted = true;
            }
            (Set::A, Some((_, false))) => data.push(TO_A),
            (Set::B, Some((_, false))) => data.push(TO_B),
            (_, Some((_, true))) => {}
        }

        match set {
            Set::A => data.extend(text.iter().map(|character| match character {
                0..32 => character + 64,
                32..=95 => character - 32,
                241..=244 => function(*character, TO_A),
                _ => 0,
            })),
            Set::B => data.extend(text.iter().map(|character| match character {
                32..=127 => character - 32,
                241..=244 => function(*character, TO_B),
                // PHP writes a character that it doesn't know as a space.
                _ => 0,
            })),
            Set::C => data.extend(text.chunks(2).map(|pair| (pair[0] - b'0') * 10 + pair[1] - b'0')),
        }
    }

    (start, data)
}

/// FNC1 to FNC4, which PHP takes from the bytes 241 to 244.
fn function(character: u8, fnc4: u8) -> u8 {
    match character {
        241 => 102,
        242 => 97,
        243 => 96,
        _ => fnc4,
    }
}

/// Four digits or more go in set C, in pairs: an odd first digit stays with the text before it.
fn runs_of(code: &[u8]) -> Vec<Run<'_>> {
    let mut runs = Vec::new();
    let mut end = 0;
    let mut position = 0;
    while position < code.len() {
        let digits = code[position..].iter().take_while(|byte| byte.is_ascii_digit()).count();
        if digits >= 4 {
            let first = position + digits % 2;
            if first > end {
                push_text(&mut runs, &code[end..first]);
            }
            end = position + digits;
            runs.push(Run {
                set: Set::C,
                text: &code[first..end],
                shifted: false,
            });
        }
        position += digits.max(1);
    }
    if end < code.len() {
        push_text(&mut runs, &code[end..]);
    }

    runs
}

/// Set B, with each control character on its own in set A.
fn push_text<'a>(runs: &mut Vec<Run<'a>>, text: &'a [u8]) {
    let mut end = 0;
    let mut push = |set, text| {
        runs.push(Run {
            set,
            text,
            shifted: false,
        });
    };
    for (position, byte) in text.iter().enumerate() {
        if *byte < 32 {
            if position > end {
                push(Set::B, &text[end..position]);
            }
            push(Set::A, &text[position..=position]);
            end = position + 1;
        }
    }
    if end < text.len() {
        push(Set::B, &text[end..]);
    }
}

/// The left half's digits with odd parity; the right half's are these inverted, and those with even
/// parity are the right half's reversed.
const EAN_ODD: [u8; 10] = [
    0b000_1101, 0b001_1001, 0b001_0011, 0b011_1101, 0b010_0011, 0b011_0001, 0b010_1111, 0b011_1011, 0b011_0111,
    0b000_1011,
];
/// Which of the left half's digits have even parity, by the first digit.
const EAN_EVEN_PLACES: [&str; 10] = [
    "000000", "001011", "001101", "001110", "010011", "011001", "011100", "010101", "010110", "011010",
];

/// The bars of 13 digits.
pub fn ean13(code: &str) -> Vec<Bar> {
    let digits: Vec<usize> = code.bytes().map(|digit| usize::from(digit - b'0')).collect();
    let mut modules = "101".to_owned();
    for (digit, is_even) in digits[1..7].iter().zip(EAN_EVEN_PLACES[digits[0]].bytes()) {
        let odd = EAN_ODD[*digit];
        let pattern = if is_even == b'1' {
            (!odd & 0x7f).reverse_bits() >> 1
        } else {
            odd
        };
        modules.push_str(&format!("{pattern:07b}"));
    }
    modules.push_str("01010");
    for digit in &digits[7..] {
        modules.push_str(&format!("{:07b}", !EAN_ODD[*digit] & 0x7f));
    }
    modules.push_str("101");

    modules
        .as_bytes()
        .chunk_by(|a, b| a == b)
        .map(|same| Bar {
            width: same.len() as i64,
            is_black: same[0] == b'1',
        })
        .collect()
}

pub fn ean13_check_digit(code: &str) -> u8 {
    let sum: u32 = code
        .bytes()
        .take(12)
        .zip([1, 3].into_iter().cycle())
        .map(|(digit, weight)| u32::from(digit - b'0') * weight)
        .sum();

    ((10 - sum % 10) % 10) as u8
}
