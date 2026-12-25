//! Connects a scenario's PHP call to the Rust function that replaces it. A ported service adds a
//! module here and a line below.

mod ai;
mod approvals;
mod audit_log;
mod barcodes;
mod batch_service;
mod branch_stock;
mod card_machines;
mod cart_discount_service;
mod catalogue;
mod catalogue_models;
mod cheques;
mod costs;
mod customer_credit;
mod customer_models;
mod data_purge;
mod deals;
mod document_number_service;
mod documents;
mod logins;
mod lookups;
mod loyalty_service;
mod menu;
mod model_methods;
mod negative_stock_lots;
mod permission_catalog;
mod pos;
mod profits;
mod purchasing;
mod pwa;
mod returns;
mod sales;
mod serial_service;
mod settings;
mod stock_changes;
mod stock_exceptions;
mod stock_movement_service;
mod supplier_pricing;
mod support_helpers;
mod support_options;
mod tenancy;
mod tenant_setup;
mod theme;
mod voucher_service;

use app::services::sale_catalogue::Document;
use app::support::sale_id;
use serde::Serialize;
use serde_json::Value;

use crate::args::Args;

/// Runs a call such as `App\Services\DocumentNumberService@next`, or `None` when it isn't ported.
async fn shared_statement(sql: &str) -> laravel::Result<bool> {
    app::support::shared::connection()?
        .query(laravel::db::AssertSqlSafe(sql.to_owned()))
        .statement()
        .await?;

    Ok(true)
}

