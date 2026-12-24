//! Port of `App\Support\Invoice\SampleInvoice`: the worst-case invoice of the live preview.

use super::invoice_business::InvoiceBusiness;
use super::invoice_document::{CustomerBlock, DiscountRow, InvoiceDocument, MetaBlock, PaymentRow, vat_breakdown};
use super::invoice_document_line::InvoiceDocumentLine;
use crate::support::{clock, php};

pub fn build(business: &InvoiceBusiness, currency_symbol: &str) -> InvoiceDocument {
    let lines = lines();

    let mut gross_subtotal = 0.0;
    let mut line_discount_total = 0.0;
    let mut vat_total = 0.0;
    for line in &lines {
        gross_subtotal += line.gross_total;
        line_discount_total += line.discount_amount;
        vat_total += line.vat_amount;
    }

    // Invoice-level discounting, applied to the discounted-plus-VAT base.
    let discount_breakdown: Vec<DiscountRow> = [
        ("Voucher NEWYEAR25", 1500.00),
        ("Loyalty points redeemed (2,400 pts)", 240.00),
        ("Invoice discount", 750.00),
    ]
    .into_iter()
    .map(|(label, amount)| DiscountRow {
        label: label.into(),
        amount,
    })
    .collect();
    let mut invoice_discount_total = 0.0;
    for row in &discount_breakdown {
        invoice_discount_total += row.amount;
    }

    let net_subtotal = php::round(gross_subtotal - line_discount_total, 2);
    let vat_total = php::round(vat_total, 2);
    let net_total = php::round(net_subtotal - invoice_discount_total + vat_total, 2).max(0.0);

    let payments: Vec<PaymentRow> = [
        ("Cash", None, 20000.00, "Approved", false),
        ("Card", Some("VISA ****4192 · auth 8830QK"), 15000.00, "Approved", false),
        (
            "Cheque",
            Some("Cheque 004417 · Sampath Bank"),
            10000.00,
            "Pending",
            true,
        ),
    ]
    .into_iter()
    .map(|(method, reference, amount, status, pending)| PaymentRow {
        method: method.into(),
        reference: reference.map(str::to_owned),
        amount,
        status: Some(status.into()),
        pending,
    })
    .collect();

    // Only cleared tenders reduce the balance.
    let mut paid_amount = 0.0;
    for payment in payments.iter().filter(|payment| !payment.pending) {
        paid_amount += payment.amount;
    }
    let paid_amount = php::round(f64::min(paid_amount, net_total), 2);

    InvoiceDocument {
        business: business.clone(),
        number: "I2611004182".into(),
        physical_reference: Some("BK-14/0291".into()),
        issued_at: clock::now().strftime("%d/%m/%Y %H:%M").to_string(),
        customer: CustomerBlock {
            name: Some("Ranaweera Motors & Hardware Supplies (Pvt) Ltd".into()),
            phone: Some("077 418 2260".into()),
            email: Some("accounts@ranaweeramotors.lk".into()),
            nic: Some("199014302617".into()),
            address: Some("No 118/4A, Kandy Road, Katugastota, Kandy".into()),
            delivery_address: Some("Site store — Digana Industrial Estate, Unit 7".into()),
            is_registered: true,
        },
        meta: MetaBlock {
            branch: Some("Badulla Main".into()),
            channel: Some("till".into()),
            till: Some("Counter 02".into()),
            rep: Some("M. Fernando".into()),
            ..MetaBlock::default()
        },
        vat_breakdown: vat_breakdown(&lines),
        discount_breakdown,
        payments,
        gross_subtotal: php::round(gross_subtotal, 2),
        line_discount_total: php::round(line_discount_total, 2),
        invoice_discount_total: php::round(invoice_discount_total, 2),
        vat_total,
        net_total,
        paid_amount,
        balance: php::round(net_total - paid_amount, 2),
        tendered_amount: None,
        change_amount: None,
        currency_symbol: currency_symbol.to_owned(),
        note: Some(
            "Goods remain the property of the seller until paid in full. None of the items are refundable except damaged items. Warranty claims require this invoice."
                .into(),
        ),
        is_sample: true,
        payment_status: Some("Partial".into()),
        order_status: Some("Completed".into()),
        amended_from: Some("I2611004108".into()),
        loyalty: None,
        employees: None,
        exchange: None,
        lines,
    }
}

/// One sample line, without the fields that only some lines have.
#[derive(Default)]
struct Sample {
    name: &'static str,
    sku: &'static str,
    quantity: f64,
    unit: &'static str,
    unit_price: f64,
    vat_rate: f64,
    discount_type: Option<&'static str>,
    discount_value: f64,
    serial_number: Option<&'static str>,
    batch_number: Option<&'static str>,
    batch_expiry: Option<&'static str>,
    bundle: bool,
}

