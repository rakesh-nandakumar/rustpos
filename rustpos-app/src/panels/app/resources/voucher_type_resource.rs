//! `App\Filament\Resources\VoucherTypeResource` and its page: the kinds of voucher the business issues.

use admin::prelude::*;
use laravel::db::{Condition, col};

use crate::models::lookups::{DiscountType, VoucherType};
use crate::panels::app::concerns::standard_table_defaults;
use crate::panels::app::support::currency_symbol;
use crate::services::audit_log;
use crate::support::php;
use crate::tenancy::context;

pub struct VoucherTypeResource;

#[async_trait]
impl Resource for VoucherTypeResource {
    fn config(&self) -> Config {
        Config {
            model: VoucherType::PHP_CLASS,
            slug: "voucher-types",
            label: "voucher type",
            plural_label: "voucher types",
            module: VoucherType::MODULE,
            record_title: Some("name"),
            navigation: Some(Navigation {
                label: "Voucher Types",
                icon: "heroicon-o-rectangle-stack",
                group: Some("Promotions & Loyalty"),
                sort: 1,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ManageVoucherTypes)]
    }

    /// `canDelete`: the permission, and no voucher of the type issued yet.
    async fn can_delete(&self, record: &Record) -> laravel::Result<bool> {
        let in_use = match record.model::<VoucherType>() {
            Some(voucher_type) => voucher_type.is_in_use().await?,
            None => false,
        };

        Ok(self.can_view_any().await? && self.module_allows("delete").await? && !in_use)
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            type_section(),
            defaults_section(),
            cashing_out_section(),
            settings_section(),
        ]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .description("The kinds of voucher this business issues. Pick a type when creating a voucher (or issuing one at the till) and its defaults are filled in. A type that is in use can only be deactivated.")
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("code").searchable().toggleable(),
                TextColumn::make("is_balance_based")
                    .label("Works as")
                    .format_state_using(|cx: Cx| if cx.state().truthy() { "Balance" } else { "Discount" })
                    .badge()
                    .color(|cx: Cx| if cx.state().truthy() { "info" } else { "success" }),
                TextColumn::make("default_value")
                    .label("Default")
                    .format_state_using(|cx: Cx| async move { describe_default(&cx.record::<VoucherType>()).await }),
                TextColumn::make("validity_days")
                    .label("Valid for")
                    .format_state_using(|cx: Cx| format!("{} days", cx.state().text()))
                    .placeholder("—"),
                TextColumn::make("is_encashable")
                    .label("Cash out")
                    .state(|cx: Cx| async move {
                        let voucher_type = cx.record::<VoucherType>();
                        if !voucher_type.can_encash() {
                            return Ok(Value::Null);
                        }
                        let symbol = currency_symbol().await?;

                        Ok(voucher_type.describe_commission(Some(&symbol)).into())
                    })
                    .placeholder("—")
                    .toggleable(),
                TextColumn::make("vouchers_count").counts("vouchers").label("Vouchers").sortable(),
                IconColumn::make("is_active").label("Active").boolean(),
            ])
            .default_sort("sort_order")
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                TernaryFilter::make("is_encashable").label("Can be cashed out"),
                TernaryFilter::make("is_balance_based").label("Balance-based"),
            ])
            .header_actions([])
            .toolbar_actions([])
            .record_actions([
                EditAction::make().after(edited).fill_form(|cx: Cx| async move { Ok(edit_data(&cx)) }),
                DeleteAction::make().after(deleted),
            ]))
    }
}

/// `describeDefault()`: what a type's default value reads as.
async fn describe_default(voucher_type: &VoucherType) -> laravel::Result<String> {
    let value = php::float(voucher_type.default_value.clone());
    if voucher_type.is_balance_based {
        return Ok(format!("Value {}", php::number_format(value, 2)));
    }
    if voucher_type.is_percentage().await? {
        let text = php::number_format(value, 2);

        return Ok(format!("{}% off", text.trim_end_matches('0').trim_end_matches('.')));
    }

    Ok(format!("{} off", php::number_format(value, 2)))
}

