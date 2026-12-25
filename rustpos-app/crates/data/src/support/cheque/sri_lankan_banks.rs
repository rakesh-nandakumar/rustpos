//! `App\Support\Cheque\SriLankanBanks`: every licensed bank in Sri Lanka, and where each one's
//! cheque wants its date, payee, words and figures.
//!
//! All cheques follow the same standard (7 x 3.5 inches), but each bank places the parts a few
//! millimetres differently. An account keeps its own nudges on top of these. The tables were copied
//! from the PHP class by a script.

use serde_json::{Map, Value, json};

use crate::support::php;

pub const WIDTH: f64 = 177.8;
pub const HEIGHT: f64 = 88.9;

/// An account at a bank that isn't listed. Its name is typed in.
pub const OTHER: &str = "other";

const COMMERCIAL: &str = "Licensed commercial banks";
const SPECIALISED: &str = "Licensed specialised banks";

/// Millimetres from the leaf's top left corner:
/// `date` is the centre of the first box, the step to the next, and the height; `payee` is where
/// the line starts and ends, and its height; `words` is the start of line one, the start of lines
/// two and three, where they end, and the heights of the first and third; `amount` is the left,
/// top, right and bottom of the box. `century` says that the `20` of the year is printed already.
struct Leaf {
    date: [f64; 3],
    payee: [f64; 3],
    words: [f64; 5],
    amount: [f64; 4],
    century: bool,
}

/// Key, name, short name, clearing code, and whether it is a specialised bank.
const BANKS: &[(&str, &str, &str, Option<&str>, bool)] = &[
    ("amana", "Amana Bank PLC", "Amana Bank", Some("7463"), false),
    ("boc", "Bank of Ceylon", "BOC", Some("7010"), false),
    (
        "bank_of_china",
        "Bank of China Ltd",
        "Bank of China",
        Some("7700"),
        false,
    ),
    ("cargills", "Cargills Bank PLC", "Cargills Bank", Some("7481"), false),
    ("citibank", "Citibank, N.A.", "Citibank", Some("7047"), false),
    (
        "commercial",
        "Commercial Bank of Ceylon PLC",
        "Commercial Bank",
        Some("7056"),
        false,
    ),
    ("deutsche", "Deutsche Bank AG", "Deutsche Bank", Some("7205"), false),
    ("dfcc", "DFCC Bank PLC", "DFCC Bank", Some("7454"), false),
    ("habib", "Habib Bank Ltd", "Habib Bank", Some("7074"), false),
    ("hnb", "Hatton National Bank PLC", "HNB", Some("7083"), false),
    ("indian_bank", "Indian Bank", "Indian Bank", Some("7108"), false),
    (
        "indian_overseas",
        "Indian Overseas Bank",
        "Indian Overseas Bank",
        Some("7117"),
        false,
    ),
    ("mcb", "MCB Bank Ltd", "MCB Bank", Some("7269"), false),
    ("ndb", "National Development Bank PLC", "NDB Bank", Some("7214"), false),
    (
        "ntb",
        "Nations Trust Bank PLC",
        "Nations Trust Bank",
        Some("7162"),
        false,
    ),
    (
        "pan_asia",
        "Pan Asia Banking Corporation PLC",
        "Pan Asia Bank",
        Some("7311"),
        false,
    ),
    ("peoples", "People's Bank", "People's Bank", Some("7135"), false),
    ("public", "Public Bank Berhad", "Public Bank", Some("7296"), false),
    ("sampath", "Sampath Bank PLC", "Sampath Bank", Some("7278"), false),
    ("seylan", "Seylan Bank PLC", "Seylan Bank", Some("7287"), false),
    (
        "standard_chartered",
        "Standard Chartered Bank",
        "Standard Chartered",
        Some("7038"),
        false,
    ),
    ("sbi", "State Bank of India", "State Bank of India", Some("7144"), false),
    (
        "hsbc",
        "The Hongkong & Shanghai Banking Corporation Ltd",
        "HSBC",
        Some("7092"),
        false,
    ),
    ("union", "Union Bank of Colombo PLC", "Union Bank", Some("7302"), false),
    (
        "hdfc",
        "Housing Development Finance Corporation Bank of Sri Lanka",
        "HDFC Bank",
        Some("7737"),
        true,
    ),
    ("nsb", "National Savings Bank", "NSB", Some("7719"), true),
    ("rdb", "Pradeshiya Sanwardhana Bank", "RDB", Some("7755"), true),
    ("sanasa", "SANASA Development Bank PLC", "SDB Bank", Some("7728"), true),
    (
        "slsb",
        "Sri Lanka Savings Bank Ltd",
        "Sri Lanka Savings Bank",
        None,
        true,
    ),
    ("smib", "State Mortgage and Investment Bank", "SMIB", Some("7764"), true),
];

