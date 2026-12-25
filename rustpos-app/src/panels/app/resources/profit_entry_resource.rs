//! `App\Filament\Resources\ProfitEntryResource`, and on it `ExpenseResource` and
//! `OtherIncomeResource` with their pages.

use admin::prelude::*;
use laravel::db::col;
use laravel::validation::InvalidInput;
use views::php::escape;

use super::profit_category_resource::{label_of, messages, module_allows};
use crate::models::finance::{Expense, OtherIncome};
use crate::models::lookups::PaymentMethod;
use crate::panels::app::concerns::{standard_export_actions, standard_export_bulk_actions, standard_table_defaults};
use crate::panels::app::support::{currency_code, currency_symbol, filters};
use crate::services::profit_category_service::ProfitCategory;
use crate::services::profit_entry_service::{self, ProfitEntry};
use crate::services::recurring_expense_service;
use crate::services::storage::tenant_storage;
use crate::services::supplier_payment_service::Upload as Attachment;
use crate::support::clock;
use crate::tenancy::context;

macro_rules! entry_resource {
    (
        $resource:ident, $page:ident, $model:ident, $slug:literal, $label:literal, $plural:literal,
        $navigation:literal, $sort:expr, $more_actions:expr
    ) => {
        pub struct $resource;

        #[async_trait]
        impl Resource for $resource {
            fn config(&self) -> Config {
                config::<$model>($slug, $label, $plural, $navigation, $sort)
            }

            fn pages(&self) -> Vec<Route> {
                vec![route("index", "/", &$page)]
            }

            async fn module_allows(&self, action: &str) -> laravel::Result<bool> {
                module_allows(<$model>::MODULE, action).await
            }

            async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
                Ok(form::<$model>())
            }

            async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
                Ok(table::<$model>(&$resource))
            }
        }

        struct $page;

        #[async_trait]
        impl Page for $page {
            fn kind(&self) -> PageKind {
                PageKind::ManageRecords
            }

            fn resource(&self) -> Option<&'static dyn Resource> {
                Some(&$resource)
            }

            async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
                let mut actions = vec![CreateAction::make().using(create::<$model>)];
                actions.extend($more_actions);

                Ok(actions)
            }
        }
    };
}

entry_resource!(
    ExpenseResource,
    ManageExpenses,
    Expense,
    "expenses",
    "expense",
    "expenses",
    "Expenses",
    Navigation::default().sort,
    [generate_due_action()]
);

entry_resource!(
    OtherIncomeResource,
    ManageOtherIncomes,
    OtherIncome,
    "other-incomes",
    "other income",
    "other incomes",
    "Other Income",
    21,
    None::<Action>
);

fn config<E: ProfitEntry>(
    slug: &'static str,
    label: &'static str,
    plural_label: &'static str,
    navigation: &'static str,
    sort: i32,
) -> Config {
    Config {
        model: E::PHP_CLASS,
        slug,
        label,
        plural_label,
        module: E::MODULE,
        record_title: None,
        navigation: Some(Navigation {
            label: navigation,
            icon: "heroicon-o-banknotes",
            group: Some("Administration"),
            sort,
            ..Navigation::default()
        }),
        exporter: None,
    }
}

// Only an expense repeats, so `E::REPEATS` is PHP's `$model === Expense::class`.

fn form<E: ProfitEntry>() -> Schema {
    let (date_label, amount_help) = match E::REPEATS {
        true => (
            "Expense date",
            "Amount excluding VAT. Stock purchases, owner withdrawals, loan principal and internal transfers use their existing workflows.",
        ),
        false => (
            "Income date",
            "Other earned income excluding VAT. POS sales are already included through invoices.",
        ),
    };
    let mut fields = vec![
        Select::make("category_id")
            .label("Category")
            .required()
            .searchable()
            .options(category_options::<E>),
        Select::make("branch_id")
            .label("Branch")
            .required()
            .options(branch_options)
            .default(|_: Cx| async { context::current().branch_id().await }),
        TextInput::make("amount")
            .numeric()
            .required()
            .min_value(0.01)
            .max_value(9_999_999_999.99)
            .rules("decimal:0,2")
            .prefix(|_: Cx| currency_symbol())
            .helper_text(amount_help),
        DatePicker::make(E::DATE_COLUMN)
            .label(date_label)
            .required()
            .default(|_: Cx| clock::today().to_string()),
        TextInput::make("reference").max_length(100),
        Select::make("payment_status")
            .options(pairs(E::PAYMENT_STATUSES.iter().copied()))
            .required()
            .default(E::PAYMENT_STATUSES[0].0),
        Select::make("payment_method_id")
            .label("Payment method")
            .searchable()
            .options(payment_method_options::<E>),
        Textarea::make("description").max_length(2000).column_span_full(),
        FileUpload::make("attachment_upload")
            .label("Attachment")
            .store_files_when(false)
            .max_size(10240)
            .accepted_file_types(vec!["application/pdf", "image/jpeg", "image/png", "image/webp"]),
        Placeholder::make("current_attachment")
            .label("Current attachment")
            .visible_when(has_attachment::<E>)
            .content(attachment_link::<E>),
        Toggle::make("remove_attachment")
            .label("Remove attachment")
            .visible_when(has_attachment::<E>),
    ];
    if E::REPEATS {
        fields.extend(recurrence_fields());
    }

    Schema::components(fields).columns(2)
}

