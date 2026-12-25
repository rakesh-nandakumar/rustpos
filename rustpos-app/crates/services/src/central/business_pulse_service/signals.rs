//! What stands out about a business, for the landlord to look into.

use super::{Business, Financials, Signal, SignalKind};
use crate::support::php;

impl Business {
    /// Adds what stands out about this business.
    pub(super) fn signals(
        &self,
        prior: &Financials,
        invoiced: f64,
        short_sessions: i64,
        days: i64,
        signals: &mut Vec<Signal>,
    ) {
        let mut add = |kind, title: &str, evidence, impact| {
            signals.push(Signal {
                tenant_id: self.id,
                tenant: self.name.clone(),
                kind,
                title: title.to_owned(),
                evidence,
                impact,
            });
        };
        let percent = |value| php::number_format(value, 1);
        let values = &self.financials;

        if let Some(change) = self.change.filter(|change| *change <= -25.0) {
            let title = if self.invoices == 0 {
                "Sales have gone quiet"
            } else {
                "Sales are losing momentum"
            };
            let evidence = format!(
                "Net sales fell {}% against the previous {days} complete days. Check closures and missing data before \
                 intervening.",
                percent(change.abs())
            );
            add(SignalKind::Warning, title, evidence, self.sales_delta.abs());
        }
        if self.returns >= 3 && invoiced > 0.0 && self.refunded / invoiced >= 0.1 {
            let evidence = format!(
                "{} returns; cash refunds are {}% of invoiced value (including VAT). Returns may relate to earlier \
                 sales. This is a review signal, not a fraud finding.",
                self.returns,
                percent(self.refunded / invoiced * 100.0)
            );
            add(
                SignalKind::Warning,
                "Cash refunds deserve a closer look",
                evidence,
                self.refunded,
            );
        }
        if let (Some(change), Some(margin), Some(prior_margin)) = (self.change, values.margin, prior.margin)
            && change >= 10.0
            && prior_margin - margin >= 5.0
        {
            let lost = prior_margin - margin;
            let evidence = format!(
                "Sales rose {}% while gross margin fell {} percentage points. Review discounts, returns and purchase \
                 costs.",
                percent(change),
                percent(lost)
            );
            let impact = (values.net_sales * lost / 100.0).abs();
            add(SignalKind::Warning, "More sales, less margin", evidence, impact);
        }
        if self.shortage > 0.0 {
            let evidence = format!(
                "{short_sessions} closed till sessions recorded a cash shortage. Review reconciliation notes; overages \
                 are not netted against shortages."
            );
            add(
                SignalKind::Danger,
                "Cash closed below expectations",
                evidence,
                self.shortage,
            );
        }
        if values.net_profit < 0.0 {
            let doubt = if values.estimated {
                "Missing cost evidence makes this result provisional."
            } else {
                "Unrecorded expenses remain excluded."
            };
            let evidence = format!("The business recorded a loss for this period. {doubt}");
            add(
                SignalKind::Danger,
                "Recorded costs exceed income",
                evidence,
                values.net_profit.abs(),
            );
        }
        if let Some(change) = self.change.filter(|change| *change >= 30.0 && self.invoices >= 10) {
            let evidence = format!(
                "Net sales grew {}% with {} invoices. Review capacity and tenant needs before suggesting an expansion.",
                percent(change),
                self.invoices
            );
            add(
                SignalKind::Opportunity,
                "A business is picking up speed",
                evidence,
                self.sales_delta,
            );
        }
    }
}
