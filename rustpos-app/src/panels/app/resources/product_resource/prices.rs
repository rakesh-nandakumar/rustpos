//! What a GRN line for the product starts from, and the markup that its selling price follows.

use admin::prelude::*;

use crate::panels::app::support::currency_symbol;
use crate::services::{cost_tracking, price_settings, supplier_pricing};
use crate::support::{json, php};

const MOST: f64 = 9_999_999_999.99;

pub fn markup() -> Component {
    TextInput::make("markup_percentage")
        .label("Markup Percentage")
        .numeric()
        .min_value(0)
        .max_value(100)
        .suffix("%")
        .live_on_blur()
        .after_state_updated(|cx: Cx| async move {
            follow_markup(&cx, None, Some(&cx.old()));

            Ok(())
        })
        .helper_text(|_: Cx| async {
            Ok(match price_settings::cost_calculated().await? {
                true => "Added to the Cost Price to give the Minimum Selling Price: the lowest this can be sold at the till, even with a discount authorization code. Left blank it counts as 0%: the Minimum Selling Price is then the Cost Price.",
                false => "The default markup percentage applied to the cost price to calculate the selling price. Used as a reference when setting prices on GRNs.",
            })
        })
}

/// What the supplier charges, the Final Selling Price, and the most a cashier may take off it. A
/// confirmed GRN moves the first two on to what it was received at; the Maximum Discount changes
/// only here.
pub fn default_prices() -> Component {
    Section::make("Default prices for GRN")
        .description("What a new GRN line for this product starts from. A confirmed GRN replaces the Supplier Price and Final Selling Price with what it was received at; the Max. Discount stays as set here.")
        .column_span_full()
        .columns(2)
        .visible_when(|_: Cx| price_settings::cost_calculated())
        .schema([
            TextInput::make("default_supplier_price")
                .label("Default Supplier Price")
                .numeric()
                .min_value(0)
                .max_value(MOST)
                .prefix(|_: Cx| currency_symbol())
                .live_on_blur()
                .after_state_updated(|cx: Cx| async move {
                    follow_markup(&cx, Some(&cx.old()), None);

                    Ok(())
                })
                .visible_when(|_: Cx| cost_tracking::enabled())
                .helper_text("What the supplier charges per unit, before any discount. With a Markup Percentage set, the Final Selling Price follows it."),
            TextInput::make("default_selling_price")
                .label("Default Selling Price (Final Selling Price)")
                .numeric()
                .min_value(0)
                .max_value(MOST)
                .prefix(|_: Cx| currency_symbol())
                .live_on_blur()
                .helper_text("What the customer is asked to pay. Filled in as Supplier Price + Markup Percentage while you have not typed over it."),
            Select::make("max_discount_type")
                .label("Maximum Discount is")
                .options(pairs([("fixed", "A fixed amount"), ("percentage", "A percentage")]))
                .default("fixed")
                .native_when(false)
                .selectable_placeholder_when(false)
                .live(),
            TextInput::make("max_discount")
                .label("Maximum Discount")
                .numeric()
                .min_value(0)
                .suffix(|cx: Cx| is_percentage(&cx).then_some("%"))
                .prefix(|cx: Cx| async move {
                    match is_percentage(&cx) {
                        true => Ok(None),
                        false => currency_symbol().await.map(Some),
                    }
                })
                .live_on_blur()
                // Blank is "none": a product with a selling price always gets a discount, 0 or more.
                .dehydrate_state_using(|cx: Cx| match cx.state() {
                    state if !state.blank() => state,
                    _ if !cx.get("default_selling_price").blank() => json!(0),
                    _ => Value::Null,
                })
                .rule(|cx: Cx| async move { Ok(refused_discount(&cx).map(str::to_owned)) })
                .helper_text("The most a cashier may take off the Final Selling Price on their own. Blank counts as 0 (no discount without approval)."),
            Placeholder::make("cashier_limit")
                .label("Cashier Discount Limit")
                .content(|cx: Cx| async move {
                    let selling = json::numeric(&cx.get("default_selling_price"));
                    let discount = json::numeric(&cx.get("max_discount")).unwrap_or(0.0);
                    let kind = cx.get("max_discount_type").text();
                    let Some(limit) = supplier_pricing::cashier_limit(selling, Some(discount), Some(&kind)) else {
                        return Ok("Enter a Final Selling Price.".to_owned());
                    };

                    Ok(format!(
                        "{} {} - the lowest price a cashier may give without approval (Final Selling Price - Maximum Discount).",
                        currency_symbol().await?,
                        php::number_format(limit, 2)
                    ))
                })
                .column_span_full(),
        ])
}

fn is_percentage(cx: &Cx) -> bool {
    cx.get("max_discount_type") == "percentage"
}

fn refused_discount(cx: &Cx) -> Option<&'static str> {
    let discount = json::numeric(&cx.state())?;
    if is_percentage(cx) {
        return (discount > 100.0).then_some("A percentage discount cannot be more than 100%.");
    }
    let selling = json::numeric(&cx.get("default_selling_price"))?;

    (discount > selling + 0.0001).then_some("A fixed discount cannot be more than the Final Selling Price.")
}

/// Supplier Price + Markup Percentage. The Final Selling Price follows a change to either, unless it
/// was typed over, which is when it isn't what the values before gave. Without a markup it's never
/// made up.
fn follow_markup(cx: &Cx, old_cost: Option<&Value>, old_markup: Option<&Value>) {
    let price = |cost: &Value, markup: &Value| {
        let (cost, markup) = (json::numeric(cost)?, json::numeric(markup)?);

        Some(php::round(cost * (1.0 + markup / 100.0), 2))
    };
    let cost = cx.get("default_supplier_price");
    let markup = cx.get("markup_percentage");
    let before = price(old_cost.unwrap_or(&cost), old_markup.unwrap_or(&markup));
    let is_untouched = match json::numeric(&cx.get("default_selling_price")) {
        Some(selling) => before.is_some_and(|before| (selling - before).abs() < 0.005),
        None => true,
    };

    if let Some(next) = price(&cost, &markup).filter(|_| is_untouched) {
        cx.set("default_selling_price", next);
    }
}
