//! What the actions of a screen get from it: the model's labels, permissions and default addresses.

use crate::action::ActionKind;
use crate::page::{Page, PageKind, RelationManager};
use crate::record::Record;
use crate::resource::Resource;
use crate::value::State;

/// The page, relation manager or widget that a request talks to.
#[derive(Clone, Default)]
pub(crate) struct Host {
    pub page: Option<&'static dyn Page>,
    pub resource: Option<&'static dyn Resource>,
    pub relation: Option<&'static dyn RelationManager>,
    /// The PHP class of the rows.
    pub model: &'static str,
    pub label: String,
    pub plural_label: String,
    /// The column that names a row, when the resource doesn't.
    pub record_title: Option<String>,
}

impl Host {
    pub fn kind(&self) -> Option<PageKind> {
        self.page.map(|page| page.kind())
    }

    /// `getRecordTitle($record)`: the model's label when it has none.
    pub async fn title_of(&self, record: Option<&Record>) -> laravel::Result<String> {
        let title = match (record, &self.record_title, self.resource) {
            (Some(record), Some(column), _) => record.get(column).filled_text(),
            (Some(record), None, Some(resource)) => resource.record_title(record).await?,
            _ => None,
        };
        let on_record = matches!(self.kind(), Some(PageKind::EditRecord | PageKind::ViewRecord));

        Ok(title.unwrap_or_else(|| match on_record && self.relation.is_none() {
            true => title_case(&self.label),
            false => self.label.clone(),
        }))
    }

    /// Who may see an action without its own `authorize`: the application configures the built-in
    /// ones to ask the resource, on the resource's own pages only.
    pub async fn allows(&self, action: ActionKind, record: Option<&Record>) -> laravel::Result<bool> {
        let Some(resource) = self.resource.filter(|_| self.asks_resource()) else {
            return Ok(true);
        };

        match (action, record) {
            (ActionKind::Create, _) => resource.can_create().await,
            (ActionKind::DeleteBulk, _) => resource.can_delete_any().await,
            (ActionKind::ForceDeleteBulk, _) => resource.can_force_delete_any().await,
            (ActionKind::RestoreBulk, _) => resource.can_restore_any().await,
            (ActionKind::View, Some(record)) => resource.can_view(record).await,
            (ActionKind::Edit, Some(record)) => resource.can_edit(record).await,
            (ActionKind::Delete, Some(record)) => resource.can_delete(record).await,
            (ActionKind::ForceDelete, Some(record)) => resource.can_force_delete(record).await,
            (ActionKind::Restore, Some(record)) => resource.can_restore(record).await,
            _ => Ok(true),
        }
    }

    fn asks_resource(&self) -> bool {
        self.relation.is_none()
            && matches!(
                self.kind(),
                Some(PageKind::ListRecords | PageKind::ManageRecords | PageKind::ViewRecord | PageKind::EditRecord)
            )
    }

    /// `getDefaultActionUrl($action)`: the resource's own page for it.
    pub async fn url_of(&self, action: ActionKind, record: Option<&Record>) -> laravel::Result<Option<String>> {
        let Some(resource) = self.resource.filter(|_| self.relation.is_none()) else {
            return Ok(None);
        };
        let page = match action {
            ActionKind::Create => "create",
            ActionKind::Edit if self.kind() != Some(PageKind::EditRecord) => "edit",
            ActionKind::View if self.kind() != Some(PageKind::ViewRecord) => "view",
            _ => return Ok(None),
        };
        if !resource.has_page(page) || (page != "create" && record.is_none()) {
            return Ok(None);
        }

        resource.url(page, record).await.map(Some)
    }
}

/// Filament's `get_model_label()`: `App\Models\MainCategory` is "main category".
pub(crate) fn label_of_class(class: &str) -> String {
    let name = class.rsplit('\\').next().unwrap_or_default();
    let mut label = String::new();
    for character in name.chars() {
        if character.is_uppercase() && !label.is_empty() {
            label.push(' ');
        }
        label.extend(character.to_lowercase());
    }

    label
}

/// Laravel's `Str::ucwords($label)`.
pub(crate) fn title_case(label: &str) -> String {
    label.split_inclusive(char::is_whitespace).map(ucfirst).collect()
}

/// Laravel's `Str::ucfirst($text)`.
pub(crate) fn ucfirst(text: &str) -> String {
    let mut characters = text.chars();

    characters
        .next()
        .map(|first| first.to_uppercase().chain(characters).collect())
        .unwrap_or_default()
}
