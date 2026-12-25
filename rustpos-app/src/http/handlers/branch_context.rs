//! `App\Http\Controllers\BranchContextController`: the branch that the user works in.

use laravel::prelude::*;
use laravel::session::Session;

use crate::support::php;
use crate::tenancy::context;

#[laravel::input]
#[validate(anyone)]
pub struct Selection {
    #[serde(default)]
    pub branch_id: Option<String>,
}

pub async fn select(session: Session, Valid(form): Valid<Selection>) -> laravel::Result<Response> {
    match form.branch_id.as_deref().filter(|id| !id.is_empty()) {
        None => {
            session.forget("selected_branch_id");
        }
        Some(id) => {
            let id = php::int(id).max(0) as u64;
            if context::current()
                .branches()
                .await?
                .iter()
                .any(|branch| branch.id == id)
            {
                session.put("selected_branch_id", id);
            }
        }
    }

    Ok(Redirect::back().with("branch_changed", true).into_response())
}
