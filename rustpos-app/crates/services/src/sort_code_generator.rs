//! `App\Support\SortCodeGenerator`: the short code of a new category or department.

use laravel::model::Model;

use crate::support::text;
use crate::tenancy::Scoped;

/// The first five letters of the name in capitals, or `default` without any, and a number after it
/// when the code is taken. Deleted rows keep their code. `M`'s table has a `sort_code` column.
pub async fn generate<M: Scoped>(name: &str, default: &str) -> laravel::Result<String> {
    let letters: String = name.chars().filter(char::is_ascii_alphabetic).take(5).collect();
    let base = if letters.is_empty() {
        default.to_owned()
    } else {
        letters.to_ascii_uppercase()
    };
    let column = format!("{}.sort_code", <M as Model>::META.table);

    let mut code = base.clone();
    let mut counter = 1;
    while M::with_trashed()
        .await?
        .filter(text::eq(&column, &code)?)
        .exists()
        .await?
    {
        code = format!("{base}{counter}");
        counter += 1;
    }

    Ok(code)
}
