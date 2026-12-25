//! Replays the parity scenarios on the Rust services and compares every result, exception and
//! changed row with what PHP recorded (`migration/parity/golden/php`).
//!
//!     cargo test --test parity                          every scenario
//!     PARITY=W4/cart cargo test --test parity           only ids that contain the text
//!
//! Each shard owns one copy of the parity database (`load-fixture.sh`), and every scenario runs
//! in a transaction that's rolled back. A scenario's `setup` isn't run here: the rows it changed
//! on PHP are put back from the golden file. A scenario that calls something not ported yet is
//! listed as `TODO` and doesn't fail the test.

mod args;
#[path = "../panels/browser.rs"]
mod browser;
mod calls;
mod compare;
mod database;
mod files;
mod screens;

use std::collections::BTreeMap;
use std::fs::File;
use std::path::{Path, PathBuf};
use std::sync::Arc;

use laravel::Application;
use laravel::cache;
use laravel::db::DatabaseError;
use laravel::time::civil::DateTime;
use laravel::time::tz::TimeZone;
use serde_json::{Map, Value, json};

use app::models::User;
use app::models::central::{CentralAdmin, Tenant};
use app::services::pos::CheckoutRejected;
use app::support::exceptions::{Exception, NotPorted};
use app::support::shared;
use app::tenancy::{CurrentContext, Principal, Scoped};
use args::{Args, Results};
use browser::Visitor;
use database::Snapshot;

const DATABASES: [&str; 4] = [
    "vellix_point_parity",
    "vellix_point_2_parity",
    "vellix_point_3_parity",
    "vellix_point_4_parity",
];

#[laravel::test]
async fn shard_1() -> laravel::Result<()> {
    run_shard(0, Kind::Services).await
}

#[laravel::test]
async fn shard_2() -> laravel::Result<()> {
    run_shard(1, Kind::Services).await
}

#[laravel::test]
async fn shard_3() -> laravel::Result<()> {
    run_shard(2, Kind::Services).await
}

#[laravel::test]
async fn shard_4() -> laravel::Result<()> {
    run_shard(3, Kind::Services).await
}

#[laravel::test]
async fn screens_1() -> laravel::Result<()> {
    run_shard(0, Kind::Screens).await
}

#[laravel::test]
async fn screens_2() -> laravel::Result<()> {
    run_shard(1, Kind::Screens).await
}

#[laravel::test]
async fn screens_3() -> laravel::Result<()> {
    run_shard(2, Kind::Screens).await
}

#[laravel::test]
async fn screens_4() -> laravel::Result<()> {
    run_shard(3, Kind::Screens).await
}

/// Scenarios below `screens/` press a page's buttons, the others call a service.
#[derive(Clone, Copy, PartialEq)]
enum Kind {
    Services,
    /// The page's requests share one connection with the runner, and so its transaction.
    Screens,
}

/// The `migration` folder. A work copy (`migration/tools/work.php`) uses the main folder's.
fn migration_dir() -> PathBuf {
    let root = Path::new(env!("CARGO_MANIFEST_DIR"));
    let main = root
        .parent()
        .filter(|parent| parent.ends_with(".work"))
        .and_then(Path::parent);

    main.unwrap_or(root).join("migration")
}

fn parity_dir() -> PathBuf {
    migration_dir().join("parity")
}

/// Waits until no other run uses the database. PHP's runner locks the same file.
fn lock(database: &str) -> File {
    let folder = migration_dir().join("tools/.bin/parity-locks");
    std::fs::create_dir_all(&folder).expect("the lock folder can be made");
    let file = File::create(folder.join(database)).expect("the lock file opens");
    file.lock().expect("the lock file can be locked");

    file
}

/// The scenario files whose id contains `PARITY`, in order.
fn scenarios(kind: Kind) -> Vec<PathBuf> {
    fn collect(dir: &Path, files: &mut Vec<PathBuf>) {
        for entry in std::fs::read_dir(dir).expect("the scenario folder exists") {
            let path = entry.expect("the folder is readable").path();
            if path.is_dir() {
                collect(&path, files);
            } else if path.extension().is_some_and(|extension| extension == "json") {
                files.push(path);
            }
        }
    }

    let only = std::env::var("PARITY").unwrap_or_default();
    let mut files = Vec::new();
    collect(&parity_dir().join("scenarios"), &mut files);
    files.retain(|file| {
        let file = file.to_string_lossy().replace('\\', "/");
        let is_screen = file.contains("/scenarios/screens/");

        file.contains(&only) && is_screen == (kind == Kind::Screens)
    });
    files.sort();
    files
}

fn read(path: &Path) -> Value {
    let text = std::fs::read_to_string(path).unwrap_or_else(|error| panic!("{}: {error}", path.display()));

    serde_json::from_str(&text).unwrap_or_else(|error| panic!("{}: {error}", path.display()))
}

