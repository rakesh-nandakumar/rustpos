//! `App\Filament\Actions\DeviceSessionsAction`: where someone is signed in, to read.

use admin::prelude::*;

use crate::services::device_sessions;
use crate::tenancy::context;

/// `DeviceSessionsAction::make($guard)`. The list it's on says who may open it, with
/// `.authorize(..)`.
pub fn device_sessions_action(guard: &'static str) -> Action {
    Action::make("sessions")
        .label("Sessions")
        .icon("heroicon-o-computer-desktop")
        .modal_heading(|cx: Cx| format!("Sessions: {}", owner(&cx).get("name").text()))
        .modal_content("filament.users.device-sessions")
        .modal_content_data(move |cx: Cx| async move {
            let current = context::current().session_id();
            let id = owner(&cx).key().id().unwrap_or_default();

            Ok(json!({
                "sessions": device_sessions::for_user(id, guard, current.as_deref()).await?,
                "available": device_sessions::are_available(),
            }))
        })
        .modal_submit_action_when(false)
        .modal_cancel_action_label("Close")
}

fn owner(cx: &Cx) -> Record {
    cx.any_record().expect("an action of a row has the row")
}
