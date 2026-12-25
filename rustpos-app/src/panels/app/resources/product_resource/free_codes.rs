//! The Barcode box's "Free codes": a window with the slots of a series. Each is one supplier's run of
//! codes, with the codes still free in and after it, and a click on a code puts it in the box.

use admin::prelude::*;

use crate::models::purchasing::Supplier;
use crate::services::{barcode_slots, in_house_barcodes, product_barcodes};

pub fn action() -> Action {
    Action::make("freeCodes")
        .label("Free codes")
        .icon("heroicon-o-magnifying-glass")
        .button()
        .color("gray")
        .modal_heading("Free codes")
        .modal_description("Each slot is one supplier's run of codes in a series. Its free codes are the unused ones inside it and after it, up to the next code in use. Click a code to put it in the Barcode box.")
        .modal_width("5xl")
        .modal_submit_action_when(false)
        .modal_cancel_action_label("Close")
        .fill_form(|cx: Cx| async move { opening_search(&cx).await })
        .schema([
            TextInput::make("search")
                .label("Search")
                .placeholder(|_: Cx| async {
                    Ok(match allows("isms_suppliers.access").await? {
                        true => "A series (VGW), the start of a code (VGW93) or a supplier's name",
                        false => "A series (VGW) or the start of a code (VGW93)",
                    })
                })
                .live_debounce(500)
                // Enter would submit the window before a code is picked.
                .extra_input_attributes(json!({ "x-on:keydown.enter.prevent": "" })),
            Hidden::make("product_supplier_id"),
            Toggle::make("mine")
                .label(|cx: Cx| async move {
                    let supplier = match cx.get("product_supplier_id").id() {
                        Some(id) => Supplier::with_trashed().await?.find(id).await?,
                        None => None,
                    };
                    let name = supplier.map_or_else(|| "this product's supplier".to_owned(), |supplier| supplier.name);

                    Ok(format!("Only {name}'s slots"))
                })
                .live()
                .visible_when(|cx: Cx| !cx.get("product_supplier_id").blank()),
            Toggle::make("room").label("Only slots with free codes").live(),
            slot_picker(),
        ])
        .action(|cx: Cx| async move {
            cx.set("/data.barcode", cx.data()["code"].clone());

            Ok(())
        })
}

/// `BarcodeSlotPicker`: each free code is a submit button that sets this field first.
fn slot_picker() -> Component {
    ViewField::make("code")
        .view("filament.forms.barcode-slot-picker")
        .hidden_label()
        .column_span_full()
        .view_data(|cx: Cx| async move {
            // Supplier names are only for whoever may see suppliers, as on the form.
            let show_suppliers = allows("isms_suppliers.access").await?;
            let supplier_id = cx.get("product_supplier_id").id().filter(|_| show_suppliers);
            let only = supplier_id.filter(|_| cx.get("mine").truthy());
            let lookup =
                barcode_slots::lookup(&cx.get("search").text(), only, cx.get("room").truthy(), show_suppliers).await?;

            Ok(json!({
                "lookup": lookup,
                "product_supplier_id": supplier_id,
                "show_suppliers": show_suppliers,
                "search_state_path": cx.absolute("search"),
            }))
        })
        .required()
        .validation_messages(json!({ "required": "Click one of the free codes." }))
        // Someone may have taken it since the window listed it.
        .rule(|cx: Cx| async move {
            let code = cx.state().text();
            let is_free = barcode_slots::is_free(&code).await?;

            Ok((!is_free).then(|| format!("{code} has just been taken - pick another.")))
        })
}

/// Where the window opens: on the code typed so far when it's one of the shop's own, or else on the
/// series that this product would continue, with only its supplier's slots when there are any.
async fn opening_search(cx: &Cx) -> laravel::Result<Value> {
    let id = |field: &str| cx.get(&format!("/data.{field}")).id();
    let supplier_id = match allows("isms_suppliers.access").await? {
        true => id("supplier_id"),
        false => None,
    };
    let typed = product_barcodes::normalize(cx.get("/data.barcode").filled_text().as_deref());
    let own = in_house_barcodes::parse(typed.as_deref());
    let is_own = own.is_some();
    let prefix = match own {
        Some(code) => Some(code.prefix),
        None => in_house_barcodes::prefix_for(id("main_category_id"), id("sub_category_id"), supplier_id).await?,
    };
    let slots = match &prefix {
        Some(prefix) => barcode_slots::slots(prefix).await?.map(|series| series.slots),
        None => None,
    };
    let has_slots = slots
        .into_iter()
        .flatten()
        .any(|slot| supplier_id.is_some() && slot.supplier_id == supplier_id);

    Ok(json!({
        "search": if is_own { typed } else { prefix }.unwrap_or_default(),
        "product_supplier_id": supplier_id,
        "mine": has_slots,
        "room": true,
    }))
}
