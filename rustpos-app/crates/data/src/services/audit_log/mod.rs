//! `App\Services\AuditLog`: writes the audit trail, and words its entries.
//!
//! ```ignore
//! audit_log::record("invoice.created", &invoice, json!({ "reference": invoice.invoice_number })).await?;
//! ```

mod descriptions;

use laravel::db;
use laravel::model::create;
use serde_json::Value;

use crate::models::{AuditLog, User};
use crate::support::json::PhpJson;
use crate::support::{clock, php};
use crate::tenancy::{Scoped, context};

/// The row an entry is about. Pass `&model` or `Option<&model>`, or [`Subject::NONE`].
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Subject {
    class: Option<&'static str>,
    id: Option<u64>,
}

impl Subject {
    /// An entry about no row in particular.
    pub const NONE: Self = Self { class: None, id: None };

    fn of<M: Scoped>(model: &M) -> Self {
        let key = M::META.key.name();
        let field = M::META.columns.iter().find(|field| field.name == key);
        let id = field.and_then(|field| match (field.value)(model) {
            db::Value::UnsignedInteger(id) => id,
            db::Value::Integer(id) => id.and_then(|id| u64::try_from(id).ok()),
            _ => None,
        });

        Self {
            class: Some(M::PHP_CLASS),
            id,
        }
    }
}

impl<M: Scoped> From<&M> for Subject {
    fn from(model: &M) -> Self {
        Self::of(model)
    }
}

impl<M: Scoped> From<Option<&M>> for Subject {
    fn from(model: Option<&M>) -> Self {
        model.map_or(Self::NONE, Self::of)
    }
}

/// `AuditLog::record($action, $subject, $context)`: records what the signed-in tenant user did.
///
/// Without a tenant, such as a sign-in on the central domain, it writes nothing and returns
/// `None`, where PHP returns a row it didn't save.
pub async fn record(action: &str, subject: impl Into<Subject>, context: Value) -> laravel::Result<Option<AuditLog>> {
    record_with(action, subject, context, None, None).await
}

/// [`record`] with `$actorId`, the user who did it when nobody is signed in, and `$description`,
/// the text to show in place of the action's own.
pub async fn record_with(
    action: &str,
    subject: impl Into<Subject>,
    context: Value,
    actor_id: Option<u64>,
    description: Option<&str>,
) -> laravel::Result<Option<AuditLog>> {
    let Subject { class, id } = subject.into();
    let current = context::current();
    if current.tenant_id().is_none_or(|id| id == 0) {
        return Ok(None);
    }

    // An actor is always a tenant's user: in the central panel, the default guard's ids belong to
    // another table and must never be written here.
    let actor = match actor_id.or_else(|| current.web_user().map(|user| user.id)) {
        Some(id) if id != 0 => User::scoped().await?.find(id).await?,
        _ => None,
    };
    let description = match description {
        Some(description) => description.to_owned(),
        None => {
            let name = actor.as_ref().map_or("System", |actor| &actor.name);
            descriptions::describe(action, name, name_of(class, id).as_deref(), &context)?
        }
    };

    create!(AuditLog {
        actor_id: actor.map(|actor| actor.id),
        action,
        description: Some(description),
        subject_type: class.map(str::to_owned),
        subject_id: id,
        context: PhpJson(context),
        ip: current.ip(),
        created_at: clock::now(),
    })
    .await
    .map(Some)
}

/// `AuditLog::describe($log)`: the entry's sentence, worded now if the row has none.
pub async fn describe(log: &AuditLog) -> laravel::Result<String> {
    if let Some(description) = log.description.as_deref().filter(|text| !php::empty(Some(text))) {
        return Ok(descriptions::sentence(description));
    }

    let name = match (log.actor.try_loaded(), log.actor_id) {
        (Some(actor), _) => actor.as_ref().map(|actor| actor.name.clone()),
        (None, Some(id)) => User::scoped().await?.find(id).await?.map(|actor| actor.name),
        (None, None) => None,
    };
    let subject = name_of(log.subject_type.as_deref(), log.subject_id);

    descriptions::describe(
        &log.action,
        name.as_deref().unwrap_or("System"),
        subject.as_deref(),
        &log.context,
    )
}

/// `class_basename($class).'#'.($id ?? '?')`.
fn name_of(class: Option<&str>, id: Option<u64>) -> Option<String> {
    let class = class.filter(|class| !php::empty(Some(class)))?;
    let name = class.rsplit(['\\', '/']).next().unwrap_or(class);

    Some(match id {
        Some(id) => format!("{name}#{id}"),
        None => format!("{name}#?"),
    })
}
