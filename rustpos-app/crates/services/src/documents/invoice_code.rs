//! Port of `App\Support\Invoice\InvoiceCode`: what a printed barcode carries, and how a scanned
//! code is read back into a sale's numbers.

const INVOICE_NUMBER: &str = "invoice_number";
const OFFLINE_REFERENCE: &str = "offline_reference";

fn trim(text: &str) -> &str {
    text.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
}

fn digits(text: &str) -> bool {
    !text.is_empty() && text.bytes().all(|byte| byte.is_ascii_digit())
}

/// The digits of a number with its T or I, `/^[TI](\d+)$/i`.
fn lettered(text: &str) -> Option<&str> {
    text.strip_prefix(['T', 'I', 't', 'i']).filter(|rest| digits(rest))
}

/// The digits an invoice or bill number's barcode carries: the number without its T or I.
pub fn barcode(number: Option<&str>) -> String {
    let number = trim(number.unwrap_or_default());

    lettered(number).unwrap_or(number).to_owned()
}

/// The numbers a scanned or typed code may be, most likely first, as `(column, value)`.
pub fn candidates(code: Option<&str>) -> Vec<(String, String)> {
    let code = trim(code.unwrap_or_default());
    if code.is_empty() {
        return Vec::new();
    }

    let mut tries = vec![(INVOICE_NUMBER, code.to_owned()), (OFFLINE_REFERENCE, code.to_owned())];
    if digits(code) {
        let invoice = (INVOICE_NUMBER, format!("I{code}"));
        let bill = (OFFLINE_REFERENCE, format!("T{code}"));
        tries.extend(if code.len() <= 10 {
            [invoice, bill]
        } else {
            [bill, invoice]
        });
    } else if let Some(number) = lettered(code) {
        tries.push((INVOICE_NUMBER, format!("I{number}")));
        tries.push((OFFLINE_REFERENCE, format!("T{number}")));
    }

    let mut unique: Vec<(String, String)> = Vec::new();
    for (column, value) in tries {
        if !unique
            .iter()
            .any(|(known, known_value)| known == column && *known_value == value)
        {
            unique.push((column.to_owned(), value));
        }
    }

    unique
}

/// Every value a code may be in one of the two columns, for a `whereIn`.
pub fn values_for(code: Option<&str>, column: &str) -> Vec<String> {
    let mut values: Vec<String> = Vec::new();
    for (found, value) in candidates(code) {
        if found == column && !values.contains(&value) {
            values.push(value);
        }
    }

    values
}
