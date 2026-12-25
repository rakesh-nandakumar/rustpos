//! `App\Filament\Resources\StockWithdrawalResource` and its pages.

use admin::prelude::*;
use admin::record::Related;
use laravel::db::col;

use crate::models::User;
use crate::models::catalog::Product;
use crate::models::inventory::{ProductSerial, StockBatch, StockWithdrawal};
use crate::panels::app::support::{filters, selects};
use crate::services::stock_withdrawal_service::{self, REASONS, WithdrawalLine};
use crate::tenancy::context;
use crate::tenancy::scope::Without;

pub struct StockWithdrawalResource;

#[async_trait]
impl Resource for StockWithdrawalResource {
    fn config(&self) -> Config {
        Config {
            model: StockWithdrawal::PHP_CLASS,
            slug: "stock-withdrawals",
            label: "stock withdrawal",
            plural_label: "stock withdrawals",
            module: "pos_stock_withdrawals",
            record_title: None,
            navigation: Some(Navigation {
                label: "Stock Withdrawals",
                icon: "heroicon-o-archive-box-arrow-down",
                group: Some("Point of Sale"),
                sort: 5,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListStockWithdrawals),
            route("create", "/create", &CreateStockWithdrawal),
        ]
    }

    async fn can_create(&self) -> laravel::Result<bool> {
        Ok(self.can_view_any().await? && allows("pos.stock_withdrawal").await?)
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("Stock Withdrawal")
            .description("Select stock and record who will take it. Confirmation deducts inventory immediately without a sale or payment.")
            .schema([
                Select::make("branch_id")
                    .label("Branch")
                    .options(|_: Cx| async {
                        let branches = context::current().branches().await?;

                        Ok(pairs(branches.iter().map(|branch| (branch.id, branch.name.clone()))))
                    })
                    .default(default_branch)
                    .required()
                    .live(),
                Select::make("recipient_user_id")
                    .label("Recipient")
                    .options(recipients)
                    .searchable()
                    .required(),
                Select::make("reason").options(pairs(REASONS)).required(),
                Textarea::make("note").max_length(500).column_span_full(),
                Repeater::make("items")
                    .label("Products")
                    .schema([
                        selects::product_picker_from("product_id", |_, query: Builder<Product>| async move {
                            Ok(query.filter(Product::is_active.eq(true)))
                        })
                        .required()
                        .live()
                        .after_state_updated(|cx: Cx| async move {
                            cx.set("stock_batch_id", Value::Null);
                            cx.set("product_serial_id", Value::Null);
                            Ok(())
                        }),
                        Select::make("stock_batch_id")
                            .label("Lot")
                            .options(lots)
                            .searchable()
                            .required()
                            .live()
                            .after_state_updated(|cx: Cx| async move {
                                cx.set("product_serial_id", Value::Null);
                                Ok(())
                            }),
                        TextInput::make("quantity").numeric().min_value(0.0001).required().default(1),
                        Select::make("product_serial_id")
                            .label("Serial number")
                            .options(serials)
                            .searchable()
                            .visible_when(|cx: Cx| async move { is_serial_tracked(&cx).await })
                            .required_when(|cx: Cx| async move { is_serial_tracked(&cx).await }),
                    ])
                    .columns(2)
                    .default_items(1)
                    .min_items(1)
                    .column_span_full(),
            ])
            .columns(2)]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .with(["items.batch", "items.serial", "branch"])
            .columns([
                TextColumn::make("id").label("Withdrawal #").sortable(),
                TextColumn::make("created_at").label("Date").date_time().sortable(),
                TextColumn::make("branch.name").label("Branch"),
                TextColumn::make("recipient_name").label("Recipient").searchable(),
                TextColumn::make("reason").format_state_using(|cx: Cx| {
                    let reason = cx.state().text();

                    stock_withdrawal_service::reason_label(&reason).map_or(reason, str::to_owned)
                }),
                TextColumn::make("items_summary")
                    .label("Products and quantities")
                    .state(items_summary)
                    .wrap(),
                TextColumn::make("performed_by_name").label("Performed by"),
                TextColumn::make("note").wrap().toggled_hidden_by_default(),
            ])
            .filters([
                filters::date::<StockWithdrawal>("created_at", "Date"),
                filters::branch("branch_id", "branch"),
                SelectFilter::make("reason").options(pairs(REASONS)),
                filters::text::<StockWithdrawal>(
                    "recipient",
                    "Recipient",
                    &["recipient_name"],
                    Some("Who took the stock"),
                ),
                filters::text::<StockWithdrawal>("performed_by", "Performed by", &["performed_by_name"], None),
            ])
            .default_sort_desc("created_at"))
    }
}