fn recurrence_fields() -> [Component; 3] {
    let is_template = |cx: Cx| cx.get("is_template").truthy();

    [
        Select::make("is_template")
            .label("Expense type")
            .options(pairs([(0, "One-time entry"), (1, "Recurring template")]))
            .default("0")
            .format_state_using(|cx: Cx| if cx.state().truthy() { "1" } else { "0" })
            .required_when(|cx: Cx| cx.any_record().is_none())
            .live()
            .disabled_when(|cx: Cx| cx.any_record().is_some())
            .helper_text("A recurring template generates individual dated entries through today. Future entries are generated daily. The template itself is excluded from profit."),
        Select::make("recurrence")
            .options(pairs(Expense::RECURRENCES.iter().copied()))
            .visible_when(is_template)
            .required_when(is_template),
        Toggle::make("is_active")
            .label("Generate future occurrences")
            .default(true)
            .visible_when(is_template),
    ]
}

fn table<E: ProfitEntry>(resource: &'static dyn Resource) -> Table {
    let mut columns = vec![
        TextColumn::make(E::DATE_COLUMN).label("Date").date().sortable(),
        TextColumn::make("category.name").label("Category").searchable(),
        TextColumn::make("branch.name").label("Branch"),
        TextColumn::make("amount").money(|_: Cx| currency_code()).sortable(),
        TextColumn::make("payment_status")
            .badge()
            .format_state_using(|cx: Cx| label_of(E::PAYMENT_STATUSES, &cx.state())),
        TextColumn::make("reference").searchable(),
        TextColumn::make("description").searchable().limit(60),
    ];
    let mut filtering = vec![
        SelectFilter::make("category_id")
            .label("Category")
            .options(all_categories::<E>),
        SelectFilter::make("branch_id").label("Branch").options(branch_options),
        SelectFilter::make("payment_status").options(pairs(E::PAYMENT_STATUSES.iter().copied())),
        Filter::make("date")
            .schema([DatePicker::make("from"), DatePicker::make("to")])
            .query(|cx: Cx, query: Builder<E>| async move { filters::whole_days(&cx, query, E::DATE_COLUMN) }),
    ];
    if E::REPEATS {
        columns.extend([
            TextColumn::make("is_template")
                .label("Type")
                .badge()
                .format_state_using(|cx: Cx| {
                    if cx.state().truthy() {
                        "Recurring template"
                    } else {
                        "Entry"
                    }
                }),
            TextColumn::make("next_occurrence_date").label("Next occurrence").date(),
        ]);
        filtering.push(
            SelectFilter::make("is_template")
                .label("Type")
                .options(pairs([(0, "Entries"), (1, "Recurring templates")])),
        );
    }
    filtering.push(filters::amount::<E>("amount", "Amount"));

    standard_table_defaults(Table::new())
        .with(["category", "branch"])
        .columns(columns)
        .filters(filtering)
        .header_actions(standard_export_actions(resource))
        .toolbar_actions(standard_export_bulk_actions(resource))
        .record_actions([
            ViewAction::make(),
            EditAction::make().using(edit::<E>),
            DeleteAction::make().using(delete::<E>),
        ])
        .default_sort_desc(E::DATE_COLUMN)
}

/// The active categories, and the one that the entry has.
async fn category_options<E: ProfitEntry>(cx: Cx) -> laravel::Result<Value> {
    let active = col("is_active").eq(true);
    let offered = match cx.find_record::<E>() {
        Some(entry) => active | col("id").eq(entry.fields().category_id),
        None => active,
    };
    let categories = E::Category::scoped()
        .await?
        .filter(offered)
        .order_by(col("name").asc())
        .get()
        .await?;

    Ok(pairs(
        categories
            .iter()
            .map(|category| (category.id(), category.fields().name)),
    ))
}

