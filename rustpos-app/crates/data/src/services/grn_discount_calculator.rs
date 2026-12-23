//! `App\Services\GrnDiscountCalculator`: what a GRN line costs after its discounts and free goods.
//!
//! It's in this crate because the tenant's settings name the free goods methods.

/// Each item's free units lower that item's own cost.
pub const FREE_GOODS_ITEM: &str = "item";

/// The saving from free goods is spread over every unit of the bill.
pub const FREE_GOODS_BILL: &str = "bill";

/// Turns any stored value into one of the two methods.
pub fn free_goods_method(method: Option<&str>) -> &'static str {
    if method == Some(FREE_GOODS_BILL) {
        FREE_GOODS_BILL
    } else {
        FREE_GOODS_ITEM
    }
}
