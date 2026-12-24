//! `Filament\Widgets`: stats, charts, tables and views on a dashboard or above a list.

use async_trait::async_trait;
use serde::Serialize;
use serde_json::Value;

use crate::cx::Cx;
use crate::dynamic::IntoDynamic;
use crate::props::{Props, dynamic, setters};
use crate::table::Table;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub enum WidgetKind {
    Stats,
    Chart,
    Table,
    View,
}

/// `StatsOverviewWidget\Stat`.
#[derive(Clone)]
pub struct Stat {
    pub props: Props,
}

impl Stat {
    pub fn make<L, V>(label: impl IntoDynamic<L>, value: impl IntoDynamic<V>) -> Self {
        let mut props = Props::default();
        props.set("label", dynamic(label));
        props.set("value", dynamic(value));

        Self { props }
    }

    setters! {
        description => "description";
        description_icon => "descriptionIcon";
        description_color => "descriptionColor";
        color => "color";
        icon => "icon";
        /// The numbers of the small chart.
        chart => "chart";
        chart_color => "chartColor";
        url => "url";
        extra_attributes => "extraAttributes";
    }
}

/// A chart, as Chart.js takes it.
#[derive(Clone, Debug, Default)]
pub struct Chart {
    /// `line`, `bar`, `pie`, `doughnut`.
    pub kind: &'static str,
    pub data: Value,
    pub options: Value,
}

#[async_trait]
#[expect(unused_variables, reason = "the names document what an override gets")]
pub trait Widget: Send + Sync + 'static {
    /// Its name in the panel: `low-stock-widget`.
    fn name(&self) -> &'static str;

    fn kind(&self) -> WidgetKind;

    async fn can_view(&self) -> laravel::Result<bool> {
        Ok(true)
    }

    fn sort(&self) -> i32 {
        -1
    }

    /// `$columnSpan`: a number, `"full"`, or `{"md": 2}`.
    fn column_span(&self) -> Value {
        1.into()
    }

    /// `$isLazy`: loaded after the page.
    fn is_lazy(&self) -> bool {
        true
    }

    /// `$pollingInterval`.
    fn polling_interval(&self) -> Option<&'static str> {
        None
    }

    async fn heading(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(None)
    }

    async fn description(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(None)
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        Err(data::support::exceptions::runtime(format!(
            "Public method [{method}] not found on component"
        )))
    }

    /// `getStats()`.
    async fn stats(&self, cx: &Cx) -> laravel::Result<Vec<Stat>> {
        Ok(Vec::new())
    }

    /// `getColumns()` of the stats.
    fn columns(&self) -> Option<Value> {
        None
    }

    async fn chart(&self, cx: &Cx) -> laravel::Result<Chart> {
        Ok(Chart::default())
    }

    /// `$maxHeight` of the chart.
    fn max_height(&self) -> Option<&'static str> {
        None
    }

    /// `getFilters()` of a chart, as `[value, label]` pairs.
    async fn filters(&self, cx: &Cx) -> laravel::Result<Value> {
        Ok(Value::Null)
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new())
    }

    /// The Jinja view.
    fn view(&self) -> Option<&'static str> {
        None
    }

    async fn view_data(&self, cx: &Cx) -> laravel::Result<Value> {
        Ok(Value::Null)
    }
}
