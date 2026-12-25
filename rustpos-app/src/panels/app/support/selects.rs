//! `RelationSelect`, `ProductSelect` and `CustomerSelect`: pick a record, or make one without
//! leaving the form.

use std::sync::Arc;

use admin::prelude::*;
use admin::schema::IntoChildren;
use laravel::db::col;

use crate::models::catalog::Product;
use crate::models::customers::Customer;
use crate::models::geo::City;
use crate::services::{customer_widths, product_search};
use crate::support::php;
use crate::tenancy::context;

const LIMIT: u64 = 50;
const PRODUCT_PROMPT: &str = "Search by name, SKU or barcode — or scan…";

/// `RelationSelect::make($name, $relationship, $title)`. A required branch is a [`branch_select`].
pub fn relation_select(name: &str, relationship: &str, title: &'static str) -> Component {
    Select::make(name)
        .relationship(relationship, title)
        .searchable()
        .preload()
}

/// `RelationSelect::make('branch_id', 'branch', 'name')->required()`: filled in and locked for
/// someone who has only one branch.
pub fn branch_select(name: &str, relationship: &str) -> Component {
    lock_sole_branch(relation_select(name, relationship, "name")).required()
}

pub fn lock_sole_branch(select: Component) -> Component {
    let sole = |_: Cx| async { context::current().sole_branch_id().await };

    select
        .default(sole)
        .disabled_when(move |cx: Cx| async move { Ok(sole(cx).await?.is_some()) })
        .dehydrated()
}

/// The `createForm` and `createPermission` of a relation select: "+" for who may make one.
pub fn with_create<Marker>(select: Component, permission: &'static str, form: impl IntoChildren<Marker>) -> Component {
    select
        .create_option_form(form)
        .create_option_action(|action| action.visible_when(move |_: Cx| allows(permission)))
}

/// `ProductSelect::make()`: the relation's products, found by name, SKU or barcode.
pub fn product_select(name: &str, relationship: &str) -> Component {
    product_select_from(name, relationship, everything::<Product>)
}

/// [`product_select`] with its `modifyQueryUsing`.
pub fn product_select_from<Q, Fut>(name: &str, relationship: &str, limit: Q) -> Component
where
    Q: Fn(Cx, Builder<Product>) -> Fut + Clone + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Builder<Product>>> + Send + 'static,
{
    let of_search = limit.clone();

    relation_select(name, relationship, "name")
        .relationship_query::<Product, _>(limit)
        .search_results_using(move |cx: Cx| {
            let limit = of_search.clone();
            async move {
                let search = cx.state().text();
                let query = limit(cx, Product::scoped().await?).await?;
                let query = match php::trim(&search).is_empty() {
                    true => query.order_by(Product::name.asc()),
                    false => query,
                };
                found_products(query, &search).await
            }
        })
        .search_prompt(PRODUCT_PROMPT)
}

/// `ProductSelect::standalone()`.
pub fn product_picker(name: &str) -> Component {
    product_picker_from(name, everything::<Product>)
}

/// `ProductSelect::standalone(modifyQueryUsing: ..)`.
pub fn product_picker_from<Q, Fut>(name: &str, limit: Q) -> Component
where
    Q: Fn(Cx, Builder<Product>) -> Fut + Clone + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Builder<Product>>> + Send + 'static,
{
    let of_search = limit.clone();

    record_picker_from(name, "name", limit)
        .search_results_using(move |cx: Cx| {
            let limit = of_search.clone();
            async move {
                let search = cx.state().text();
                found_products(limit(cx, Product::scoped().await?).await?, &search).await
            }
        })
        .search_prompt(PRODUCT_PROMPT)
}

async fn found_products(query: Builder<Product>, search: &str) -> laravel::Result<Value> {
    let columns = &product_search::COLUMNS;

    product_search::options_for(query, search, "name", columns, "id", LIMIT)
        .await
        .map(pairs)
}

/// `RelationSelect::standalone($name, $modelClass, $title)`: for a field whose form has no such
/// relationship.
pub fn record_picker<M: Scoped + Clone + Sync>(name: &str, title: &'static str) -> Component {
    record_picker_from(name, title, everything::<M>)
}

