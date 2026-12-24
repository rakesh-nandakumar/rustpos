//! `admin::format` against PHP and Filament: `migration/tools/kit/formats.php` wrote the fixture.

use admin::format;
use admin::value::State;
use data::tenancy::CurrentContext;
use laravel::time::tz::TimeZone;
use serde_json::Value;

fn cases(name: &str) -> Vec<Vec<Value>> {
    let fixture: Value = serde_json::from_str(include_str!("fixtures/formats.json")).expect("valid JSON");

    serde_json::from_value(fixture[name].clone()).expect("a list of cases")
}

fn text(value: &Value) -> &str {
    value.as_str().expect("a text")
}

#[test]
fn every_currency_matches_intl() {
    for case in cases("currencies") {
        let code = text(&case[0]);
        assert_eq!(format::money(1234.5, code), text(&case[1]), "{code}");
        assert_eq!(format::money(-1234.5678, code), text(&case[2]), "{code}");
    }
}

#[test]
fn money_rounds_as_intl_does() {
    for case in cases("money") {
        for (code, expected) in ["USD", "LKR", "JPY", "KWD"].into_iter().zip(&case[1..]) {
            assert_eq!(
                format::money(case[0].float(), code),
                text(expected),
                "{code} {}",
                case[0]
            );
        }
    }
}

#[test]
fn numbers_match_intl() {
    for case in cases("numeric") {
        for (places, expected) in [None, Some(0), Some(2), Some(4), Some(6)].into_iter().zip(&case[1..]) {
            assert_eq!(
                format::number(&case[0], places),
                text(expected),
                "{places:?} {}",
                case[0]
            );
        }
    }
}

#[laravel::test]
async fn dates_match_carbon() {
    let context = CurrentContext::console();
    context.set_app_timezone(TimeZone::get("Asia/Colombo").expect("a known timezone"));

    context
        .scope(async {
            for case in cases("dates") {
                let formatted = format::date(text(&case[1]), text(&case[0])).expect("a valid date");
                assert_eq!(formatted, text(&case[2]), "{} as {}", case[0], case[1]);
            }
        })
        .await;
}

#[test]
fn texts_are_cut_as_laravel_does() {
    for case in cases("limits") {
        assert_eq!(
            format::limit(text(&case[0]), case[1].int() as usize),
            text(&case[2]),
            "{case:?}"
        );
    }
    for case in cases("words") {
        assert_eq!(
            format::words(text(&case[0]), case[1].int() as usize),
            text(&case[2]),
            "{case:?}"
        );
    }
}

#[test]
fn labels_come_from_names_as_in_filament() {
    for case in cases("labels") {
        let name = text(&case[0]);
        assert_eq!(format::column_label(name), text(&case[1]), "column {name}");
        assert_eq!(format::label(name), text(&case[2]), "field {name}");
        assert_eq!(format::action_label(name), text(&case[3]), "action {name}");
    }
}
