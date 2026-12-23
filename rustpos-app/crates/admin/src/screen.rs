//! What the browser can open and talk to: a page, a relation manager, a widget or a legacy screen.
//! `runtime` turns requests into calls of this trait.

use async_trait::async_trait;
use serde_json::Value;

use crate::action::Action;
use crate::cx::Cx;
use crate::schema::Schema;
use crate::table::Table;

/// A screen holds no state: the [`Cx`] does, and the browser sends it back signed.
#[async_trait]
#[expect(unused_variables, reason = "the names document what an implementation gets")]
pub trait Screen: Send + Sync + 'static {
    /// Its name in the panel: `departments.edit`.
    fn name(&self) -> String;

    /// `create`, `edit`, `view` or an empty text.
    fn operation(&self) -> &'static str {
        ""
    }

    /// Runs before `mount`, and again on every later request.
    async fn authorize(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    /// Loads what the state only names, such as the record. It runs on every request.
    async fn boot(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        Ok(())
    }

    /// The forms and infolists by name: `form`, `infolist`, `content`.
    async fn schemas(&self, cx: &Cx) -> laravel::Result<Vec<(&'static str, Schema)>> {
        Ok(Vec::new())
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Option<Table>> {
        Ok(None)
    }

    /// The actions that belong to neither a schema nor the table.
    async fn actions(&self, cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(Vec::new())
    }

    async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        Ok(())
    }

    /// A method that isn't one of the kit's.
    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()>;

    /// The tree that the browser draws.
    async fn render(&self, cx: &Cx) -> laravel::Result<Value>;
}
