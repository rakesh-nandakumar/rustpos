// A VISVAM load and a database transfer nest more futures than the compiler counts by default.
#![recursion_limit = "256"]

//! Business logic: point-filament's `app/Services`, one module per PHP class.
//!
//! It's a crate of its own so that a change to a screen doesn't compile it again. Services that
//! a model's hooks call live in the `data` crate, and are listed here too.

pub use data::services::*;
pub use data::{config, models, support, tenancy};

pub mod ai;
pub mod ai_brand;
pub mod cashier_max_discount;
pub mod column_width;
pub mod discount_limits;
pub mod tenant_settings_writer;
pub mod theme;
pub mod unit_conversion_service;
pub mod vat_settings;
pub mod whats_app;

pub mod cart_discount_service;
pub mod central;
pub mod credit_note_service;
pub mod customer_credit_limit_service;
pub mod customer_credit_service;
pub mod customer_widths;
pub mod deal_price_check;
pub mod deal_service;
pub mod documents;
pub mod loyalty_service;
pub mod pdf;
pub mod platform;
pub mod pwa;

mod provider;
pub use provider::ServicesServiceProvider;

pub mod batch_service;
pub mod cost_breakdown;
pub mod damage_service;
pub mod invoice_cost_service;
pub mod missing_cost_service;
pub mod negative_stock_lots;
pub mod new_lot_adjustment;
pub mod serial_service;
pub mod stock_adjustment_service;
pub mod stock_columns;
pub mod stock_exceptions;
pub mod stock_movement_service;
pub mod stock_transfer_service;
pub mod stock_withdrawal_service;
pub mod visvams;

pub mod barcode_generator;
pub mod barcode_slots;
pub mod bundle_service;
pub mod category_sku_service;
pub mod in_house_barcodes;
pub mod label_print;
pub mod line_category;
pub mod lot_pricing;
pub mod lot_pricing_service;
pub mod product_attribute_sync;
pub mod product_print_label;
pub mod product_search;
pub mod sort_code_generator;
pub mod supplier_products;
pub mod supplier_service;

pub mod cash_movement_service;
pub mod draft_key;
pub mod gross_profit_service;
pub mod held_sale_service;
pub mod invoice_service;
pub mod net_profit_service;
pub mod payment_service;
pub mod pos;
pub mod pos_session_service;
pub mod profit_category_service;
pub mod profit_entry_service;
pub mod quotation_service;
pub mod recurring_expense_service;
pub mod repair_service;
pub mod reports;
pub mod return_service;
pub mod returns;
pub mod sale_catalogue;
pub mod sales_order_catalog;
pub mod sales_order_service;
pub mod tenants;
pub mod till_cash;
pub mod till_history_service;
pub mod voucher_service;

pub mod app_authentication;
pub mod barcode_label_service;
pub mod bulk_product_barcode_print;
pub mod device_sessions;
pub mod device_token_service;
pub mod discount_authorization_service;
pub mod login_otp_service;
pub mod login_throttle;
pub mod mail;
pub mod menu_renderer;
pub mod menu_sync;
pub mod opening_stock_service;
pub mod user_access;
pub mod user_landing;

pub mod checkout_credit;
pub mod cheque_leaf;
pub mod cheque_service;
pub mod form_rules;
pub mod grn_payment_service;
pub mod grn_prn_credit_service;
pub mod grn_service;
pub mod purchase_order_service;
pub mod return_grn_service;
pub mod supplier_invoice_service;
pub mod supplier_payment_service;
