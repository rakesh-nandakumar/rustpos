//! `App\Support\WhatsApp`: links that open a WhatsApp chat.

use super::php;

/// Whether the link invites to a group (`https://chat.whatsapp.com/…`). Such a link can't carry a
/// message, unlike a link to a number.
pub fn is_group_invite(target: &str) -> bool {
    let target = php::trim(target).to_ascii_lowercase();

    ["https://chat.whatsapp.com/", "http://chat.whatsapp.com/"]
        .iter()
        .any(|link| target.starts_with(link))
}
