//! Takes the lines of a new invoice out of stock, and writes its items.
//!
//! A line with serial numbers becomes one item for each unit, and a line that comes from several
//! lots one item for each lot. A return can then be traced back to the exact unit that was sold.

use laravel::model::{Fill, create};
use laravel::numeric::Decimal;
use laravel::str;
use serde_json::json;

use super::lines::SaleLine;
use super::refuse;
use crate::batch_service::Allocation;
use crate::models::BranchStock;
use crate::models::catalog::{Product, ProductBundle, UnlistedItemCode};
use crate::models::inventory::{ProductSerial, StockBatch};
use crate::models::lookups::MovementType;
use crate::models::sales::{Invoice, InvoiceItem};
use crate::pos::CheckoutRejected;
use crate::stock_columns::{cost as cost_column, price, quantity as quantity_column};
use crate::stock_exceptions::{InsufficientStockException, StockReferenceException};
use crate::support::{exceptions, php, serial_input};
use crate::tenancy::Scoped;
use crate::{
    batch_service, bundle_service, invoice_cost_service, line_category, serial_service, stock_movement_service,
    unit_conversion_service,
};

/// What holds for every line of a sale.
#[derive(Clone, Copy, Debug)]
pub(super) struct SaleRules {
    pub branch_id: u64,
    /// A till names the lot of every line, so that lot itself has to hold it.
    pub enforce_lot_stock: bool,
    pub allow_negative_stock: bool,
    pub vat_enabled: bool,
}

/// The columns that every item of a product line shares.
#[derive(Clone, Debug, Fill)]
#[fills(InvoiceItem)]
struct Common {
    invoice_id: u64,
    product_id: Option<u64>,
    unit_id: Option<u64>,
    product_name: String,
    product_sku: Option<String>,
    product_barcode: Option<String>,
    vat_rate: Decimal,
    product_bundle_id: Option<u64>,
    bundle_group_key: Option<String>,
    unit_price: Decimal,
    discount_type: Option<String>,
    discount_value: Decimal,
    deal_id: Option<u64>,
    deal_name: Option<String>,
}

/// A product line that is being sold.
struct ProductLine<'a> {
    line: &'a SaleLine,
    invoice: &'a Invoice,
    rules: SaleRules,
    product: Product,
    common: Common,
    quantity: f64,
    /// The quantity in the product's base unit.
    base_quantity: f64,
    unit_price: f64,
    vat_rate: f64,
}

/// The line's discounts, given out to its items.
struct Shares {
    discount: f64,
    deal: f64,
    given_discount: f64,
    given_deal: f64,
}

impl Shares {
    fn new(line: &SaleLine, gross: f64) -> Self {
        Self {
            discount: line.manual_discount(gross),
            deal: line.float("deal_discount_amount"),
            given_discount: 0.0,
            given_deal: 0.0,
        }
    }

    /// The next item's discount and deal. The last item takes what is left of the rounding.
    fn next(&mut self, is_last: bool, share: impl Fn(f64) -> f64) -> (f64, f64) {
        let part = |total: f64, given: f64| {
            if is_last {
                php::round(total - given, 2)
            } else {
                php::round(share(total), 2)
            }
        };
        let discount = part(self.discount, self.given_discount);
        let deal = part(self.deal, self.given_deal);
        self.given_discount += discount;
        self.given_deal += deal;

        (discount, deal)
    }
}

