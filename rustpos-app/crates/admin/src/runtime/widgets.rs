//! `Filament\Widgets` on a dashboard, or above and below a page.

use async_trait::async_trait;
use serde_json::{Map, Value, json};

use crate::cx::Cx;
use crate::panel;
use crate::query::Query;
use crate::record::Record;
use crate::registry;
use crate::screen::Screen;
use crate::table::Table;
use crate::value::{self, State};
use crate::widget::{Widget, WidgetKind};

use super::embed::embed;
use super::host::title_case;
use super::locate;
use super::pages::{PageScreen, params_of_page, require, without_nulls};
use super::{tables, views};

/// The table's state that a widget above it follows: `InteractsWithPageTable`.
const PAGE_TABLE: [&str; 8] = [
    "activeTab",
    "paginators",
    "tableColumnSearches",
    "tableFilters",
    "tableGrouping",
    "tableRecordsPerPage",
    "tableSearch",
    "tableSort",
];

pub(crate) struct WidgetScreen {
    pub widget: &'static dyn Widget,
    /// The page's record.
    pub record: Option<Record>,
}

/// `$this->getPageTableQuery()` of a widget: the rows that the page's table shows, on every page.
pub async fn page_table_query(cx: &Cx) -> laravel::Result<Query> {
    let (page, cx) = locate::page_of_widget(cx).await?;
    let table = page.table(&cx).await?.ok_or_else(|| laravel::abort(404))?;

    table.filtered_sorted_query(&cx).await
}

/// `$livewire->getFilteredTableQuery()` in an action of a page.
pub async fn filtered_table_query(cx: &Cx) -> laravel::Result<Query> {
    let page = cx.host().page.ok_or_else(|| laravel::abort(404))?;
    let table = locate::screen_of(page).table(cx).await?;

    table.ok_or_else(|| laravel::abort(404))?.filtered_query(cx).await
}

/// `$livewire->getFilteredSortedTableQuery()->get()` in an action of a page: every row that its table
/// shows, on all pages.
pub async fn table_records(cx: &Cx) -> laravel::Result<Vec<Record>> {
    let page = cx.host().page.ok_or_else(|| laravel::abort(404))?;
    let screen = locate::screen_of(page);
    let table = screen.table(cx).await?.ok_or_else(|| laravel::abort(404))?;

    let query = table.filtered_sorted_query(cx).await?;
    let mut records = query.all().await?;
    table.compute(registry::model(query.class())?, &mut records).await?;

    Ok(records)
}

#[async_trait]
impl Screen for WidgetScreen {
    fn name(&self) -> String {
        format!("widgets.{}", self.widget.name())
    }

    async fn boot(&self, cx: &Cx) -> laravel::Result<()> {
        if let Some(record) = &self.record {
            cx.set_record(record.clone());
        }

        Ok(())
    }

    async fn authorize(&self, _cx: &Cx) -> laravel::Result<()> {
        require(self.widget.can_view().await?)
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        if self.widget.kind() == WidgetKind::Chart {
            cx.set_property("filter", Value::Null);
        }
        self.widget.mount(cx).await?;

        match self.table(cx).await? {
            Some(table) => table.mount(cx).await,
            None => Ok(()),
        }
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Option<Table>> {
        if self.widget.kind() != WidgetKind::Table {
            return Ok(None);
        }
        let mut table = self.widget.table(cx).await?;
        if !table.props.has("heading") {
            let heading = match self.widget.heading(cx).await? {
                Some(heading) => heading,
                None => title_case(&self.widget.name().trim_end_matches("-widget").replace('-', " ")),
            };
            table = table.heading(heading);
        }
        if !table.props.has("paginationMode") {
            table = table.prop("paginationMode", "simple");
        }

        Ok(Some(tables::with_row_defaults(table, None, cx)))
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        self.widget.call(cx, method, arguments).await
    }

    async fn render(&self, cx: &Cx) -> laravel::Result<Value> {
        let widget = self.widget;
        let mut view = json!({
            "type": "widget",
            "name": widget.name(),
            "heading": widget.heading(cx).await?,
            "description": widget.description(cx).await?,
            "poll": widget.polling_interval(),
        });
        match widget.kind() {
            WidgetKind::Stats => {
                let stats = self.stats(cx).await?;
                view["kind"] = "stats".into();
                view["columns"] = widget.columns().unwrap_or_else(|| columns_for(stats.len()));
                view["stats"] = stats.into();
            }
            WidgetKind::Chart => {
                let chart = widget.chart(cx).await?;
                view["kind"] = "chart".into();
                view["chart"] = json!({ "type": chart.kind, "data": chart.data, "options": chart.options });
                view["filters"] = widget.filters(cx).await?;
                view["maxHeight"] = widget.max_height().into();
            }
            WidgetKind::Table => {
                view["kind"] = "table".into();
                if let Some(table) = self.table(cx).await? {
                    view["table"] = table.render(cx).await?;
                }
            }
            WidgetKind::View => {
                view["kind"] = "html".into();
                view["html"] = self.html(cx).await?;
            }
        }

        Ok(without_nulls(view))
    }
}

impl WidgetScreen {
    async fn stats(&self, cx: &Cx) -> laravel::Result<Vec<Value>> {
        let mut stats = Vec::new();
        for stat in self.widget.stats(cx).await? {
            stats.push(stat.props.evaluate(cx).await?.into());
        }

        Ok(stats)
    }

    async fn html(&self, cx: &Cx) -> laravel::Result<Value> {
        let Some(view) = self.widget.view() else {
            return Ok(Value::Null);
        };
        let mut data = cx.snapshot();
        for (name, value) in value::entries(&self.widget.view_data(cx).await?) {
            data[name] = value;
        }

        views::render(view, &data).map(Value::from)
    }
}

/// `StatsOverviewWidget::getColumns()`: three, or four when three would leave one alone.
fn columns_for(stats: usize) -> Value {
    let columns = if stats >= 3 && stats % 3 == 1 { 4 } else { 3 };

    json!({ "@xl": columns, "!@lg": columns })
}

impl PageScreen {
    pub fn panel_widgets(&self) -> laravel::Result<Vec<&'static dyn Widget>> {
        let mut widgets = panel::current()?.widgets.clone();
        widgets.sort_by_key(|widget| widget.sort());

        Ok(widgets)
    }

    /// The widgets that the user may see, each a screen of its own.
    pub async fn widgets(
        &self,
        cx: &Cx,
        place: &str,
        widgets: Vec<&'static dyn Widget>,
    ) -> laravel::Result<Vec<Value>> {
        let mut nodes = Vec::new();
        for (index, widget) in widgets.into_iter().enumerate() {
            if !widget.can_view().await? {
                continue;
            }
            let key = format!("{place}-{}-{index}", widget.name());
            let name = format!("widgets.{}", widget.name());
            let mut node = embed(cx, &key, &name, self.widget_params(cx), widget.is_lazy()).await?;
            node["props"] = json!({ "columnSpan": widget.column_span() });
            nodes.push(node);
        }

        Ok(nodes)
    }

    fn widget_params(&self, cx: &Cx) -> Value {
        let mut params = params_of_page(self, cx);
        let table: Map<String, Value> = PAGE_TABLE
            .iter()
            .filter(|property| cx.has_property(property))
            .map(|property| ((*property).to_owned(), cx.property(property)))
            .collect();
        if cx.has_property("tableFilters") {
            params.insert("table".to_owned(), table.into());
        }
        if cx.property("filters").filled() {
            params.insert("pageFilters".to_owned(), cx.property("filters"));
        }

        params.into()
    }
}
