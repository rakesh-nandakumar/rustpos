//! `App\Support\Visvams\CatalogueSource`: the VISVAM TRADERS catalogue as first delivered, a
//! supplier master and every item filed under department, main category and sub category.
//!
//! VISVAM keeps exactly one supplier per item: the same goods bought from two suppliers are
//! entered twice, under two item codes, so that a return can always be sent back to the right
//! supplier. So every row stays a product of its own: rows are never merged by name.

use std::collections::{HashMap, HashSet};
use std::path::Path;

use indexmap::IndexMap;
use serde_json::{Map, Value};

use super::source::{self, FOLDER, Item, MAX_QUANTITY, Pinned, SUPPLIER_MASTER, Supplier};
use crate::support::{exceptions, php, tenant_data_migrations};

pub const PRODUCTS: Pinned = Pinned {
    file: "visvam_traders_products_with_suppliers.json",
    sha256: "bfb23db2cb9b2e5d1f8b73f19672618b2da7a08bffbbaccc938466502c3494aa",
    rows: 43917,
};

/// The review flags a product row can carry, with what each means.
pub const FLAGS: [(&str, &str); 12] = [
    (
        "item_code_missing",
        "No item code in the source; the product got a generated SKU and no barcode.",
    ),
    (
        "item_code_duplicate",
        "Another row already uses this item code; this one got a suffixed SKU and no barcode.",
    ),
    (
        "supplier_name_completed",
        "The supplier name was cut off in the source and was completed from the supplier master.",
    ),
    (
        "supplier_low_confidence",
        "The source marked its supplier match as low confidence.",
    ),
    ("no_selling_price", "The cash price is 0."),
    ("no_cost", "The source has no cost."),
    ("selling_price_below_cost", "The cash price is below the cost."),
    (
        "discount_above_selling_price",
        "The fixed discount is more than the cash price, so no Max. Cashier Discount was set.",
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
    (
        "quantity_only_in_zero_stock_report",
        "Stock above 0 that the source found only in the zero-stock report.",
    ),
];

#[derive(Clone, Debug)]
pub struct CatalogueProduct {
    pub department: String,
    pub main_category: String,
    pub sub_category: String,
    pub item: Item,
}

#[derive(Debug, Default)]
pub struct CatalogueSource {
    /// By supplier code, in the master's order.
    pub suppliers: IndexMap<String, Supplier>,
    pub products: Vec<CatalogueProduct>,
    /// Each file's `source` section, by file.
    pub reports: Map<String, Value>,
}

/// What the supplier master says a supplier has.
struct Declared {
    products: i64,
    in_stock: i64,
}

/// What the rows share while they are read.
#[derive(Default)]
struct Reading {
    /// The master's code for a supplier name, and whether the name was completed from it.
    resolved: HashMap<String, (String, bool)>,
    /// The SKUs given out, by key.
    codes: HashSet<String>,
    /// Every item code in the file, by key, so that a code made up for a duplicate or a missing
    /// one can never take a code that a later row really has.
    taken: HashSet<String>,
    zero_report_only: HashSet<String>,
}

impl CatalogueSource {
    pub fn load() -> laravel::Result<Self> {
        Self::load_from(&tenant_data_migrations::data_path(FOLDER, ""))
    }

    pub fn load_from(directory: &Path) -> laravel::Result<Self> {
        let suppliers = source::read(directory, &SUPPLIER_MASTER, "a JSON object")?;
        let products = source::read(directory, &PRODUCTS, "a JSON object")?;
        let mut catalogue = Self::default();
        catalogue
            .reports
            .insert(SUPPLIER_MASTER.file.to_owned(), suppliers["source"].clone());
        catalogue
            .reports
            .insert(PRODUCTS.file.to_owned(), products["source"].clone());
        let declared = catalogue.read_suppliers(&suppliers)?;
        catalogue.read_products(&products, &declared)?;

        Ok(catalogue)
    }

    /// "General" before "Default Department", in the source's order.
    pub fn departments(&self) -> Vec<String> {
        let mut seen = HashSet::new();

        self.products
            .iter()
            .filter(|product| seen.insert(product.department.as_str()))
            .map(|product| product.department.clone())
            .collect()
    }

    fn read_suppliers(&mut self, data: &Value) -> laravel::Result<HashMap<String, Declared>> {
        let rows = data["suppliers"].as_array().filter(|rows| {
            rows.len() == SUPPLIER_MASTER.rows && data["total_suppliers"].as_u64() == Some(rows.len() as u64)
        });
        let Some(rows) = rows else {
            return Err(exceptions::runtime(
                "VISVAM supplier master has an unexpected structure or row count.",
            ));
        };

        let mut names = HashSet::new();
        let mut declared = HashMap::new();
        for (index, row) in rows.iter().enumerate() {
            let code = source::text(&row["supplier_code"]).filter(|code| source::is_supplier_code(code));
            let (Some(code), Some(name)) = (code, source::text(&row["company_name"])) else {
                return Err(exceptions::runtime(format!(
                    "VISVAM supplier master row {} has no valid code or name.",
                    index + 1
                )));
            };
            if self.suppliers.contains_key(&code) || !names.insert(source::key(&name)) {
                return Err(exceptions::runtime(format!(
                    "VISVAM supplier master repeats {code} / {name}."
                )));
            }

            let credit = &row["credit_days"];
            let credit_days = credit.as_i64().filter(|days| (0..=365).contains(days));
            if !credit.is_null() && credit_days.is_none() {
                return Err(exceptions::runtime(format!(
                    "VISVAM supplier {code} has invalid credit days."
                )));
            }

            declared.insert(
                code.clone(),
                Declared {
                    products: whole(&row["product_count"]),
                    in_stock: whole(&row["products_in_stock"]),
                },
            );
            self.suppliers.insert(
                code.clone(),
                Supplier {
                    code,
                    name,
                    category: source::text(&row["category"]),
                    city: source::meaningful(&row["city"]),
                    contact_person: source::meaningful(&row["contact_person"]),
                    phone: source::text(&row["phone"]),
                    fax: source::text(&row["fax"]),
                    credit_days,
                },
            );
        }

        Ok(declared)
    }

    fn read_products(&mut self, data: &Value, declared: &HashMap<String, Declared>) -> laravel::Result<()> {
        let departments = &data["departments"];
        if !(departments.is_array() || departments.is_object())
            || data["total_products"].as_u64() != Some(PRODUCTS.rows as u64)
        {
            return Err(exceptions::runtime("VISVAM product file has an unexpected structure."));
        }

        let summary = &data["supplier_mapping_summary"];
        let mut reading = Reading {
            zero_report_only: source::children(summary, "qty_above_zero_but_only_in_zero_report")
                .into_iter()
                .filter_map(|entry| source::text(&entry["item_code"]))
                .collect(),
            ..Reading::default()
        };
        let departments = source::children(data, "departments");
        for department in &departments {
            for main in source::children(department, "main_categories") {
                for sub in source::children(main, "sub_categories") {
                    for product in source::children(sub, "products") {
                        if let Some(code) = source::text(&product["item_code"]) {
                            reading.taken.insert(source::key(&code));
                        }
                    }
                }
            }
        }

        let mut row = 0;
        for department in departments {
            let department_name = source::text(&department["department"]);
            for main in source::children(department, "main_categories") {
                let main_name = source::text(&main["main_category"]);
                for sub in source::children(main, "sub_categories") {
                    let (Some(department_name), Some(main_name), Some(sub_name)) =
                        (&department_name, &main_name, source::text(&sub["sub_category"]))
                    else {
                        return Err(exceptions::runtime(
                            "VISVAM product file has a department or category without a name.",
                        ));
                    };
                    for product in source::children(sub, "products") {
                        row += 1;
                        let item = self.product(row, [department_name, main_name, &sub_name], product, &mut reading)?;
                        self.products.push(CatalogueProduct {
                            department: department_name.clone(),
                            main_category: main_name.clone(),
                            sub_category: sub_name.clone(),
                            item,
                        });
                    }
                }
            }
        }

        if row != PRODUCTS.rows {
            return Err(exceptions::runtime(format!(
                "VISVAM product file holds {row} products, not the {} it declares.",
                PRODUCTS.rows
            )));
        }

        self.check_supplier_counts(declared)
    }

    /// The supplier master counts each supplier's items and items in stock: every one must agree
    /// with the product file, or a name was matched wrongly.
    fn check_supplier_counts(&self, declared: &HashMap<String, Declared>) -> laravel::Result<()> {
        let mut counts: HashMap<&str, (i64, i64)> = HashMap::new();
        for product in &self.products {
            let count = counts.entry(&product.item.supplier_code).or_default();
            count.0 += 1;
            count.1 += i64::from(product.item.quantity > 0.0);
        }
        for (code, supplier) in &self.suppliers {
            let (products, in_stock) = counts.get(code.as_str()).copied().unwrap_or_default();
            if declared
                .get(code)
                .is_none_or(|said| said.products != products || said.in_stock != in_stock)
            {
                return Err(exceptions::runtime(format!(
                    "VISVAM supplier {code} ({}) does not match its item counts in the product file.",
                    supplier.name
                )));
            }
        }

        Ok(())
    }

    fn product(
        &self,
        row: usize,
        [department, main, sub]: [&str; 3],
        product: &Value,
        reading: &mut Reading,
    ) -> laravel::Result<Item> {
        let Some(fields) = product.as_object() else {
            return Err(exceptions::runtime(format!(
                "VISVAM product row {row} is not an object."
            )));
        };

        let name = source::text(&product["trade_name"]);
        let supplier_name = source::text(&product["supplier_name"]);
        let cost_given = &product["cost"];
        let (price, cost, discount, quantity) = (
            source::money(&product["cash_price"]),
            source::money(cost_given),
            source::money(&product["fixed_discount"]),
            source::quantity(&product["available_qty"]),
        );
        let (Some(name), Some(supplier_name), Some(price), Some(discount), Some(quantity)) =
            (name, supplier_name, price, discount, quantity)
        else {
            return Err(invalid(row));
        };
        if !cost_given.is_null() && cost.is_none() {
            return Err(invalid(row));
        }

        let mut flags = Vec::new();
        let price = php::round(price, 2);
        let cost = cost.map(|cost| php::round(cost, 2));
        let mut discount = php::round(discount, 2);

        // Identity: the item code is the SKU and the barcode it is scanned by.
        let item_code = source::text(&product["item_code"]);
        let (sku, barcode) = match &item_code {
            None => {
                flags.push("item_code_missing");
                (format!("VISVAM-NOCODE-{row}"), None)
            }
            Some(code) if reading.codes.contains(&source::key(code)) => {
                flags.push("item_code_duplicate");
                (source::suffixed(code, &reading.codes, &reading.taken), None)
            }
            Some(code) => (code.clone(), Some(code.clone())),
        };
        if !reading.codes.insert(source::key(&sku)) {
            return Err(exceptions::runtime(format!(
                "VISVAM product row {row}: SKU {sku} is already used."
            )));
        }

        // Supplier: by name, as the product file has no supplier id.
        let (supplier_code, completed) = match reading.resolved.get(&supplier_name) {
            Some(found) => found.clone(),
            None => {
                let found = self.resolve_supplier(&supplier_name, row)?;
                reading.resolved.insert(supplier_name, found.clone());
                found
            }
        };
        if completed {
            flags.push("supplier_name_completed");
        }
        if product["supplier_match"]["status"] == "MATCHED_LOW_CONFIDENCE" {
            flags.push("supplier_low_confidence");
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
        if discount > price {
            flags.push("discount_above_selling_price");
            discount = 0.0;
        }

        // Stock. Only a real positive quantity becomes opening stock.
        let mut opening_quantity = 0.0;
        if quantity < 0.0 {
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
        if quantity > 0.0
            && item_code
                .as_ref()
                .is_some_and(|code| reading.zero_report_only.contains(code))
        {
            flags.push("quantity_only_in_zero_stock_report");
        }

        // PHP's array union: the three names first, then what the row holds besides them.
        let mut original = Map::new();
        original.insert("department".to_owned(), department.into());
        original.insert("main_category".to_owned(), main.into());
        original.insert("sub_category".to_owned(), sub.into());
        for (field, value) in fields {
            if !original.contains_key(field) {
                original.insert(field.clone(), value.clone());
            }
        }

        Ok(Item {
            row,
            sku,
            barcode,
            name,
            selling_price: price,
            cost,
            max_discount: discount,
            max_discount_type: "fixed",
            quantity,
            opening_quantity,
            fractional,
            supplier_code,
            flags,
            original: Value::Object(original),
        })
    }

    /// The master's code for a supplier name of the product file: the same name, or, for a name
    /// the report cut off, the one master name that begins with it.
    fn resolve_supplier(&self, name: &str, row: usize) -> laravel::Result<(String, bool)> {
        let wanted = source::key(name);
        let mut matches = Vec::new();
        for (code, supplier) in &self.suppliers {
            let candidate = source::key(&supplier.name);
            if candidate == wanted {
                return Ok((code.clone(), false));
            }
            if wanted.len() >= 8 && candidate.starts_with(&wanted) {
                matches.push(code);
            }
        }
        if let [only] = matches[..] {
            return Ok((only.clone(), true));
        }

        Err(exceptions::runtime(format!(
            "VISVAM product row {row}: supplier \"{name}\" is not (or not uniquely) in the supplier master."
        )))
    }
}

fn invalid(row: usize) -> laravel::Error {
    exceptions::runtime(format!(
        "VISVAM product row {row} has a missing name or supplier, or an invalid price or quantity."
    ))
}

/// `(int) ($value ?? -1)`.
fn whole(value: &Value) -> i64 {
    match value {
        Value::Null => -1,
        Value::Number(number) => number
            .as_i64()
            .unwrap_or_else(|| number.as_f64().unwrap_or_default() as i64),
        Value::String(text) => php::int(text),
        Value::Bool(value) => i64::from(*value),
        Value::Array(items) => i64::from(!items.is_empty()),
        Value::Object(map) => i64::from(!map.is_empty()),
    }
}
