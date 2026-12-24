use app::models::sales::{Invoice, PosSession};
use app::models::vouchers::{Voucher, VoucherRedemption};
use app::services::voucher_service::{self as service, VoucherAttributes};
use app::tenancy::Scoped;
use laravel::model::Model;
use serde_json::Value;

use super::json;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "normaliseCode" => {
            return json(Ok(service::normalise_code(
                args.to::<Option<String>>(0, "code").as_deref(),
            )));
        }
        "rangeCodes" => {
            let digits = args.to(3, "digits");

            return json(Ok(service::range_codes(
                &args.text(0, "prefix"),
                args.to(1, "from"),
                args.to(2, "to"),
                digits,
            )));
        }
        "codeExists" => return json(service::code_exists(&args.text(0, "code"), args.to(1, "ignoreId")).await),
        "expireDue" => return json(service::expire_due().await),
        "validate" | "computeDiscount" | "apply" | "reverse" | "generate" | "bulkCreate" | "inRange"
        | "bulkSetActive" | "bulkVoid" | "giftForIssue" | "giftTerms" | "settleGiftTerms" | "issueGift"
        | "unissueGiftsOf" | "assertEncashable" | "encashQuote" | "encash" => {}
        _ => return None,
    }

    Some(with_rows(method, args).await)
}

async fn with_rows(method: &str, args: &Args) -> laravel::Result<Value> {
    Ok(match method {
        "validate" => {
            let code = args.text(0, "code");
            let found = service::validate(
                &code,
                args.to(1, "customerId"),
                args.to(2, "branchId"),
                args.float(3, "cartTotal"),
            );

            args::model(&found.await?)
        }
        "computeDiscount" => {
            let voucher = voucher(args).await?;

            service::compute_discount(&voucher, args.float(1, "eligibleAmount"))
                .await?
                .into()
        }
        "apply" => {
            let invoice: Invoice = args.model(1, "invoice").await?;

            args::model(&service::apply(&mut voucher(args).await?, &invoice, args.float(2, "amount")).await?)
        }
        "reverse" => {
            let mut redemption: VoucherRedemption = args.model(0, "redemption").await?;
            service::reverse(&mut redemption, &args.text(1, "reason")).await?;

            Value::Null
        }
        "generate" => args::model(&service::generate(&args.to::<VoucherAttributes>(0, "attributes")).await?),
        "bulkCreate" => {
            let batch: Option<String> = args.to(5, "batchReference");
            let attributes = args.to::<VoucherAttributes>(0, "attributes");
            let prefix = args.text(1, "prefix");
            let created = service::bulk_create(
                &attributes,
                &prefix,
                args.to(2, "from"),
                args.to(3, "to"),
                args.to(4, "digits"),
                batch.as_deref(),
            );

            serde_json::to_value(created.await?)?
        }
        "inRange" => {
            args::models(&service::in_range(&args.text(0, "prefix"), args.to(1, "from"), args.to(2, "to")).await?)
        }
        "bulkSetActive" => {
            let vouchers = collection::<Voucher>(args, 0, "vouchers").await?;
            let description: Option<String> = args.to(2, "description");

            service::bulk_set_active(&vouchers, args.to(1, "active"), description.as_deref())
                .await?
                .into()
        }
        "bulkVoid" => {
            let vouchers = collection::<Voucher>(args, 0, "vouchers").await?;
            let description: Option<String> = args.to(2, "description");

            service::bulk_void(&vouchers, &args.text(1, "reason"), description.as_deref())
                .await?
                .into()
        }
        "giftForIssue" => {
            let lock = args.to::<Option<bool>>(2, "lock").unwrap_or_default();

            args::model(&service::gift_for_issue(&args.text(0, "code"), args.to(1, "branchId"), lock).await?)
        }
        "giftTerms" => serde_json::to_value(service::gift_terms(&voucher(args).await?).await?)?,
        "settleGiftTerms" => {
            let terms = Some(args.get(2, "terms")).filter(|terms| !terms.is_null());
            let voucher = voucher(args).await?;
            let settled = service::settle_gift_terms(&voucher, args.float(1, "price"), terms);

            serde_json::to_value(settled.await?)?
        }
        "issueGift" => {
            let invoice: Invoice = args.model(2, "invoice").await?;
            let terms = Some(args.get(3, "terms")).filter(|terms| !terms.is_null());

            args::model(&service::issue_gift(&mut voucher(args).await?, args.float(1, "price"), &invoice, terms).await?)
        }
        "unissueGiftsOf" => {
            service::unissue_gifts_of(&args.model::<Invoice>(0, "invoice").await?).await?;

            Value::Null
        }
        "assertEncashable" => {
            service::assert_encashable(&voucher(args).await?, args.to(1, "branchId")).await?;

            Value::Null
        }
        "encashQuote" => serde_json::to_value(service::encash_quote(&voucher(args).await?).await?)?,
        _ => {
            let session: PosSession = args.model(1, "session").await?;
            let holder: Option<String> = args.to(2, "holderName");
            let note: Option<String> = args.to(3, "note");
            let voucher = voucher(args).await?;
            let paid = service::encash(
                &voucher,
                &session,
                holder.as_deref(),
                note.as_deref(),
                args.to(4, "approvedBy"),
            );

            args::model(&paid.await?)
        }
    })
}

async fn voucher(args: &Args) -> laravel::Result<Voucher> {
    args.model(0, "voucher").await
}

/// A `Collection` of models: what an earlier step returned, or `{ "$new": "Illuminate\\Support\\Collection" }`.
pub async fn collection<M: Scoped + Model<Key = u64>>(
    args: &Args,
    index: usize,
    name: &str,
) -> laravel::Result<Vec<M>> {
    let value = args.get(index, name);
    let items = value.as_array().or_else(|| value["args"][0].as_array());

    let mut models = Vec::new();
    for item in items.into_iter().flatten() {
        let key = item["key"].as_u64().expect("a collection holds models");
        models.push(M::unscoped().filter(M::META.key.eq(key)).first_or_fail().await?);
    }

    Ok(models)
}