/// The till's branch when the user may use it, else the one they work in.
async fn default_branch(_: Cx) -> laravel::Result<Option<u64>> {
    let current = context::current();
    if let Some(branch) = current.pos_branch_id()
        && current.can_access_branch(branch).await?
    {
        return Ok(Some(branch));
    }

    current.branch_id().await
}

/// The active users by name, each with their role.
async fn recipients(_: Cx) -> laravel::Result<Value> {
    let users = User::scoped()
        .await?
        .filter(User::status.eq(User::STATUS_ACTIVE))
        .with(User::role)
        .order_by(User::name.asc())
        .get()
        .await?;

    Ok(pairs(users.into_iter().map(|user| {
        let role = user.role.as_ref().map_or("Employee", |role| role.name.as_str());
        let label = format!("{} ({role})", user.name);

        (user.id, label)
    })))
}

/// The active lots with stock of the line's product in the chosen branch, oldest first.
async fn lots(cx: Cx) -> laravel::Result<Value> {
    let (Some(branch), Some(product)) = (cx.get("../../branch_id").id(), cx.get("product_id").id()) else {
        return Ok(json!([]));
    };
    let lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(branch))
        .filter(StockBatch::product_id.eq(product))
        .filter(StockBatch::active().await?)
        .filter(col("available_quantity").gt(0))
        .order_by(StockBatch::created_at.asc())
        .get()
        .await?;

    Ok(pairs(lots.into_iter().map(|lot| {
        let label = format!("{} (available: {})", lot.internal_batch_number, lot.available_quantity);

        (lot.id, label)
    })))
}

/// The serial numbers that the chosen lot holds in this branch.
async fn serials(cx: Cx) -> laravel::Result<Value> {
    let (Some(lot), Some(branch)) = (cx.get("stock_batch_id").id(), cx.get("../../branch_id").id()) else {
        return Ok(json!([]));
    };
    let any_branch = Without {
        branch: true,
        ..Without::default()
    };
    let serials = ProductSerial::scoped_without(any_branch)
        .await?
        .filter(ProductSerial::stock_batch_id.eq(Some(lot)))
        .filter(ProductSerial::branch_id.eq(Some(branch)))
        .filter(ProductSerial::available().await?)
        .order_by(ProductSerial::serial_number.asc())
        .get()
        .await?;

    Ok(pairs(
        serials.into_iter().map(|serial| (serial.id, serial.serial_number)),
    ))
}

async fn is_serial_tracked(cx: &Cx) -> laravel::Result<bool> {
    let Some(id) = cx.get("product_id").id() else {
        return Ok(false);
    };

    match Product::scoped().await?.find(id).await? {
        Some(product) => product.tracks_serials().await,
        None => Ok(false),
    }
}

/// `name × quantity (lot) [serial]` of each line.
fn items_summary(cx: Cx) -> String {
    let Some(record) = cx.any_record() else {
        return String::new();
    };
    let Some(Related::Many(items)) = record.related("items") else {
        return String::new();
    };

    items
        .iter()
        .map(|item| {
            let mut line = format!("{} × {}", item.get("product_name").text(), item.get("quantity").text());
            if !item.get("batch").is_null() {
                line += &format!(" ({})", item.get("batch.internal_batch_number").text());
            }
            if !item.get("serial").is_null() {
                line += &format!(" [{}]", item.get("serial.serial_number").text());
            }

            line
        })
        .collect::<Vec<_>>()
        .join(", ")
}

pub struct ListStockWithdrawals;

#[async_trait]
impl Page for ListStockWithdrawals {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&StockWithdrawalResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make().label("New Stock Withdrawal")])
    }
}

pub struct CreateStockWithdrawal;

#[async_trait]
impl Page for CreateStockWithdrawal {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&StockWithdrawalResource)
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let lines: Vec<WithdrawalLine> = admin::value::entries(&data["items"])
            .into_iter()
            .map(|(_, line)| WithdrawalLine {
                product_id: line["product_id"].clone(),
                stock_batch_id: line["stock_batch_id"].clone(),
                quantity: line["quantity"].clone(),
                product_serial_id: line["product_serial_id"].clone(),
            })
            .collect();
        let withdrawal = stock_withdrawal_service::create(
            data["branch_id"].id().unwrap_or_default(),
            data["recipient_user_id"].id().unwrap_or_default(),
            &data["reason"].text(),
            &lines,
            data["note"].filled_text().as_deref(),
        )
        .await?;

        Ok(Some(Record::new(withdrawal)))
    }

    async fn form_actions(&self, _cx: &Cx, default: Vec<Action>) -> laravel::Result<Vec<Action>> {
        Ok(default
            .into_iter()
            .enumerate()
            .map(|(index, action)| match index {
                0 => action.label("Confirm Withdrawal"),
                _ => action,
            })
            .collect())
    }
}
