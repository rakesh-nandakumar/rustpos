//! The panels through HTTP: `cargo test --test panels`. `fixture.json` is what PHP says about the
//! same pages: `KIT_ROOT=<this copy> php migration/tools/kit/panels.php`.
//!
//! Every test runs on the demo data, in a transaction that's rolled back.

mod access;
mod browser;
mod central_admins;
mod central_login;
mod documents;
mod exports;
mod impersonation;
mod returns;
mod screens;
mod shell;
mod stock_transfers;
mod tenant_relations;
mod tenants;
