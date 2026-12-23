//! Requests: opening a screen, `POST _screen`, snapshots, actions, pages and the shell.

mod actions;
mod embed;
mod host;
mod kinds;
mod live;
mod locate;
mod modals;
mod mounted;
mod pages;
mod relation_managers;
mod request;
mod snapshot;
mod tables;
mod url;
mod views;
mod widgets;

pub(crate) use host::Host;
pub(crate) use locate::page_name;
pub use request::{Call, Message, answer, open};
pub use widgets::page_table_query;
