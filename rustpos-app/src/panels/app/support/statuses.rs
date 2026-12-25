//! `StatusLookup` and `HasStatusTabs`: the shop's own names and colours for a document's states.
//! PHP keeps them in its cache for ten minutes; here they are read each time.

use std::collections::BTreeMap;

use admin::prelude::*;
use admin::query::IntoQueryHook;
use laravel::db::col;

use crate::models::lookups::Status;

/// `StatusLookup::forContext($context)`: the active ones, in their order.
pub async fn for_context(context: &str) -> laravel::Result<Vec<Status>> {
    Status::scoped()
        .await?
        .filter(Status::context.eq(context) & Status::is_active.eq(true))
        .order_by(Status::sort_order.asc())
        .get()
        .await
}

/// `StatusLookup::options($context)`: code and name.
pub async fn options(context: &str) -> laravel::Result<Value> {
    let statuses = for_context(context).await?;

    Ok(pairs(statuses.into_iter().map(|status| (status.code, status.name))))
}

/// `StatusLookup::nameOf($context, $code)`.
pub async fn name_of(context: &str, code: &str) -> laravel::Result<String> {
    let status = for_context(context)
        .await?
        .into_iter()
        .find(|status| status.code == code);

    Ok(status.map_or_else(|| code.to_owned(), |status| status.name))
}

/// `StatusLookup::colorOfStatus($status)`: also for the statuses of GRNs and returned GRNs, which
/// have their own tables.
pub fn color_or_gray(color: Option<&str>) -> String {
    let color = color.map(str::trim).filter(|color| !color.is_empty());

    color.unwrap_or("gray").to_owned()
}

/// `StatusLookup::colorOf($context, $code)`.
pub async fn color_of(context: &str, code: &str) -> laravel::Result<String> {
    let status = for_context(context)
        .await?
        .into_iter()
        .find(|status| status.code == code);

    Ok(status.map_or_else(|| "gray".to_owned(), |status| status.color.unwrap_or_default()))
}

/// `HasStatusTabs::getTabs()`: "All", then a tab for each status, with the count of its rows.
pub async fn tabs<M: Scoped + Clone + Sync>(
    resource: &dyn Resource,
    context: &str,
    column: &'static str,
) -> laravel::Result<Vec<ListTab>> {
    let key = col(format!("{}.{column}", M::META.table));
    let counts: Vec<(Option<u64>, i64)> = resource
        .query()
        .await?
        .typed::<M>()
        .unordered()
        .select_column(key.clone())
        .select((key.clone(), col("*").count()))
        .group_by([key.clone()])
        .get()
        .await?;
    let total: i64 = counts.iter().map(|(_, count)| count).sum();
    let counts: BTreeMap<Option<u64>, i64> = counts.into_iter().collect();

    let mut tabs = vec![ListTab {
        key: "all".to_owned(),
        label: "All".to_owned(),
        badge: Some(total.to_string()),
        badge_color: None,
        icon: None,
        query: None,
    }];
    for status in for_context(context).await? {
        let condition = key.clone().eq(status.id);
        let count = counts.get(&Some(status.id)).copied().unwrap_or_default();
        tabs.push(ListTab {
            key: status.code,
            label: status.name,
            badge: Some(count.to_string()),
            badge_color: Some(status.color.unwrap_or_default()),
            icon: None,
            query: Some((move |_: Cx, query: Builder<M>| query.filter(condition.clone())).into_query_hook()),
        });
    }

    Ok(tabs)
}
