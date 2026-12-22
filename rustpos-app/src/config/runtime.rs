//! Keeps everything the framework stores for itself in the runtime database, whatever `.env` says.

use laravel::config::cache::{Cache, DatabaseStore};
use laravel::config::features::Features;
use laravel::config::queue::{DatabaseBatches, DatabaseFailedJobs, DatabaseQueue, Queue};
use laravel::config::session::Session;
use laravel::config::workflow::{self, Workflow};
use laravel::config::{self, Env};

use super::database::RUNTIME;

#[config::section]
fn session(env: &Env) -> Session {
    Session {
        connection: Some(RUNTIME.to_owned()),
        ..Session::from_env(env)
    }
}

#[config::section]
fn cache(env: &Env) -> Cache {
    let mut cache = Cache::from_env(env);
    let store = DatabaseStore {
        connection: Some(RUNTIME.to_owned()),
        lock_connection: Some(RUNTIME.to_owned()),
        ..DatabaseStore::from_env(env)
    };

    cache.add_store("database", store);

    cache
}

#[config::section]
fn queue(env: &Env) -> Queue {
    let mut queue = Queue::from_env(env);

    queue.add_connection("database", DatabaseQueue::from_env(env).connection(RUNTIME));
    queue.failed = DatabaseFailedJobs::new().connection(RUNTIME).into();
    queue.batches = DatabaseBatches::new().connection(RUNTIME);

    queue
}

#[config::section]
fn features(env: &Env) -> Features {
    Features {
        connection: Some(RUNTIME.to_owned()),
        ..Features::from_env(env)
    }
}

#[config::section]
fn workflow(env: &Env) -> Workflow {
    let mut workflow = Workflow::from_env(env);

    workflow.add_store("database", workflow::DatabaseStore::new().connection(RUNTIME));

    workflow
}
