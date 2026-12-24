use laravel::console::{Console, command};
use laravel::model::create;
use laravel::validation::{Validate, ValidationError};

use crate::models::central::CentralAdmin;
use crate::support::{digest, php};

#[derive(Validate)]
struct Login {
    #[validate(required, email, unique(CentralAdmin::email))]
    email: String,
}

/// Create a master-control (landlord) administrator.
#[command("central:make-admin")]
async fn make_central_admin(
    /// Full name
    name: String,
    /// Login email
    email: String,
    /// Password (generated if omitted)
    #[arg(long)]
    password: Option<String>,
    console: &mut Console,
) -> laravel::Result<u8> {
    let login = Login {
        email: php::trim(&email).to_lowercase(),
    };
    match login.validate().await {
        Ok(()) => {}
        Err(ValidationError::Invalid(errors)) => {
            let first = errors.errors().iter().find_map(|(_, messages)| messages.first());
            console.error(first.map(ToString::to_string).unwrap_or_default());

            return Ok(1);
        }
        Err(ValidationError::Failed(error)) => return Err(error),
    }

    let password = password
        .filter(|password| !php::empty(Some(password)))
        .unwrap_or_else(|| random_password(16));
    create!(CentralAdmin {
        name: name,
        email: login.email.clone(),
        password: password.as_str(),
        is_active: true,
    })
    .await?;

    console.success("Central admin created.");
    console.table(["Email", "Password"], [[&login.email, &password]]);

    Ok(0)
}

/// `Str::password($length)`: at least one letter, one digit and one symbol, in any order.
fn random_password(length: usize) -> String {
    const LETTERS: &str = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ";
    const DIGITS: &str = "0123456789";
    const SYMBOLS: &str = r"~!#$%^&*()-_.,<>?/\{}[]|:;";

    let below = |limit: usize| digest::random_int(0, limit as u64 - 1) as usize;
    let pick = |from: &str| char::from(from.as_bytes()[below(from.len())]);
    let all = [LETTERS, DIGITS, SYMBOLS].concat();
    let mut password = vec![pick(LETTERS), pick(DIGITS), pick(SYMBOLS)];
    password.extend((password.len()..length).map(|_| pick(&all)));
    for last in (1..password.len()).rev() {
        password.swap(last, below(last + 1));
    }

    password.into_iter().collect()
}