/// A line as a sale builds it: the discount clamped to the gross, VAT on what is left.
fn line(sample: Sample) -> InvoiceDocumentLine {
    let gross_total = php::round(sample.quantity * sample.unit_price, 2);
    let discount_amount = match sample.discount_type {
        Some("percentage") => php::round(gross_total * (sample.discount_value / 100.0), 2),
        Some("fixed") => php::round(sample.discount_value * sample.quantity, 2),
        _ => 0.0,
    };
    let discount_amount = php::round(discount_amount.max(0.0).min(gross_total), 2);
    let line_total = php::round(gross_total - discount_amount, 2);

    InvoiceDocumentLine {
        name: sample.name.into(),
        sku: Some(sample.sku.into()),
        quantity: sample.quantity,
        unit: Some(sample.unit.into()),
        unit_price: sample.unit_price,
        gross_total,
        discount_type: sample.discount_type.map(str::to_owned),
        discount_value: sample.discount_value,
        discount_amount,
        line_total,
        vat_rate: sample.vat_rate,
        vat_amount: php::round(line_total * sample.vat_rate / 100.0, 2),
        serial_number: sample.serial_number.map(str::to_owned),
        batch_number: sample.batch_number.map(str::to_owned),
        batch_expiry: sample.batch_expiry.map(str::to_owned),
        bundle_name: sample.bundle.then(|| "Full Service Bundle".into()),
        bundle_group_key: sample.bundle.then(|| "BND1".into()),
        deal_discount_amount: 0.0,
    }
}

#[rustfmt::skip]
fn lines() -> Vec<InvoiceDocumentLine> {
    vec![
        line(Sample { name: "Bosch S4 Silver 12V 74Ah Maintenance-Free Automotive Battery with 3-Year Replacement Warranty", sku: "BAT-BSH-S4-074", quantity: 2.0, unit: "EACH", unit_price: 28500.00, vat_rate: 18.0, discount_type: Some("percentage"), discount_value: 7.5, serial_number: Some("BSH74-2026-0041827"), ..Sample::default() }),
        line(Sample { name: "Castrol GTX 20W-50 Engine Oil", sku: "OIL-CTL-GTX-4L", quantity: 3.0, unit: "BOX", unit_price: 9450.00, vat_rate: 18.0, discount_type: Some("fixed"), discount_value: 2000.00, batch_number: Some("CTL-B2291"), batch_expiry: Some("14 Mar 2028"), ..Sample::default() }),
        line(Sample { name: "Front Brake Pad Set — ceramic", sku: "BRK-PAD-CER-11", quantity: 4.0, unit: "SET", unit_price: 6800.00, vat_rate: 18.0, ..Sample::default() }),
        line(Sample { name: "Radiator Coolant Concentrate", sku: "CLT-GRN-005", quantity: 2.5, unit: "LTR", unit_price: 2240.00, vat_rate: 8.0, ..Sample::default() }),
        line(Sample { name: "Service Kit — Filters & Plugs", sku: "BND-SVC-KIT-A", quantity: 1.0, unit: "SET", unit_price: 7900.00, vat_rate: 18.0, bundle: true, ..Sample::default() }),
        line(Sample { name: "Wiper Blade Pair 22\"", sku: "WPR-22-PR", quantity: 1.0, unit: "PAIR", unit_price: 3100.00, vat_rate: 18.0, bundle: true, ..Sample::default() }),
        line(Sample { name: "Workshop Labour — 1.5 hours", sku: "LAB-WRK-STD", quantity: 1.5, unit: "MTR", unit_price: 3500.00, vat_rate: 0.0, ..Sample::default() }),
        line(Sample { name: "Microfibre Cloth (complimentary)", sku: "ACC-MF-CLTH", quantity: 1.0, unit: "EACH", unit_price: 850.00, vat_rate: 18.0, discount_type: Some("percentage"), discount_value: 100.0, ..Sample::default() }),
        // Packaging and add-ons are ordinary products.
        line(Sample { name: "Heavy-duty crate packaging", sku: "PKG-OTHR-001", quantity: 1.0, unit: "EACH", unit_price: 1250.00, vat_rate: 18.0, ..Sample::default() }),
        line(Sample { name: "Pallet wrap & strapping", sku: "PKG-OTHR-002", quantity: 2.0, unit: "EACH", unit_price: 320.00, vat_rate: 0.0, ..Sample::default() }),
    ]
}
