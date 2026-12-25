//! Who may give a discount on an order. Someone without the permission can still save an order that
//! already has one, as long as they leave it alone.

use std::collections::BTreeMap;

use serde_json::Value;

use super::{items_of, refuse};
use crate::models::sales::SalesOrder;
use crate::support::json::truthy;
use crate::support::{mixed, php};
use crate::tenancy::context;

/// The type as it was sent or saved, and the value.
#[derive(Clone, Debug, Default, PartialEq)]
struct Discount {
    kind: Value,
    value: f64,
}

impl Discount {
    fn sent(data: &Value) -> Self {
        Self {
            kind: data["discount_type"].clone(),
            value: php::round(mixed::float(&data["discount_value"]), 2),
        }
    }

    fn is_empty(&self) -> bool {
        self.kind.is_null() && self.value == 0.0
    }
}

pub async fn assert_allowed(header: &Value, lines: &[Value]) -> laravel::Result<()> {
    if may_discount().await? {
        return Ok(());
    }

    let has_value = |data: &Value| mixed::float(&data["discount_value"]) > 0.0;
    if (!header["discount_type"].is_null() && has_value(header)) || lines.iter().any(has_value) {
        return refuse("You do not have permission to apply a discount to a sales order.");
    }

    Ok(())
}

/// Whether the discounts that were sent may be saved. Without the permission they may not
/// (`false`), and one that differs from what the order has is refused.
pub async fn assert_edits_allowed(order: &SalesOrder, header: &Value, lines: &[Value]) -> laravel::Result<bool> {
    if may_discount().await? {
        return Ok(true);
    }

    let sent = Discount::sent(header);
    let saved = Discount {
        kind: order.discount_type.clone().into(),
        value: php::round(php::float(order.discount_value.clone()), 2),
    };
    if !sent.is_empty() && sent != saved {
        return refuse("You do not have permission to change this order's discount.");
    }

    let saved = saved_lines(order).await?;
    for line in lines {
        let sent = Discount::sent(line);
        if !sent.is_empty() && sent != saved.get(&goods_of(line)).cloned().unwrap_or_default() {
            return refuse("You do not have permission to change this order's line discounts.");
        }
    }

    Ok(false)
}

/// Puts the saved discounts back on the lines, for someone who can't change them.
pub async fn keep_saved(order: &SalesOrder, lines: &mut [Value]) -> laravel::Result<()> {
    let saved = saved_lines(order).await?;
    for line in lines {
        if line.get("discount_type").is_none() && line.get("discount_value").is_none() {
            continue;
        }
        if let Some(discount) = saved.get(&goods_of(line)) {
            line["discount_type"] = discount.kind.clone();
            line["discount_value"] = discount.value.into();
        }
    }

    Ok(())
}

async fn may_discount() -> laravel::Result<bool> {
    match context::current().user() {
        Some(user) => user.has_permission_to("isms_sales_orders.discount").await,
        None => Ok(false),
    }
}

async fn saved_lines(order: &SalesOrder) -> laravel::Result<BTreeMap<String, Discount>> {
    let items = items_of(order).await?;

    Ok(items
        .into_iter()
        .map(|item| {
            let product_id = item.product_id.unwrap_or_default() as i64;
            let goods = goods(item.is_custom, item.is_unlisted, product_id, &item.product_name);
            let discount = Discount {
                kind: item.discount_type.into(),
                value: php::round(php::float(item.discount_value), 2),
            };

            (goods, discount)
        })
        .collect())
}

fn goods_of(line: &Value) -> String {
    goods(
        truthy(&line["is_custom"]),
        truthy(&line["is_unlisted"]),
        mixed::float(&line["product_id"]) as i64,
        &mixed::text(&line["product_name"]),
    )
}

/// What a line is recognised by after an edit. All custom lines count as one.
fn goods(is_custom: bool, is_unlisted: bool, product_id: i64, name: &str) -> String {
    if is_custom {
        "custom".into()
    } else if is_unlisted {
        format!("u:{}", php::trim(name).to_lowercase())
    } else {
        format!("p{product_id}")
    }
}