/// `$record` is in use: the type's vouchers exist already, so how it works is fixed.
async fn in_use(cx: &Cx) -> laravel::Result<bool> {
    match cx.any_record().and_then(|record| record.model::<VoucherType>()) {
        Some(voucher_type) => voucher_type.is_in_use().await,
        None => Ok(false),
    }
}

/// `isPercentage($get)`: a rate-based type whose discount is a percentage.
async fn is_percentage(cx: &Cx) -> laravel::Result<bool> {
    if cx.get("is_balance_based").truthy() {
        return Ok(false);
    }
    let chosen = cx.get("discount_type_id").id();
    let percentage = DiscountType::id_of(DiscountType::PERCENTAGE).await?;

    Ok(chosen.is_some() && chosen == percentage)
}

fn type_section() -> Component {
    Section::make("Type")
        .schema([
            TextInput::make("name")
                .required()
                .max_length(60)
                .unique(Unique::default().filter(of_the_tenant)),
            TextInput::make("code")
                .max_length(20)
                .alpha_dash()
                .unique(Unique::default().filter(of_the_tenant))
                .helper_text("Leave blank to make one from the name."),
            Toggle::make("is_balance_based")
                .label("Balance voucher (gift card style)")
                .live()
                .default(false)
                .disabled_when(|cx: Cx| async move { in_use(&cx).await })
                .dehydrated_when(|cx: Cx| async move { Ok(!in_use(&cx).await?) })
                .helper_text(|cx: Cx| async move {
                    Ok(if in_use(&cx).await? {
                        "Vouchers of this type are already issued, so how it works cannot change."
                    } else {
                        "On: the voucher holds a value the customer spends. Off: it takes an amount or a % off the bill."
                    })
                })
                .column_span_full(),
            Textarea::make("description").max_length(500).rows(2).column_span_full(),
        ])
        .columns(2)
}

fn defaults_section() -> Component {
    Section::make("Defaults for new vouchers")
        .description("A new voucher of this type starts with these values; they can still be changed on the voucher. Changing them here never changes vouchers already issued.")
        .schema([
            Select::make("discount_type_id")
                .label("Discount")
                .options(discount_type_options)
                .required_when(|cx: Cx| !cx.get("is_balance_based").truthy())
                .visible_when(|cx: Cx| !cx.get("is_balance_based").truthy())
                .live(),
            TextInput::make("default_value")
                .label(|cx: Cx| if cx.get("is_balance_based").truthy() { "Voucher value" } else { "Discount value" })
                .numeric()
                .min_value(0)
                .default(0)
                .max_value(|cx: Cx| async move { Ok(if is_percentage(&cx).await? { Some(100) } else { None }) })
                .suffix(|cx: Cx| async move { Ok(if is_percentage(&cx).await? { Some("%") } else { None }) }),
            TextInput::make("maximum_discount")
                .label("Maximum discount")
                .numeric()
                .min_value(0)
                .visible_when(|cx: Cx| !cx.get("is_balance_based").truthy())
                .helper_text("Blank: no cap."),
            TextInput::make("minimum_purchase")
                .numeric()
                .min_value(0)
                .default(0)
                .helper_text("0: no minimum."),
            TextInput::make("usage_limit")
                .numeric()
                .integer()
                .min_value(1)
                .helper_text("Blank: unlimited."),
            TextInput::make("validity_days")
                .label("Valid for (days)")
                .numeric()
                .integer()
                .min_value(1)
                .helper_text("Blank: no end date."),
            Toggle::make("is_partial_redemption")
                .label("Can be spent a little at a time")
                .visible_when(|cx: Cx| cx.get("is_balance_based").truthy()),
            Toggle::make("is_stackable").label("Can be combined with other discounts"),
        ])
        .columns(3)
}

