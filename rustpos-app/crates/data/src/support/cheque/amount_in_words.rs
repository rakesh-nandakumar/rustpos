//! `App\Support\Cheque\AmountInWords`: a cheque's amount written out, such as `One Million Two
//! Hundred Fifty Thousand and Cents Fifty Only`.
//!
//! It works from the decimal text and never a float, so that the words and the figures on a cheque
//! can't differ by a cent. `cheque-writer.js` does the same for the preview.

use crate::support::exceptions;

const UNITS: [&str; 20] = [
    "",
    "One",
    "Two",
    "Three",
    "Four",
    "Five",
    "Six",
    "Seven",
    "Eight",
    "Nine",
    "Ten",
    "Eleven",
    "Twelve",
    "Thirteen",
    "Fourteen",
    "Fifteen",
    "Sixteen",
    "Seventeen",
    "Eighteen",
    "Nineteen",
];
const TENS: [&str; 10] = [
    "", "", "Twenty", "Thirty", "Forty", "Fifty", "Sixty", "Seventy", "Eighty", "Ninety",
];
const SCALES: [(u64, &str); 4] = [
    (1_000_000_000, "Billion"),
    (1_000_000, "Million"),
    (1_000, "Thousand"),
    (1, ""),
];

/// `amount` is a plain decimal with at most two places, such as `1250.50`.
pub fn make(amount: &str) -> laravel::Result<String> {
    let Some((rupees, cents)) = parse(amount) else {
        return Err(exceptions::invalid_argument(format!("Not a cheque amount: {amount}")));
    };

    let mut parts = Vec::new();
    if rupees > 0 {
        parts.push(whole(rupees));
    }
    if cents > 0 {
        parts.push(format!("Cents {}", below_thousand(cents)));
    }
    let words = if parts.is_empty() {
        "Zero".to_owned()
    } else {
        parts.join(" and ")
    };

    Ok(format!("{words} Only"))
}

/// `/^\d{1,12}(\.\d{1,2})?$/`, where PHP's `$` also allows one line break at the end.
fn parse(amount: &str) -> Option<(u64, u64)> {
    let amount = amount.strip_suffix('\n').unwrap_or(amount);
    let digits =
        |text: &str, max: usize| (1..=max).contains(&text.len()) && text.bytes().all(|byte| byte.is_ascii_digit());
    let (rupees, cents) = match amount.split_once('.') {
        Some((rupees, cents)) if digits(cents, 2) => (rupees, format!("{cents:0<2}")),
        Some(_) => return None,
        None => (amount, "0".to_owned()),
    };
    if !digits(rupees, 12) {
        return None;
    }

    Some((rupees.parse().ok()?, cents.parse().ok()?))
}

fn whole(mut number: u64) -> String {
    let mut words = Vec::new();
    for (size, name) in SCALES {
        let count = number / size;
        number %= size;
        if count > 0 {
            words.push(format!("{} {name}", below_thousand(count)).trim().to_owned());
        }
    }

    words.join(" ")
}

fn below_thousand(mut number: u64) -> String {
    let mut words = Vec::new();
    if number >= 100 {
        words.push(format!("{} Hundred", UNITS[(number / 100) as usize]));
        number %= 100;
    }
    if number >= 20 {
        words.push(TENS[(number / 10) as usize].to_owned());
        number %= 10;
    }
    if number > 0 {
        words.push(UNITS[number as usize].to_owned());
    }

    words.join(" ")
}
