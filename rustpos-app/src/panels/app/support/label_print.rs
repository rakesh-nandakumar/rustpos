//! `LabelPrintOptions`: the "Print" dialog of every screen that prints labels.

use admin::prelude::*;

use crate::services::label_print::{DEFAULT_SIZE, MAX_COPIES, SIZES};

/// Which stock, how many, and whether the price prints: asked each time, as one label goes on a
/// roll today and on an A4 sheet tomorrow.
pub fn schema() -> Vec<Component> {
    vec![
        Select::make("size")
            .label("Label size")
            .options(size_options())
            .required(),
        TextInput::make("copies")
            .label("Copies of each")
            .numeric()
            .default(1)
            .min_value(1)
            .max_value(MAX_COPIES)
            .required(),
        Toggle::make("show_price")
            .label("Show price on label")
            .default(true)
            .helper_text("On: the price prints under the barcode. Off: the label carries no price — a scan is the only way to know it."),
    ]
}

pub fn size_options() -> Value {
    pairs(SIZES.iter().map(|size| (size.key, size.label)))
}

/// `LabelPrintOptions::open()`: the sheet in a tab of its own. `path` is the screen's own sheet,
/// `counts` the copies of each record, in the order of the ids.
pub async fn open(cx: &Cx, path: &str, ids: &[u64], counts: Option<&[i64]>) -> laravel::Result<()> {
    if ids.is_empty() {
        return Ok(());
    }
    let list = |numbers: Vec<String>| numbers.join(",");
    let data = cx.data();
    let size = data.at("size").filled_text().unwrap_or_else(|| DEFAULT_SIZE.to_owned());
    let copies = match data.at("copies") {
        Value::Null => 1,
        copies => copies.int(),
    };
    let shows_price = data
        .get("show_price")
        .is_none_or(|shows| shows.is_null() || shows.truthy());
    let mut parameters = vec![
        ("ids", list(ids.iter().map(u64::to_string).collect())),
        ("size", size),
        ("copies", copies.to_string()),
        ("show_price", u8::from(shows_price).to_string()),
    ];
    if let Some(counts) = counts {
        parameters.push(("counts", list(counts.iter().map(i64::to_string).collect())));
    }
    let query = form_urlencoded::Serializer::new(String::new())
        .extend_pairs(parameters)
        .finish();
    let url = format!("{}?{query}", super::tenant_url(path).await?);
    cx.js(format!("window.open({}, '_blank')", serde_json::to_string(&url)?));

    Ok(())
}
