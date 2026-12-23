//! `App\Services\MenuSync`: brings the `menu_items` table in line with the
//! [menu definition](crate::support::menu_definition) without wiping it, so ids stay as they are on
//! a live system.
//!
//! - A node that is new is created.
//! - A node that exists but differs (renamed, moved, new actions, new order) is updated.
//! - A node that was removed earlier and is back in the definition is restored.
//! - A row that is no longer in the definition is soft-deleted.
//!
//! Nodes are matched by module and route, or by name under the same parent for a group, which has
//! no key. Running it twice changes nothing.

use laravel::db;
use laravel::model::{create, update};
use serde::{Deserialize, Serialize};
use serde_json::json;

use crate::models::MenuItem;
use crate::support::json::PhpJson;
use crate::support::menu_definition::{self, MenuNode};
use crate::support::shared;
use crate::tenancy::Scoped;
use crate::tenancy::soft_deletes::SoftDeletes;

/// How many rows [`run`] changed.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct Stats {
    pub created: i64,
    pub updated: i64,
    pub restored: i64,
    pub removed: i64,
}

pub async fn run() -> laravel::Result<Stats> {
    shared::transaction(async |_| {
        let mut stats = Stats::default();
        let mut seen = Vec::new();
        sync_nodes(menu_definition::tree(), None, &mut seen, &mut stats).await?;

        let gone = MenuItem::scoped()
            .await?
            .filter(MenuItem::id.is_not_in(seen))
            .get()
            .await?;
        for mut item in gone {
            item.trash().await?;
            stats.removed += 1;
        }

        Ok(stats)
    })
    .await
}

async fn sync_nodes(
    nodes: &[MenuNode],
    parent_id: Option<u64>,
    seen: &mut Vec<u64>,
    stats: &mut Stats,
) -> laravel::Result<()> {
    for (order, node) in (0u16..).zip(nodes) {
        let actions = PhpJson(json!(node.actions));
        let item = match find(node, parent_id, seen).await? {
            None => {
                stats.created += 1;
                create!(MenuItem {
                    parent_id,
                    name: node.name,
                    icon: node.icon.map(str::to_owned),
                    route_name: node.route_name.map(str::to_owned),
                    module_key: node.module_key.map(str::to_owned),
                    actions,
                    order,
                    is_active: true,
                })
                .await?
            }
            Some(mut item) => {
                if item.is_trashed() {
                    item.restore().await?;
                    stats.restored += 1;
                } else if differs(&item, node, parent_id, order) {
                    stats.updated += 1;
                }
                update!(item {
                    parent_id,
                    name: node.name,
                    icon: node.icon.map(str::to_owned),
                    route_name: node.route_name.map(str::to_owned),
                    module_key: node.module_key.map(str::to_owned),
                    actions,
                    order,
                    is_active: true,
                })
                .await?;
                item
            }
        };
        seen.push(item.id);

        Box::pin(sync_nodes(node.children, Some(item.id), seen, stats)).await?;
    }

    Ok(())
}

/// `$item->isDirty()`, once it is filled with what the node says.
fn differs(item: &MenuItem, node: &MenuNode, parent_id: Option<u64>, order: u16) -> bool {
    item.parent_id != parent_id
        || item.name != node.name
        || item.icon.as_deref() != node.icon
        || item.route_name.as_deref() != node.route_name
        || item.module_key.as_deref() != node.module_key
        || item.actions.0 != json!(node.actions)
        || item.order != order
        || !item.is_active
}

async fn find(node: &MenuNode, parent_id: Option<u64>, seen: &[u64]) -> laravel::Result<Option<MenuItem>> {
    let items = MenuItem::with_trashed()
        .await?
        .filter(MenuItem::id.is_not_in(seen.iter().copied()));
    let items = match node.module_key {
        // Several links can share one permission module (Customer Report and Customer Payments).
        // Keep each route's own menu row.
        Some(module) => {
            let route = node.route_name;
            items
                .filter(MenuItem::module_key.eq(module))
                .order_by(db::raw!("case when route_name = {route} then 0 else 1 end"))
        }
        None => {
            let items = items
                .filter(MenuItem::module_key.is_null())
                .filter(MenuItem::name.eq(node.name));
            match parent_id {
                Some(parent_id) => items.filter(MenuItem::parent_id.eq(parent_id)),
                None => items.filter(MenuItem::parent_id.is_null()),
            }
        }
    };

    // A live row wins over a removed one with the same identity.
    items.order_by(db::raw!("deleted_at is null desc")).first().await
}
