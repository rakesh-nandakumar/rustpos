//! `Filament\Actions`: buttons, with their confirmation or form in a modal.

use serde::Serialize;
use serde_json::Value;

use crate::cx::Cx;
use crate::dynamic::{Hook, IntoDynamic, hook};
use crate::export::Exporter;
use crate::props::{Props, dynamic, flags, setters};
use crate::record::Record;
use crate::schema::{Children, IntoChildren};

/// The Filament class of an action, which sets its label, icon, colour and what it does.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
pub enum ActionKind {
    Action,
    Group,
    Bulk,
    BulkGroup,
    Create,
    Edit,
    View,
    Delete,
    DeleteBulk,
    ForceDelete,
    ForceDeleteBulk,
    Restore,
    RestoreBulk,
    Replicate,
    Export,
    ExportBulk,
}

#[derive(Clone, Default)]
pub struct ActionHooks {
    /// `->action(..)`: the form's data is `cx.data()`, a bulk action's rows are `cx.records()`.
    pub action: Option<Hook<()>>,
    /// `->using(..)`, which replaces how the row is created, saved or deleted.
    pub using: Option<Hook<Option<Record>>>,
    pub fill_form: Option<Hook<Value>>,
    pub mount: Option<Hook<()>>,
    pub before: Vec<Hook<()>>,
    pub after: Vec<Hook<()>>,
    /// `->mutateFormDataUsing(..)`: the data is `cx.data()`.
    pub mutate_data: Option<Hook<Value>>,
}

#[derive(Clone)]
pub struct Action {
    pub kind: ActionKind,
    pub name: String,
    pub props: Props,
    pub hooks: ActionHooks,
    pub form: Option<Children>,
    /// The actions of a group.
    pub actions: Vec<Action>,
    /// What an export action exports.
    pub exporter: Option<&'static dyn Exporter>,
}

