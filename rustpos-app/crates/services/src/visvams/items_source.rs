//! `App\Support\Visvams\ItemsSource`: VISVAM TRADERS' refreshed item sheet of 2026-12-15, a flat
//! list of every item with its one supplier by master code. The supplier master only checks each
//! item's supplier and adds one that the workspace no longer has. Suppliers newer than the master
//! are known by the sheet's name only.
//!
//! The sheet has no department or category: a product keeps the category that its item code is
//! filed under in the workspace now. As before, every row stays a product of its own.

use std::collections::HashSet;
use std::path::Path;

use indexmap::IndexMap;
use serde_json::Value;

use super::source::{self, FOLDER, Item, MAX_QUANTITY, Pinned, SUPPLIER_MASTER, Supplier};
use crate::support::{exceptions, php, tenant_data_migrations};

pub const ITEMS: Pinned = Pinned {
    file: "visvam_traders_items_with_suppliers.json",
    sha256: "20dcdf29a77665fdb2cad77f2164e6131e37610cd7350f71ee2f821ec38983c4",
    rows: 44130,
};

/// The review flags a row can carry, with what each means.
pub const FLAGS: [(&str, &str); 17] = [
    (
        "item_code_duplicate",
        "Another row already uses this item code; this one got a suffixed SKU and no barcode.",
    ),
    (
        "name_missing",
        "The source has no trade name; the product is named after its item code.",
    ),
    (
        "supplier_low_confidence",
        "The source marked its supplier match as low confidence.",
    ),
    (
        "supplier_matched_manually",
        "The source matched its supplier by hand (the report row was split differently).",
    ),
    (
        "supplier_not_in_master",
        "The supplier is newer than the supplier master; it is matched by name, or added with the code the sheet gives.",
    ),
    (
        "supplier_added",
        "The workspace no longer had this supplier; it was added back from the supplier master.",
    ),
    (
        "supplier_archived",
        "The supplier is archived (deleted) in the workspace; the product still names it.",
    ),
    (
        "category_not_carried_over",
        "The item code was not in the catalogue before, so the product is filed under \"To Categorise\".",
    ),
    ("no_selling_price", "The cash price is 0."),
    ("no_cost", "The source has no cost."),
    ("selling_price_below_cost", "The cash price is below the cost."),
    (
        "discount_above_selling_price",
        "The fixed discount is more than the cash price, so no Max. Cashier Discount was set.",
    ),
    (
        "percentage_discount",
        "The source gives the discount as a percentage (\"15%\"); the Max. Cashier Discount is that percentage.",
    ),
    (
        "quantity_unreadable",
        "The source could not read the available quantity (a barcode was printed in its place); no stock was posted. Check it in the system.",
    ),
    (
        "negative_quantity_not_posted",
        "The available quantity is negative; no stock was posted.",
    ),
    (
        "quantity_outlier_held",
        "The available quantity is beyond any real stock (a code typed into the quantity); no stock was posted.",
    ),
    (
        "fractional_quantity",
        "The available quantity has a fraction, so the product uses a unit that allows fractions.",
    ),
];

#[derive(Debug, Default)]
pub struct ItemsSource {
    /// By supplier code, as the master has them.
    pub suppliers: IndexMap<String, Supplier>,
    /// Code to name, for suppliers that the sheet has and the master does not.
    pub new_suppliers: IndexMap<String, String>,
    pub products: Vec<Item>,
}

impl ItemsSource {
    pub fn load() -> laravel::Result<Self> {
        Self::load_from(&tenant_data_migrations::data_path(FOLDER, ""))
    }

    pub fn load_from(directory: &Path) -> laravel::Result<Self> {
        let mut sheet = Self::default();
        sheet.read_suppliers(&source::read(directory, &SUPPLIER_MASTER, "JSON")?)?;
        sheet.read_items(source::read(directory, &ITEMS, "JSON")?)?;

        Ok(sheet)
    }

