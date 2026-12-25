//! The modal nodes of `KIT.md`: `CanOpenModal`.

use serde_json::{Value, json};

use crate::action::ActionKind;
use crate::cx::Cx;

use super::live::{Live, Open};
use super::views;

impl Live<'_> {
    /// The open modals, from the outside in.
    pub async fn modals(&self) -> laravel::Result<Vec<Value>> {
        let mut modals = Vec::new();
        for open in self.open_actions().await? {
            modals.push(open.modal(&self.cx).await?);
        }

        Ok(modals)
    }
}

impl Open {
    async fn modal(&self, screen: &Cx) -> laravel::Result<Value> {
        let (props, cx, defaults) = (&self.action.props, &self.cx, self.action.kind.defaults());
        let confirms = props.flag_or("requiresConfirmation", defaults.confirms, cx).await?;
        let color = self.action.color_name(cx).await?;
        let width = match props.text("modalWidth", cx).await? {
            Some(width) => width,
            None if confirms => "md".to_owned(),
            None if self.action.exporter.is_some() => "md".to_owned(),
            None => "4xl".to_owned(),
        };
        let icon = match (props.text("modalIcon", cx).await?, defaults.modal_icon) {
            (Some(icon), _) => Some(icon),
            (None, Some(icon)) => Some(icon.to_owned()),
            (None, None) => confirms.then(|| "heroicon-o-exclamation-triangle".to_owned()),
        };
        let icon_color = match props.text("modalIconColor", cx).await? {
            Some(icon_color) => icon_color,
            None => color.clone().unwrap_or_else(|| "primary".to_owned()),
        };
        let centered = confirms || matches!(width.as_str(), "xs" | "sm");
        let (form, columns) = self.form_nodes(screen).await?;
        let mut modal = json!({
            "name": self.action.name,
            "heading": self.heading().await?,
            "description": self.description(confirms).await?,
            "icon": icon,
            "iconColor": icon_color,
            "width": width,
            "slideOver": props.flag("slideOver", cx).await?,
            "alignment": if centered { "center" } else { "start" },
            "contentHtml": views::html_of(props, "modalContent", "modalContentData", cx).await?,
            "form": form,
            "columns": columns,
            "submit": self.submit_button(confirms, color).await?,
            "cancel": self.cancel_button().await?,
            "footerActions": self.footer_actions().await?,
            // Filament centers a confirmation's buttons, which also turns their order round.
            "footerAlignment": confirms.then_some("center"),
            "closeByClickingAway": props.flag_or("closeModalByClickingAway", true, cx).await?,
        });
        if let Some(modal) = modal.as_object_mut() {
            modal.retain(|_, value| !value.is_null());
        }

        Ok(modal)
    }

    async fn heading(&self) -> laravel::Result<String> {
        if let Some(heading) = self.action.props.text("modalHeading", &self.cx).await? {
            return Ok(heading);
        }

        match self.action.kind.defaults().heading {
            Some(heading) => self.cx.host().text(heading, self.cx.any_record().as_ref()).await,
            None => self.action.label_text(&self.cx).await,
        }
    }

    async fn description(&self, confirms: bool) -> laravel::Result<Option<String>> {
        let description = self.action.props.text("modalDescription", &self.cx).await?;

        Ok(description.or_else(|| confirms.then(|| "Are you sure you would like to do this?".to_owned())))
    }

    async fn form_nodes(&self, screen: &Cx) -> laravel::Result<(Vec<Value>, Option<Value>)> {
        let Some(form) = &self.form else {
            return Ok((Vec::new(), None));
        };
        let cx = self.form_cx(screen);
        let columns = form.props.get("columns", &cx).await?;

        Ok((form.render(&cx).await?, (!columns.is_null()).then_some(columns)))
    }

    async fn submit_button(&self, confirms: bool, color: Option<String>) -> laravel::Result<Option<Value>> {
        let (props, defaults) = (&self.action.props, self.action.kind.defaults());
        let shown = self.action.kind != ActionKind::View;
        if !props.flag_or("modalSubmitAction", shown, &self.cx).await? {
            return Ok(None);
        }
        let label = match props.text("modalSubmitActionLabel", &self.cx).await? {
            Some(label) => label,
            None => defaults
                .submit
                .unwrap_or(if confirms { "Confirm" } else { "Submit" })
                .to_owned(),
        };
        let color = color
            .filter(|color| color != "gray")
            .unwrap_or_else(|| "primary".to_owned());
        let attributes = props.get("modalSubmitActionAttributes", &self.cx).await?;
        let attributes = if attributes.is_null() { json!({}) } else { attributes };

        Ok(Some(
            json!({ "label": label, "color": color, "attributes": attributes }),
        ))
    }

    async fn cancel_button(&self) -> laravel::Result<Option<Value>> {
        let props = &self.action.props;
        if !props.flag_or("modalCancelAction", true, &self.cx).await? {
            return Ok(None);
        }
        let default = self.action.kind.defaults().cancel.unwrap_or("Cancel");
        let label = props.text("modalCancelActionLabel", &self.cx).await?;

        Ok(Some(json!({ "label": label.unwrap_or_else(|| default.to_owned()) })))
    }

    /// The buttons between submit and cancel: "Create & create another".
    async fn footer_actions(&self) -> laravel::Result<Vec<Value>> {
        let creates_another = self.action.kind == ActionKind::Create
            && self.action.props.flag_or("createAnother", true, &self.cx).await?;
        if !creates_another {
            return Ok(Vec::new());
        }

        Ok(vec![json!({
            "type": "action",
            "name": "createAnother",
            "label": "Create & create another",
            "color": "gray",
            "view": "button",
            "size": "md",
            "call": { "method": "callMountedAction", "arguments": [{ "another": true }] },
        })])
    }
}
