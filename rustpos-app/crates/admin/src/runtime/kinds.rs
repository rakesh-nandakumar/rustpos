//! What each of Filament's action classes sets for itself: texts, icon, colour and confirmation.
//! `tests/kit/actions.rs` compares them with what the PHP classes say.

use crate::action::ActionKind;
use crate::record::Record;

use super::host::{Host, title_case};

/// Texts may name the model (`:label`, `:Label`), its plural (`:Plural`) or the row (`:title`).
#[derive(Clone, Copy, Default)]
pub(crate) struct Defaults {
    pub label: Option<&'static str>,
    pub heading: Option<&'static str>,
    pub submit: Option<&'static str>,
    pub cancel: Option<&'static str>,
    pub success: Option<&'static str>,
    pub color: Option<&'static str>,
    /// A `Heroicon`, without the prefix of its set.
    pub icon: Option<&'static str>,
    pub shows_icon: ShowsIcon,
    pub modal_icon: Option<&'static str>,
    pub confirms: bool,
    pub key_bindings: &'static [&'static str],
}

/// Where a built-in icon appears.
#[derive(Clone, Copy, Default, PartialEq, Eq)]
pub(crate) enum ShowsIcon {
    #[default]
    Always,
    InTablesAndGroups,
    InGroups,
}

const NONE: Defaults = Defaults {
    label: None,
    heading: None,
    submit: None,
    cancel: None,
    success: None,
    color: None,
    icon: None,
    shows_icon: ShowsIcon::Always,
    modal_icon: None,
    confirms: false,
    key_bindings: &[],
};

impl ActionKind {
    pub(crate) const fn defaults(self) -> Defaults {
        match self {
            Self::Action | Self::Bulk => NONE,
            Self::Group => Defaults {
                label: Some("Actions"),
                icon: Some("ellipsis-vertical"),
                ..NONE
            },
            Self::BulkGroup => Defaults {
                label: Some("Bulk actions"),
                icon: Some("ellipsis-vertical"),
                color: Some("gray"),
                ..NONE
            },
            Self::Create => Defaults {
                label: Some("New :label"),
                heading: Some("Create :Label"),
                submit: Some("Create"),
                success: Some("Created"),
                icon: Some("plus"),
                shows_icon: ShowsIcon::InGroups,
                ..NONE
            },
            Self::Edit => Defaults {
                label: Some("Edit"),
                heading: Some("Edit :title"),
                submit: Some("Save changes"),
                success: Some("Saved"),
                color: Some("primary"),
                icon: Some("pencil-square"),
                shows_icon: ShowsIcon::InTablesAndGroups,
                ..NONE
            },
            Self::View => Defaults {
                label: Some("View"),
                heading: Some("View :title"),
                cancel: Some("Close"),
                color: Some("gray"),
                icon: Some("eye"),
                shows_icon: ShowsIcon::InTablesAndGroups,
                ..NONE
            },
            Self::Delete => Defaults {
                label: Some("Delete"),
                heading: Some("Delete :title"),
                shows_icon: ShowsIcon::InTablesAndGroups,
                key_bindings: &["mod+d"],
                ..DELETES
            },
            Self::ForceDelete => Defaults {
                label: Some("Force delete"),
                heading: Some("Force delete :title"),
                shows_icon: ShowsIcon::InTablesAndGroups,
                ..DELETES
            },
            Self::DeleteBulk => Defaults {
                label: Some("Delete selected"),
                heading: Some("Delete selected :Plural"),
                ..DELETES
            },
            Self::ForceDeleteBulk => Defaults {
                label: Some("Force delete selected"),
                heading: Some("Force delete selected :Plural"),
                ..DELETES
            },
            Self::Restore => Defaults {
                label: Some("Restore"),
                heading: Some("Restore :title"),
                shows_icon: ShowsIcon::InTablesAndGroups,
                ..RESTORES
            },
            Self::RestoreBulk => Defaults {
                label: Some("Restore selected"),
                heading: Some("Restore selected :Plural"),
                ..RESTORES
            },
            Self::Replicate => Defaults {
                label: Some("Replicate"),
                heading: Some("Replicate :title"),
                submit: Some("Replicate"),
                success: Some("Replicated"),
                icon: Some("square-2-stack"),
                shows_icon: ShowsIcon::InTablesAndGroups,
                ..NONE
            },
            Self::Export | Self::ExportBulk => Defaults {
                label: Some("Export :plural"),
                heading: Some("Export :Plural"),
                submit: Some("Export"),
                success: Some("Export started"),
                color: Some("gray"),
                icon: Some("arrow-down-tray"),
                shows_icon: ShowsIcon::InGroups,
                ..NONE
            },
        }
    }

    /// Whether it works on the selected rows.
    pub const fn is_bulk(self) -> bool {
        matches!(
            self,
            Self::Bulk | Self::DeleteBulk | Self::ForceDeleteBulk | Self::RestoreBulk | Self::ExportBulk
        )
    }

    pub const fn is_group(self) -> bool {
        matches!(self, Self::Group | Self::BulkGroup)
    }
}

const DELETES: Defaults = Defaults {
    submit: Some("Delete"),
    success: Some("Deleted"),
    color: Some("danger"),
    icon: Some("trash"),
    modal_icon: Some("heroicon-o-trash"),
    confirms: true,
    ..NONE
};

const RESTORES: Defaults = Defaults {
    submit: Some("Restore"),
    success: Some("Restored"),
    color: Some("gray"),
    icon: Some("arrow-uturn-left"),
    modal_icon: Some("heroicon-o-arrow-uturn-left"),
    confirms: true,
    ..NONE
};

impl Host {
    /// A default text with the names of the model and the row in it.
    pub async fn text(&self, text: &str, record: Option<&Record>) -> laravel::Result<String> {
        if !text.contains(':') {
            return Ok(text.to_owned());
        }
        let title = match text.contains(":title") {
            true => self.title_of(record).await?,
            false => String::new(),
        };

        Ok(text
            .replace(":label", &self.label)
            .replace(":Label", &title_case(&self.label))
            .replace(":plural", &self.plural_label)
            .replace(":Plural", &title_case(&self.plural_label))
            .replace(":title", &title))
    }
}
