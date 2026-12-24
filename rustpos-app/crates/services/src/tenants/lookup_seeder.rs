//! `Database\Seeders\LookupSeeder`: the lookup rows that every business starts with. It adds what is
//! missing and leaves what is there, except for the cash movement reasons, which it brings up to
//! date.
//!
//! PHP ships every new row twice: here, for new businesses, and in a migration for those that
//! exist. While PHP runs the migrations, a row that it adds has to be added here too.

use laravel::model::{create, update};

use crate::models::lookups::{
    AdjustmentReason, CashMovementReason, DamageReason, DiscountType, LedgerEntryType, LoyaltyTransactionType,
    MovementType, PaymentMethod, PaymentTerm, ReturnReason, Status, StockTransferReason, SupplierAddressType,
    UnitOfMeasure, VoucherType,
};
use crate::models::returns::RefundMethod;
use crate::support::text;
use crate::tenancy::Scoped;

/// `Model::firstOrCreate(['code' => $code], [..])`.
macro_rules! first_or_create {
    ($model:ident, $code:expr, { $($values:tt)* }) => {{
        let known = $model::scoped().await?.filter($model::code.eq($code)).exists().await?;
        if !known {
            create!($model { code: $code, $($values)* }).await?;
        }
    }};
}

/// Context, code, name, colour and place.
const STATUSES: [(&str, &str, &str, &str, u16); 65] = [
    (Status::CTX_INVOICE_ORDER, Status::CREATED, "Created", "gray", 10),
    (Status::CTX_INVOICE_ORDER, Status::INVOICED, "Invoiced", "blue", 20),
    (Status::CTX_INVOICE_ORDER, Status::PACKING, "Packing", "amber", 30),
    (
        Status::CTX_INVOICE_ORDER,
        Status::READY_FOR_DELIVERY,
        "Ready for Delivery",
        "indigo",
        40,
    ),
    (
        Status::CTX_INVOICE_ORDER,
        Status::OUT_FOR_DELIVERY,
        "Out for Delivery",
        "purple",
        50,
    ),
    (Status::CTX_INVOICE_ORDER, Status::UNDELIVERED, "Undelivered", "red", 55),
    (Status::CTX_INVOICE_ORDER, Status::DELIVERED, "Delivered", "green", 60),
    (Status::CTX_INVOICE_ORDER, Status::CANCELLED, "Cancelled", "slate", 90),
    (Status::CTX_INVOICE_PAYMENT, Status::UNPAID, "Unpaid", "red", 10),
    (Status::CTX_INVOICE_PAYMENT, Status::PARTIAL, "Partial", "amber", 20),
    (Status::CTX_INVOICE_PAYMENT, Status::PAID, "Paid", "green", 30),
    (Status::CTX_TRANSACTION, Status::PENDING, "Pending", "amber", 10),
    (Status::CTX_TRANSACTION, Status::APPROVED, "Approved", "green", 20),
    (Status::CTX_TRANSACTION, Status::UTILIZED, "Utilized", "purple", 30),
    (Status::CTX_TRANSACTION, Status::REJECTED, "Rejected", "red", 40),
    (Status::CTX_CREDIT_NOTE, Status::DRAFT, "Draft", "gray", 10),
    (Status::CTX_CREDIT_NOTE, Status::ISSUED, "Issued", "blue", 20),
    (Status::CTX_CREDIT_NOTE, Status::CLAIMED, "Claimed", "green", 30),
    (Status::CTX_CREDIT_NOTE, Status::VOID, "Void", "red", 40),
    (Status::CTX_RETURN, Status::RETURN_PENDING, "Pending", "amber", 10),
    (Status::CTX_RETURN, Status::RETURN_APPROVED, "Approved", "blue", 20),
    (Status::CTX_RETURN, Status::RETURN_CREDITED, "Credited", "green", 30),
    (Status::CTX_RETURN, Status::RETURN_REPLACED, "Replaced", "indigo", 35),
    (Status::CTX_RETURN, Status::RETURN_CANCELLED, "Cancelled", "red", 40),
    (Status::CTX_REPAIR, Status::REPAIR_PENDING, "Pending", "amber", 10),
    (Status::CTX_REPAIR, Status::REPAIR_COMPLETED, "Completed", "green", 20),
    (Status::CTX_POS_SESSION, Status::SESSION_OPEN, "Open", "green", 10),
    (Status::CTX_POS_SESSION, Status::SESSION_CLOSED, "Closed", "gray", 20),
    (Status::CTX_SALES_ORDER, Status::SO_DRAFT, "Draft", "gray", 10),
    (Status::CTX_SALES_ORDER, Status::SO_CONFIRMED, "Confirmed", "blue", 20),
    (
        Status::CTX_SALES_ORDER,
        Status::SO_IN_PROGRESS,
        "In Progress",
        "amber",
        30,
    ),
    (Status::CTX_SALES_ORDER, Status::SO_READY, "Ready", "indigo", 40),
    (Status::CTX_SALES_ORDER, Status::SO_DELIVERED, "Delivered", "purple", 50),
    (Status::CTX_SALES_ORDER, Status::SO_INVOICED, "Invoiced", "green", 60),
    (Status::CTX_SALES_ORDER, Status::SO_CANCELLED, "Cancelled", "red", 90),
    (Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE, "Active", "green", 10),
    (Status::CTX_STOCK_BATCH, Status::BATCH_EXPIRED, "Expired", "red", 20),
    (Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE, "Inactive", "gray", 25),
    (
        Status::CTX_STOCK_BATCH,
        Status::BATCH_RECALLED,
        "Recalled",
        "orange",
        30,
    ),
    (Status::CTX_STOCK_BATCH, Status::BATCH_LOCKED, "Locked", "slate", 40),
    (
        Status::CTX_PRODUCT_SERIAL,
        Status::SERIAL_IN_STOCK,
        "In Stock",
        "green",
        10,
    ),
    (
        Status::CTX_PRODUCT_SERIAL,
        Status::SERIAL_AVAILABLE,
        "Available",
        "green",
        15,
    ),
    (
        Status::CTX_PRODUCT_SERIAL,
        Status::SERIAL_RESERVED,
        "Reserved",
        "amber",
        20,
    ),
    (Status::CTX_PRODUCT_SERIAL, Status::SERIAL_SOLD, "Sold", "blue", 30),
    (
        Status::CTX_PRODUCT_SERIAL,
        Status::SERIAL_RETURNED,
        "Returned",
        "indigo",
        40,
    ),
    (
        Status::CTX_PRODUCT_SERIAL,
        Status::SERIAL_UNDER_REPAIR,
        "Under Repair",
        "purple",
        50,
    ),
    (Status::CTX_PRODUCT_SERIAL, Status::SERIAL_DAMAGED, "Damaged", "red", 60),
    (Status::CTX_PRODUCT_SERIAL, Status::SERIAL_LOST, "Lost", "slate", 70),
    (
        Status::CTX_PRODUCT_SERIAL,
        Status::SERIAL_WRITTEN_OFF,
        "Written Off",
        "gray",
        80,
    ),
    (
        Status::CTX_PRODUCT_SERIAL,
        Status::SERIAL_RETURNED_TO_SUPPLIER,
        "Returned to Supplier",
        "slate",
        90,
    ),
    (Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE, "Active", "green", 10),
    (Status::CTX_SUPPLIER, Status::SUPPLIER_INACTIVE, "Inactive", "gray", 20),
    (
        Status::CTX_SUPPLIER,
        Status::SUPPLIER_BLACKLISTED,
        "Blacklisted",
        "red",
        30,
    ),
    (Status::CTX_PURCHASE_ORDER, Status::PO_DRAFT, "Draft", "gray", 10),
    (
        Status::CTX_PURCHASE_ORDER,
        Status::PO_CONFIRMED,
        "Confirmed",
        "indigo",
        15,
    ),
    (Status::CTX_PURCHASE_ORDER, Status::PO_SENT, "Sent", "blue", 20),
    (Status::CTX_PURCHASE_ORDER, Status::PO_PARTIAL, "Partial", "amber", 30),
    (Status::CTX_PURCHASE_ORDER, Status::PO_RECEIVED, "Received", "green", 40),
    (Status::CTX_PURCHASE_ORDER, Status::PO_CANCELLED, "Cancelled", "red", 50),
    (Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE, "Active", "green", 10),
    (Status::CTX_VOUCHER, Status::VOUCHER_EXPIRED, "Expired", "gray", 20),
    (Status::CTX_VOUCHER, Status::VOUCHER_VOID, "Void", "red", 30),
    (Status::CTX_VOUCHER, Status::VOUCHER_EXHAUSTED, "Exhausted", "amber", 40),
    (Status::CTX_VOUCHER, Status::VOUCHER_NOT_ISSUED, "Not issued", "gray", 5),
    (Status::CTX_VOUCHER, Status::VOUCHER_REDEEMED, "Redeemed", "blue", 45),
];

