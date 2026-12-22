//! Refuses commands that would change the schema or seed the database PHP owns.

use crate::config::database::RUNTIME;

const GUARDED: [&str; 3] = ["migrate", "migrate:fresh", "db:seed"];

/// Returns why the command line may not run, or `None` when it may.
pub fn refusal(arguments: impl IntoIterator<Item = String>) -> Option<String> {
    let arguments: Vec<String> = arguments.into_iter().collect();
    let command = arguments.iter().find(|argument| GUARDED.contains(&argument.as_str()))?;

    let targets = databases(&arguments);
    if !targets.is_empty() && targets.iter().all(|target| target == RUNTIME) {
        return None;
    }

    Some(format!(
        "`{command}` only runs on the `{RUNTIME}` connection, because PHP owns the shared database. \
         Run `{command} --database {RUNTIME}`."
    ))
}

fn databases(arguments: &[String]) -> Vec<String> {
    arguments
        .iter()
        .enumerate()
        .filter_map(|(index, argument)| match argument.strip_prefix("--database") {
            Some("") => Some(arguments.get(index + 1).cloned().unwrap_or_default()),
            Some(value) => Some(value.trim_start_matches('=').to_owned()),
            None => None,
        })
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn refused(line: &str) -> bool {
        refusal(line.split_whitespace().map(str::to_owned)).is_some()
    }

    #[test]
    fn schema_commands_are_refused_unless_they_name_the_runtime_database() {
        assert!(refused("migrate"));
        assert!(refused("migrate:fresh --force"));
        assert!(refused("migrate --database shared"));
        assert!(refused("migrate:fresh --database=shared --force"));
        assert!(refused("--quiet migrate"));
        assert!(refused("db:seed"));
        assert!(refused("migrate --database"));
        assert!(refused("migrate --database rustpos_runtime --database shared"));
    }

    #[test]
    fn the_runtime_database_and_read_only_commands_are_allowed() {
        assert!(!refused("migrate --database rustpos_runtime"));
        assert!(!refused("migrate:fresh --force --database=rustpos_runtime"));
        assert!(!refused("migrate:status"));
        assert!(!refused("serve"));
        assert!(!refused(""));
    }
}
