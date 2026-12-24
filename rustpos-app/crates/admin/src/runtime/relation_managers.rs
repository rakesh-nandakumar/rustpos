//! `Filament\Resources\RelationManagers`: related tables on an edit or a view page.

use async_trait::async_trait;
use serde_json::{Value, json};

use crate::cx::Cx;
use crate::page::{PageKind, RelationManager};
use crate::record::Record;
use crate::resource::Resource;
use crate::screen::Screen;
use crate::table::Table;
use crate::value::State;

use super::embed::embed;
use super::pages::{PageScreen, params_of_page, require};
use super::tables;

pub(crate) struct RelationScreen {
    pub relation: &'static dyn RelationManager,
    pub resource: &'static dyn Resource,
    pub page: PageKind,
    pub owner: Record,
}

#[async_trait]
impl Screen for RelationScreen {
    fn name(&self) -> String {
        name_of(self.resource, self.relation)
    }

    async fn boot(&self, cx: &Cx) -> laravel::Result<()> {
        cx.set_record(self.owner.clone());

        Ok(())
    }

    async fn authorize(&self, _cx: &Cx) -> laravel::Result<()> {
        require(self.relation.can_view_for_record(&self.owner, self.page).await?)
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        match self.table(cx).await? {
            Some(table) => table.mount(cx).await,
            None => Ok(()),
        }
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Option<Table>> {
        let mut table = self.relation.table(cx).await?;
        if !table.props.has("heading") {
            table = table.heading(self.relation.title());
        }

        tables::of_relation(table, self.relation.relationship(), &self.owner, cx).map(Some)
    }

    async fn call(&self, _cx: &Cx, method: &str, _arguments: &[Value]) -> laravel::Result<()> {
        Err(data::support::exceptions::runtime(format!(
            "Public method [{method}] not found on component"
        )))
    }

    async fn render(&self, cx: &Cx) -> laravel::Result<Value> {
        let content = match self.table(cx).await? {
            Some(table) => vec![json!({ "type": "EmbeddedTable", "key": "table", "table": table.render(cx).await? })],
            None => Vec::new(),
        };

        Ok(json!({ "type": "relationManager", "content": content }))
    }
}

fn name_of(resource: &dyn Resource, relation: &dyn RelationManager) -> String {
    format!("{}.relations.{}", resource.config().slug, relation.relationship())
}

impl PageScreen {
    /// The managers that the user may see, as tabs when there are several, with the open one.
    pub async fn relation_managers(&self, cx: &Cx) -> laravel::Result<Value> {
        let shows_them = matches!(self.page.kind(), PageKind::EditRecord | PageKind::ViewRecord);
        let (Some(resource), Some(owner), true) = (self.resource(), cx.screen_record(), shows_them) else {
            return Ok(Value::Null);
        };
        let mut managers = Vec::new();
        for (index, relation) in resource.relations().into_iter().enumerate() {
            if relation.can_view_for_record(&owner, self.page.kind()).await? {
                managers.push((index.to_string(), relation));
            }
        }
        let Some((first, _)) = managers.first() else {
            return Ok(Value::Null);
        };
        let mut active = cx.property("activeRelationManager").text();
        if !managers.iter().any(|(key, _)| *key == active) {
            active = first.clone();
            cx.set_property("activeRelationManager", active.clone());
        }

        let (mut items, mut content) = (Vec::new(), Vec::new());
        for (key, relation) in managers {
            if key == active {
                let name = name_of(resource, relation);
                let params = params_of_page(self, cx).into();
                content.push(embed(cx, &format!("relation-{key}"), &name, params, true).await?);
            }
            items.push(json!({
                "key": key,
                "label": relation.title(),
                "badge": relation.badge(&owner).await?,
                "icon": relation.icon(),
            }));
        }

        Ok(json!({ "active": active, "items": items, "content": content }))
    }
}