/// Seeds the current business.
pub async fn run() -> laravel::Result<()> {
    statuses().await?;
    payment_methods().await?;
    return_reasons().await?;
    damage_reasons().await?;
    cash_movement_reasons().await?;
    movement_types().await?;
    adjustment_reasons().await?;
    stock_transfer_reasons().await?;
    units_of_measure().await?;
    payment_terms().await?;
    ledger_entry_types().await?;
    supplier_address_types().await?;
    discount_types().await?;
    voucher_types().await?;
    loyalty_transaction_types().await?;
    refund_methods().await
}

async fn statuses() -> laravel::Result<()> {
    for (context, code, name, color, sort_order) in STATUSES {
        let known = Status::scoped()
            .await?
            .filter(Status::in_context(context))
            .filter(text::eq("statuses.code", code)?)
            .exists()
            .await?;
        if !known {
            create!(Status {
                context: context,
                code: code,
                name: name,
                color: color,
                sort_order: sort_order,
                is_active: true,
            })
            .await?;
        }
    }

    Ok(())
}

async fn payment_methods() -> laravel::Result<()> {
    // Whether it asks for a reference, asks for the cheque's details, and is approved at once.
    let rows: [(&str, &str, bool, bool, bool, u16); 6] = [
        (PaymentMethod::CASH, "Cash", false, false, true, 10),
        (PaymentMethod::CARD, "Card", false, false, true, 20),
        (PaymentMethod::BANK_TRANSFER, "Bank Transfer", true, false, true, 30),
        (PaymentMethod::CHEQUE, "Cheque", false, true, false, 40),
        (PaymentMethod::CREDIT, "Credit", false, false, true, 50),
        (PaymentMethod::OTHER, "Other", false, false, true, 90),
    ];
    for (code, name, requires_reference, requires_cheque_fields, auto_approve, sort_order) in rows {
        first_or_create!(PaymentMethod, code, {
            name: name,
            requires_reference: requires_reference,
            requires_cheque_fields: requires_cheque_fields,
            auto_approve: auto_approve,
            sort_order: sort_order,
            is_active: true,
        });
    }

    Ok(())
}