macro_rules! kinds {
    ($($(#[$doc:meta])* $class:ident => $kind:ident, $name:literal;)+) => {$(
        $(#[$doc])*
        pub struct $class;

        impl $class {
            pub fn make() -> Action {
                Action::of(ActionKind::$kind, $name)
            }
        }
    )+};
}

kinds! {
    CreateAction => Create, "create";
    EditAction => Edit, "edit";
    ViewAction => View, "view";
    DeleteAction => Delete, "delete";
    DeleteBulkAction => DeleteBulk, "delete";
    ForceDeleteAction => ForceDelete, "forceDelete";
    ForceDeleteBulkAction => ForceDeleteBulk, "forceDelete";
    RestoreAction => Restore, "restore";
    RestoreBulkAction => RestoreBulk, "restore";
    ReplicateAction => Replicate, "replicate";
    ExportAction => Export, "export";
    ExportBulkAction => ExportBulk, "export";
}

pub struct BulkAction;

impl BulkAction {
    pub fn make(name: impl Into<String>) -> Action {
        Action::of(ActionKind::Bulk, name)
    }
}

pub struct ActionGroup;

impl ActionGroup {
    pub fn make(actions: impl IntoIterator<Item = Action>) -> Action {
        Action {
            actions: actions.into_iter().collect(),
            ..Action::of(ActionKind::Group, "group")
        }
    }
}

pub struct BulkActionGroup;

impl BulkActionGroup {
    pub fn make(actions: impl IntoIterator<Item = Action>) -> Action {
        Action {
            actions: actions.into_iter().collect(),
            ..Action::of(ActionKind::BulkGroup, "bulkGroup")
        }
    }
}

impl Action {
    pub fn make(name: impl Into<String>) -> Self {
        Self::of(ActionKind::Action, name)
    }

    pub fn of(kind: ActionKind, name: impl Into<String>) -> Self {
        Self {
            kind,
            name: name.into(),
            props: Props::default(),
            hooks: ActionHooks::default(),
            form: None,
            actions: Vec::new(),
            exporter: None,
        }
    }

    #[must_use]
    pub fn prop<Marker>(mut self, name: &'static str, value: impl IntoDynamic<Marker>) -> Self {
        self.props.set(name, dynamic(value));
        self
    }

    #[must_use]
    pub fn named(mut self, name: impl Into<String>) -> Self {
        self.name = name.into();
        self
    }

    setters! {
        label => "label";
        icon => "icon";
        icon_position => "iconPosition";
        color => "color";
        size => "size";
        tooltip => "tooltip";
        badge => "badge";
        badge_color => "badgeColor";
        url => "url";
        extra_attributes => "extraAttributes";
        key_bindings => "keyBindings";
        /// Browser-side JavaScript to run instead of a request.
        alpine_click_handler => "alpineClickHandler";
        modal_heading => "modalHeading";
        modal_description => "modalDescription";
        modal_submit_action_label => "modalSubmitActionLabel";
        modal_cancel_action_label => "modalCancelActionLabel";
        modal_icon => "modalIcon";
        modal_icon_color => "modalIconColor";
        modal_width => "modalWidth";
        /// A Jinja view, by its Blade name, or HTML.
        modal_content => "modalContent";
        modal_content_data => "modalContentData";
        success_notification_title => "successNotificationTitle";
        failure_notification_title => "failureNotificationTitle";
        success_redirect_url => "successRedirectUrl";
        /// More attributes of the modal's submit button: `->modalSubmitAction(fn ($action) => ..)`.
        modal_submit_action_attributes => "modalSubmitActionAttributes";
        /// `->submit('save')`: the button submits the page's form.
        submit => "submit";
    }

    flags! {
        requires_confirmation, requires_confirmation_when => "requiresConfirmation";
        open_url_in_new_tab, open_url_in_new_tab_when => "openUrlInNewTab";
        outlined, outlined_when => "outlined";
        disabled, disabled_when => "disabled";
        hidden, hidden_when => "hidden";
        visible, visible_when => "visible";
        slide_over, slide_over_when => "slideOver";
        /// `->modalSubmitAction(false)` is `modal_submit_action_when(false)`.
        modal_submit_action, modal_submit_action_when => "modalSubmitAction";
        modal_cancel_action, modal_cancel_action_when => "modalCancelAction";
        close_modal_by_clicking_away, close_modal_by_clicking_away_when => "closeModalByClickingAway";
        deselect_records_after_completion, deselect_records_after_completion_when => "deselectRecordsAfterCompletion";
        create_another, create_another_when => "createAnother";
    }

    /// `->authorize(..)`: hides the action, and refuses to open or run it.
    #[must_use]
    pub fn authorize<Marker>(self, allowed: impl IntoDynamic<Marker>) -> Self {
        self.prop("authorize", allowed)
    }

    #[must_use]
    pub fn button(self) -> Self {
        self.prop("view", "button")
    }

    #[must_use]
    pub fn link(self) -> Self {
        self.prop("view", "link")
    }

    #[must_use]
    pub fn icon_button(self) -> Self {
        self.prop("view", "iconButton")
    }

    /// `->schema([..])` and `->form([..])`: the modal's form.
    #[must_use]
    pub fn schema<Marker>(mut self, components: impl IntoChildren<Marker>) -> Self {
        self.form = Some(components.into_children());
        self
    }

    /// `->exporter(ProductExporter::class)`.
    #[must_use]
    pub fn exporter(mut self, exporter: &'static dyn Exporter) -> Self {
        self.exporter = Some(exporter);
        self
    }

    /// `->action(fn (array $data, Model $record) => ..)`: read them from `cx.data()` and
    /// `cx.record::<Model>()`.
    #[must_use]
    pub fn action<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.hooks.action = Some(hook(callback));
        self
    }

    /// `->using(..)`: creates, saves or deletes the row in place of the kit, and returns it. `None`
    /// from a delete means that it failed.
    #[must_use]
    pub fn using<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<Record>>> + Send + 'static,
    {
        self.hooks.using = Some(hook(callback));
        self
    }

    /// `->fillForm(..)`: the form's data, in place of its defaults or the record's columns.
    #[must_use]
    pub fn fill_form<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        self.hooks.fill_form = Some(hook(callback));
        self
    }

    /// `->mountUsing(..)`: runs once the form has its defaults, and changes them with `cx.set(..)`.
    #[must_use]
    pub fn mount_using<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.hooks.mount = Some(hook(callback));
        self
    }

    #[must_use]
    pub fn mutate_data_using<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        self.hooks.mutate_data = Some(hook(callback));
        self
    }

    #[must_use]
    pub fn before<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.hooks.before.push(hook(callback));
        self
    }

    #[must_use]
    pub fn after<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.hooks.after.push(hook(callback));
        self
    }
}
