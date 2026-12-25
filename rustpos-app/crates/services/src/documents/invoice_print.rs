//! A stored invoice on paper: what the print layouts read, and the layout that the business chose.
//! `InvoicePrintController` and the till's receipt (`PosSaleResponse::receiptHtml`) share it.

use serde_json::{Value, json};

use super::{invoice_business, invoice_document};
use crate::models::central::{CustomInvoiceTemplate, TenantSetting};
use crate::models::sales::Invoice;
use crate::support::php;
use crate::tenancy::{Scoped, context};

/// The paper sizes that an invoice prints on.
pub const PAPERS: [&str; 2] = ["a4", "thermal80"];

/// An invoice, ready for a print view.
pub struct InvoicePrint {
    /// `default`, `template2`, `template3`, or the id of a custom template.
    template: String,
    custom: Option<CustomInvoiceTemplate>,
    /// Everything that the layouts read.
    data: Value,
}

impl InvoicePrint {
    pub async fn of(invoice: &Invoice) -> laravel::Result<Self> {
        let context = context::current();
        let tenant = context.tenant().await?;
        // Read past the cache, so that a new setting prints at once.
        let settings = match context.tenant_id() {
            Some(id) => {
                TenantSetting::unscoped()
                    .filter(TenantSetting::tenant_id.eq(id))
                    .first()
                    .await?
            }
            None => None,
        };
        let business = invoice_business::for_tenant(tenant.as_deref()).await?;
        let doc = invoice_document::from_invoice(invoice, &business, &context.currency_symbol().await?).await?;

        let template = settings
            .as_ref()
            .map_or_else(|| "default".to_owned(), |settings| settings.invoice_template.clone());
        let custom = if php::is_numeric(&template) {
            CustomInvoiceTemplate::scoped()
                .await?
                .find(php::float_from_str(&template) as u64)
                .await?
        } else {
            None
        };

        let mut data = doc.view_data();
        data["template"] = json!(custom);
        data["show_discount_details"] = json!(settings.is_some_and(|settings| settings.pos_show_discount_details));

        Ok(Self { template, custom, data })
    }

    /// `invoices.print.document`: the invoice with the page around it, as the print address shows
    /// it. `embed` keeps the print dialog shut, for the till's frame.
    pub fn page(mut self, paper: &str, other_paper_url: &str, embed: bool) -> laravel::Result<String> {
        self.data["custom_template"] = self.data["template"].take();
        self.data["template"] = json!(self.template);
        self.data["paper"] = json!(paper);
        self.data["invoices_print_url"] = json!(other_paper_url);
        self.data["embed"] = json!(embed);

        Ok(laravel::view::view("invoices.print.document", self.data)
            .render()?
            .into_string())
    }

    /// The invoice alone, without the page around it.
    pub fn html(self, paper: &str) -> laravel::Result<String> {
        let layout = self.layout(paper);

        Ok(laravel::view::view(layout, self.data).render()?.into_string())
    }

    fn layout(&self, paper: &str) -> &'static str {
        let is_thermal = paper == "thermal80";
        match (self.template.as_str(), &self.custom) {
            ("template2", _) if is_thermal => "invoices.print.template2.thermal80",
            ("template2", _) => "invoices.print.template2.a4",
            ("template3", _) if is_thermal => "invoices.print.template3.thermal80",
            ("template3", _) => "invoices.print.template3.a4",
            // Custom templates print on the 80mm roll only.
            (_, Some(custom)) if is_thermal && has_layout(custom) => "invoices.print.custom.layout",
            (_, Some(_)) if is_thermal => "invoices.print.custom.thermal80",
            (_, Some(_)) => "invoices.print.thermal80",
            _ if is_thermal => "invoices.print.thermal80",
            _ => "invoices.print.a4",
        }
    }
}

/// Whether the template was drawn in the designer.
fn has_layout(template: &CustomInvoiceTemplate) -> bool {
    let layout = template.layout.as_ref().map(|layout| json!(layout));

    layout.is_some_and(|layout| crate::support::json::truthy(&layout))
}
