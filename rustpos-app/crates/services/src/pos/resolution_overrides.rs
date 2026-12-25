//! `App\Services\Pos\ResolutionOverrides`: what a manager may waive or choose when posting a sale
//! that the till made earlier and the server refused.

use std::collections::BTreeMap;

use serde::Serialize;
use serde_json::{Value, json};

/// Each field lifts one rule for one sale. An ordinary checkout has none of them.
#[derive(Clone, Debug, Default, PartialEq, Serialize)]
pub struct ResolutionOverrides {
    /// Sells from the chosen lots, even when one isn't the next to sell.
    pub allow_any_lot: bool,
    /// The lot to sell a line from, by the line's place in the cart.
    pub lot_by_line: BTreeMap<usize, u64>,
    /// The serials to sell on a line, by the line's place in the cart.
    pub serials_by_line: BTreeMap<usize, Vec<u64>>,
    /// The customer paid what the receipt said, so the invoice has to come to that.
    pub honour_receipt_total: bool,
    /// The cashier gave a discount that they weren't allowed to give, and the manager approves it.
    pub skip_discount_permissions: bool,
    /// The shift is closed, so the sale's cash stays out of its drawer.
    pub detach_from_shift: bool,
    /// The voucher isn't valid any more. The sale is posted without it.
    pub drop_vouchers: bool,
    /// The customer doesn't have the points any more. The sale is posted without them.
    pub drop_points: bool,
    /// The credit doesn't cover what the receipt says any more. The rest is owed on the account.
    pub leave_balance_on_account: bool,
    /// The customer may go over their credit limit for this sale.
    pub allow_over_credit_limit: bool,
    /// With `honour_receipt_total`, the most that the receipt may be below the system's total, as a
    /// part of it. `None` accepts any difference.
    pub honour_gap_limit: Option<f64>,
}

impl ResolutionOverrides {
    /// PHP's `toArray()`, for the sale's record of how it was posted.
    pub fn to_json(&self) -> Value {
        let mut fields = json!(self);
        fields["lot_by_line"] = by_line(&self.lot_by_line);
        fields["serials_by_line"] = by_line(&self.serials_by_line);

        fields
    }

    /// Whether a receipt of `expected` may stand when the system's total is `server`. A receipt
    /// for more than the system's total always may.
    pub fn honours_gap(&self, server: f64, expected: f64) -> bool {
        self.honour_receipt_total
            && self
                .honour_gap_limit
                .is_none_or(|limit| expected >= server || server - expected <= limit * server + 0.005)
    }
}

/// PHP writes an array with the keys 0, 1, 2… as a list, and any other as an object.
fn by_line<T: Serialize>(items: &BTreeMap<usize, T>) -> Value {
    if items.keys().copied().eq(0..items.len()) {
        json!(items.values().collect::<Vec<_>>())
    } else {
        json!(items)
    }
}