pub async fn call(call: &str, args: &Args) -> Option<laravel::Result<Value>> {
    // A PHP service that a later step passes on. Rust has no object for it.
    if call == "Illuminate\\Container\\Container@make" {
        return Some(Ok(Value::Null));
    }
    // A change between two steps, which someone else made.
    if call == "Illuminate\\Support\\Facades\\DB::statement" {
        let sql = args.text(0, "query");

        return json(shared_statement(&sql).await);
    }
    if call == "Illuminate\\Container\\Container@call" {
        if let Some(result) = catalogue_models::call_method(args).await {
            return Some(result);
        }
        if let Some(result) = cheques::call_method(args).await {
            return Some(result);
        }
        return model_methods::call(args).await;
    }
    let (class, method) = call.split_once('@').or_else(|| call.split_once("::"))?;
    if class == "Illuminate\\Support\\Facades\\RateLimiter" {
        return logins::rate_limiter(method, args).await;
    }
    if class == "Database\\Seeders\\PermissionsAndRolesSeeder" {
        return tenant_setup::roles(method).await;
    }
    match (class, method) {
        ("Illuminate\\Support\\Facades\\DB", _) => return data_purge::database(method, args).await,
        ("Illuminate\\Support\\Facades\\Artisan", "call") => return data_purge::command(args).await,
        ("Illuminate\\Support\\Facades\\Storage", "put") => return data_purge::put_file(args).await,
        ("Illuminate\\Http\\Testing\\FileFactory", _) => return profits::fake_file(method, args),
        ("Illuminate\\Support\\Collection", "make") => return Some(Ok(args.get(0, "items").clone())),
        ("Illuminate\\Support\\Js", "encode") => return Some(data_purge::encoded(args.get(0, "data"))),
        _ => {}
    }
    let class = class.strip_prefix("App\\")?;
    if let Some(class) = class.strip_prefix("Services\\Tenancy\\DataPurge\\") {
        return Box::pin(data_purge::call(class, method, args)).await;
    }

    match class {
        "Models\\BranchStock" => branch_stock::call(method, args).await,
        "Models\\Returns\\RefundMethod" => profits::refund_method(method, args).await,
        "Services\\GrossProfitService" => profits::gross_profit(method, args).await,
        "Services\\Central\\BusinessPulseService" => profits::business_pulse(method, args).await,
        "Services\\NetProfitService" if method == "report" => profits::net_profit(args).await,
        "Services\\ProfitCategoryService" => profits::categories(method, args).await,
        "Services\\ProfitEntryService" => profits::entries(method, args).await,
        "Services\\RecurringExpenseService" => profits::recurring(method, args).await,
        "Services\\ReturnService" => returns::returns(method, args).await,
        "Services\\Returns\\PosExchange" => returns::exchange(method, args).await,
        "Services\\Returns\\ReturnableSale" => returns::returnable(method, args).await,
        "Services\\RepairService" => profits::repairs(method, args).await,
        "Support\\Reports\\ProfitPresentation" => profits::presentation(method, args).await,
        "Support\\Returns\\InvoiceSearchRange" => profits::search_range(method, args).await,
        "Support\\Returns\\RefundOptions" => profits::refunds(method, args).await,
        "Services\\Ai\\OrderRecommendationEngine" => ai::recommend(method, args).await,
        "Services\\Ai\\RecommendationExplainer" => ai::explain(method, args).await,
        "Services\\Ai\\RuleBasedDemandForecaster" => ai::forecast(method, args).await,
        "Services\\ApprovalPasswords" => approvals::passwords(method, args).await,
        "Services\\AuditLog" => audit_log::call(method, args).await,
        "Services\\BatchService" => batch_service::call(method, args).await,
        "Services\\CartDiscountService" => cart_discount_service::call(method, args).await,
        "Services\\CostBreakdown" => costs::breakdown(method, args).await,
        "Services\\CurrentContext" if method == "runForTenant" => costs::rows(args).await,
        "Services\\DamageService" => stock_changes::damage(method, args).await,
        "Services\\DeviceSessions" => logins::sessions(method, args).await,
        "Services\\DeviceTokenService" => logins::device_tokens(method, args).await,
        "Services\\DiscountAuthorizationService" => approvals::discount_codes(method, args).await,
        "Services\\DocumentNumberService" => document_number_service::call(method, args).await,
        "Services\\InvoiceCostService" => costs::invoice(method, args).await,
        "Services\\LoginOtpService" => logins::one_time_codes(method, args).await,
        "Services\\LoginThrottle" => logins::throttle(method, args).await,
        "Services\\MenuRenderer" => menu::render(method, args).await,
        "Services\\MenuSync" => menu::sync(method).await,
        "Services\\MissingCostService" => costs::missing(method, args).await,
        "Services\\NegativeStockLots" => negative_stock_lots::call(method, args).await,
        "Services\\NewLotAdjustment" => stock_changes::new_lot(method, args).await,
        "Services\\PermissionCatalog" => permission_catalog::call(method, args).await,
        "Services\\SerialService" => serial_service::call(method, args).await,
        "Services\\StockSeederService" => tenant_setup::stock(method, args).await,
        "Services\\Tenancy\\TableTopology" => data_purge::topology(method, args),
        "Services\\Tenancy\\TenantProvisioner" => tenant_setup::provisioner(method, args).await,
        "Services\\StockMovementService" => stock_movement_service::call(method, args).await,
        "Services\\StockWithdrawalService" => stock_changes::withdrawal(method, args).await,
        "Services\\UserLanding" => logins::landing(method, args).await,
        "Models\\Promotions\\Deal" => deals::statics(method, args).await,
        "Services\\CreditNoteService" => customer_credit::credit_note(method, args).await,
        "Services\\CustomerCreditLimitService" => customer_credit::limit(method, args).await,
        "Services\\CustomerCreditService" => customer_credit::credit(method, args).await,
        "Services\\DealService" => deals::call(method, args).await,
        "Services\\LoyaltyService" => loyalty_service::call(method, args).await,
        "Services\\VoucherService" => voucher_service::call(method, args).await,
        "Support\\ColumnWidth" => support_helpers::column_width(method, args).await,
        "Support\\SerialInput" => stock_changes::serials(method, args).await,
        "Support\\Theme\\TenantTheme" => theme::tenant(method, args).await,
        "Support\\Theme\\ThemePalette" => theme::palette(method, args).await,
        "Support\\Theme\\ThemeFonts" => theme::fonts(method, args).await,
        "Support\\Theme\\ThemePresets" => theme::presets(method, args).await,
        "Support\\WhatsApp" => support_helpers::whats_app(method, args).await,
        "Support\\Invoice\\InvoiceCode" => documents::code(method, args).await,
        "Support\\Invoice\\InvoiceBarcode" => documents::barcode(method, args).await,
        "Support\\Invoice\\InvoiceBusiness" => documents::invoice_business(method, args).await,
        "Support\\Invoice\\InvoiceDocument" => documents::invoice_document(method, args).await,
        "Support\\Invoice\\InvoiceDocumentLine" => documents::document_line(method, args).await,
        "Support\\Invoice\\SampleInvoice" => documents::sample(method, args).await,
        "Support\\Invoice\\ProvisionalReceipt" => documents::receipt(method, args).await,
        "Support\\Pwa\\PwaIcons" => pwa::icons(method, args).await,
        "Support\\Pwa\\PwaManifest" => pwa::manifest(method, args).await,
        "Models\\Catalog\\Product" if method == "resolveStoredImage" => {
            support_options::stored_image(args.get(0, "value")).await
        }
        "Models\\Central\\Tenant" => tenancy::tenant(method, args).await,
        "Models\\Central\\TenantSetting" => settings::tenant_setting(method, args).await,
        "Services\\Ai\\AiRecommendationSettings" => settings::ai_recommendations(method, args).await,
        "Services\\AppSettings" => settings::app(method, args).await,
        "Services\\CashierMaxDiscount" => settings::max_discount(method, args).await,
        "Services\\CostTracking" => settings::cost(method, args).await,
        "Services\\CurrentContext" => tenancy::current_context(method, args).await,
        "Services\\DiscountLimits" => settings::limits(method, args).await,
        "Services\\PosSettings" => settings::pos(method, args).await,
        "Services\\PriceSettings" => settings::price(method, args).await,
        "Services\\ProductTrackingSettings" => settings::product_tracking(method, args).await,
        "Services\\TenantSettingsWriter" => settings::writer(method, args).await,
        "Services\\VatSettings" => settings::vat(method, args).await,
        "Support\\Locale\\TimezoneOptions" => support_options::timezones(method, args).await,
        "Support\\Quantity" => support_options::quantity(method, args).await,
        "Support\\ReasonOptions" => support_options::reason_options(method, args).await,
        "Support\\TenantFeatures" => settings::features(method, args).await,
        _ if class.starts_with("Models\\Lookups\\") => {
            lookups::call(&class["Models\\Lookups\\".len()..], method, args).await
        }
        _ if class.starts_with("Models\\Reference\\") => {
            lookups::reference(&class["Models\\Reference\\".len()..], method, args).await
        }
        class if class.starts_with("Models\\Catalog\\") => {
            catalogue_models::call(&class["Models\\Catalog\\".len()..], method, args).await
        }
        "Models\\Lookups\\UnitOfMeasure" => catalogue_models::call("UnitOfMeasure", method, args).await,
        "Services\\BarcodeLabelService" => barcodes::labels(method, args).await,
        "Services\\BarcodeSlots" => barcodes::slots(method, args).await,
        "Services\\BundleService" => catalogue::bundle_service(method, args).await,
        "Services\\CategorySkuService" => catalogue::category_sku_service(method, args).await,
        "Services\\InHouseBarcodes" => barcodes::in_house(method, args).await,
        "Services\\CardMachineService" => card_machines::call(method, args).await,
        "Services\\CashMovementService" => sales::cash_movements(method, args).await,
        "Services\\HeldSaleService" => sales::held_sales(method, args).await,
        "Services\\InvoiceService" => sales::invoices(method, args).await,
        "Services\\LegacyInvoiceCatalogue" => sales::catalogue(Document::LegacyInvoice, method, args).await,
        "Services\\PaymentService" => sales::payments(method, args).await,
        "Services\\Pos\\PosCheckoutService" => pos::checkouts(method, args).await,
        "Services\\Pos\\ResolutionOverrides" => pos::overrides(method, args),
        "Services\\Pos\\QueuedSaleProcessor" => pos::queue(method, args).await,
        "Services\\Pos\\QueuedSaleDiagnoser" => pos::diagnoser(args).await,
        "Services\\Pos\\QueuedSaleResolver" => pos::resolver(method, args).await,
        "Services\\Pos\\QueuedSaleAutoResolver" => pos::auto_resolver(method, args).await,
        "Services\\Pos\\QueuedSaleAlert" => pos::alert(args).await,
        "Filament\\Resources\\StockAdjustmentResource" => stock_changes::corrections(method, args).await,
        "Services\\PosSessionService" => pos::sessions(method, args).await,
        "Services\\TillHistoryService" => pos::till_history(method, args).await,
        "Support\\TillCash" => pos::till_cash(method, args).await,
        "Support\\SaleId" => json(Ok(serde_json::json!(sale_id::normalise(
            args.to::<Option<String>>(0, "id").as_deref()
        )))),
        "Services\\Pos\\PosSaleResponse" => pos::sale_response(method, args).await,
        "Services\\Pos\\TerminalChanges" => pos::terminal_changes(method, args).await,
        "Services\\QuotationService" => sales::quotations(method, args).await,
        "Services\\SalesOrderCatalog" => sales::order_catalogue(method, args).await,
        "Services\\SalesOrderCatalogService" => sales::terminal_catalogue(method, args).await,
        "Services\\SalesOrderService" => sales::orders(method, args).await,
        "Support\\DraftKey" => sales::draft_keys(method, args),
        "Support\\Invoice\\LegacyInvoiceTotals" => sales::legacy_totals(method, args).await,
        "Services\\ChequeService" => cheques::service(method, args).await,
        "Services\\GrnDiscountCalculator" => purchasing::discounts(method, args).await,
        "Services\\GrnPaymentService" => purchasing::grn_payments(method, args).await,
        "Services\\GrnPrnCreditService" => purchasing::grn_credits(method, args).await,
        "Services\\GrnService" => purchasing::grns(method, args).await,
        "Services\\PurchaseOrderService" => purchasing::orders(method, args).await,
        "Services\\ReturnGrnService" => purchasing::returns(method, args).await,
        "Services\\SupplierInvoiceService" => purchasing::supplier_invoices(method, args).await,
        "Services\\SupplierPaymentService" => purchasing::supplier_payments(method, args).await,
        "Support\\Cheque\\AmountInWords" => cheques::words(method, args).await,
        "Support\\Cheque\\SriLankanBanks" => cheques::banks(method, args).await,
        "Services\\LotPricingService" => catalogue::lot_pricing_service(method, args).await,
        "Services\\OpeningStockService" => barcodes::opening_stock(method, args).await,
        "Services\\ProductBarcodes" => supplier_pricing::product_barcodes(method, args).await,
        "Services\\SupplierPricing" => supplier_pricing::call(method, args).await,
        "Services\\SupplierProducts" => catalogue::supplier_products(method, args).await,
        "Services\\SupplierService" => catalogue::supplier_service(method, args).await,
        "Services\\UnitConversionService" => catalogue::unit_conversion(method, args).await,
        "Support\\BarcodeGenerator" => barcodes::generator(method, args).await,
        "Support\\BulkProductBarcodePrint" => barcodes::bulk_print(method, args).await,
        "Support\\LineCategory" => catalogue::line_category(method, args).await,
        "Support\\LotPricing" => catalogue::lot_pricing(method, args).await,
        "Support\\Pricing\\PriceLevels" => catalogue::price_levels(method, args).await,
        "Support\\ProductAttributeSync" => catalogue::product_attribute_sync(method, args).await,
        "Support\\ProductSearch" => catalogue::product_search(method, args).await,
        "Support\\SortCodeGenerator" => catalogue::sort_code_generator(method, args).await,
        class => customer_models::statics(class, method, args).await,
    }
}

/// A result as JSON.
pub fn json<T: Serialize>(result: laravel::Result<T>) -> Option<laravel::Result<Value>> {
    Some(
        result
            .map_err(stock_exceptions::by_class)
            .and_then(|value| Ok(serde_json::to_value(value)?)),
    )
}
