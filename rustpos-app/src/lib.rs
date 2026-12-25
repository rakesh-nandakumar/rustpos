// The commands nest as many futures as the services crate, which has the same limit.
#![recursion_limit = "256"]

mod app;
pub mod config;
mod console;
pub mod events;
pub mod http;
pub mod listeners;
pub mod panels;
pub mod routes;
#[path = "../database/seeders/mod.rs"]
pub mod seeders;
pub mod testing;

pub use admin;
pub use app::{configure, create};
pub use data::{models, support, tenancy};
pub use services;