async fn return_reasons() -> laravel::Result<()> {
    // Whether the goods count as damaged, and whether a note is needed.
    let rows: [(&str, &str, bool, bool, u16); 9] = [
        (ReturnReason::WRONG_ITEM, "Wrong Item Delivered", false, false, 10),
        (ReturnReason::OVERSTOCK, "Customer Overstock", false, false, 20),
        (ReturnReason::QUALITY, "Quality Issue (not damaged)", false, false, 30),
        (ReturnReason::EXPIRED, "Expired Product", false, false, 40),
        (ReturnReason::MISTAKENLY_ORDERED, "Mistakenly Ordered", false, false, 45),
        (ReturnReason::DAMAGE_TRANSIT, "Damaged in Transit", true, false, 50),
        (ReturnReason::DAMAGE_WAREHOUSE, "Damaged in Branch", true, false, 55),
        (ReturnReason::DAMAGE_CUSTOMER, "Damaged by Customer", true, false, 60),
        (ReturnReason::OTHER, "Other (specify in note)", false, true, 90),
    ];
    for (code, name, triggers_damage, requires_note, sort_order) in rows {
        first_or_create!(ReturnReason, code, {
            name: name,
            triggers_damage: triggers_damage,
            requires_note: requires_note,
            sort_order: sort_order,
            is_active: true,
        });
    }

    Ok(())
}