pub(super) async fn sell_line(line: &SaleLine, invoice: &Invoice, rules: SaleRules) -> laravel::Result<()> {
    if line.has("product_bundle_id") {
        return Box::pin(sell_bundle(line, invoice, rules)).await;
    }
    if !line.has("product_id") {
        return sell_free_line(line, invoice, rules).await;
    }

    let product = Product::scoped().await?.find_or_fail(line.id("product_id")).await?;
    // The printed invoice shows the unit, and most callers don't send one.
    let unit_id = Some(line.id("unit_id"))
        .filter(|_| !line.get("unit_id").is_null())
        .or(product.base_unit_id);
    let quantity = line.float("quantity");
    let base_quantity = match unit_id.filter(|id| *id > 0) {
        Some(unit_id) => unit_conversion_service::to_base_unit(&product, unit_id, quantity).await?,
        None => quantity,
    };
    // Lots are only locked after this row, so two sales that split a product over its lots wait for
    // each other instead of deadlocking.
    BranchStock::everywhere()
        .await?
        .filter(BranchStock::branch_id.eq(rules.branch_id))
        .filter(BranchStock::product_id.eq(product.id))
        .lock_for_update()
        .first()
        .await?;

    let unit_price = line.float("unit_price");
    let vat_rate = line.vat_rate(rules.vat_enabled);
    let common = Common {
        invoice_id: invoice.id,
        product_id: Some(product.id),
        unit_id,
        product_name: line.text("product_name").unwrap_or_default(),
        product_sku: line.text("product_sku"),
        product_barcode: line.text("product_barcode"),
        vat_rate: price(vat_rate)?,
        product_bundle_id: line.has("_bundle_id").then(|| line.id("_bundle_id")),
        bundle_group_key: line.text("_bundle_group_key"),
        unit_price: price(unit_price)?,
        discount_type: line.text("discount_type"),
        discount_value: price(line.float("discount_value"))?,
        deal_id: line.has("deal_id").then(|| line.id("deal_id")),
        deal_name: line.text("deal_name"),
    };
    let sold = ProductLine {
        line,
        invoice,
        rules,
        product,
        common,
        quantity,
        base_quantity,
        unit_price,
        vat_rate,
    };

    let serial_ids = serial_input::ids(line.get("serial_ids"));
    if serial_ids.is_empty() {
        sold.sell_from_lots().await
    } else {
        sold.sell_serials(&serial_ids).await
    }
}

/// A line without a product moves no stock. An unlisted item is such a line, with a mark, so that
/// what was sold off the books can be found again.
async fn sell_free_line(line: &SaleLine, invoice: &Invoice, rules: SaleRules) -> laravel::Result<()> {
    let gross = line.gross();
    let discount = line.manual_discount(gross);
    let line_total = php::round(gross - discount, 2);
    let vat_rate = line.vat_rate(rules.vat_enabled);
    let is_unlisted = line.has("is_unlisted");
    let categories =
        line_category::columns(is_unlisted, line.get("main_category_id"), line.get("sub_category_id")).await?;
    let code = UnlistedItemCode::line_columns(is_unlisted, line.get("unlisted_item_code_id")).await?;

    create!(InvoiceItem {
        invoice_id: invoice.id,
        unit_id: line.has("unit_id").then(|| line.id("unit_id")),
        is_unlisted,
        voucher_id: line.has("voucher_id").then(|| line.id("voucher_id")),
        main_category_id: categories.main_category_id,
        sub_category_id: categories.sub_category_id,
        unlisted_item_code_id: code.unlisted_item_code_id,
        product_name: line.text("product_name").unwrap_or_default(),
        product_sku: line.text("product_sku"),
        product_barcode: line.text("product_barcode"),
        quantity: quantity_column(line.float("quantity"))?,
        unit_price: price(line.float("unit_price"))?,
        vat_rate: price(vat_rate)?,
        vat_amount: price(php::round(line_total * vat_rate / 100.0, 2))?,
        gross_total: price(php::round(gross, 2))?,
        discount_type: line.text("discount_type"),
        discount_value: price(line.float("discount_value"))?,
        discount_amount: price(discount)?,
        line_total: price(line_total)?,
    })
    .await?;

    Ok(())
}

