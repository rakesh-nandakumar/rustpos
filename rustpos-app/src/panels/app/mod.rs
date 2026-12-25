//! `TenantPanelProvider`: the tenant's own application at `/{tenant}/app`.

mod concerns;
pub mod exports;
mod pages;
mod quick_customer_create;
pub mod resources;
mod support;
mod widgets;

use std::collections::HashSet;

use admin::panel::Panel;
use admin::runtime::{Brand, Look};
use laravel::session::Session;
use serde_json::{Value, json};

use services::pwa::tenant_branding;

use super::look::{self, Hooks};
use crate::tenancy::context;
use resources::*;

/// The lists have PHP's order: resources and pages by their file's path, as Filament discovers
/// them, then the pages and widgets that the provider names.
pub fn panel() -> Panel {
    Panel {
        id: "app",
        path: "app",
        tenant: true,
        resources: vec![
            &ApprovalPasswordResource,
            &AuditLogResource,
            &BranchResource,
            &CardMachineResource,
            &CartDiscountResource,
            &CreditNoteResource,
            &DamageResource,
            &DealResource,
            &CustomOrderResource,
            &DepartmentResource,
            &DiscountAuthorizationResource,
            &MainCategoryResource,
            &SubCategoryResource,
            &BarcodeLabelResource,
            &EmployeeResource,
            &OtherIncomeResource,
            &OtherIncomeCategoryResource,
            &ExpenseResource,
            &ExpenseCategoryResource,
            &PackagingProductResource,
            &ProductBundleResource,
            &ProductResource,
            &ProductSerialResource,
            &QuotationResource,
            &RepairResource,
            &ReturnResource,
            &StockTransferResource,
            &BinCardResource,
            &StockAdjustmentResource,
            &StockBatchResource,
            &StockWithdrawalResource,
            &SupplierPaymentResource,
            &SupplierResource,
            &TillResource,
            &TransactionResource,
            &UnitOfMeasureResource,
            &UnlistedItemCodeResource,
            &LoyaltyBalanceResource,
            &LoyaltyProgramResource,
            &LoyaltyTransactionResource,
            &VoucherTypeResource,
            &ChequeAccountResource,
            &ChequeResource,
        ],
        pages: vec![&pages::Dashboard],
        widgets: vec![&widgets::AccountBannerWidget, &widgets::ClockWidget],
        embedded_widgets: Vec::new(),
        screens: vec![&quick_customer_create::QuickCustomerCreate],
        navigation_groups: vec![
            "Point of Sale",
            "Sales",
            "Master Data",
            "HRIS",
            "Inventory",
            "Purchasing",
            "Cheque Writer",
            "Reports",
            "Analysis",
            "Promotions & Loyalty",
            "Administration",
        ],
        spa: true,
    }
}

pub async fn look(screen: &str, session: &Session) -> laravel::Result<Look> {
    let theme = tenant_branding::current_theme().await?;
    let colors = theme.filament_colors();
    let gray = colors
        .0
        .iter()
        .find(|(name, _)| *name == "gray")
        .map(|(_, ramp)| ramp.clone())
        .unwrap_or_default();
    let (hooks, head) = hooks(screen, session).await?.finish();
    let user = match context::current().user() {
        Some(user) => {
            let url = admin::panel::current()?.url().await?;
            Some(look::account(&user.name, &user.email, &gray, &url))
        }
        None => None,
    };

    Ok(Look {
        brand: Brand {
            name: tenant_branding::brand_name().await?,
            logo: tenant_branding::brand_logo().await?,
            logo_height: Some("1.75rem".to_owned()),
            favicon: Some(laravel::url::to("/images/vellix-point-logo.png")),
        },
        css: look::css(colors),
        head: format!("{EXPORT_BUTTON}{}{head}", theme_head(&theme)),
        hooks,
        scripts: Vec::new(),
        user,
        notifications_url: None,
        unsaved_changes_alerts: false,
    })
}

/// What the sign-in page shows: the tenant's brand and theme, and the landlord's two login texts.
pub async fn sign_in_look() -> laravel::Result<Value> {
    let theme = tenant_branding::current_theme().await?;
    let tenant = context::current().branding_tenant().await?;
    let mut texts = [Value::Null, Value::Null];
    if let Some(tenant) = tenant {
        for (slot, key) in texts
            .iter_mut()
            .zip(["branding.login_heading", "branding.login_subtitle"])
        {
            let text = tenant.setting(key).await?;
            *slot = text.as_str().map(str::trim).filter(|text| !text.is_empty()).into();
        }
    }
    let [heading, subheading] = texts;

    Ok(json!({
        "brand": {
            "name": tenant_branding::brand_name().await?,
            "logo": tenant_branding::brand_logo().await?,
        },
        "heading": heading,
        "subheading": subheading,
        "css": look::css(theme.filament_colors()),
        "head": theme_head(&theme),
    }))
}

