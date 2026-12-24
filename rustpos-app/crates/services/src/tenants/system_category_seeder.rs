//! `Database\Seeders\SystemCategorySeeder`: the protected "Packaging & Add-ons" category that every
//! business has, with ordinary sub categories to start from. The POS hides it while it has no
//! products.

use laravel::model::{create, update};

use crate::models::catalog::{MainCategory, SubCategory};
use crate::tenancy::Scoped;

const PACKAGING_SUB_CATEGORIES: [(&str, &str); 4] = [
    ("BAGS", "Shopping Bags"),
    ("GIFTBOX", "Gift Boxes"),
    ("GIFTPACK", "Gift Packing"),
    ("OTHR", "Other Add-ons"),
];

/// Adds what the current business is missing.
pub async fn run() -> laravel::Result<()> {
    let mut packaging = match MainCategory::packaging().await? {
        Some(category) => category,
        None => {
            create!(MainCategory {
                sort_code: MainCategory::SYSTEM_PACKAGING,
                name: MainCategory::SYSTEM_PACKAGING_NAME,
                description: "Chargeable packaging and add-ons sold alongside a sale — bags, gift boxes, wrapping.",
                is_active: true,
                is_system: true,
            })
            .await?
        }
    };

    // The business had the category from before the system owned it.
    if !packaging.is_system {
        update!(packaging { is_system: true }).await?;
    }

    for (sort_code, name) in PACKAGING_SUB_CATEGORIES {
        let known = SubCategory::scoped()
            .await?
            .filter(SubCategory::main_category_id.eq(packaging.id))
            .filter(SubCategory::sort_code.eq(sort_code))
            .exists()
            .await?;
        if !known {
            create!(SubCategory {
                main_category_id: packaging.id,
                sort_code: sort_code,
                name: name,
                is_active: true,
            })
            .await?;
        }
    }

    Ok(())
}
