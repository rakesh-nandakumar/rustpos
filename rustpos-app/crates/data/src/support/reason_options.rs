//! `App\Support\ReasonOptions`: the reasons to pick from wherever a user must say why.
//!
//! Each list ends with "Other", which asks for a typed detail. The pick and the detail are stored
//! together in one text column: [`combine`] joins them and [`split`] takes them apart.

use super::php;

pub const OTHER: &str = "other";

/// Stored keys and their labels.
pub type Options = [(&'static str, &'static str)];

/// Why the cash counted when a till opens or closes differs from what was expected.
pub fn till_variance() -> &'static Options {
    &[
        ("cash_shortage", "Cash Missing / Shortage"),
        ("cash_overage", "Cash Overage / Extra Cash"),
        ("counting_difference", "Counting Difference"),
        ("owner_withdrawal", "Owner / Cash Withdrawal"),
        ("owner_deposit", "Owner Deposit / Float Top-Up"),
        ("petty_cash", "Petty Cash Expense"),
        ("banking", "Banked / Deposited Difference"),
        ("float_correction", "Opening Float Correction"),
        (OTHER, "Other (specify)"),
    ]
}

/// Why a card machine's settlement differs from what the ledger expected.
pub fn card_machine_variance() -> &'static Options {
    &[
        ("batch_cutoff", "Batch Cut-Off / Timing Difference"),
        ("voided_on_terminal", "Voided or Reversed on the Terminal"),
        ("not_rung_through_pos", "Card Sale Not Rung Through the POS"),
        ("wrong_machine", "Paid on Another Card Machine"),
        ("declined_after_sale", "Declined / Failed After the Sale Was Saved"),
        ("bank_adjustment", "Bank Adjustment"),
        (OTHER, "Other (specify)"),
    ]
}

/// Why a card machine's balance is corrected by hand.
pub fn card_machine_adjustment() -> &'static Options {
    &[
        ("not_rung_through_pos", "Card Sale Not Rung Through the POS"),
        ("voided_on_terminal", "Voided or Reversed on the Terminal"),
        ("wrong_machine", "Recorded on the Wrong Card Machine"),
        ("duplicate_entry", "Duplicate Entry"),
        ("opening_balance", "Unsettled Balance When the Machine Was Set Up"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn credit_note_void() -> &'static Options {
    &[
        ("issued_in_error", "Issued in Error"),
        ("duplicate", "Duplicate Credit Note"),
        ("customer_request", "Customer Request"),
        ("order_cancelled", "Order Cancelled"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn purchase_order_cancel() -> &'static Options {
    &[
        ("supplier_cancelled", "Supplier Cancelled"),
        ("duplicate", "Duplicate Order"),
        ("pricing_issue", "Pricing Issue"),
        ("no_longer_needed", "No Longer Needed"),
        ("supplier_delay", "Supplier Delay"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn sales_order_cancel() -> &'static Options {
    &[
        ("customer_request", "Customer Request"),
        ("duplicate", "Duplicate Order"),
        ("out_of_stock", "Out of Stock"),
        ("payment_issue", "Payment Issue"),
        ("no_longer_needed", "No Longer Needed"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn batch_deactivate() -> &'static Options {
    &[
        ("quality_hold", "Quality Hold"),
        ("expired", "Expired Stock"),
        ("pending_check", "Pending Verification"),
        ("supplier_issue", "Supplier Issue"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn batch_recall() -> &'static Options {
    &[
        ("supplier_alert", "Supplier Alert"),
        ("customer_complaint", "Customer Complaint"),
        ("quality_issue", "Quality Issue"),
        ("expired", "Expired Stock"),
        ("wrong_labelling", "Wrong Labelling / Packing"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn serial_write_off() -> &'static Options {
    &[
        ("damaged", "Damaged"),
        ("expired", "Expired"),
        ("lost", "Lost"),
        ("stolen", "Stolen"),
        ("faulty", "Faulty / Defective"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn voucher_void() -> &'static Options {
    &[
        ("issued_in_error", "Issued in Error"),
        ("duplicate", "Duplicate Voucher"),
        ("customer_request", "Customer Request"),
        ("fraud_suspected", "Fraud Suspected"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn supplier_return() -> &'static Options {
    &[
        ("defective", "Defective Batch"),
        ("wrong_items", "Wrong Items Delivered"),
        ("excess_stock", "Excess Stock"),
        ("expired", "Expired Goods"),
        ("damaged_transit", "Damaged in Transit"),
        (OTHER, "Other (specify)"),
    ]
}

pub fn is_other(reason: Option<&str>) -> bool {
    reason == Some(OTHER)
}

/// The text to store. A listed reason is stored as its label, "Other" as the typed detail, and a
/// detail without a reason as it is.
pub fn combine(reason: Option<&str>, detail: Option<&str>, options: &Options) -> Option<String> {
    let reason = reason.map(php::trim).filter(|reason| !reason.is_empty());
    let detail = detail.map(php::trim).filter(|detail| !detail.is_empty());
    let Some(reason) = reason else {
        return detail.map(str::to_owned);
    };

    if is_other(Some(reason)) {
        return Some(detail.map_or_else(|| "Other".to_owned(), |detail| format!("Other: {detail}")));
    }
    let label = options
        .iter()
        .find(|(key, _)| *key == reason)
        .map_or(reason, |(_, label)| label);

    Some(detail.map_or_else(|| label.to_owned(), |detail| format!("{label} — {detail}")))
}

/// A stored text as the reason's key and the detail, for an edit form. A text that starts with no
/// label of `options` comes back as a detail alone.
pub fn split(stored: Option<&str>, options: &Options) -> (Option<&'static str>, Option<String>) {
    let Some(stored) = stored.map(php::trim).filter(|stored| !stored.is_empty()) else {
        return (None, None);
    };
    let detail = |detail: &str| Some(php::trim(detail).to_owned()).filter(|detail| !detail.is_empty());

    for (key, label) in options.iter().filter(|(key, _)| *key != OTHER) {
        if stored == *label {
            return (Some(key), None);
        }
        if let Some(rest) = stored.strip_prefix(label).and_then(|rest| rest.strip_prefix(" — ")) {
            return (Some(key), detail(rest));
        }
    }
    if stored == "Other" {
        return (Some(OTHER), None);
    }
    if let Some(rest) = stored.strip_prefix("Other: ") {
        return (Some(OTHER), detail(rest));
    }

    (None, Some(stored.to_owned()))
}
