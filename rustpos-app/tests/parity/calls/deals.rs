//! `DealService`, `DealPriceCheck` and `DealCoverage`.

use app::models::promotions::Deal;
use app::services::deal_price_check::DealPriceCheck;
use app::services::deal_service as service;
use app::support::deals::{DealCoverage, GroupColumns, Listed};
use app::support::php;
use app::tenancy::Scoped;
use laravel::time::civil::DateTime;
use serde_json::{Map, Value};

use super::sales;
use super::stock_exceptions::by_class;
use super::voucher_service::collection;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "activeDeals"
        | "activeDealsForProducts"
        | "dealForProduct"
        | "forTerminal"
        | "version"
        | "productIdsByDeal"
        | "overlapping"
        | "computeDiscount" => Some(run(method, args).await),
        _ => None,
    }
}

async fn run(method: &str, args: &Args) -> laravel::Result<Value> {
    Ok(match method {
        "activeDeals" => args::models(&service::active_deals(args.to(0, "at")).await?),
        "activeDealsForProducts" => {
            let ids = args.to::<Vec<u64>>(0, "productIds");
            let deals = service::active_deals_for_products(&ids, args.to(1, "at"));
            let deals: Map<_, _> = deals
                .await?
                .iter()
                .map(|(id, deal)| (id.to_string(), args::model(deal)))
                .collect();

            deals.into()
        }
        "dealForProduct" => {
            let deal = service::deal_for_product(args.to(0, "productId")).await?;

            deal.as_ref().map_or(Value::Null, args::model)
        }
        "forTerminal" => serde_json::to_value(service::for_terminal(&args.model(0, "deal").await?).await?)?,
        "version" => service::version(&collection(args, 0, "deals").await?).into(),
        "productIdsByDeal" => {
            serde_json::to_value(service::product_ids_by_deal(&collection(args, 0, "deals").await?).await?)?
        }
        "overlapping" => {
            let found = service::overlapping(args.to(0, "startsAt"), args.to(1, "endsAt"), args.to(2, "exceptId"));

            args::models(&found.await?)
        }
        _ => {
            let deal: Deal = args.model(0, "deal").await?;

            service::compute_discount(&deal, args.float(1, "grossTotal"), args.float(2, "quantity"))
                .await?
                .into()
        }
    })
}

/// `Deal::describeSchedule()`.
pub async fn statics(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    (method == "describeSchedule").then(|| {
        let [starts, ends]: [Option<DateTime>; 2] = [args.to(0, "startsAt"), args.to(1, "endsAt")];

        Ok(Deal::describe_schedule(starts, ends).into())
    })
}

/// A method of an object that the scenario makes: `[{ "$new": "App\\Services\\DealPriceCheck", "args": [..] }, "rows"]`.
pub async fn built(class: &str, made_with: &Value, method: &str, with: &Value) -> Option<laravel::Result<Value>> {
    match class {
        "App\\Services\\DealPriceCheck" => Some(price_check(made_with, method, with).await),
        "App\\Services\\Pos\\DiscountLimitCheck" => Some(
            sales::built_limit_check(made_with, method, with)
                .await
                .map_err(by_class),
        ),
        "App\\Support\\Deals\\DealCoverage" if method == "isEmpty" => {
            Some(coverage(made_with).await.map(|coverage| coverage.is_empty().into()))
        }
        _ => None,
    }
}

async fn price_check(made_with: &Value, method: &str, with: &Value) -> laravel::Result<Value> {
    // A scenario adds the deal at the end for a `DealCoverage::of()`, which PHP's answers can't show.
    let coverage = match made_with[5]["key"].as_u64() {
        Some(deal) => DealCoverage::of(&Deal::unscoped().filter(Deal::id.eq(deal)).first_or_fail().await?).await?,
        None => coverage(&made_with[0]["args"]).await?,
    };
    let check = DealPriceCheck::new(
        coverage,
        serde_json::from_value(made_with[1].clone())?,
        serde_json::from_value(made_with[2].clone())?,
        made_with[3].as_f64().expect("a discount value"),
        made_with[4].as_bool().expect("with costs or not"),
    );
    let text = |name: &str| with[name].as_str().unwrap_or_default().to_owned();
    let (show, search) = (text("show"), text("search"));

    Ok(match method {
        "counts" => serde_json::to_value(check.counts().await?)?,
        "count" => check.count(&show, &search).await?.into(),
        "ids" => check.ids(&show, &search).await?.into(),
        "rows" => {
            let page = with["page"].as_i64().expect("a page");
            let per_page = with["perPage"].as_i64().expect("a page size");

            serde_json::to_value(check.rows(&show, &search, page, per_page).await?)?
        }
        method => panic!("DealPriceCheck has no {method}"),
    })
}

async fn coverage(made_with: &Value) -> laravel::Result<DealCoverage> {
    let ids = |value: &Value| Listed::Ids(serde_json::from_value(value.clone()).unwrap_or_default());
    let column = |group: &Value, name: &str| match &group[name] {
        Value::String(id) => Some(php::float_from_str(id) as u64),
        id => id.as_u64(),
    };
    let groups: Vec<GroupColumns> = made_with[1]
        .as_array()
        .into_iter()
        .flatten()
        .map(|group| GroupColumns {
            main_category_id: column(group, "main_category_id"),
            sub_category_id: column(group, "sub_category_id"),
            supplier_id: column(group, "supplier_id"),
        })
        .collect();

    Ok(DealCoverage::new(
        made_with[0].as_bool().unwrap_or_default(),
        &groups,
        ids(&made_with[2]),
        ids(&made_with[3]),
    ))
}