    fn read_suppliers(&mut self, data: &Value) -> laravel::Result<()> {
        let rows = data["suppliers"]
            .as_array()
            .filter(|rows| rows.len() == SUPPLIER_MASTER.rows);
        let Some(rows) = rows else {
            return Err(exceptions::runtime(
                "VISVAM supplier master has an unexpected structure or row count.",
            ));
        };

        for (index, row) in rows.iter().enumerate() {
            let code = source::text(&row["supplier_code"])
                .filter(|code| source::is_supplier_code(code) && !self.suppliers.contains_key(code));
            let (Some(code), Some(name)) = (code, source::text(&row["company_name"])) else {
                return Err(exceptions::runtime(format!(
                    "VISVAM supplier master row {} has no valid or a repeated code.",
                    index + 1
                )));
            };
            self.suppliers.insert(
                code.clone(),
                Supplier {
                    code,
                    name,
                    category: source::text(&row["category"]),
                    city: source::meaningful(&row["city"]),
                    contact_person: None,
                    phone: source::text(&row["phone"]),
                    fax: source::text(&row["fax"]),
                    credit_days: row["credit_days"].as_i64().filter(|days| (0..=365).contains(days)),
                },
            );
        }

        Ok(())
    }

    fn read_items(&mut self, data: Value) -> laravel::Result<()> {
        let rows = match data {
            Value::Array(rows) if rows.len() == ITEMS.rows => rows,
            _ => {
                return Err(exceptions::runtime(format!(
                    "VISVAM item sheet is not a list of {} items.",
                    ITEMS.rows
                )));
            }
        };

        // Every real item code, so that a code made up for a duplicate can never take a code
        // that a later row really has.
        let taken: HashSet<String> = rows
            .iter()
            .filter_map(|item| source::text(&item["item_code"]))
            .map(|code| source::key(&code))
            .collect();
        let mut codes = HashSet::new();
        self.products.reserve(rows.len());
        for (index, item) in rows.into_iter().enumerate() {
            let product = self.product(index + 1, item, &mut codes, &taken)?;
            self.products.push(product);
        }

        Ok(())
    }