async fn all_categories<E: ProfitEntry>(_cx: Cx) -> laravel::Result<Value> {
    let categories = E::Category::scoped().await?.get().await?;

    Ok(pairs(
        categories
            .iter()
            .map(|category| (category.id(), category.fields().name)),
    ))
}

async fn branch_options(_cx: Cx) -> laravel::Result<Value> {
    let branches = context::current().branches().await?;

    Ok(pairs(branches.into_iter().map(|branch| (branch.id, branch.name))))
}

/// The methods that are tendered, and the one that the entry has.
async fn payment_method_options<E: ProfitEntry>(cx: Cx) -> laravel::Result<Value> {
    let system = PaymentMethod::SYSTEM.iter().map(|code| (*code).to_owned());
    let tendered = PaymentMethod::is_active.eq(true) & PaymentMethod::code.is_not_in(system);
    let offered = match cx.find_record::<E>().and_then(|entry| entry.fields().payment_method_id) {
        Some(chosen) => tendered | PaymentMethod::id.eq(chosen),
        None => tendered,
    };
    let methods = PaymentMethod::scoped().await?.filter(offered).get().await?;

    Ok(pairs(methods.into_iter().map(|method| (method.id, method.name))))
}

fn has_attachment<E: ProfitEntry>(cx: Cx) -> bool {
    cx.find_record::<E>()
        .is_some_and(|entry| json!(entry.fields().attachment_path).filled())
}

async fn attachment_link<E: ProfitEntry>(cx: Cx) -> laravel::Result<Value> {
    let path = cx.find_record::<E>().and_then(|entry| entry.fields().attachment_path);
    let link = match tenant_storage::resolve_url(path.as_deref(), None).await? {
        Some(url) => format!(
            r#"<a href="{}" target="_blank" rel="noopener">Open attachment</a>"#,
            escape(&url)
        ),
        None => "Attachment unavailable".to_owned(),
    };

    Ok(admin::value::html(link))
}

/// The form's `attachment_upload`, when a file was chosen.
async fn chosen_attachment(state: &Value) -> laravel::Result<Option<Attachment>> {
    // PHP takes the first of a list.
    let file = admin::value::entries(state).into_iter().next();
    let file = file.map_or_else(|| state.clone(), |(_, file)| file);
    let Some(upload) = Upload::from_state(&file).await? else {
        return Ok(None);
    };

    Ok(Some(Attachment {
        bytes: upload.bytes().await?,
        mime: upload.mime,
    }))
}

/// `saveEntry()`: a refusal is also said in a notification.
async fn save_entry<E: ProfitEntry>(cx: &Cx, entry: Option<&E>) -> laravel::Result<Option<Record>> {
    let attachment = chosen_attachment(&cx.data()["attachment_upload"]).await?;
    match profit_entry_service::save(entry, cx.data(), attachment.as_ref()).await {
        Ok(saved) => Ok(Some(Record::new(saved))),
        Err(error) => {
            if let Some(invalid) = error.downcast_ref::<InvalidInput>() {
                Notification::make()
                    .title("Entry could not be saved")
                    .body(messages(invalid))
                    .danger()
                    .send(cx);
            }

            Err(error)
        }
    }
}

async fn create<E: ProfitEntry>(cx: Cx) -> laravel::Result<Option<Record>> {
    save_entry::<E>(&cx, None).await
}

async fn edit<E: ProfitEntry>(cx: Cx) -> laravel::Result<Option<Record>> {
    save_entry(&cx, Some(&*cx.record::<E>())).await
}

async fn delete<E: ProfitEntry>(cx: Cx) -> laravel::Result<Option<Record>> {
    let mut entry = (*cx.record::<E>()).clone();
    profit_entry_service::delete(&mut entry).await?;

    Ok(Some(Record::new(entry)))
}

async fn may_generate() -> laravel::Result<bool> {
    Ok(ExpenseResource.can_view_any().await? && ExpenseResource.can_create().await?)
}

fn generate_due_action() -> Action {
    Action::make("generateDue")
        .label("Generate due entries")
        .authorize(|_: Cx| may_generate())
        .action(|_: Cx| async move {
            laravel::abort_unless(may_generate().await?, 403)?;
            let templates = Expense::scoped()
                .await?
                .filter(Expense::is_template.eq(true))
                .filter(Expense::is_active.eq(true))
                .filter(Expense::next_occurrence_date.le(Some(clock::today())))
                .get()
                .await?;
            for template in templates {
                recurring_expense_service::generate(&template, None).await?;
            }

            Ok(())
        })
}
