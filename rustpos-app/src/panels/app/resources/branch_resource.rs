//! `App\Filament\Resources\BranchResource`: a list only. Branches are managed in Master Control.

use admin::prelude::*;
use laravel::db::col;

use crate::models::Branch;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::exports::BranchExporter;

pub struct BranchResource;

#[async_trait]
impl Resource for BranchResource {
    fn config(&self) -> Config {
        Config {
            model: Branch::PHP_CLASS,
            slug: "branches",
            label: "branch",
            plural_label: "branches",
            module: "isms_branches",
            record_title: None,
            navigation: Some(Navigation {
                label: "Branches",
                icon: "heroicon-o-building-storefront",
                group: Some("Master Data"),
                sort: 70,
                ..Navigation::default()
            }),
            exporter: Some(&BranchExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ListBranches)]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components(Vec::<Component>::new()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&BranchResource, &cx).await })
            .empty_state_heading("No branches yet")
            .empty_state_description("Add a branch to start organising tills and stock.")
            .description(table_info_box("The branches (stores) of this shop. Branches are created and managed from the master account - this screen lists them so you can see their contact details and active status. Search by name or city, filter by Active, sort by any column, and export the list to Excel, CSV or PDF.")?)
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("phone").toggleable(),
                TextColumn::make("email").toggleable(),
                TextColumn::make("city").toggleable(),
                IconColumn::make("is_active").label("Active").boolean(),
            ])
            .filters([
                Filter::make("name")
                    .schema([TextInput::make("value").label("Name")])
                    .query(|cx: Cx, query: Builder<Branch>| containing(&cx, query, "name")),
                Filter::make("city")
                    .schema([TextInput::make("value").label("City")])
                    .query(|cx: Cx, query: Builder<Branch>| containing(&cx, query, "city")),
                TernaryFilter::make("is_active").label("Active"),
            ])
            .default_sort_desc("is_active"))
    }
}

/// `$query->when($data['value'] ?? null, ..)`: a `LIKE` on the column, for a value PHP holds true.
fn containing(cx: &Cx, query: Builder<Branch>, column: &'static str) -> Builder<Branch> {
    let value = &cx.data()["value"];
    if !value.truthy() {
        return query;
    }

    query.filter(col(column).like(format!("%{}%", value.text())))
}

pub struct ListBranches;

#[async_trait]
impl Page for ListBranches {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&BranchResource)
    }
}
