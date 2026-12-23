//! `App\Support\LineCategory`: which main and sub category an unlisted line may be filed under.
//!
//! Both are optional, and what the terminal sends is only a payload, so every write path runs it
//! through here:
//!
//! - A sub category belongs to one main category, and that one wins over any other that was sent.
//! - An id that isn't a category of this workspace becomes "no category". It never fails: a
//!   category is no reason to refuse a sale at the till.

use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::models::catalog::{MainCategory, SubCategory};
use crate::support::mixed;
use crate::tenancy::Scoped;

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct LineCategories {
    pub main_category_id: Option<u64>,
    pub sub_category_id: Option<u64>,
}

/// The category columns that the insert of a line gets: only those with a value.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct LineCategoryColumns {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub main_category_id: Option<u64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub sub_category_id: Option<u64>,
}

pub async fn resolve(main_category_id: &Value, sub_category_id: &Value) -> laravel::Result<LineCategories> {
    if let Some(id) = mixed::id(sub_category_id)
        && let Some(sub) = SubCategory::scoped().await?.find(id).await?
    {
        return Ok(LineCategories {
            main_category_id: Some(sub.main_category_id),
            sub_category_id: Some(sub.id),
        });
    }

    let main = match mixed::id(main_category_id) {
        Some(id) => MainCategory::scoped().await?.find(id).await?,
        None => None,
    };

    Ok(LineCategories {
        main_category_id: main.map(|main| main.id),
        sub_category_id: None,
    })
}

/// [`resolve`], for a line that may be a product's. That one is filed under its product's
/// categories, whatever the payload claims.
pub async fn for_line(
    is_unlisted: bool,
    main_category_id: &Value,
    sub_category_id: &Value,
) -> laravel::Result<LineCategories> {
    if is_unlisted {
        resolve(main_category_id, sub_category_id).await
    } else {
        Ok(LineCategories::default())
    }
}

/// [`for_line`], as the columns of an insert.
pub async fn columns(
    is_unlisted: bool,
    main_category_id: &Value,
    sub_category_id: &Value,
) -> laravel::Result<LineCategoryColumns> {
    let LineCategories {
        main_category_id,
        sub_category_id,
    } = for_line(is_unlisted, main_category_id, sub_category_id).await?;

    Ok(LineCategoryColumns {
        main_category_id,
        sub_category_id,
    })
}
