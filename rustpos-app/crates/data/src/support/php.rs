//! PHP 8.2's numbers, bit for bit. Point-filament calculates money in floats and rounds with
//! `round()`, so ported code does the same: a "cleaner" decimal calculation gives other cents.
//!
//! `tests/php_numbers.rs` compares every function here with PHP itself.

use laravel::numeric::Decimal;

/// `round($value, $places)`.
pub fn round(value: f64, places: i32) -> f64 {
    if !value.is_finite() || value == 0.0 {
        return value;
    }

    let scale = pow10(places.abs());
    let digits = 14 - value.abs().log10().floor() as i32;
    let scaled = if digits > places && digits - 15 < places {
        // PHP first rounds to the 15 digits a float can hold, so 1.005 rounds to 1.01.
        let digits = digits.max(-60);
        let rounded = round_half_up(if digits >= 0 {
            value * pow10(digits)
        } else {
            value / pow10(-digits)
        });

        rounded / pow10((places - digits).max(-60).abs())
    } else {
        let scaled = if places >= 0 { value * scale } else { value / scale };
        if scaled.abs() >= 1e15 {
            return value;
        }
        scaled
    };
    let rounded = round_half_up(scaled);

    if places > 0 { rounded / scale } else { rounded * scale }
}

fn round_half_up(value: f64) -> f64 {
    if value >= 0.0 {
        (value + 0.5).floor()
    } else {
        (value - 0.5).ceil()
    }
}

/// PHP's `php_intpow10`: exact up to 10^22.
fn pow10(power: i32) -> f64 {
    const POWERS: [f64; 23] = [
        1e0, 1e1, 1e2, 1e3, 1e4, 1e5, 1e6, 1e7, 1e8, 1e9, 1e10, 1e11, 1e12, 1e13, 1e14, 1e15, 1e16, 1e17, 1e18, 1e19,
        1e20, 1e21, 1e22,
    ];

    usize::try_from(power)
        .ok()
        .and_then(|power| POWERS.get(power).copied())
        .unwrap_or_else(|| 10f64.powi(power))
}

/// `number_format($value, $decimals)`.
pub fn number_format(value: f64, decimals: usize) -> String {
    number_format_with(value, decimals, ".", ",")
}

/// `number_format($value, $decimals, $point, $thousands)`.
pub fn number_format_with(value: f64, decimals: usize, point: &str, thousands: &str) -> String {
    let text = format!("{:.decimals$}", round(value, decimals as i32).abs());
    let (whole, fraction) = text.split_once('.').unwrap_or((&text, ""));
    let mut out = String::new();
    if value < 0.0 && text.bytes().any(|byte| byte.is_ascii_digit() && byte != b'0') {
        out.push('-');
    }
    for (index, digit) in whole.chars().enumerate() {
        if index > 0 && (whole.len() - index).is_multiple_of(3) {
            out.push_str(thousands);
        }
        out.push(digit);
    }
    if decimals > 0 {
        out.push_str(point);
        out.push_str(fraction);
    }

    out
}

/// `(string) $value`: 14 significant digits (`precision = 14`). PHP binds a float to a query
/// in this form too.
pub fn float_to_string(value: f64) -> String {
    gcvt(&format!("{value:.13e}"), 14, 'E', value)
}

/// The float in `json_encode($value)`: the shortest digits that read back as the same float.
pub fn float_repr(value: f64) -> String {
    let shortest = format!("{value:e}");

    gcvt(&halfway_to_even(&shortest, value).unwrap_or(shortest), 17, 'e', value)
}

/// When a float is exactly halfway between two shortest forms, PHP picks the even one and Rust
/// the larger. That needs a number above 2^49 with a fraction.
fn halfway_to_even(shortest: &str, value: f64) -> Option<String> {
    let (mantissa, power) = shortest.split_once('e')?;
    let last = mantissa.chars().next_back()?.to_digit(10)?;
    if last % 2 == 0 {
        return None;
    }
    let places = mantissa.split_once('.')?.1.len();
    let exact = format!("{value:.*e}", places + 25);
    let lower = format!("{}{}e{power}", &mantissa[..mantissa.len() - 1], last - 1);
    let rest = exact.split_once('e')?.0.strip_prefix(&lower[..mantissa.len()])?;
    let halfway = rest.strip_prefix('5')?.bytes().all(|digit| digit == b'0');

    (halfway && lower.parse() == Ok(value)).then_some(lower)
}

