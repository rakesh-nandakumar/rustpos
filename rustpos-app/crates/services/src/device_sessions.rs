//! `App\Services\DeviceSessions`: where a user is signed in.

use std::time::Duration;

use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;
use laravel::config::session::Driver;
use laravel::crypt;
use laravel::db::{self, col};
use laravel::time::tz::TimeZone;
use laravel::time::{Timestamp, ToSpan, Unit};
use serde::Serialize;

use crate::support::shared;

/// Where a session on this app holds the landlord operator, as `{"id": .., "fingerprint": ..}`. The
/// framework's guard is for the tenants' users.
pub const CENTRAL_LOGIN: &str = "login_central";

/// `Auth::guard($guard)->getName()` ends with `sha1(SessionGuard::class)`.
const LOGIN_KEY_SUFFIX: &str = "59ba36addc2b2f9401580f014c7f58ea4e30989d";

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct DeviceSession {
    pub ip_address: Option<String>,
    pub user_agent: Option<String>,
    pub last_active: String,
    pub is_current: bool,
}

struct Seen {
    at: i64,
    session: DeviceSession,
}

/// Whether there are sessions to list: only the database can be asked for them.
pub fn are_available() -> bool {
    matches!(laravel::config().session.driver, Driver::Database)
}

/// The sessions in which the user is signed in on `guard` (`web` for a tenant's user, `central` for
/// a central admin), on either app, latest first. `current` is the id of the session that asks.
///
/// Empty unless sessions are in the database.
pub async fn for_user(user_id: u64, guard: &str, current: Option<&str>) -> laravel::Result<Vec<DeviceSession>> {
    if !are_available() {
        return Ok(Vec::new());
    }

    let mut seen = on_php(user_id, guard).await?;
    seen.extend(on_rust(user_id, guard, current).await?);
    seen.sort_by_key(|seen| std::cmp::Reverse(seen.at));

    Ok(seen.into_iter().map(|seen| seen.session).collect())
}

async fn on_php(user_id: u64, guard: &str) -> laravel::Result<Vec<Seen>> {
    let rows: Vec<(Option<String>, Option<String>, i64, String)> = shared::table("sessions")
        .select(["ip_address", "user_agent", "last_activity", "payload"])
        .filter(col("user_id").is_not_null())
        .filter(col("last_activity").gt(idle_since().as_second()))
        .order_by(col("last_activity").desc())
        .get()
        .await?;
    let login_key = format!("login_{guard}_{LOGIN_KEY_SUFFIX}");

    // Central and tenant user ids can overlap, so the guard in the stored session counts, and not
    // `user_id`: that is only the guard of the browser's most recent request.
    let signed_in = rows
        .into_iter()
        .filter(|(.., payload)| signed_in_as(payload, &login_key).as_deref() == Some(&*user_id.to_string()));

    Ok(signed_in
        .map(|(ip_address, user_agent, at, _)| Seen {
            at,
            session: DeviceSession {
                ip_address,
                user_agent,
                last_active: ago(at),
                is_current: false,
            },
        })
        .collect())
}

/// `user_id` is the tenants' user. An operator is in the session itself.
async fn on_rust(user_id: u64, guard: &str, current: Option<&str>) -> laravel::Result<Vec<Seen>> {
    let config = laravel::config();
    let connection = match &config.session.connection {
        Some(name) => db::connection(name)?,
        None => db::default_connection()?,
    };
    let sessions = connection
        .table(config.session.table.as_str())
        .select(["id", "ip_address", "user_agent", "last_activity", "payload"])
        .filter(col("last_activity").gt(idle_since()));
    let sessions = match guard {
        "web" => sessions.filter(col("user_id").eq(user_id)),
        _ => sessions,
    };
    let rows: Vec<(String, Option<String>, Option<String>, Timestamp, String)> = sessions.get().await?;

    Ok(rows
        .into_iter()
        .filter(|(.., payload)| guard == "web" || operator_of(payload) == Some(user_id))
        .map(|(id, ip_address, user_agent, at, _)| Seen {
            at: at.as_second(),
            session: DeviceSession {
                ip_address,
                user_agent,
                last_active: ago(at.as_second()),
                is_current: current == Some(id.as_str()),
            },
        })
        .collect())
}

/// Who is signed in to Master Control in a session of this app.
fn operator_of(payload: &str) -> Option<u64> {
    let session: serde_json::Value = if laravel::config().session.encrypt {
        serde_json::from_str(&crypt::decrypt_string(payload).ok()?).ok()?
    } else {
        serde_json::from_str(payload).ok()?
    };

    session[CENTRAL_LOGIN]["id"].as_u64()
}

fn idle_since() -> Timestamp {
    let lifetime: Duration = laravel::config().session.lifetime.into();

    laravel::now().timestamp() - lifetime
}

/// Who a PHP session holds under `login_key`. `None` for a payload that nobody can read.
fn signed_in_as(payload: &str, login_key: &str) -> Option<String> {
    let mut data = STANDARD.decode(payload).ok()?;
    if laravel::config().session.encrypt {
        data = crypt::decrypt_string(std::str::from_utf8(&data).ok()?)
            .ok()?
            .into_bytes();
    }

    Serialized { rest: &data }.scalar_at(login_key.as_bytes())
}