async fn cash_movement_reasons() -> laravel::Result<()> {
    let rows: [(&str, &str, bool, u32); 10] = [
        (CashMovementReason::PETTY_CASH, "Petty Cash", false, 10),
        (CashMovementReason::BANK_DEPOSIT, "Bank Deposit", false, 20),
        (CashMovementReason::SUPPLIER_PAYMENT, "Supplier Payment", false, 30),
        (
            CashMovementReason::OWNER_WITHDRAWAL,
            "Owner / Cash Withdrawal",
            false,
            40,
        ),
        (CashMovementReason::EXPENSE, "Expense", false, 50),
        (CashMovementReason::FLOAT_TOP_UP, "Float Top-Up", false, 55),
        (CashMovementReason::OWNER_DEPOSIT, "Owner Deposit", false, 57),
        (CashMovementReason::CASH_SHORTAGE, "Cash Missing / Shortage", false, 60),
        (CashMovementReason::CASH_OVERAGE, "Cash Overage / Difference", false, 65),
        (CashMovementReason::OTHER, "Other (specify in note)", true, 90),
    ];
    for (code, name, requires_note, sort_order) in rows {
        let known = CashMovementReason::scoped()
            .await?
            .filter(CashMovementReason::code.eq(code))
            .first()
            .await?;
        // Updated too: a label that was renamed reaches businesses that already have the reason.
        match known {
            Some(mut reason) => {
                update!(reason {
                    name: name,
                    requires_note: requires_note,
                    sort_order: sort_order,
                    is_active: true,
                })
                .await?;
            }
            None => {
                create!(CashMovementReason {
                    code: code,
                    name: name,
                    requires_note: requires_note,
                    sort_order: sort_order,
                    is_active: true,
                })
                .await?;
            }
        }
    }

    Ok(())
}

async fn damage_reasons() -> laravel::Result<()> {
    let rows: [(&str, &str, u16); 6] = [
        (DamageReason::TRANSIT, "Damaged in Transit", 10),
        (DamageReason::WAREHOUSE, "Damaged in Branch", 20),
        (DamageReason::CUSTOMER, "Damaged by Customer", 30),
        (DamageReason::EXPIRED, "Expired", 40),
        (DamageReason::ACCIDENT, "Accident", 50),
        (DamageReason::OTHER, "Other", 90),
    ];
    for (code, name, sort_order) in rows {
        first_or_create!(DamageReason, code, { name: name, sort_order: sort_order, is_active: true });
    }

    Ok(())
}

async fn movement_types() -> laravel::Result<()> {
    const IN: &str = MovementType::DIRECTION_IN;
    const OUT: &str = MovementType::DIRECTION_OUT;
    let rows: [(&str, &str, &str, u16); 16] = [
        (MovementType::PURCHASE, "Purchase (GRN)", IN, 10),
        (MovementType::SALE, "Sale", OUT, 20),
        (MovementType::RETURN_IN, "Customer Return — Restock", IN, 30),
        (MovementType::RETURN_OUT, "Return to Supplier", OUT, 40),
        (MovementType::ADJUSTMENT, "Adjustment", IN, 50),
        (MovementType::TRANSFER_IN, "Transfer In", IN, 60),
        (MovementType::TRANSFER_OUT, "Transfer Out", OUT, 70),
        (MovementType::DAMAGE, "Damage Write-off", OUT, 80),
        (MovementType::STOCK_WITHDRAWAL, "Stock Withdrawal", OUT, 85),
        (MovementType::GRN_REVERSAL, "GRN Reversal", OUT, 90),
        (MovementType::INVOICE_REVERSAL, "Invoice Reversal", IN, 100),
        (MovementType::RETURN_REVERSAL, "Return Reversal", OUT, 110),
        (MovementType::DAMAGE_REVERSAL, "Damage Reversal", IN, 120),
        (MovementType::ADJUSTMENT_REVERSAL, "Adjustment Reversal", OUT, 130),
        (MovementType::TRANSFER_REVERSAL, "Transfer Reversal", IN, 140),
        (
            MovementType::RETURN_OUT_REVERSAL,
            "Return to Supplier Reversal",
            IN,
            150,
        ),
    ];
    for (code, name, direction, sort_order) in rows {
        first_or_create!(MovementType, code, {
            name: name,
            direction: direction,
            sort_order: sort_order,
            is_active: true,
        });
    }

    Ok(())
}