/// The middle of the leaves that were measured, for a bank whose own leaf was not.
const STANDARD: Leaf = Leaf {
    date: [122.7, 6.36, 10.2],
    payee: [12.5, 170.4, 26.0],
    words: [17.4, 7.5, 108.3, 36.2, 51.4],
    amount: [118.4, 33.5, 170.5, 46.3],
    century: false,
};

const LAYOUTS: &[(&str, Leaf)] = &[
    (
        "amana",
        Leaf {
            date: [123.3, 6.34, 11.3],
            payee: [12.1, 170.7, 26.7],
            words: [16.1, 7.4, 107.4, 37.3, 52.6],
            amount: [118.7, 34.4, 170.9, 47.3],
            century: false,
        },
    ),
    (
        "boc",
        Leaf {
            date: [122.4, 6.29, 9.9],
            payee: [11.5, 170.0, 26.1],
            words: [17.4, 7.1, 109.1, 36.4, 51.4],
            amount: [118.0, 33.1, 170.0, 46.0],
            century: true,
        },
    ),
    (
        "cargills",
        Leaf {
            date: [123.0, 6.37, 10.3],
            payee: [10.3, 170.6, 26.0],
            words: [14.3, 5.3, 108.7, 36.0, 51.4],
            amount: [118.4, 33.6, 170.7, 46.3],
            century: true,
        },
    ),
    (
        "citibank",
        Leaf {
            date: [122.7, 6.34, 10.8],
            payee: [12.6, 170.4, 26.3],
            words: [16.9, 7.1, 108.3, 36.5, 51.8],
            amount: [118.4, 34.0, 170.6, 46.7],
            century: true,
        },
    ),
    (
        "commercial",
        Leaf {
            date: [122.4, 6.37, 10.1],
            payee: [10.3, 170.4, 25.6],
            words: [14.6, 4.7, 109.4, 35.9, 51.1],
            amount: [118.0, 33.1, 170.4, 45.9],
            century: true,
        },
    ),
    (
        "dfcc",
        Leaf {
            date: [123.9, 6.39, 11.0],
            payee: [13.6, 172.0, 26.7],
            words: [17.1, 7.9, 109.1, 37.0, 52.0],
            amount: [119.4, 34.1, 172.1, 46.7],
            century: true,
        },
    ),
    (
        "hnb",
        Leaf {
            date: [122.7, 6.34, 9.9],
            payee: [11.1, 170.4, 25.6],
            words: [16.0, 6.6, 108.1, 35.8, 51.1],
            amount: [118.1, 33.2, 170.6, 46.0],
            century: false,
        },
    ),
    (
        "hsbc",
        Leaf {
            date: [123.9, 6.36, 10.1],
            payee: [13.9, 171.9, 25.7],
            words: [23.6, 8.9, 109.6, 35.9, 51.1],
            amount: [119.7, 33.1, 172.0, 45.7],
            century: true,
        },
    ),
    (
        "ndb",
        Leaf {
            date: [122.4, 6.39, 9.4],
            payee: [11.4, 170.1, 25.0],
            words: [17.1, 7.9, 108.1, 35.3, 50.3],
            amount: [118.1, 32.4, 170.0, 45.1],
            century: true,
        },
    ),
    (
        "ntb",
        Leaf {
            date: [122.6, 6.3, 11.0],
            payee: [10.7, 170.0, 26.9],
            words: [13.9, 4.7, 107.0, 37.3, 52.1],
            amount: [117.7, 34.4, 170.0, 47.1],
            century: true,
        },
    ),
    (
        "pan_asia",
        Leaf {
            date: [123.4, 6.37, 9.1],
            payee: [14.6, 171.7, 24.6],
            words: [14.6, 14.6, 110.3, 35.0, 50.4],
            amount: [119.3, 32.1, 171.3, 45.0],
            century: true,
        },
    ),
    (
        "peoples",
        Leaf {
            date: [122.3, 6.37, 10.1],
            payee: [11.1, 170.3, 25.9],
            words: [17.4, 7.1, 108.9, 36.3, 51.6],
            amount: [117.9, 33.6, 169.9, 46.1],
            century: false,
        },
    ),
    (
        "public",
        Leaf {
            date: [121.9, 6.4, 7.6],
            payee: [11.1, 169.9, 26.4],
            words: [17.1, 6.6, 107.3, 36.7, 51.9],
            amount: [117.7, 34.6, 170.0, 47.0],
            century: false,
        },
    ),
    (
        "sampath",
        Leaf {
            date: [123.3, 6.26, 10.9],
            payee: [12.9, 170.7, 26.5],
            words: [16.9, 8.1, 108.9, 36.8, 51.6],
            amount: [118.9, 34.1, 170.9, 46.8],
            century: true,
        },
    ),
    (
        "seylan",
        Leaf {
            date: [122.6, 6.36, 9.0],
            payee: [11.1, 170.7, 24.7],
            words: [16.1, 6.4, 108.0, 34.9, 50.3],
            amount: [118.6, 32.3, 171.1, 45.1],
            century: true,
        },
    ),
    (
        "standard_chartered",
        Leaf {
            date: [122.4, 6.35, 9.9],
            payee: [11.7, 170.3, 25.6],
            words: [18.1, 6.7, 107.9, 35.9, 51.0],
            amount: [117.9, 32.9, 170.6, 45.7],
            century: false,
        },
    ),
    (
        "union",
        Leaf {
            date: [123.7, 6.2, 14.3],
            payee: [15.3, 170.7, 31.1],
            words: [20.0, 11.1, 111.0, 42.6, 59.6],
            amount: [119.7, 39.4, 170.6, 53.4],
            century: false,
        },
    ),
];