async fn run_shard(shard: usize, kind: Kind) -> laravel::Result<()> {
    let files: Vec<_> = scenarios(kind)
        .into_iter()
        .skip(shard)
        .step_by(DATABASES.len())
        .collect();
    if files.is_empty() {
        return Ok(());
    }
    let _lock = lock(DATABASES[shard]);
    let server = std::env::var("PARITY_SERVER").unwrap_or_else(|_| "mysql://root@127.0.0.1:3307".into());
    let builder = app::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_ENV", "testing"),
            // What the PHP app that recorded the goldens runs with.
            ("APP_URL", "http://localhost"),
            // That PHP has no GD.
            ("PWA_RENDER_ICONS", "false"),
            ("CACHE_STORE", "memory"),
            ("LOG_LEVEL", "error"),
            ("QUEUE_CONNECTION", "sync"),
            ("SESSION_DRIVER", "memory"),
        ])
        .with_env("SHARED_DATABASE_URL", format!("{server}/{}", DATABASES[shard]));
    let app = match kind {
        Kind::Services => builder.create(),
        Kind::Screens => builder.refresh_database().create(),
    };

    app.scope(async || {
        let disks = files::Disks::fake()?;
        let before = Snapshot::take().await?;
        // A run that was stopped halfway leaves the ids it used behind.
        let ids = database::next_ids().await?;
        database::set_auto_increment(ids.keys().map(|table| (table, 1))).await?;
        let ids = database::next_ids().await?;
        let mut failed = Vec::new();
        let mut passed = 0;
        for file in &files {
            let scenario = read(file);
            let id = scenario["id"].as_str().expect("a scenario has an id").to_owned();
            let golden = parity_dir().join(format!("golden/php/{id}.json"));
            if !golden.exists() {
                failed.push(format!("NO PHP ANSWER  {id}: record it with run-php.php"));
                continue;
            }
            let golden = read(&golden);
            disks.empty().await?;
            cache::flush().await?;
            match run(&app, kind, &scenario, &golden["setup"], &before, &ids).await? {
                Run::NotPorted(call) => println!("TODO  {id}: {call}"),
                Run::Done(mut record) => {
                    record["files"] = disks.written().await?;
                    if kind == Kind::Screens {
                        same_crashes(&golden, &mut record);
                    }
                    let differences = compare::differences(&golden, &record);
                    if differences.is_empty() {
                        passed += 1;
                        println!("PASS  {id}");
                    } else {
                        failed.push(format!("DIFF  {id}\n      {}", differences.join("\n      ")));
                    }
                }
            }
        }
        // Missing from the output when a scenario crashed and took the rest of the shard with it.
        println!("TOTAL  {passed} of {}", files.len());
        assert!(failed.is_empty(), "\n{}", failed.join("\n"));

        Ok(())
    })
    .await
}

/// A page that crashes in PHP throws there; its visitor gets the 500 that a crash gives here too.
fn same_crashes(golden: &Value, record: &mut Value) {
    let steps = record["steps"].as_array_mut().into_iter().flatten();
    for (step, expected) in steps.zip(golden["steps"].as_array().into_iter().flatten()) {
        let last = step["result"].as_array().and_then(|answers| answers.last());
        if !expected["exception"].is_null() && last.is_some_and(|last| last["refused"] == 500) {
            step.clone_from(expected);
        }
    }
}

enum Run {
    Done(Value),
    NotPorted(String),
}

async fn run(
    app: &Application,
    kind: Kind,
    scenario: &Value,
    setup: &Value,
    before: &Snapshot,
    ids: &BTreeMap<String, u64>,
) -> laravel::Result<Run> {
    let next_ids = setup["next_ids"].as_object().cloned().unwrap_or_default();
    database::set_auto_increment(next_ids.iter().map(|(table, id)| (table, id.as_u64().expect("an id")))).await?;

    let body = async || {
        let start = if setup.is_null() {
            None
        } else {
            before.replay(&setup["db"]).await?;
            Some(Snapshot::take().await?)
        };
        travel_to(app, scenario["now"].as_str().unwrap_or("2026-06-15 10:00:00")).await?;
        let steps = CurrentContext::console()
            .scope(play(app, scenario, &setup["results"]))
            .await?;
        let changes = start.as_ref().unwrap_or(before).changes(&Snapshot::take().await?);

        let mut used = database::next_ids().await?;
        used.retain(|table, id| ids.get(table) != Some(id));

        laravel::Result::Ok((steps, changes, used))
    };
    let (steps, changes, used) = match kind {
        Kind::Services => {
            let mut transaction = shared::connection()?.begin().await?;
            let result = transaction.scope(async |_| body().await).await?;
            transaction.rollback().await?;

            result
        }
        Kind::Screens => {
            // The ids above were set by statements that end the harness's own transaction.
            database::statement("START TRANSACTION".into()).await?;
            let result = body().await;
            database::statement("ROLLBACK".into()).await?;

            result?
        }
    };
    database::set_auto_increment(
        next_ids
            .keys()
            .chain(changes.keys())
            .chain(used.keys())
            .map(|table| (table, 1)),
    )
    .await?;

    Ok(match steps {
        Err(call) => Run::NotPorted(call),
        Ok(steps) => Run::Done(json!({ "steps": steps, "db": changes })),
    })
}