async fn adjustment_reasons() -> laravel::Result<()> {
    let rows: [(&str, &str, u16); 5] = [
        (AdjustmentReason::COUNT_ERROR, "Physical Count Error", 10),
        (AdjustmentReason::THEFT, "Theft", 20),
        (AdjustmentReason::FOUND, "Found Stock", 30),
        (AdjustmentReason::SUPPLIER_CORRECTION, "Supplier Correction", 40),
        (AdjustmentReason::OTHER, "Other", 90),
    ];
    for (code, name, sort_order) in rows {
        first_or_create!(AdjustmentReason, code, { name: name, sort_order: sort_order, is_active: true });
    }

    Ok(())
}

async fn stock_transfer_reasons() -> laravel::Result<()> {
    let rows: [(&str, &str, u16); 4] = [
        (StockTransferReason::INTERNAL, "Internal Transfer", 10),
        (StockTransferReason::REPLENISH, "Branch Replenishment", 20),
        (StockTransferReason::RELOCATION, "Stock Relocation", 30),
        (StockTransferReason::OTHER, "Other", 90),
    ];
    for (code, name, sort_order) in rows {
        first_or_create!(StockTransferReason, code, { name: name, sort_order: sort_order, is_active: true });
    }

    Ok(())
}

/// A unit's tracking defaults only fill in the form of a new product measured in it. What is sold
/// in pieces starts with batches, so that each consignment keeps its own cost and price.
async fn units_of_measure() -> laravel::Result<()> {
    // Whether it's fractional, and whether its products start with batches.
    let rows: [(&str, &str, bool, bool, u16); 8] = [
        (UnitOfMeasure::EACH, "Each", false, true, 10),
        (UnitOfMeasure::BOX, "Box", false, true, 20),
        (UnitOfMeasure::PAIR, "Pair", false, true, 30),
        (UnitOfMeasure::SET, "Set", false, true, 40),
        (UnitOfMeasure::KG, "Kilogram", true, false, 50),
        (UnitOfMeasure::LTR, "Litre", true, false, 60),
        (UnitOfMeasure::ML, "Millilitre", true, false, 65),
        (UnitOfMeasure::MTR, "Metre", true, false, 70),
    ];
    for (code, name, is_fractional, batches, sort_order) in rows {
        first_or_create!(UnitOfMeasure, code, {
            name: name,
            is_fractional: is_fractional,
            default_is_batch_tracked: batches,
            default_is_serial_tracked: false,
            default_is_expiry_tracked: false,
            sort_order: sort_order,
            is_active: true,
        });
    }

    Ok(())
}

async fn payment_terms() -> laravel::Result<()> {
    let rows: [(&str, &str, u16, u32); 6] = [
        (PaymentTerm::COD, "Cash on Delivery", 0, 10),
        (PaymentTerm::NET7, "Net 7 Days", 7, 20),
        (PaymentTerm::NET15, "Net 15 Days", 15, 30),
        (PaymentTerm::NET30, "Net 30 Days", 30, 40),
        (PaymentTerm::NET60, "Net 60 Days", 60, 50),
        (PaymentTerm::NET90, "Net 90 Days", 90, 60),
    ];
    for (code, name, net_days, sort_order) in rows {
        first_or_create!(PaymentTerm, code, {
            name: name,
            net_days: net_days,
            sort_order: sort_order,
            is_active: true,
        });
    }

    Ok(())
}

