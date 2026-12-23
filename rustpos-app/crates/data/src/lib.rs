//! The shared database: its models, the tenant and branch rules every query obeys, and PHP's
//! number, JSON and clock behaviour.
//!
//! It's a crate of its own so that a change to a service or a screen doesn't compile it again.

pub mod config;
pub mod models;
mod provider;
pub mod services;
pub mod support;
pub mod tenancy;

pub use provider::DataServiceProvider;
