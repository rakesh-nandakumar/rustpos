//! `TableFilters`: the filters that more than one list has. They apply as they are typed.

use admin::prelude::*;
use admin::table::contains_words;
use laravel::db::col;
use laravel::time::civil::Date;

pub use crate::panels::report_date_range::list_filter as date;
use crate::support::{php, text as compare};
use crate::tenancy::context;

/// `TableFilters::text($name, $label, $columns)`: every word typed is in one of the columns. A
/// column of a related record is `customer.business_name`.
pub fn text<M: Scoped + Clone + Sync>(
    name: &str,
    label: &'static str,
    columns: &'static [&'static str],
    placeholder: Option<&'static str>,
) -> Filter {
    let field = TextInput::make("value").label(label);
    let field = match placeholder {
        Some(placeholder) => field.placeholder(placeholder),
        None => field,
    };

    Filter::make(name)
        .label(label)
        .schema([field])
        .query(move |cx: Cx, query: Builder<M>| async move {
            contains_words(query, &cx.data().at("value").text(), columns).await
        })
        .indicate_using(move |cx: Cx| typed(&cx, label))
}

/// `Label: what was typed`.
fn typed(cx: &Cx, label: &str) -> Option<String> {
    let value = cx.data().at("value").filled_text()?;

    Some(format!("{label}: {}", php::trim(&value)))
}

/// `TableFilters::barcode()`: the product with this barcode or, while it's typed, those whose
/// barcode has the text in it.
pub fn barcode<M: Scoped + Clone + Sync>() -> Filter {
    Filter::make("barcode")
        .label("Barcode")
        .schema([TextInput::make("value")
            .label("Barcode")
            .placeholder("Scan or type a barcode")
            .live_debounce(250)
            // The page's own capture of a scanner's keys must leave this box alone.
            .extra_input_attributes(json!({ "data-scan-ignore": "", "spellcheck": "false" }))])
        .query(|cx: Cx, query: Builder<M>| async move {
            match_barcode(query, &cx.data().at("value").text(), "barcode").await
        })
        .indicate_using(|cx: Cx| typed(&cx, "Barcode"))
}

/// `TableFilters::matchBarcode($query, $term)`.
pub async fn match_barcode<M: Scoped>(query: Builder<M>, term: &str, column: &str) -> laravel::Result<Builder<M>> {
    let term = php::trim(term);
    if term.is_empty() {
        return Ok(query);
    }
    let column = format!("{}.{column}", M::META.table);
    let exact = query.clone().filter(compare::eq(&column, term)?);

    Ok(match exact.exists().await? {
        true => exact,
        false => query.filter(col(column).like(format!("%{term}%"))),
    })
}

/// A filter's `from` and `to`, each a day: `->when($data['from'], fn ($q, $d) => $q->whereDate(..))`.
pub fn whole_days<M: Scoped>(cx: &Cx, query: Builder<M>, column: &str) -> laravel::Result<Builder<M>> {
    days(query, column, cx.data().at("from"), cx.data().at("to"))
}

/// Rows from the start of one day to the end of another; a blank one is no limit.
pub fn days<M: Scoped>(mut query: Builder<M>, column: &str, from: &Value, to: &Value) -> laravel::Result<Builder<M>> {
    let day = |value: &Value| -> laravel::Result<Option<Date>> {
        match value.truthy() {
            true => Ok(value.text().get(..10).and_then(|text| text.parse().ok())),
            false => Ok(None),
        }
    };
    let column = || col(format!("{}.{column}", M::META.table));
    if let Some(from) = day(from)? {
        query = query.filter(column().ge(from.at(0, 0, 0, 0)));
    }
    if let Some(to) = day(to)? {
        query = query.filter(column().lt(to.tomorrow()?.at(0, 0, 0, 0)));
    }

    Ok(query)
}

/// `TableFilters::amount($column, $label)`: from and to.
pub fn amount<M: Scoped + Clone + Sync>(column: &'static str, label: &'static str) -> Filter {
    let field = |name: &str| {
        TextInput::make(name)
            .label(format!("{label} {name}"))
            .numeric()
            .min_value(0)
    };
    let limit = |cx: &Cx, name: &str| {
        let text = cx.data().at(name).text();
        php::is_numeric(&text).then_some(text)
    };

    Filter::make(format!("{column}_range"))
        .label(label)
        .schema([field("from"), field("to")])
        .columns(2)
        .query(move |cx: Cx, query: Builder<M>| async move {
            let column = || col(format!("{}.{column}", M::META.table));
            let mut query = query;
            if let Some(from) = limit(&cx, "from") {
                query = query.filter(column().ge(php::decimal(php::float_from_str(&from))?));
            }
            if let Some(to) = limit(&cx, "to") {
                query = query.filter(column().le(php::decimal(php::float_from_str(&to))?));
            }

            Ok(query)
        })
        .indicate_using(move |cx: Cx| {
            let from = limit(&cx, "from").map(|from| format!("{label} from {from}"));
            let to = limit(&cx, "to").map(|to| format!("{label} up to {to}"));

            from.into_iter().chain(to).collect::<Vec<_>>()
        })
}

/// `TableFilters::branch()`: for who has more than one.
pub fn branch(column: &str, relation: &str) -> Filter {
    SelectFilter::make(column)
        .label("Branch")
        .relationship(relation, "name")
        .searchable()
        .preload()
        .visible_when(|_: Cx| async { Ok(context::current().branches().await?.len() > 1) })
}

/// `TableFilters::user()`: who made, processed or opened the record.
pub fn user(column: &str, relation: &str, label: &'static str) -> Filter {
    SelectFilter::make(column)
        .label(label)
        .relationship(relation, "name")
        .searchable()
        .preload()
}

pub fn customer(column: &str, relation: &str) -> Filter {
    SelectFilter::make(column)
        .label("Customer")
        .relationship(relation, "business_name")
        .searchable()
}

/// `TableFilters::supplier()`: for who may see suppliers at all.
pub fn supplier(column: &str, relation: &str) -> Filter {
    SelectFilter::make(column)
        .label("Supplier")
        .relationship(relation, "name")
        .searchable()
        .preload()
        .visible_when(|_: Cx| allows("isms_suppliers.access"))
}

pub fn product(column: &str, relation: &str) -> Filter {
    SelectFilter::make(column)
        .label("Product")
        .relationship(relation, "name")
        .searchable()
}

/// `TableFilters::toggle($name, $label, $apply)`: one switch.
pub fn toggle<M: Scoped + Clone + Sync>(
    name: &str,
    label: &'static str,
    apply: impl Fn(Builder<M>) -> Builder<M> + Send + Sync + 'static,
) -> Filter {
    Filter::make(name)
        .label(label)
        .toggle()
        .query(move |_: Cx, query: Builder<M>| apply(query))
}
