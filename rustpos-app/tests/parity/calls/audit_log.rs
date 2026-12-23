use serde_json::{Value, json as value};

use super::json;
use crate::args::{Args, model};
use app::models::sales::Till;
use app::models::{AuditLog, Role, User};
use app::services::audit_log::{self, Subject};
use app::tenancy::Scoped;

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "record" => Some(record(args).await),
        "describe" => json(describe(args).await),
        _ => None,
    }
}

async fn record(args: &Args) -> laravel::Result<Value> {
    let context = match args.get(2, "context") {
        Value::Null => value!([]),
        context => context.clone(),
    };
    let action = args.text(0, "action");
    let description: Option<String> = args.to(4, "description");
    let log = audit_log::record_with(
        &action,
        subject(args).await?,
        context,
        args.to(3, "actorId"),
        description.as_deref(),
    )
    .await?;

    // PHP returns a row that it didn't save.
    Ok(log.map_or_else(|| value!({ "$model": AuditLog::PHP_CLASS }), |log| model(&log)))
}

async fn subject(args: &Args) -> laravel::Result<Subject> {
    Ok(match args.get(1, "subject")["$model"].as_str() {
        None => Subject::NONE,
        Some(User::PHP_CLASS) => (&args.model::<User>(1, "subject").await?).into(),
        Some(Role::PHP_CLASS) => (&args.model::<Role>(1, "subject").await?).into(),
        Some(Till::PHP_CLASS) => (&args.model::<Till>(1, "subject").await?).into(),
        Some(class) => panic!("add {class} here"),
    })
}

async fn describe(args: &Args) -> laravel::Result<String> {
    audit_log::describe(&args.model::<AuditLog>(0, "log").await?).await
}