    fn product(
        &mut self,
        row: usize,
        item: Value,
        codes: &mut HashSet<String>,
        taken: &HashSet<String>,
    ) -> laravel::Result<Item> {
        if !item.is_object() {
            return Err(exceptions::runtime(format!("VISVAM item row {row} is not an object.")));
        }

        let item_code = source::text(&item["item_code"]);
        let name = source::text(&item["trade_name"]);
        let supplier_code = source::text(&item["supplier_id"]);

        // A discount is an amount (15) or a percentage of the cash price ("15%").
        let mut discount_type = "fixed";
        let discount = match item["fixed_discount"].as_str().and_then(percentage) {
            Some(percent) => {
                if percent > 0.0 {
                    discount_type = "percentage";
                }
                Some(percent)
            }
            None => source::money(&item["fixed_discount"]),
        };

        // An unreadable quantity is null in the source: no stock, and flagged.
        let unreadable = item["available_qty"].is_null();
        let quantity = if unreadable {
            Some(0.0)
        } else {
            source::quantity(&item["available_qty"])
        };
        let price = source::money(&item["cash_price"]);
        let cost = source::money(&item["cost"]);

        let (Some(item_code), Some(supplier_code), Some(price), Some(discount), Some(quantity)) =
            (item_code, supplier_code, price, discount, quantity)
        else {
            return Err(invalid(row));
        };
        if !item["cost"].is_null() && cost.is_none() {
            return Err(invalid(row));
        }

        // A master supplier must be named as the master names it. A newer supplier is known by
        // its name in the sheet, the same for every row that uses its code.
        let mut flags = Vec::new();
        let supplier_name = source::text(&item["supplier_name"]);
        match self.suppliers.get(&supplier_code) {
            Some(supplier) => {
                if supplier_name.is_none_or(|name| source::key(&name) != source::key(&supplier.name)) {
                    return Err(exceptions::runtime(format!(
                        "VISVAM item row {row}: supplier {supplier_code} is not named as in the supplier master."
                    )));
                }
            }
            None => {
                let consistent = supplier_name.filter(|name| {
                    let known = self.new_suppliers.get(&supplier_code).unwrap_or(name);
                    source::is_supplier_code(&supplier_code) && source::key(known) == source::key(name)
                });
                let Some(name) = consistent else {
                    return Err(exceptions::runtime(format!(
                        "VISVAM item row {row}: supplier {supplier_code} is not in the supplier master and has no consistent name."
                    )));
                };
                self.new_suppliers.insert(supplier_code.clone(), name);
                flags.push("supplier_not_in_master");
            }
        }

        let price = php::round(price, 2);
        let cost = cost.map(|cost| php::round(cost, 2));
        let mut discount = php::round(discount, 2);

        // Identity: the item code is the SKU and the barcode it is scanned by.
        let (sku, barcode) = if codes.contains(&source::key(&item_code)) {
            flags.push("item_code_duplicate");
            (source::suffixed(&item_code, codes, taken), None)
        } else {
            (item_code.clone(), Some(item_code.clone()))
        };
        codes.insert(source::key(&sku));

        let name = name.unwrap_or_else(|| {
            flags.push("name_missing");
            item_code
        });

        match item["supplier_match"]["status"].as_str() {
            Some("MATCHED_LOW_CONFIDENCE") => flags.push("supplier_low_confidence"),
            Some("MATCHED_MANUAL") => flags.push("supplier_matched_manually"),
            _ => {}
        }

        // Prices. The fixed discount is the most a cashier may take off.
        if price <= 0.0 {
            flags.push("no_selling_price");
        }
        match cost {
            None => flags.push("no_cost"),
            Some(cost) if price > 0.0 && cost > price => flags.push("selling_price_below_cost"),
            Some(_) => {}
        }
        if discount_type == "percentage" {
            flags.push("percentage_discount");
        } else if discount > price {
            flags.push("discount_above_selling_price");
            discount = 0.0;
        }

        // Stock. Only a real positive quantity becomes opening stock.
        let mut opening_quantity = 0.0;
        if unreadable {
            flags.push("quantity_unreadable");
        } else if quantity < 0.0 {
            flags.push("negative_quantity_not_posted");
        } else if quantity > MAX_QUANTITY {
            flags.push("quantity_outlier_held");
        } else {
            opening_quantity = quantity;
        }
        let fractional = (quantity - quantity.round()).abs() > 0.000_01;
        if fractional {
            flags.push("fractional_quantity");
        }

        Ok(Item {
            row,
            sku,
            barcode,
            name,
            selling_price: price,
            cost,
            max_discount: discount,
            max_discount_type: discount_type,
            quantity,
            opening_quantity,
            fractional,
            supplier_code,
            flags,
            original: item,
        })
    }
}

fn invalid(row: usize) -> laravel::Error {
    exceptions::runtime(format!(
        "VISVAM item row {row} has no item code or supplier, or an invalid price or quantity."
    ))
}

/// `"15%"` as 15: up to 100, with spaces allowed around the number and the sign.
fn percentage(text: &str) -> Option<f64> {
    let space = |c: char| matches!(c, ' ' | '\t' | '\n' | '\u{b}' | '\u{c}' | '\r');
    let number = text.trim_matches(space).strip_suffix('%')?.trim_end_matches(space);
    let digits = |part: &str| !part.is_empty() && part.bytes().all(|byte| byte.is_ascii_digit());
    let (whole, fraction) = number.split_once('.').map_or((number, None), |(w, f)| (w, Some(f)));
    if !digits(whole) || !fraction.is_none_or(digits) {
        return None;
    }

    number.parse().ok().filter(|percent| *percent <= 100.0)
}

#[cfg(test)]
mod tests {
    use super::percentage;

    #[test]
    fn reads_percentage_discounts() {
        assert_eq!(percentage(" 15 % "), Some(15.0));
        assert_eq!(percentage("7.5%"), Some(7.5));
        assert_eq!(percentage("101%"), None);
        assert_eq!(percentage(".5%"), None);
        assert_eq!(percentage("15"), None);
        assert_eq!(percentage("-1%"), None);
    }
}
