//! Requests: opening a screen, `POST _screen`, snapshots, actions, pages and the shell.

mod actions;
pub(crate) mod embed;
mod host;
mod kinds;
mod live;
mod locate;
mod modals;
mod mounted;
mod pages;
mod relation_managers;
mod request;
mod shell;
mod snapshot;
mod tables;
mod url;
pub(crate) mod views;
mod widgets;

pub(crate) use host::Host;
pub(crate) use locate::page_name;
pub use request::{Call, Message, answer, open, screen_at};
pub use shell::{Account, Brand, Look, shell};
pub use widgets::{filtered_table_query, page_table_query, table_records};
