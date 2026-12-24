//! `$model->relation()->sync($ids)` of a many-to-many relation.

use std::collections::HashSet;

use laravel::db::{col, values};

use crate::support::{clock, shared};

pub(super) struct Pivot {
    pub table: &'static str,
    pub owner: &'static str,
    pub related: &'static str,
    /// `withTimestamps()`.
    pub timestamps: bool,
}

impl Pivot {
    /// Leaves exactly `ids` linked to the owner. Links that stay aren't written.
    pub async fn sync(&self, owner_id: u64, ids: &[u64]) -> laravel::Result<()> {
        let links = shared::table(self.table).filter(col(self.owner).eq(owner_id));
        let linked: Vec<u64> = links.clone().pluck(self.related).await?;

        let wanted: HashSet<u64> = ids.iter().copied().collect();
        let removed: Vec<u64> = linked.iter().copied().filter(|id| !wanted.contains(id)).collect();
        if !removed.is_empty() {
            links.filter(col(self.related).is_in(removed)).delete().await?;
        }

        let mut seen: HashSet<u64> = linked.into_iter().collect();
        for id in ids.iter().copied().filter(|id| seen.insert(*id)) {
            let mut row = values! {}.set(self.owner, owner_id).set(self.related, id);
            if self.timestamps {
                row = row.set("created_at", clock::now()).set("updated_at", clock::now());
            }
            shared::table(self.table).insert(row).await?;
        }

        Ok(())
    }
}