pub fn exists(key: Option<&str>) -> bool {
    key == Some(OTHER) || bank(key.unwrap_or("")).is_some()
}

pub fn name(key: &str) -> &'static str {
    bank(key).map_or("Other bank", |bank| bank.1)
}

pub fn short_name(key: &str) -> &'static str {
    bank(key).map_or("Other bank", |bank| bank.2)
}

/// The bank's code for clearing cheques.
pub fn code(key: &str) -> Option<&'static str> {
    bank(key).and_then(|bank| bank.3)
}

/// Whether this bank's own leaf was measured. The others use the standard one.
pub fn is_measured(key: &str) -> bool {
    LAYOUTS.iter().any(|(measured, _)| *measured == key)
}

pub fn keys() -> Vec<&'static str> {
    BANKS.iter().map(|bank| bank.0).chain([OTHER]).collect()
}

/// A select's options, grouped the way the Central Bank lists them.
pub fn grouped_options() -> Vec<(&'static str, Vec<(&'static str, String)>)> {
    let group = |is_specialised: bool| {
        BANKS
            .iter()
            .filter(|bank| bank.4 == is_specialised)
            .map(|(key, name, _, code, _)| {
                let label = code.map_or_else(|| (*name).to_owned(), |code| format!("{name} ({code})"));

                (*key, label)
            })
            .collect()
    };

    vec![
        (COMMERCIAL, group(false)),
        (SPECIALISED, group(true)),
        ("Not listed", vec![(OTHER, "Other bank (type its name)".to_owned())]),
    ]
}

/// Whether this bank's leaf has the `20` of the year printed in its boxes: `layout($key)['century']`.
pub fn has_century_printed(key: &str) -> bool {
    leaf(key).century
}

pub fn layout(key: &str) -> Value {
    let Leaf {
        date,
        payee,
        words,
        amount,
        century,
    } = leaf(key);

    json!({
        "date": { "x": date[0], "step": date[1], "y": date[2] },
        "payee": { "x": payee[0], "right": payee[1], "rule": payee[2] },
        "words": {
            "x": words[0],
            "x2": words[1],
            "right": words[2],
            "rule": words[3],
            "step": php::round((words[4] - words[3]) / 2.0, 3),
        },
        "amount": { "left": amount[0], "top": amount[1], "right": amount[2], "bottom": amount[3] },
        "century": century,
    })
}

/// The whole list in the shape that the Write Cheque page reads.
pub fn for_browser() -> Map<String, Value> {
    keys()
        .into_iter()
        .map(|key| {
            let bank = json!({
                "name": name(key),
                "short": short_name(key),
                "code": code(key),
                "measured": is_measured(key),
                "layout": layout(key),
            });

            (key.to_owned(), bank)
        })
        .collect()
}

fn bank(key: &str) -> Option<&'static (&'static str, &'static str, &'static str, Option<&'static str>, bool)> {
    BANKS.iter().find(|bank| bank.0 == key)
}

fn leaf(key: &str) -> &'static Leaf {
    LAYOUTS
        .iter()
        .find(|(measured, _)| *measured == key)
        .map_or(&STANDARD, |(_, leaf)| leaf)
}