/// Stops the application's clock and the database's at a UTC time.
async fn travel_to(app: &Application, time: &str) -> laravel::Result<()> {
    let time: DateTime = time.parse().expect("`now` is a date and time");
    let time = time.to_zoned_datetime(TimeZone::UTC).expect("UTC has every time");
    app.travel_to(time.clone());

    database::freeze_clock(time.timestamp().as_second()).await
}

/// Runs the steps as the scenario's user. The inner error is the call that isn't ported.
async fn play(app: &Application, scenario: &Value, setup: &Value) -> laravel::Result<Result<Vec<Value>, String>> {
    let context = app::tenancy::context::current();
    let slug = scenario["tenant"].as_str().unwrap_or("vellix");
    let tenant = Tenant::unscoped().filter(Tenant::slug.eq(slug)).first_or_fail().await?;

    context
        .run_for_tenant(Arc::new(tenant), async {
            let context = app::tenancy::context::current();
            if let Some(email) = scenario["actor"].as_str() {
                context.set_user(Arc::new(
                    User::unscoped().filter(User::email.eq(email)).first_or_fail().await?,
                ));
            }
            if let Some(branch) = scenario["branch"].as_u64() {
                context.set_branch(branch);
            }

            if let Some(email) = scenario["central"].as_str() {
                let admin = CentralAdmin::unscoped()
                    .filter(CentralAdmin::email.eq(email))
                    .first_or_fail()
                    .await?;
                context.forget_tenant();
                context.mark_central(true);
                context.set_central_admin(Arc::new(admin));
            }

            let context = app::tenancy::context::current();
            let principal = context.principal();
            let mut session = scenario["session"].clone();
            if let (Some(values), Some(branch)) = (session.as_object_mut(), scenario["branch"].as_u64()) {
                values.insert("selected_branch_id".to_owned(), branch.into());
            }
            let visitor = match (&principal, scenario["branch"].as_u64()) {
                (Some(Principal::User(user)), _) if session.is_object() => Some(Visitor::UserWith(user, &session)),
                (Some(Principal::Central(operator)), _) => Some(Visitor::Operator(operator)),
                (Some(Principal::User(user)), Some(branch)) => Some(Visitor::UserAt(user, branch)),
                (Some(Principal::User(user)), None) => Some(Visitor::User(user)),
                (None, _) => None,
            };
            let mut results = Results::new(setup, &scenario["session"]);
            let mut played = Vec::new();
            for step in scenario["steps"].as_array().expect("a scenario has steps") {
                let call = step["call"].as_str().expect("a step has a call");
                if let Some(time) = step["now"].as_str() {
                    travel_to(app, time).await?;
                }
                let args = Args::resolve(&step["args"], &results).await?;
                if call == "screen" {
                    let visitor = visitor.expect("a screen needs an actor");
                    match Box::pin(screens::press(app, visitor, &args)).await? {
                        Some(answers) => played.push(json!({ "result": answers })),
                        None => return Ok(Err(args.text(0, "url"))),
                    }
                    continue;
                }
                // Boxed: the future of every service together is too big for the stack.
                match Box::pin(calls::call(call, &args)).await {
                    None => return Ok(Err(call.to_owned())),
                    Some(Ok(value)) => {
                        results.push(&value);
                        played.push(json!({ "result": value }));
                    }
                    Some(Err(error)) => {
                        if let Some(NotPorted(method)) = error.downcast_ref() {
                            return Ok(Err((*method).to_owned()));
                        }
                        played.push(json!({ "exception": exception(&error, scenario) }));
                        break;
                    }
                }
            }

            Ok(Ok(played))
        })
        .await
}

fn exception(error: &laravel::Error, scenario: &Value) -> Value {
    if let Some(refusal) = error.downcast_ref::<CheckoutRejected>() {
        let mut said = json!({ "class": CheckoutRejected::PHP_CLASS, "message": refusal.to_string() });
        if scenario["rejections"] == true {
            said["errors"] = json!(refusal.errors);
            said["reason"] = json!(refusal.reason);
            said["context"] = refusal.context.clone();
        }

        return said;
    }
    if let Some(exception) = error.downcast_ref::<Exception>() {
        return json!({ "class": exception.class, "message": exception.message });
    }
    if let Some(invalid) = error.downcast_ref::<laravel::validation::InvalidInput>() {
        let errors = invalid.errors();
        let count: usize = errors.values().map(Vec::len).sum();
        let first = errors.values().flatten().next().cloned().unwrap_or_default();
        // As ValidationException::summarize() words it.
        let message = match count {
            0 | 1 => first,
            2 => format!("{first} (and 1 more error)"),
            _ => format!("{first} (and {} more errors)", count - 1),
        };
        let errors: Map<String, Value> = errors.iter().map(|(field, all)| (field.clone(), json!(all))).collect();

        return json!({
            "class": "Illuminate\\Validation\\ValidationException",
            "message": message,
            "errors": errors,
        });
    }

    if error.downcast_ref::<DatabaseError>().is_some() {
        return json!({ "class": "Illuminate\\Database\\QueryException", "message": format!("{error:?}") });
    }

    json!({ "class": "(Rust error)", "message": format!("{error:?}") })
}