/// [`record_picker`] with its `modifyQueryUsing`.
pub fn record_picker_from<M, Q, Fut>(name: &str, title: &'static str, limit: Q) -> Component
where
    M: Scoped + Clone + Sync,
    Q: Fn(Cx, Builder<M>) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Builder<M>>> + Send + 'static,
{
    let limit = Arc::new(limit);

    record_picker_over::<M, _, _>(name, title, move |cx: Cx| {
        let limit = limit.clone();
        async move { limit(cx, M::scoped().await?).await }
    })
}

/// [`record_picker`] over a query of the caller's own, such as one without a model's branch scope.
pub fn record_picker_over<M, Q, Fut>(name: &str, title: &'static str, base: Q) -> Component
where
    M: Scoped + Clone + Sync,
    Q: Fn(Cx) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Builder<M>>> + Send + 'static,
{
    let column = move |name: &str| col(format!("{}.{name}", M::META.table));
    let key = M::META.key.name();
    let base = Arc::new(base);
    let rows = move |cx: Cx| {
        let base = base.clone();
        async move { base(cx).await }
    };
    let (of_options, of_search, of_label) = (rows.clone(), rows.clone(), rows);

    Select::make(name)
        .search_results_using(move |cx: Cx| {
            let rows = of_search.clone();
            async move {
                let pattern = format!("%{}%", cx.state().text());
                let query = rows(cx).await?.filter(column(title).like(pattern));
                titles(query, column(key), column(title)).await
            }
        })
        .option_label_using(move |cx: Cx| {
            let rows = of_label.clone();
            async move {
                let chosen = column(key).eq(admin::value::to_db(&cx.state()));
                let query = rows(cx).await?.filter(chosen);
                let label: Option<Option<String>> = query.select_column(column(title)).value(column(title)).await?;

                Ok(label.flatten())
            }
        })
        .options(move |cx: Cx| {
            let rows = of_options.clone();
            async move { titles(rows(cx).await?, column(key), column(title)).await }
        })
}

async fn titles<M: Scoped>(
    query: Builder<M>,
    key: laravel::db::Expr,
    title: laravel::db::Expr,
) -> laravel::Result<Value> {
    let rows: Vec<(u64, Option<String>)> = query
        .limit(LIMIT)
        .select_column(key.clone())
        .select([key, title])
        .get()
        .await?;

    Ok(pairs(rows))
}

async fn everything<M: Scoped>(_: Cx, query: Builder<M>) -> laravel::Result<Builder<M>> {
    Ok(query)
}

/// `CustomerSelect::make($name)`: found by phone number, name or NIC, with a short "New customer".
pub fn customer_select(name: &str) -> Component {
    Select::make(name)
        .label("Customer")
        .preload()
        .search_results_using(|cx: Cx| async move {
            let pattern = format!("%{}%", cx.state().text());
            let found = Customer::business_name.like(pattern.as_str())
                | Customer::phone.like(pattern.as_str())
                | Customer::nic.like(pattern.as_str());

            customers(active_customers().await?.filter(found)).await
        })
        .option_label_using(|cx: Cx| async move {
            let customer = Customer::scoped()
                .await?
                .filter(col("customers.id").eq(admin::value::to_db(&cx.state())));

            Ok(customer.first().await?.map(|customer| customer_label(&customer)))
        })
        .options(|_: Cx| async { customers(active_customers().await?).await })
        .search_prompt("Search by phone number, name or NIC…")
        .create_option(
            |_: Cx| async {
                Ok(vec![
                    TextInput::make("business_name")
                        .label("Customer name")
                        .required()
                        .max_length(200),
                    TextInput::make("phone")
                        .required()
                        .max_length(customer_widths::customer_phone().await?)
                        .tel(),
                    TextInput::make("nic").label("NIC").max_length(20),
                    TextInput::make("email").email().max_length(150),
                    record_picker::<City>("city_id", "name").label("City"),
                ])
            },
            |cx: Cx| async move {
                let mut data = cx.data().clone();
                data["is_active"] = true.into();
                let model = admin::registry::model(Customer::PHP_CLASS)?;

                Ok((model.create)(data).await?.key())
            },
        )
        .create_option_action(|action| {
            action
                .label("New customer")
                .modal_heading("New customer")
                .modal_submit_action_label("Create")
                .visible_when(|_: Cx| allows("isms_customers.create"))
        })
}

async fn active_customers() -> laravel::Result<Builder<Customer>> {
    Ok(Customer::scoped().await?.filter(Customer::is_active.eq(true)))
}

async fn customers(query: Builder<Customer>) -> laravel::Result<Value> {
    let query = query.order_by(Customer::business_name.asc()).limit(LIMIT);
    let customers = query.get().await?;

    Ok(pairs(
        customers.iter().map(|customer| (customer.id, customer_label(customer))),
    ))
}

/// The phone tells two shops of one name apart.
pub fn customer_label(customer: &Customer) -> String {
    match php::empty(Some(&customer.phone)) {
        true => customer.business_name.clone(),
        false => format!("{} — {}", customer.business_name, customer.phone),
    }
}