impl ProductLine<'_> {
    /// One item for each serial number.
    async fn sell_serials(&self, serial_ids: &[u64]) -> laravel::Result<()> {
        let product_id = self.product.id;
        let expected = php::round(self.quantity, 0);
        let count = serial_ids.len();
        if (self.quantity - expected).abs() > 0.0001 || count as f64 != expected {
            return Err(StockReferenceException::serial(
                Some(product_id),
                format!(
                    "Product {}: exactly {} serial number(s) must be selected for this line, {count} given",
                    self.common.product_name, expected as i64
                ),
            )
            .into());
        }

        let mut shares = Shares::new(self.line, php::round(self.unit_price * self.quantity, 2));
        let serials = ProductSerial::scoped()
            .await?
            .filter(ProductSerial::id.is_in(serial_ids.iter().copied()))
            .get()
            .await?;
        let selected_lot = self.line.id("batch_id");
        let unit_quantity = self.base_quantity / self.quantity;

        for (index, serial_id) in serial_ids.iter().enumerate() {
            let Some(mut serial) = serials.iter().find(|serial| serial.id == *serial_id).cloned() else {
                return Err(exceptions::exception(
                    "Illuminate\\Database\\Eloquent\\ModelNotFoundException",
                    format!("Serial #{serial_id} not found"),
                ));
            };
            serial_service::validate_available(&serial).await?;

            // A serial stays on the lot that it arrived in, and the line was priced from that lot.
            let number = &serial.serial_number;
            let Some(lot_id) = serial.stock_batch_id else {
                return Err(StockReferenceException::lot(
                    Some(product_id),
                    format!("Serial #{number} has no lot on file"),
                )
                .into());
            };
            if selected_lot > 0 && lot_id != selected_lot {
                return Err(StockReferenceException::serial(
                    Some(product_id),
                    format!("Serial #{number} does not belong to the selected lot"),
                )
                .into());
            }

            let mut lot = StockBatch::everywhere().await?.find_or_fail(lot_id).await?;
            let cost = invoice_cost_service::unit_cost(&lot).await?;
            self.move_stock(unit_quantity, cost, lot_id, false).await?;
            batch_service::consume(&mut lot, unit_quantity).await?;
            serial_service::assign_to_invoice(&mut serial, self.invoice.id, self.invoice.customer_id.unwrap_or(0))
                .await?;

            let gross = php::round(self.unit_price, 2);
            let (discount, deal) = shares.next(index + 1 == count, |total| total / count as f64);
            let net = php::round(gross - discount - deal, 2);
            create!(InvoiceItem {
                cogs_total: cost.map(|cost| cost_column(cost * unit_quantity)).transpose()?,
                quantity: quantity_column(1.0)?,
                vat_amount: price(php::round(net * self.vat_rate / 100.0, 2))?,
                gross_total: price(gross)?,
                discount_amount: price(discount)?,
                deal_discount_amount: price(deal)?,
                line_total: price(net)?,
                stock_batch_id: lot_id,
                product_serial_id: *serial_id,
                ..self.common.clone()
            })
            .await?;
        }

        Ok(())
    }

    /// One item for each lot that the line takes from.
    async fn sell_from_lots(&self) -> laravel::Result<()> {
        let is_batch_tracked = self.product.tracks_batches().await?;
        let lot = self.selected_lot(is_batch_tracked).await?;
        let pool_cost = if is_batch_tracked {
            None
        } else {
            invoice_cost_service::unit_cost(&lot).await?
        };
        let allocations = self.allocate(&lot, is_batch_tracked).await?;

        let line_gross = php::round(self.quantity * self.unit_price, 2);
        let mut shares = Shares::new(self.line, line_gross);
        let count = allocations.len();
        for (index, allocation) in allocations.into_iter().enumerate() {
            let Allocation {
                batch_id,
                mut batch,
                quantity: taken,
            } = allocation;
            let cost = if is_batch_tracked {
                invoice_cost_service::unit_cost(&batch).await?
            } else {
                pool_cost
            };
            let quantity = if self.base_quantity > 0.0 {
                self.quantity * (taken / self.base_quantity)
            } else {
                self.quantity
            };
            let gross = php::round(quantity * self.unit_price, 2);
            let part = if line_gross > 0.0 { gross / line_gross } else { 0.0 };
            let (discount, deal) = shares.next(index + 1 == count, |total| total * part);
            let net = php::round(gross - discount - deal, 2);

            self.move_stock(taken, cost, batch_id, self.rules.allow_negative_stock)
                .await?;
            batch_service::consume(&mut batch, taken).await?;

            create!(InvoiceItem {
                cogs_total: cost.map(|cost| cost_column(cost * taken)).transpose()?,
                quantity: quantity_column(quantity)?,
                vat_amount: price(php::round(net * self.vat_rate / 100.0, 2))?,
                gross_total: price(gross)?,
                discount_amount: price(discount)?,
                deal_discount_amount: price(deal)?,
                line_total: price(net)?,
                stock_batch_id: batch_id,
                ..self.common.clone()
            })
            .await?;
        }

        Ok(())
    }

    /// The lot that the line was priced from. At the till it's read with a lock and has to hold the
    /// whole line: the branch's total can cover a sale that this lot can't.
    async fn selected_lot(&self, is_batch_tracked: bool) -> laravel::Result<StockBatch> {
        let must_hold = self.rules.enforce_lot_stock && is_batch_tracked;
        let mut lots = StockBatch::everywhere().await?;
        if must_hold {
            lots = lots.lock_for_update();
        }
        let lot = lots.find_or_fail(self.line.id("batch_id")).await?;
        if lot.branch_id != self.rules.branch_id {
            return refuse(format!(
                "Lot {} does not belong to this branch.",
                lot.internal_batch_number
            ));
        }

        let held = php::float(lot.available_quantity.clone());
        if must_hold && !self.rules.allow_negative_stock && held + 0.0001 < self.base_quantity {
            return Err(CheckoutRejected::because(
                CheckoutRejected::LOT,
                format!(
                    "Lot {} of {} holds only {}, but {} was asked for from it.",
                    lot.internal_batch_number,
                    self.common.product_name,
                    units(held),
                    units(self.base_quantity)
                ),
            )
            .with_context(json!({ "lot_id": lot.id, "held": held, "requested": self.base_quantity }))
            .into());
        }

        Ok(lot)
    }

    /// Which lots the line comes from. A product without batch tracking takes from the branch's
    /// whole pool, and what negative stock allows beyond it stays on the lot that set the price.
    async fn allocate(&self, lot: &StockBatch, is_batch_tracked: bool) -> laravel::Result<Vec<Allocation>> {
        let SaleRules {
            branch_id,
            enforce_lot_stock,
            allow_negative_stock,
            ..
        } = self.rules;
        let wanted = self.base_quantity;
        let from_lot = |quantity: f64| Allocation {
            batch_id: lot.id,
            batch: lot.clone(),
            quantity,
        };

        let mut allocations = if !is_batch_tracked {
            batch_service::allocate_unified(self.product.id, branch_id, wanted).await?
        } else if !enforce_lot_stock && php::float(lot.available_quantity.clone()) < wanted {
            let mut lots = batch_service::sellable_for(self.product.id, branch_id, None, false).await?;
            lots.sort_by_key(|other| other.id != lot.id);
            take(lots, wanted)
        } else {
            vec![from_lot(wanted)]
        };

        let allocated = |allocations: &[Allocation]| allocations.iter().map(|part| part.quantity).sum::<f64>();
        let shortfall = wanted - allocated(&allocations);
        if allow_negative_stock && shortfall > 0.0001 {
            allocations.push(from_lot(shortfall));
        }

        let allocated = allocated(&allocations);
        if !allow_negative_stock && allocated + 0.0001 < wanted {
            return Err(
                InsufficientStockException::new(branch_id, self.product.id, allocated, wanted)
                    .with_message(format!(
                        "Product {} does not have enough available stock at this branch.",
                        self.common.product_name
                    ))
                    .into(),
            );
        }

        Ok(allocations)
    }

    async fn move_stock(
        &self,
        quantity: f64,
        cost: Option<f64>,
        lot_id: u64,
        allow_negative_stock: bool,
    ) -> laravel::Result<()> {
        stock_movement_service::record(
            self.rules.branch_id,
            self.product.id,
            MovementType::SALE,
            -quantity,
            cost,
            Some(Invoice::PHP_CLASS),
            Some(self.invoice.id),
            Some(&self.invoice.invoice_number),
            None,
            None,
            None,
            Some(lot_id),
            allow_negative_stock,
        )
        .await?;

        Ok(())
    }
}