/// `Carbon::createFromTimestamp($at)->diffForHumans()`, for a time in the past.
fn ago(at: i64) -> String {
    let now = laravel::now();
    let at = Timestamp::from_second(at)
        .unwrap_or(Timestamp::MIN)
        .to_zoned_datetime(TimeZone::UTC);
    let since = at.until((Unit::Year, &now)).unwrap_or_else(|_| 0.seconds());

    let units = [
        (i64::from(since.get_years()), "year"),
        (i64::from(since.get_months()), "month"),
        (i64::from(since.get_days()) / 7, "week"),
        (i64::from(since.get_days()), "day"),
        (i64::from(since.get_hours()), "hour"),
        (since.get_minutes(), "minute"),
    ];
    let (count, unit) = units
        .into_iter()
        .find(|(count, _)| *count > 0)
        .unwrap_or((since.get_seconds(), "second"));
    let plural = if count == 1 { "" } else { "s" };

    format!("{count} {unit}{plural} ago")
}

/// A reader of what PHP's `serialize()` wrote. It walks the values rather than searching the text,
/// where a visitor could have put anything, such as in the address of the page they last asked for.
struct Serialized<'a> {
    rest: &'a [u8],
}

impl<'a> Serialized<'a> {
    /// The text or number under `key` in the outermost array.
    fn scalar_at(mut self, key: &[u8]) -> Option<String> {
        for _ in 0..self.open_array()? {
            let found = self.value()? == Some(key);
            let value = self.value()?;
            if found {
                return value.and_then(|value| String::from_utf8(value.to_vec()).ok());
            }
        }

        None
    }

    fn open_array(&mut self) -> Option<usize> {
        self.skip(b"a:")?;
        let count = self.number()?;
        self.skip(b"{")?;

        Some(count)
    }

    /// Reads one value: the bytes of a text or a number, or `Some(None)` for anything else.
    fn value(&mut self) -> Option<Option<&'a [u8]>> {
        match self.rest.first()? {
            b'N' => self.skip(b"N;").map(|()| None),
            b'b' | b'd' | b'r' | b'R' => self.until(b';').map(|_| None),
            b'i' => {
                self.skip(b"i:")?;
                self.until(b';').map(Some)
            }
            b's' => {
                self.skip(b"s:")?;
                let text = self.text()?;
                self.skip(b";")?;
                Some(Some(text))
            }
            b'E' => {
                self.skip(b"E:")?;
                self.text()?;
                self.skip(b";").map(|()| None)
            }
            b'a' => {
                let count = self.open_array()?;
                self.close(count)
            }
            b'O' => {
                self.skip(b"O:")?;
                self.text()?;
                self.skip(b":")?;
                let count = self.number()?;
                self.skip(b"{")?;
                self.close(count)
            }
            _ => None,
        }
    }

    /// The rest of an array or object with `count` keys and values.
    fn close(&mut self, count: usize) -> Option<Option<&'a [u8]>> {
        for _ in 0..count {
            self.value()?;
            self.value()?;
        }

        self.skip(b"}").map(|()| None)
    }

    /// `4:"text"`.
    fn text(&mut self) -> Option<&'a [u8]> {
        let length = self.number()?;
        self.skip(b"\"")?;
        let (text, rest) = self.rest.split_at_checked(length)?;
        self.rest = rest;
        self.skip(b"\"")?;

        Some(text)
    }

    /// `4:`.
    fn number(&mut self) -> Option<usize> {
        std::str::from_utf8(self.until(b':')?).ok()?.parse().ok()
    }

    fn until(&mut self, end: u8) -> Option<&'a [u8]> {
        let at = self.rest.iter().position(|byte| *byte == end)?;
        let (found, rest) = self.rest.split_at(at);
        self.rest = &rest[1..];

        Some(found)
    }

    fn skip(&mut self, expected: &[u8]) -> Option<()> {
        self.rest = self.rest.strip_prefix(expected)?;

        Some(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const KEY: &[u8] = b"login_web_59ba36addc2b2f9401580f014c7f58ea4e30989d";

    /// What PHP serialized, with a session's usual contents around the login.
    #[test]
    fn reads_the_user_of_a_php_session() {
        let session = concat!(
            r#"a:6:{s:6:"_token";s:4:"abcd";s:3:"url";a:1:{s:8:"intended";s:7:"/a";i:9";}"#,
            r#"s:4:"when";O:13:"Carbon\Carbon":2:{s:4:"date";s:3:"now";s:13:"timezone_type";i:3;}"#,
            r#"s:4:"rate";d:1.5;s:4:"kind";E:9:"Kind:Open";"#,
            r#"s:50:"login_web_59ba36addc2b2f9401580f014c7f58ea4e30989d";i:5;}"#,
        );

        assert_eq!(
            Serialized {
                rest: session.as_bytes()
            }
            .scalar_at(KEY)
            .as_deref(),
            Some("5")
        );
    }

    #[test]
    fn a_login_inside_another_value_does_not_count() {
        let fake = r#"s:50:"login_web_59ba36addc2b2f9401580f014c7f58ea4e30989d";i:1;"#;
        let text = format!(r#"a:1:{{s:3:"url";s:{}:"{fake}";}}"#, fake.len());
        let nested = format!(r#"a:1:{{s:3:"url";a:1:{{{fake}}}}}"#);

        assert_eq!(Serialized { rest: text.as_bytes() }.scalar_at(KEY), None);
        assert_eq!(
            Serialized {
                rest: nested.as_bytes()
            }
            .scalar_at(KEY),
            None
        );
        assert_eq!(Serialized { rest: b"a:1:{s:3:\"ur" }.scalar_at(KEY), None);
    }
}
