//! `App\Filament\Resources\CartDiscountResource` and its pages.

use admin::prelude::*;
use laravel::db::col;

use crate::models::lookups::DiscountType;
use crate::models::promotions::CartDiscount;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::{currency_code, selects};
use crate::services::audit_log;
use crate::support::clock;

pub struct CartDiscountResource;

#[async_trait]
impl Resource for CartDiscountResource {
    fn config(&self) -> Config {
        Config {
            model: CartDiscount::PHP_CLASS,
            slug: "cart-discounts",
            label: "cart discount",
            plural_label: "cart discounts",
            module: "isms_cart_discounts",
            record_title: None,
            navigation: Some(Navigation {
                label: "Cart Discounts",
                icon: "heroicon-o-shopping-bag",
                group: Some("Promotions & Loyalty"),
                sort: 35,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListCartDiscounts),
            route("create", "/create", &CreateCartDiscount),
            route("edit", "/{record}/edit", &EditCartDiscount),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("Details")
            .description("A cart discount rewards the whole basket: when the cart total crosses the minimum, the discount is applied automatically at checkout — the cashier does nothing.")
            .schema([
                TextInput::make("name").required().max_length(150).column_span_full(),
                TextInput::make("min_cart_value")
                    .label("Minimum cart value")
                    .required()
                    .numeric()
                    .min_value(0)
                    .prefix("Rs.")
                    .helper_text("The cart must reach at least this much (net subtotal + VAT) before the discount applies.")
                    .column_span(1),
                selects::record_picker::<DiscountType>("discount_type_id", "name")
                    .label("Discount type")
                    .required()
                    .live()
                    .helper_text("Percentage takes a % of the whole cart. Fixed takes the same flat amount off the cart regardless of its size."),
                TextInput::make("discount_value")
                    .label("Discount")
                    .required()
                    .numeric()
                    .min_value(0)
                    .suffix(|cx: Cx| async move { Ok(is_percentage(&cx).await?.then_some("%")) })
                    .helper_text(|cx: Cx| async move {
                        Ok(match is_percentage(&cx).await? {
                            true => "Percentage taken off the whole cart value, e.g. 10 = 10% off the bill.",
                            false => "Flat amount taken off the whole cart (not per unit), e.g. Rs. 100 off the bill.",
                        })
                    }),
                TextInput::make("max_discount_amount")
                    .label("Maximum discount")
                    .numeric()
                    .min_value(0)
                    .prefix("Rs.")
                    .helper_text("Optional ceiling — a percentage rule never takes more than this off a cart.")
                    .placeholder("No limit"),
                Toggle::make("is_active")
                    .default(true)
                    .helper_text("On: this rule is offered to shoppers right now. Off: the rule is paused and does nothing, but its settings are kept for later."),
                DatePicker::make("starts_at").helper_text("Optional. The rule begins on this day; leave blank for no start date."),
                DatePicker::make("ends_at")
                    .rule(|cx: Cx| async move {
                        let (ends, starts) = (cx.state(), cx.get("starts_at"));
                        let before = !ends.blank() && !starts.blank() && ends.text() < starts.text();

                        Ok(before.then(|| "End date must be on or after the start date.".to_owned()))
                    })
                    .helper_text("Optional. The rule stops applying after this day; leave blank for no end date."),
                Textarea::make("description").max_length(1000).column_span_full(),
            ])
            .columns(3)]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&CartDiscountResource, &cx).await })
            .empty_state_heading("No cart discounts yet")
            .empty_state_description("A rule that discounts the whole basket will appear here.")
            .description(table_info_box("Every spend-and-save rule created here is shown in this list, live and paused alike. Rules are only ever created or edited in this screen; they are applied automatically to checkouts that cross the minimum cart value. Search by name, sort by any column, filter by Active, click a row to edit, or delete a rule you no longer need.")?)
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("min_cart_value").label("Min. cart").money(|_: Cx| currency_code()).sortable(),
                TextColumn::make("discountType.name").label("Discount type").placeholder("—"),
                TextColumn::make("discount_value").label("Discount"),
                TextColumn::make("max_discount_amount")
                    .label("Max. discount")
                    .money(|_: Cx| currency_code())
                    .placeholder("—"),
                TextColumn::make("starts_at").date().placeholder("—"),
                TextColumn::make("ends_at").date().placeholder("—"),
                IconColumn::make("is_active").boolean().label("Active"),
            ])
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                SelectFilter::make("validity")
                    .label("Running")
                    .options(pairs([("now", "Running now"), ("upcoming", "Starts later"), ("ended", "Has ended")]))
                    .query(running),
                SelectFilter::make("discount_type_id")
                    .label("Discount type")
                    .relationship("discountType", "name"),
            ])
            .default_sort("name")
            .record_actions([
                EditAction::make(),
                DeleteAction::make().after(|cx: Cx| async move { audit(&cx, "cart_discount.deleted").await }),
            ]))
    }
}

async fn is_percentage(cx: &Cx) -> laravel::Result<bool> {
    let Some(id) = cx.get("discount_type_id").id() else {
        return Ok(false);
    };
    let kind = DiscountType::scoped().await?.find(id).await?;

    Ok(kind.is_some_and(|kind| kind.code == DiscountType::PERCENTAGE))
}

/// The "Running" filter.
async fn running(cx: Cx, query: Builder<CartDiscount>) -> laravel::Result<Builder<CartDiscount>> {
    let now = clock::now();
    let (starts_at, ends_at) = (col("cart_discounts.starts_at"), col("cart_discounts.ends_at"));

    Ok(match cx.data().at("value").text().as_str() {
        "now" => query
            .filter(CartDiscount::is_active.eq(true))
            .filter(starts_at.clone().is_null() | starts_at.le(now))
            .filter(ends_at.clone().is_null() | ends_at.ge(now)),
        "upcoming" => query.filter(starts_at.gt(now)),
        "ended" => query.filter(ends_at.lt(now)),
        _ => query,
    })
}

async fn audit(cx: &Cx, action: &str) -> laravel::Result<()> {
    let rule = cx.record::<CartDiscount>();
    audit_log::record(action, &*rule, json!({ "name": rule.name })).await?;

    Ok(())
}

pub struct ListCartDiscounts;

#[async_trait]
impl Page for ListCartDiscounts {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CartDiscountResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateCartDiscount;

#[async_trait]
impl Page for CreateCartDiscount {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CartDiscountResource)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        audit(cx, "cart_discount.created").await
    }
}

pub struct EditCartDiscount;

#[async_trait]
impl Page for EditCartDiscount {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CartDiscountResource)
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        audit(cx, "cart_discount.updated").await
    }
}