fn take(lots: Vec<StockBatch>, wanted: f64) -> Vec<Allocation> {
    let mut remaining = wanted;
    let mut allocations = Vec::new();
    for lot in lots {
        let quantity = remaining.min(php::float(lot.available_quantity.clone()).max(0.0));
        if quantity > 0.0 {
            allocations.push(Allocation {
                batch_id: lot.id,
                batch: lot,
                quantity,
            });
            remaining -= quantity;
        }
        if remaining <= 0.000001 {
            break;
        }
    }

    allocations
}

/// Sells the products of a bundle, each like a line of its own. They share the bundle's price by
/// what each one costs on its own, and the last one takes what is left of the rounding.
async fn sell_bundle(line: &SaleLine, invoice: &Invoice, rules: SaleRules) -> laravel::Result<()> {
    let SaleRules {
        branch_id,
        allow_negative_stock,
        ..
    } = rules;
    let bundle = ProductBundle::scoped()
        .await?
        .find_or_fail(line.id("product_bundle_id"))
        .await?;
    if !bundle.is_currently_active() {
        return refuse(format!(
            "Bundle \"{}\" is not currently available for sale.",
            bundle.name
        ));
    }
    let quantity = line.float("quantity");
    bundle_service::validate_stock(&bundle, branch_id, quantity, allow_negative_stock).await?;

    let retail = bundle_service::components_retail_total(&bundle, branch_id, allow_negative_stock).await?;
    let bundle_price = php::round(php::float(bundle.sale_price.clone()) * quantity, 2);
    let factor = if retail > 0.0 {
        bundle_price / (retail * quantity)
    } else {
        1.0
    };
    let components = bundle_service::expand(&bundle, quantity, branch_id, allow_negative_stock).await?;
    let group_key = str::ulid().to_string();
    let count = components.len();
    let mut allocated = 0.0;

    for (index, component) in components.into_iter().enumerate() {
        let total = if index + 1 == count {
            php::round(bundle_price - allocated, 2)
        } else {
            php::round(component.sale_price * component.quantity * factor, 2)
        };
        allocated += total;
        let unit_price = if component.quantity > 0.0 {
            total / component.quantity
        } else {
            0.0
        };
        let product = Product::scoped().await?.find(component.product_id).await?;
        let name = product.as_ref().map(|product| product.name.clone());

        let part = SaleLine::new(&json!({
            "product_id": component.product_id,
            "unit_id": component.unit_id,
            "quantity": component.quantity,
            "unit_price": unit_price,
            "batch_id": component.batch_id,
            "product_name": name.unwrap_or_else(|| format!("Product#{}", component.product_id)),
            "product_sku": product.as_ref().map(|product| product.sku.clone()),
            "vat_rate": product.map_or(0.0, |product| php::float(product.vat_rate)),
            "line_total": total,
            "_bundle_id": bundle.id,
            "_bundle_group_key": group_key,
        }));
        let rules = SaleRules {
            enforce_lot_stock: false,
            ..rules
        };
        Box::pin(sell_line(&part, invoice, rules)).await?;
    }

    Ok(())
}

/// A quantity without the zeros at its end.
fn units(quantity: f64) -> String {
    php::number_format_with(quantity, 4, ".", "")
        .trim_end_matches('0')
        .trim_end_matches('.')
        .to_owned()
}
