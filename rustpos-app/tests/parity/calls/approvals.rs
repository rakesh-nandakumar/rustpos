use serde::Serialize;
use serde_json::{Map, Value, json as value};

use super::json;
use crate::args::{Args, model, models};
use app::models::User;
use app::models::promotions::DiscountAuthorization;
use app::models::sales::Invoice;
use app::models::settings::ApprovalPassword;
use app::services::{approval_passwords, discount_authorization_service as codes};
use app::support::exceptions;

/// `App\Services\ApprovalPasswords`.
pub async fn passwords(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let text = |name: &str| args.text(0, name);

    match method {
        "purposes" => Some(Ok(approval_passwords::purposes()
            .iter()
            .map(|(purpose, label)| ((*purpose).to_owned(), Value::from(*label)))
            .collect())),
        "categories" => Some(Ok(approval_passwords::categories()
            .iter()
            .map(|category| {
                let mut row = Map::from_iter([
                    ("label".to_owned(), category.label.into()),
                    ("description".to_owned(), category.description.into()),
                    ("purposes".to_owned(), value!(category.purposes)),
                ]);
                if !category.exclusive_purposes.is_empty() {
                    row.insert("exclusive_purposes".to_owned(), value!(category.exclusive_purposes));
                }
                (category.key.to_owned(), Value::Object(row))
            })
            .collect())),
        "categoryLabel" => json(Ok(approval_passwords::category_label(&text("category")))),
        "purposeLabel" => json(Ok(approval_passwords::purpose_label(&text("purpose")))),
        "covers" => json(Ok(approval_passwords::covers(
            &text("category"),
            &args.text(1, "purpose"),
        ))),
        "worksFor" => json(Ok(approval_passwords::works_for(&text("category")))),
        "normalise" => json(Ok(approval_passwords::normalise(&text("input")))),
        "enabled" => json(approval_passwords::enabled().await),
        "availableActiveTills" => Some(
            approval_passwords::available_active_tills()
                .await
                .map(|tills| models(&tills)),
        ),
        "anyFor" => json(approval_passwords::any_for(&text("purpose")).await),
        "managesPasswords" => {
            answer(async { approval_passwords::manages_passwords(&args.model::<User>(0, "user").await?).await }).await
        }
        "asks" => {
            answer(async {
                let user = args.optional_model::<User>(1, "user").await?;
                approval_passwords::asks(&text("purpose"), user.as_ref()).await
            })
            .await
        }
        "approverFor" => {
            let (purpose, input) = (text("purpose"), args.text(1, "input"));
            let found = approval_passwords::approver_for(&purpose, &input, args.to(2, "tillId"));
            answer(async { Ok(found.await?.as_ref().map(model)) }).await
        }
        "create" => answer(async { Ok(model(&approval_passwords::create(args.get(0, "data")).await?)) }).await,
        "setTills" => {
            answer(async {
                approval_passwords::set_tills(&args.model(0, "password").await?, args.get(1, "tillIds")).await
            })
            .await
        }
        "changePassword" => {
            answer(async {
                let mut password: ApprovalPassword = args.model(0, "password").await?;
                approval_passwords::change_password(&mut password, &args.text(1, "new")).await
            })
            .await
        }
        "remove" => answer(async { approval_passwords::remove(&args.model(0, "password").await?).await }).await,
        "markUsed" => {
            answer(async {
                let mut password: ApprovalPassword = args.model(0, "password").await?;
                approval_passwords::mark_used(&mut password).await
            })
            .await
        }
        "auditContext" => {
            answer(async { approval_passwords::audit_context(&args.model(0, "password").await?).await }).await
        }
        _ => None,
    }
}

/// `App\Services\DiscountAuthorizationService`.
pub async fn discount_codes(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "generate" => answer(async { Ok(models(&codes::generate(args.get(0, "data")).await?)) }).await,
        "reveal" => answer(async { codes::reveal(&args.model(0, "authorization").await?).await }).await,
        "revoke" => {
            answer(async {
                let mut authorization: DiscountAuthorization = args.model(0, "authorization").await?;
                let reason: Option<String> = args.to(1, "reason");
                codes::revoke(&mut authorization, reason.as_deref()).await
            })
            .await
        }
        "verify" => answer(verify(args)).await,
        "approverFor" => {
            answer(async {
                let cashier: User = args.model(1, "cashier").await?;
                let found = codes::approver_for(&args.text(0, "code"), &cashier).await?;
                Ok(found.as_ref().map(model))
            })
            .await
        }
        "spend" => {
            answer(async {
                let spent = codes::spend(
                    &mut args.model(0, "authorization").await?,
                    &args.model::<Invoice>(1, "invoice").await?,
                    &args.model(2, "cashier").await?,
                    args.float(3, "belowLimitTotal"),
                    args.get(4, "details"),
                    args.get(5, "carriedOver").as_bool().unwrap_or(false),
                )
                .await?;
                Ok(model(&spent))
            })
            .await
        }
        "format" => json(Ok(codes::format(&args.text(0, "code")))),
        _ => None,
    }
}

async fn verify(args: &Args) -> laravel::Result<Value> {
    let cashier: User = args.model(1, "cashier").await?;
    let lock = args.get(3, "lock").as_bool().unwrap_or(false);
    let code = codes::verify(&args.text(0, "code"), &cashier, args.to(2, "branchId"), lock).await?;

    Ok(model(&code))
}

/// PHP's `rescue($callback, $rescue, false)`, so that a scenario goes on after a rejected code. The
/// callback is a closure that its setup made, so `$rescue`, which PHP returns when the callback
/// throws, says what to run: `{ "verify": [code, cashier, branchId] }`.
pub async fn rescue(parameters: &Value) -> Option<laravel::Result<Value>> {
    let rescue = &parameters["rescue"];
    let args = Args::from(rescue["verify"].clone());

    Some(Ok(match verify(&args).await {
        Ok(code) => code,
        Err(_) => rescue.clone(),
    }))
}

/// A result as JSON, with `abort(403)` as the exception that PHP throws for it.
async fn answer<T: Serialize>(result: impl Future<Output = laravel::Result<T>>) -> Option<laravel::Result<Value>> {
    json(result.await.map_err(|error| {
        if error.status().as_u16() == 403 {
            let message = error.to_string();
            let message = if message == "Forbidden" { String::new() } else { message };
            return exceptions::exception("Symfony\\Component\\HttpKernel\\Exception\\HttpException", message);
        }

        error
    }))
}
