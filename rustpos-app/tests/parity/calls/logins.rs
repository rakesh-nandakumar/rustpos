use serde_json::Value;

use super::json;
use crate::args::{Args, model};
use app::models::User;
use app::services::{device_sessions, device_token_service, login_otp_service, login_throttle, user_landing};
use app::support::rate_limiter;

/// `App\Services\LoginOtpService`.
pub async fn one_time_codes(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let mut user: User = match args.model(0, "user").await {
        Ok(user) => user,
        Err(error) => return Some(Err(error)),
    };

    match method {
        "issue" => json(login_otp_service::issue(&mut user).await),
        "send" => json(login_otp_service::send(&mut user).await),
        "verify" => json(login_otp_service::verify(&mut user, &args.text(1, "code")).await),
        "clear" => json(login_otp_service::clear(&mut user).await),
        "secondsUntilResend" => json(Ok(login_otp_service::seconds_until_resend(&user))),
        "attemptsRemaining" => json(Ok(login_otp_service::attempts_remaining(&user))),
        _ => None,
    }
}

/// `App\Services\LoginThrottle`.
pub async fn throttle(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "burstKey" => json(Ok(login_throttle::burst_key(
            &args.text(0, "email"),
            &args.text(1, "ip"),
        ))),
        "lockoutKey" => json(Ok(login_throttle::lockout_key(&args.text(0, "email")))),
        "tooManyAttempts" => json(login_throttle::too_many_attempts(&args.text(0, "burstKey")).await),
        "availableInSeconds" => json(login_throttle::available_in_seconds(&args.text(0, "burstKey")).await),
        "passwordMatches" => json(password_matches(args).await),
        "recordFailure" => json(record_failure(args).await),
        "clear" => json(clear(args).await),
        _ => None,
    }
}

async fn password_matches(args: &Args) -> laravel::Result<bool> {
    let user = args.optional_model::<User>(0, "user").await?;

    login_throttle::password_matches(user.as_ref(), &args.text(1, "password")).await
}

async fn record_failure(args: &Args) -> laravel::Result<()> {
    let mut user = args.optional_model::<User>(2, "user").await?;

    login_throttle::record_failure(&args.text(0, "burstKey"), &args.text(1, "lockoutKey"), user.as_mut()).await
}

async fn clear(args: &Args) -> laravel::Result<()> {
    let mut user = args.model::<User>(2, "user").await?;

    login_throttle::clear(&args.text(0, "burstKey"), &args.text(1, "lockoutKey"), &mut user).await
}

/// `App\Services\DeviceTokenService`.
pub async fn device_tokens(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "issue" => match args.model(0, "user").await {
            Ok(user) => json(device_token_service::issue(&user).await),
            Err(error) => Some(Err(error)),
        },
        "resolve" => {
            let found = device_token_service::resolve(&args.text(0, "rawToken")).await;
            json(found.map(|user| user.as_ref().map(model)))
        }
        _ => None,
    }
}

/// `App\Services\DeviceSessions`.
pub async fn sessions(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let guard: Option<String> = args.to(1, "guard");

    match (method, args.model::<User>(0, "user").await) {
        ("forUser", Ok(user)) => {
            json(device_sessions::for_user(user.id, guard.as_deref().unwrap_or("web"), None).await)
        }
        ("forUser", Err(error)) => Some(Err(error)),
        _ => None,
    }
}

/// `App\Services\UserLanding`.
pub async fn landing(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match (method, args.model::<User>(0, "user").await) {
        ("urlFor", Ok(user)) => json(user_landing::url_for(&user).await),
        ("urlFor", Err(error)) => Some(Err(error)),
        _ => None,
    }
}

/// The facade `RateLimiter`.
pub async fn rate_limiter(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let key = args.text(0, "key");

    match method {
        "tooManyAttempts" => json(rate_limiter::too_many_attempts(&key, args.to(1, "maxAttempts")).await),
        "hit" => json(rate_limiter::hit(&key, args.to(1, "decaySeconds")).await),
        "attempts" => json(rate_limiter::attempts(&key).await),
        "availableIn" => json(rate_limiter::available_in(&key).await),
        "clear" => json(rate_limiter::clear(&key).await),
        _ => None,
    }
}
