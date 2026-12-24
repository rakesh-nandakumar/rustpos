//! `PaymentMethodsRelationManager`: which tenders a business takes, and what each asks the cashier
//! for. The built-in ones can only be switched off; checkout depends on their codes. `credit`,
//! `other` and `exchange` are bookkeeping codes and aren't listed.

use admin::prelude::*;

use super::relations::{audit, owner_id};
use crate::models::lookups::PaymentMethod;
use crate::models::purchasing::SupplierPayment;
use crate::models::sales::Transaction;
use crate::tenancy::scope::Without;

pub struct PaymentMethodsRelationManager;

#[async_trait]
impl RelationManager for PaymentMethodsRelationManager {
    fn relationship(&self) -> &'static str {
        "paymentMethods"
    }

    fn title(&self) -> &'static str {
        "Payment Methods"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("name")
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            TextInput::make("name").required().max_length(100),
            TextInput::make("code")
                .required()
                .max_length(50)
                .alpha_dash()
                .helper_text("Fixed once saved — used internally to key checkout logic.")
                // Past transactions are keyed by the code.
                .disabled_when(|cx: Cx| cx.find_record::<PaymentMethod>().is_some())
                .unique(
                    Unique::on::<PaymentMethod>()
                        .filter(|cx| async move { Ok(PaymentMethod::tenant_id.eq(owner_id(&cx))) }),
                )
                .rules(|cx: Cx| match cx.find_record::<PaymentMethod>() {
                    Some(_) => String::new(),
                    None => none_of(PaymentMethod::BUILT_IN),
                })
                .validation_messages(json!({ "not_in": "That code is reserved for a built-in payment method." })),
            Toggle::make("is_active")
                .label("Active — accepted at checkout")
                .default(true),
            Toggle::make("requires_reference")
                .label("Requires a reference / verification number")
                .helper_text("Cashier must enter a reference (e.g. transaction ID) before this method can be used."),
            Toggle::make("requires_cheque_fields")
                .label("Requires cheque details")
                .helper_text("Cashier must fill in cheque number, bank and date before this method can be used."),
            Toggle::make("auto_approve")
                .label("Auto-approve (skip pending review)")
                .helper_text("Off = payments wait as \"pending\" until manually approved, like cheques do by default."),
            TextInput::make("sort_order").numeric().default(0).min_value(0),
            checkout_fields(),
        ])
        .columns(2))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .modify_query_using(|_: Cx, query: Builder<PaymentMethod>| {
                query.filter(PaymentMethod::code.is_not_in(PaymentMethod::SYSTEM.iter().copied()))
            })
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("code").badge().color("gray"),
                ToggleColumn::make("is_active")
                    .label("Active")
                    .after_state_updated(|cx| async move {
                        let method = cx.record::<PaymentMethod>();
                        let details = json!({ "is_active": method.is_active.to_string() });

                        record(&method, "payment_method.toggled", details).await
                    }),
                ToggleColumn::make("requires_reference").label("Ref. required"),
                ToggleColumn::make("requires_cheque_fields").label("Cheque fields required"),
                TextColumn::make("sort_order").label("Order").sortable(),
            ])
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                TernaryFilter::make("requires_reference").label("Asks for a reference"),
            ])
            .default_sort("sort_order")
            .header_actions([CreateAction::make().after(|cx| async move {
                record(&cx.record::<PaymentMethod>(), "payment_method.created", json!({})).await
            })])
            .record_actions([
                EditAction::make().after(|cx| async move {
                    record(&cx.record::<PaymentMethod>(), "payment_method.updated", json!({})).await
                }),
                DeleteAction::make()
                    .visible_when(|cx: Cx| is_custom(&cx.record::<PaymentMethod>()))
                    .action(delete),
            ]))
    }
}

/// `$method->isCustom()`.
fn is_custom(method: &PaymentMethod) -> bool {
    !PaymentMethod::BUILT_IN.contains(&method.code.as_str())
}

/// What a custom method asks for at checkout. The built-in ones have their own fields there.
fn checkout_fields() -> Component {
    let types = [
        ("text", "Text"),
        ("number", "Number"),
        ("dropdown", "Dropdown"),
        ("file", "File upload"),
    ];

    Repeater::make("fields")
        .label("Extra checkout fields")
        .helper_text(
            "Only used for custom (non built-in) methods — cash/card/bank transfer/cheque keep their own fixed fields.",
        )
        .schema([
            TextInput::make("key").required().max_length(50).alpha_dash(),
            TextInput::make("label").required().max_length(100),
            Select::make("type").options(pairs(types)).default("text").required(),
            Toggle::make("required").default(false),
            TagsInput::make("options")
                .label("Dropdown options")
                .visible_when(|cx: Cx| cx.get("type") == "dropdown"),
        ])
        .columns(2)
        .add_action_label("Add field")
        .visible_when(|cx: Cx| {
            cx.find_record::<PaymentMethod>()
                .is_none_or(|method| is_custom(&method))
        })
        .column_span_full()
}

async fn delete(cx: Cx) -> laravel::Result<()> {
    let method = cx.record::<PaymentMethod>();
    if has_payments(method.id).await? {
        Notification::make()
            .title("Cannot delete: this method has recorded transactions.")
            .body("Turn it off instead so history stays intact.".to_owned())
            .danger()
            .send(&cx);

        return Err(cx.cancel());
    }
    (*method).clone().delete().await?;
    record(&method, "payment_method.deleted", json!({})).await?;
    Notification::make()
        .title("Payment method deleted.")
        .success()
        .send(&cx);

    Ok(())
}

/// A sale, or a supplier's payment in any branch and even a deleted one.
async fn has_payments(method_id: u64) -> laravel::Result<bool> {
    let sold = Transaction::scoped()
        .await?
        .filter(Transaction::payment_method_id.eq(method_id))
        .exists()
        .await?;
    if sold {
        return Ok(true);
    }
    let anywhere = Without {
        branch: true,
        soft_deletes: true,
        ..Without::default()
    };

    SupplierPayment::scoped_without(anywhere)
        .await?
        .filter(SupplierPayment::payment_method_id.eq(method_id))
        .exists()
        .await
}

async fn record(method: &PaymentMethod, action: &str, mut details: Value) -> laravel::Result<()> {
    details["name"] = method.name.clone().into();
    details["code"] = method.code.clone().into();

    audit(method.tenant_id, action, method, details).await
}