async fn ledger_entry_types() -> laravel::Result<()> {
    let rows: [(&str, &str, u32); 2] = [
        (LedgerEntryType::DEBIT, "Debit", 10),
        (LedgerEntryType::CREDIT, "Credit", 20),
    ];
    for (code, name, sort_order) in rows {
        first_or_create!(LedgerEntryType, code, { name: name, sort_order: sort_order });
    }

    Ok(())
}

async fn supplier_address_types() -> laravel::Result<()> {
    let rows: [(&str, &str, u32); 3] = [
        (SupplierAddressType::BILLING, "Billing", 10),
        (SupplierAddressType::SHIPPING, "Shipping", 20),
        (SupplierAddressType::WAREHOUSE, "Warehouse", 30),
    ];
    for (code, name, sort_order) in rows {
        first_or_create!(SupplierAddressType, code, { name: name, sort_order: sort_order });
    }

    Ok(())
}

async fn discount_types() -> laravel::Result<()> {
    let rows: [(&str, &str, u32); 2] = [
        (DiscountType::PERCENTAGE, "Percentage", 10),
        (DiscountType::FIXED, "Fixed Amount", 20),
    ];
    for (code, name, sort_order) in rows {
        first_or_create!(DiscountType, code, { name: name, sort_order: sort_order });
    }

    Ok(())
}

/// The types to start from. The business edits them, so what is there stays as it is.
async fn voucher_types() -> laravel::Result<()> {
    let fixed = DiscountType::id_of(DiscountType::FIXED).await?;

    first_or_create!(VoucherType, VoucherType::GIFT, {
        name: "Gift Voucher",
        is_balance_based: true,
        sort_order: 10_u32,
        is_partial_redemption: true,
        validity_days: 365_u32,
    });
    first_or_create!(VoucherType, VoucherType::DISCOUNT, {
        name: "Discount Voucher",
        is_balance_based: false,
        sort_order: 20_u32,
        discount_type_id: fixed,
        usage_limit: 1_u32,
    });
    first_or_create!(VoucherType, VoucherType::PROMOTIONAL, {
        name: "Promotional Voucher",
        is_balance_based: false,
        sort_order: 30_u32,
        discount_type_id: fixed,
    });
    first_or_create!(VoucherType, VoucherType::REFUND, {
        name: "Refund Voucher",
        is_balance_based: true,
        sort_order: 40_u32,
        is_partial_redemption: true,
    });
    first_or_create!(VoucherType, VoucherType::COMPENSATION, {
        name: "Compensation Voucher",
        is_balance_based: true,
        sort_order: 50_u32,
        is_partial_redemption: true,
    });
    VoucherType::first_or_create_school().await?;

    Ok(())
}

async fn loyalty_transaction_types() -> laravel::Result<()> {
    let rows: [(&str, &str, u32); 6] = [
        (LoyaltyTransactionType::EARN, "Earned", 10),
        (LoyaltyTransactionType::REDEEM, "Redeemed", 20),
        (LoyaltyTransactionType::EXPIRE, "Expired", 30),
        (LoyaltyTransactionType::ADJUST, "Manual Adjustment", 40),
        (LoyaltyTransactionType::REVERSAL, "Reversal", 50),
        (LoyaltyTransactionType::CLAWBACK, "Clawback (return)", 45),
    ];
    for (code, name, sort_order) in rows {
        first_or_create!(LoyaltyTransactionType, code, { name: name, sort_order: sort_order });
    }

    Ok(())
}

async fn refund_methods() -> laravel::Result<()> {
    let rows: [(&str, &str, u16); 2] = [
        (RefundMethod::CASH, "Cash", 1),
        (RefundMethod::CREDIT_NOTE, "Credit Note", 2),
    ];
    for (code, name, sort_order) in rows {
        first_or_create!(RefundMethod, code, { name: name, sort_order: sort_order });
    }

    Ok(())
}