/// PHP's `php_gcvt`, from Rust's scientific notation of the digits to print.
fn gcvt(scientific: &str, precision: i32, exponent: char, value: f64) -> String {
    if value.is_nan() {
        return "NAN".into();
    }
    if value.is_infinite() {
        return if value > 0.0 { "INF" } else { "-INF" }.into();
    }

    let (mantissa, power) = scientific.split_once('e').expect("`{:e}` writes an exponent");
    let power: i32 = power.parse().expect("`{:e}` writes a decimal exponent");
    let (sign, mantissa) = mantissa.strip_prefix('-').map_or(("", mantissa), |rest| ("-", rest));
    let digits = mantissa.replace('.', "");
    let digits = match digits.trim_end_matches('0') {
        "" => return format!("{sign}0"),
        digits => digits,
    };

    let point = power + 1;
    let body = if point < -3 || point > precision {
        let (first, rest) = digits.split_at(1);
        let rest = if rest.is_empty() { "0" } else { rest };
        let direction = if power < 0 { '-' } else { '+' };
        format!("{first}.{rest}{exponent}{direction}{}", power.abs())
    } else if point <= 0 {
        format!("0.{}{digits}", "0".repeat(point.unsigned_abs() as usize))
    } else if digits.len() <= point as usize {
        format!("{digits}{}", "0".repeat(point as usize - digits.len()))
    } else {
        let (whole, fraction) = digits.split_at(point as usize);
        format!("{whole}.{fraction}")
    };

    format!("{sign}{body}")
}

/// `(float) $decimal`, for a decimal column read into a calculation.
pub fn float(decimal: Decimal) -> f64 {
    decimal.to_string().parse().expect("a decimal is a valid float")
}

/// A calculated float for a decimal column. The database gets the same digits as from PHP and
/// rounds them to the column's scale itself.
pub fn decimal(value: f64) -> laravel::Result<Decimal> {
    let text = float_to_string(value);

    plain(&text)
        .parse()
        .map_err(|_| laravel::Error::msg(format!("{text} doesn't fit a decimal column")))
}

/// `1.5E+15` written out in full.
fn plain(text: &str) -> String {
    let Some((mantissa, exponent)) = text.split_once('E') else {
        return text.to_owned();
    };
    let exponent: i32 = exponent.parse().expect("PHP writes a whole exponent");
    let (sign, mantissa) = mantissa.strip_prefix('-').map_or(("", mantissa), |rest| ("-", rest));
    let (whole, fraction) = mantissa.split_once('.').unwrap_or((mantissa, ""));
    let digits = format!("{whole}{fraction}");
    let point = whole.len() as i32 + exponent;

    if point <= 0 {
        format!("{sign}0.{}{digits}", "0".repeat(point.unsigned_abs() as usize))
    } else if point as usize >= digits.len() {
        format!("{sign}{digits}{}", "0".repeat(point as usize - digits.len()))
    } else {
        let (whole, fraction) = digits.split_at(point as usize);
        format!("{sign}{whole}.{fraction}")
    }
}

/// `(int) $text`: the leading number, or 0.
pub fn int(text: &str) -> i64 {
    let value = float_prefix(text);

    if value.is_finite() { value as i64 } else { 0 }
}

/// `(float) $text`: the leading number, or 0.
pub fn float_from_str(text: &str) -> f64 {
    float_prefix(text)
}

fn float_prefix(text: &str) -> f64 {
    let text = text.trim_start_matches([' ', '\t', '\n', '\r', '\u{b}', '\u{c}']);
    let bytes = text.as_bytes();
    let digits = |from: usize| bytes[from..].iter().take_while(|byte| byte.is_ascii_digit()).count();

    let mut end = usize::from(matches!(bytes.first(), Some(b'+' | b'-')));
    let whole = digits(end);
    end += whole;
    let mut fraction = 0;
    if bytes.get(end) == Some(&b'.') {
        fraction = digits(end + 1);
        if whole + fraction > 0 {
            end += 1 + fraction;
        }
    }
    if whole + fraction == 0 {
        return 0.0;
    }
    if matches!(bytes.get(end), Some(b'e' | b'E')) {
        let sign = usize::from(matches!(bytes.get(end + 1), Some(b'+' | b'-')));
        let power = digits(end + 1 + sign);
        if power > 0 {
            end += 1 + sign + power;
        }
    }

    text[..end].trim_end_matches('.').parse().unwrap_or(0.0)
}

/// `is_numeric($text)`.
pub fn is_numeric(text: &str) -> bool {
    let text = text.trim_matches([' ', '\t', '\n', '\r', '\u{b}', '\u{c}']);
    let unsigned = text.strip_prefix(['+', '-']).unwrap_or(text);

    unsigned.starts_with(|first: char| first.is_ascii_digit() || first == '.')
        && unsigned
            .bytes()
            .all(|byte| byte.is_ascii_digit() || matches!(byte, b'.' | b'e' | b'E' | b'+' | b'-'))
        && text.parse::<f64>().is_ok()
}

/// `trim($text)`.
pub fn trim(text: &str) -> &str {
    text.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
}

/// Laravel's `blank($text)` for a string: null, empty, or only whitespace.
pub fn blank(text: Option<&str>) -> bool {
    text.is_none_or(|text| text.trim().is_empty())
}

/// Laravel's `filled($text)` for a string.
pub fn filled(text: Option<&str>) -> bool {
    !blank(text)
}

/// PHP's `empty($text)` for a string: null, `''` and `'0'`.
pub fn empty(text: Option<&str>) -> bool {
    text.is_none_or(|text| text.is_empty() || text == "0")
}