/// `themeHeadHtml()`: the webfont and the theme's own rules.
fn theme_head(theme: &services::theme::tenant_theme::TenantTheme) -> String {
    let font = theme
        .font_url()
        .map(|url| format!(r#"<link rel="stylesheet" href="{}">"#, url.replace('&', "&amp;")));

    format!("{}<style>{}</style>", font.unwrap_or_default(), theme.css())
}

/// The provider's render hooks, in its order. The till's outbox comes with the POS.
async fn hooks(screen: &str, session: &Session) -> laravel::Result<Hooks> {
    // A landlord operator is signed in as the user.
    let is_impersonated = session.has("impersonator");
    let context = context::current();
    let user = context.user();
    let tenant = context
        .tenant()
        .await?
        .map(|tenant| tenant.slug.clone())
        .unwrap_or_default();
    let sells = match &user {
        Some(user) => user.has_permission_to("pos.access").await? && user.has_permission_to("pos.checkout").await?,
        None => false,
    };

    let mut hooks = Hooks::default();
    hooks.pwa(sells).await?;
    hooks.chrome()?;
    if is_impersonated && user.is_some() {
        hooks.view(
            "topbarBefore",
            "impersonation-banner",
            json!({
                "impersonate_stop_url": format!("/{tenant}/impersonate/stop"),
                "impersonator": session.get::<Value>("impersonator"),
                "auth_web_user": user.as_ref().map(|user| json!({ "name": user.name })),
            }),
        )?;
    }
    let clock = json!({ "locale_tag": context.locale_tag().await?, "timezone": context.timezone().await? });
    hooks.view("globalSearchAfter", "clock", clock)?;
    branch_switcher(&mut hooks).await?;
    if let Some(user) = user.filter(|_| !is_impersonated) {
        let data = json!({
            "user_id": user.id,
            "has_pin": user.can_use_quick_login(),
            "device_token_store_url": format!("/{tenant}/device-token"),
        });
        hooks.view("bodyEnd", "device-token-script", data)?;
    }
    hooks.html("bodyEnd", NUMBER_WHEEL_GUARD);
    for script in ["scan-capture", "scan-select", "catalog-search", "unlisted-item"] {
        hooks.view("bodyEnd", &format!("{script}-script"), json!({}))?;
    }
    // `DraftKey::pullCleared()`: the drafts that a saved form left for the browser to delete.
    let mut cleared: Vec<String> = session.pull("vellix_draft_clear").unwrap_or_default();
    let mut seen = HashSet::new();
    cleared.retain(|key| seen.insert(key.clone()));
    hooks.view(
        "bodyEnd",
        "draft-storage-script",
        json!({ "draft_key_pull_cleared": cleared }),
    )?;
    if let Some(script) = page_script(screen) {
        hooks.view("head", script, json!({}))?;
    }
    for charts in ["sales-analysis", "product-movement", "outstanding"] {
        hooks.view("scriptsBefore", &format!("{charts}-charts-script"), json!({}))?;
    }

    Ok(hooks)
}

/// The scripts that only some pages have in their `<head>`.
fn page_script(screen: &str) -> Option<&'static str> {
    match screen {
        "returns.create" => Some("return-document-script"),
        "grns.create" | "grns.edit" => Some("grn-editor-script"),
        "quotations.create" | "quotations.edit" => Some("quotation-editor-script"),
        "stock-transfers.create" => Some("stock-transfer-editor-script"),
        "legacy-invoices.create" => Some("legacy-invoice-editor-script"),
        "pages.write-cheque" => Some("cheque-writer-script"),
        _ => None,
    }
}

/// `renderBranchSwitcher()`: only for who has a choice.
async fn branch_switcher(hooks: &mut Hooks) -> laravel::Result<()> {
    let context = context::current();
    let branches = context.branches().await?;
    if branches.len() <= 1 {
        return Ok(());
    }
    let selected = if context.is_all_branches() {
        None
    } else {
        context.branch_id().await?
    };
    let name = branches
        .iter()
        .find(|branch| Some(branch.id) == selected)
        .map(|branch| &branch.name);
    let list: Vec<_> = branches
        .iter()
        .map(|branch| json!({ "id": branch.id, "name": branch.name }))
        .collect();

    hooks.view(
        "topbarEnd",
        "branch-switcher",
        json!({ "branches": list, "selected_id": selected, "current_name": name }),
    )
}

/// The `<style>` that the provider puts first in `<head>`.
const EXPORT_BUTTON: &str = r#"<style>.native-styled-export-btn{display:inline-flex!important;flex-direction:row!important;align-items:center;justify-content:center;gap:.5rem!important;width:auto!important;height:2.5rem!important;min-width:0;padding:0 1rem!important;border-radius:.5rem!important;font-size:.875rem;font-weight:500;line-height:1;white-space:nowrap;cursor:pointer;transition:all .2s;background:rgba(59,130,246,.12)!important;border:1px solid rgba(59,130,246,.35)!important;color:#60a5fa!important}.native-styled-export-btn:hover{background:rgba(59,130,246,.24)!important}.native-styled-export-btn svg{width:1.25rem!important;height:1.25rem!important;flex-shrink:0;margin:0!important;order:-1}</style>"#;

/// `numberInputWheelGuardScript()`: the wheel scrolls the page and doesn't change a number.
const NUMBER_WHEEL_GUARD: &str = r#"<script>
    (() => {
        if (window.__vellixNumberInputWheelGuard) {
            return;
        }

        window.__vellixNumberInputWheelGuard = true;

        document.addEventListener(
            'wheel',
            (event) => {
                const input = event.target;

                if (
                    input instanceof HTMLInputElement &&
                    input.type === 'number' &&
                    document.activeElement === input
                ) {
                    /*
                     * Remove focus before the browser performs the
                     * number-input wheel increment/decrement.
                     *
                     * The wheel event is NOT cancelled, so the page
                     * continues scrolling normally.
                     */
                    input.blur();
                }
            },
            {
                capture: true,
                passive: true,
            }
        );
    })();
</script>"#;
