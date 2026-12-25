//! `support::php` against PHP itself: `migration/tools/php-numbers.php` recorded the fixture.

use data::support::php;

const FIXTURE: &str = include_str!("fixtures/php_numbers.tsv");

fn float(bits: &str) -> f64 {
    f64::from_bits(u64::from_str_radix(bits, 16).expect("the fixture holds hexadecimal bits"))
}

#[test]
fn numbers_match_php() {
    let mut wrong = Vec::new();
    let mut check = |what: &str, input: f64, php: String, rust: String| {
        if php != rust {
            wrong.push(format!("{what} of {input:?}: PHP {php}, Rust {rust}"));
        }
    };
    let show = |value: f64| format!("{value:?}");

    for line in FIXTURE.lines().filter(|line| !line.starts_with('s')) {
        let fields: Vec<_> = line.split('\t').collect();
        let value = float(fields[0]);
        for (index, places) in [0, 1, 2, 3, 4, 6, -2].into_iter().enumerate() {
            let what = format!("round({places})");
            check(
                &what,
                value,
                show(float(fields[index + 1])),
                show(php::round(value, places)),
            );
        }
        if fields[8] != "-" {
            check(
                "number_format(0)",
                value,
                fields[8].into(),
                php::number_format(value, 0),
            );
            check(
                "number_format(2)",
                value,
                fields[9].into(),
                php::number_format(value, 2),
            );
            check(
                "number_format(3)",
                value,
                fields[10].into(),
                php::number_format_with(value, 3, ",", "."),
            );
        }
        check("(string)", value, fields[11].into(), php::float_to_string(value));
        check("json_encode", value, fields[12].into(), php::float_repr(value));
    }

    assert!(
        wrong.is_empty(),
        "{} differ:\n{}",
        wrong.len(),
        wrong[..wrong.len().min(40)].join("\n")
    );
}

#[test]
fn strings_match_php() {
    for line in FIXTURE.lines().filter(|line| line.starts_with('s')) {
        let fields: Vec<_> = line.split('\t').collect();
        let text: String = serde_json::from_str(fields[1]).expect("the fixture holds JSON strings");

        assert_eq!(php::int(&text).to_string(), fields[2], "(int) {text:?}");
        assert_eq!(php::float_from_str(&text), float(fields[3]), "(float) {text:?}");
        assert_eq!(php::is_numeric(&text), fields[4] == "1", "is_numeric({text:?})");
        assert_eq!(php::empty(Some(&text)), fields[5] == "1", "empty({text:?})");
    }
}

#[test]
fn a_float_for_a_decimal_column_is_written_out() {
    for (value, text) in [
        (1234.5, "1234.5"),
        (1e15, "1000000000000000"),
        (-2.5e-7, "-0.00000025"),
        (0.1 + 0.2, "0.3"),
    ] {
        assert_eq!(php::decimal(value).expect("it fits").to_string(), text);
    }
}