fn cashing_out_section() -> Component {
    Section::make("Cashing out")
        .description("For vouchers someone else issued that the holder may bring in for cash instead of goods — a government school voucher, for one. The till pays the value less the commission from the drawer, and the business claims the full value back from the issuer.")
        .visible_when(|cx: Cx| cx.get("is_balance_based").truthy())
        .schema([
            Toggle::make("is_encashable")
                .label("Can be cashed out at the till")
                .live()
                .default(false)
                .helper_text("On: a cashier with the \"Cash out vouchers\" permission can pay the holder cash for a voucher of this type (POS → Till → Voucher Cash).")
                .column_span_full(),
            Select::make("encashment_commission_type")
                .label("Commission")
                .options(pairs([
                    (DiscountType::PERCENTAGE, "Percentage of the voucher value"),
                    (DiscountType::FIXED, "Fixed amount per voucher"),
                ]))
                .default(DiscountType::PERCENTAGE)
                .selectable_placeholder_when(false)
                .live()
                .visible_when(|cx: Cx| cx.get("is_encashable").truthy()),
            TextInput::make("encashment_commission_value")
                .label("Commission kept")
                .numeric()
                .min_value(0)
                .default(0)
                .max_value(|cx: Cx| async move {
                    Ok(if cx.get("encashment_commission_type") == DiscountType::PERCENTAGE { Some(100) } else { None })
                })
                .suffix(|cx: Cx| async move {
                    Ok(if cx.get("encashment_commission_type") == DiscountType::PERCENTAGE { Some("%") } else { None })
                })
                .helper_text("Taken off the value before the cash is paid. 0: the full value is paid out.")
                .visible_when(|cx: Cx| cx.get("is_encashable").truthy()),
        ])
        .columns(2)
}

fn settings_section() -> Component {
    Section::make(())
        .schema([
            Toggle::make("is_active")
                .label("Active")
                .default(true)
                .helper_text("Off: no new vouchers of this type can be issued. Vouchers already issued keep working."),
            TextInput::make("sort_order")
                .numeric()
                .integer()
                .min_value(0)
                .default(0),
        ])
        .columns(2)
}

async fn of_the_tenant(_cx: Cx) -> laravel::Result<Condition> {
    Ok(col("tenant_id").eq(context::current().tenant_id()))
}

/// The discount kinds, in their order.
async fn discount_type_options(_cx: Cx) -> laravel::Result<Value> {
    let rows = DiscountType::scoped()
        .await?
        .order_by(DiscountType::sort_order.asc())
        .get()
        .await?;

    Ok(rows.into_iter().map(|row| json!([row.id, row.name])).collect())
}

/// The edit form starts with the type's columns, and with the count of its vouchers that the row
/// showed (PHP's `withCount`), so the form's data has `vouchers_count` too.
fn edit_data(cx: &Cx) -> Value {
    let Some(record) = cx.any_record() else {
        return Value::Null;
    };
    let mut data = record.attributes();
    if let Some(admin::record::Related::Value(count)) = record.related("vouchers_count") {
        data["vouchers_count"] = count.clone();
    }

    data
}

async fn edited(cx: Cx) -> laravel::Result<()> {
    let voucher_type = cx.record::<VoucherType>();
    audit_log::record(
        "voucher_type.updated",
        &*voucher_type,
        json!({ "name": voucher_type.name }),
    )
    .await?;

    Ok(())
}

async fn deleted(cx: Cx) -> laravel::Result<()> {
    let voucher_type = cx.record::<VoucherType>();
    audit_log::record(
        "voucher_type.deleted",
        &*voucher_type,
        json!({ "name": voucher_type.name }),
    )
    .await?;

    Ok(())
}

/// The model's `creating` hook: a type without a code gets one from its name. The modal's create
/// doesn't run the hooks, so it is done here.
async fn code_from_name(cx: Cx) -> laravel::Result<Value> {
    let mut data = cx.data().clone();
    if data["code"].text().trim().is_empty() {
        data["code"] = VoucherType::unique_code_for(&data["name"].text()).await?.into();
    }

    Ok(data)
}

async fn created(cx: Cx) -> laravel::Result<()> {
    let voucher_type = cx.record::<VoucherType>();
    audit_log::record(
        "voucher_type.created",
        &*voucher_type,
        json!({ "name": voucher_type.name }),
    )
    .await?;

    Ok(())
}

pub struct ManageVoucherTypes;

#[async_trait]
impl Page for ManageVoucherTypes {
    fn kind(&self) -> PageKind {
        PageKind::ManageRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&VoucherTypeResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            CreateAction::make().mutate_data_using(code_from_name).after(created),
        ])
    }
}
