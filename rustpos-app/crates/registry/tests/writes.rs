//! The registry's writes against Eloquent's: `migration/tools/kit/registry.php` wrote the fixture.

mod common;

use std::collections::BTreeMap;

use admin::registry::{self as kit, ModelEntry};
use admin::value::{self, State};
use data::support::shared;
use data::tenancy::scope::Without;
use laravel::db::{self, AssertSqlSafe, FromRow, Row, col};
use serde_json::Value;

use common::{fixture, on_demo_data};

const STEPS: [&str; 5] = ["created", "updated", "deleted", "restored", "removed"];

/// A row whose columns are all read as text.
struct Texts(BTreeMap<String, Option<String>>);

impl FromRow for Texts {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        let texts = row
            .column_names()
            .into_iter()
            .map(|name| Ok((name.to_owned(), row.try_get(name)?)));

        texts.collect::<laravel::Result<_>>().map(Self)
    }
}

/// Checks the row, each column as a text, against what PHP read. A null row is gone.
async fn check(model: &ModelEntry, key: &Value, case: &Value, step: &str) -> laravel::Result<()> {
    let expected = &case["steps"][step];
    let query = shared::table(model.table).filter(col("id").eq(value::to_db(key)));
    let Some(columns) = expected.as_object() else {
        assert_eq!(query.count().await?, 0, "{} {step}", model.class);
        return Ok(());
    };
    let as_text = |name: &String| db::raw!(AssertSqlSafe(format!("CAST(`{name}` AS CHAR)"))).alias(name.as_str());
    let query = columns
        .keys()
        .fold(query, |query, name| query.add_select((as_text(name),)));
    let row = query.first::<Texts>().await?.expect("the row exists");
    for (name, value) in columns {
        let expected = (!value.is_null()).then(|| value.text());
        assert_eq!(row.0[name], expected, "{} {step} {name}", model.class);
    }

    Ok(())
}

async fn play(model: &ModelEntry, case: &Value) -> laravel::Result<()> {
    let record = (model.create)(case["create"].clone()).await?;
    let key = record.key();
    check(model, &key, case, STEPS[0]).await?;
    let record = (model.update)(record, case["update"].clone()).await?;
    check(model, &key, case, STEPS[1]).await?;
    (model.delete)(record.clone()).await?;
    check(model, &key, case, STEPS[2]).await?;
    if model.soft_deletes {
        let trashed = (model.query)(Without {
            soft_deletes: true,
            ..Without::default()
        })
        .await?;
        let trashed = trashed.filter(col("id").eq(value::to_db(&key))).all().await?.remove(0);
        (model.restore)(trashed).await?;
        check(model, &key, case, STEPS[3]).await?;
    }
    (model.force_delete)(record).await?;

    check(model, &key, case, STEPS[4]).await
}

#[laravel::test]
async fn rows_are_written_as_eloquent_writes_them() -> laravel::Result<()> {
    on_demo_data(async || {
        for case in fixture(include_str!("fixtures/writes.json"))
            .as_array()
            .expect("a list")
        {
            let model = kit::model(case["class"].as_str().expect("a class"))?;
            let refused = play(model, case).await.err().map(|error| error.to_string());
            assert_eq!(
                refused.is_some(),
                case["steps"]["error"].is_string(),
                "{} {refused:?}",
                model.class
            );
        }

        Ok(())
    })
    .await
}

#[test]
fn every_related_model_is_registered() {
    registry::install();
    for model in registry::MODELS {
        for relation in model.relations.iter().filter(|relation| !relation.class.is_empty()) {
            assert!(kit::model(relation.class).is_ok(), "{}::{}", model.class, relation.name);
        }
    }
}
