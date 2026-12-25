//! `App\Filament\Resources\BinCardResource` and its page. The stock ledger is only read here.

use admin::prelude::*;
use laravel::db::col;

use crate::models::StockMovement;
use crate::models::lookups::UnitOfMeasure;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::exports::StockMovementExporter;
use crate::panels::app::support::filters;
use crate::support::{php, quantity};

pub struct BinCardResource;

#[async_trait]
impl Resource for BinCardResource {
    fn config(&self) -> Config {
        Config {
            model: StockMovement::PHP_CLASS,
            slug: "bin-cards",
            label: "stock movement",
            plural_label: "stock movements",
            module: "isms_bin_card",
            record_title: None,
            // `shouldRegisterNavigation()` is false: the reports link here.
            navigation: None,
            exporter: Some(&StockMovementExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ListBinCard)]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components(Vec::<Component>::new()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .with(["unit"])
            .record_url(|cx: Cx| async move { standard_record_url(&BinCardResource, &cx).await })
            .empty_state_heading("No stock movements yet")
            .empty_state_description("Every issue and receipt against a product builds its bin card.")
            .description(table_info_box("The bin card is the complete history of every stock movement for each product — receipts, sales, returns, adjustments, transfers and damages, in date order, with the quantity remaining after each movement. Nothing here can be edited; it is the audit trail of your stock. Filter by movement type, product or reference, search, and export for your records.")?)
            .columns([
                TextColumn::make("created_at").date_time().sortable(),
                TextColumn::make("product.name").label("Product").searchable(),
                TextColumn::make("branch.name").label("Branch"),
                TextColumn::make("movementType.name").label("Type").badge(),
                TextColumn::make("quantity_change")
                    .label("Qty Change")
                    .format_state_using(in_the_unit)
                    .color(|cx: Cx| {
                        if php::float(cx.record::<StockMovement>().quantity_change.clone()) >= 0.0 {
                            "success"
                        } else {
                            "danger"
                        }
                    }),
                TextColumn::make("quantity_after").label("Qty After").format_state_using(in_the_unit),
                TextColumn::make("reference_number").label("Reference").placeholder("—"),
                TextColumn::make("creator.name").label("Recorded By").placeholder("—"),
            ])
            .default_sort_desc("created_at")
            .default_pagination_page_option(25)
            .filters([
                filters::date::<StockMovement>("created_at", "Date"),
                SelectFilter::make("movement_type_id")
                    .label("Movement Type")
                    .relationship("movementType", "name"),
                SelectFilter::make("product_id").relationship("product", "name"),
                Filter::make("reference_number")
                    .schema([TextInput::make("value").label("Reference")])
                    .query(|cx: Cx, query: Builder<StockMovement>| async move {
                        let value = cx.data().at("value");

                        Ok(match value.truthy() {
                            true => query.filter(col("reference_number").like(format!("%{}%", value.text()))),
                            false => query,
                        })
                    }),
                SelectFilter::make("direction")
                    .label("Stock in / out")
                    .options(pairs([
                        ("in", "Stock in (received, returned, added)"),
                        ("out", "Stock out (sold, issued, removed)"),
                    ]))
                    .query(|cx: Cx, query: Builder<StockMovement>| async move {
                        Ok(match cx.data().at("value").text().as_str() {
                            "in" => query.filter(col("quantity_change").gt(0)),
                            "out" => query.filter(col("quantity_change").lt(0)),
                            _ => query,
                        })
                    }),
                filters::branch("branch_id", "branch"),
                filters::user("created_by", "creator", "Done by"),
            ]))
    }
}

/// `Quantity::format($state, $record->unit)`.
fn in_the_unit(cx: Cx) -> String {
    quantity::format(cx.state().float(), cx.related::<UnitOfMeasure>("unit").as_deref())
}

pub struct ListBinCard;

#[async_trait]
impl Page for ListBinCard {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&BinCardResource)
    }
}
