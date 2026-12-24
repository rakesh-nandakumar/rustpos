//! Queries on the shared database must go through the scoped layer (`tenancy::Scoped`). A query
//! that the framework generates on a model sees every tenant's rows.

use std::path::{Path, PathBuf};

/// What `#[model]` generates to start a query.
const UNSCOPED: [&str; 14] = [
    "query",
    "all",
    "find",
    "find_many",
    "find_or_fail",
    "first",
    "first_or_create",
    "first_or_new",
    "filter",
    "filter_any",
    "update_or_create",
    "with",
    "destroy",
    "upsert",
];

fn rust_files(folder: &str) -> Vec<PathBuf> {
    fn collect(folder: &Path, files: &mut Vec<PathBuf>) {
        for entry in std::fs::read_dir(folder).expect("the folder exists") {
            let path = entry.expect("the folder is readable").path();
            if path.is_dir() {
                collect(&path, files);
            } else if path.extension().is_some_and(|extension| extension == "rs") {
                files.push(path);
            }
        }
    }

    let mut files = Vec::new();
    collect(&Path::new(env!("CARGO_MANIFEST_DIR")).join(folder), &mut files);
    files
}

fn is_name(character: char) -> bool {
    character.is_alphanumeric() || character == '_'
}

/// The structs declared below `#[model(..)]`.
fn models() -> Vec<String> {
    rust_files("crates/data/src/models")
        .iter()
        .flat_map(|file| {
            let source = std::fs::read_to_string(file).expect("the file is readable");
            let after_model = source.split("#[model").skip(1);

            after_model
                .filter_map(|part| part.split("pub struct ").nth(1))
                .map(|part| part.chars().take_while(|character| is_name(*character)).collect())
                .collect::<Vec<_>>()
        })
        .collect()
}

#[test]
fn shared_models_are_only_queried_through_their_scopes() {
    let models = models();
    assert!(models.len() > 100, "found only {} models", models.len());

    let mut found = Vec::new();
    for file in ["src", "crates/services/src", "crates/data/src"]
        .into_iter()
        .flat_map(rust_files)
    {
        // The scoped layer itself starts from the bare query.
        if file.to_string_lossy().replace('\\', "/").contains("/data/src/tenancy/") {
            continue;
        }
        let source = std::fs::read_to_string(&file).expect("the file is readable");
        // A model's generated part defines `unscoped()` itself.
        let generated = source.lines().position(|line| line.starts_with("// @end-generated"));
        for (number, line) in source.lines().enumerate().skip(generated.unwrap_or(0)) {
            let code = line.split("//").next().unwrap_or_default();
            for (at, _) in code.match_indices("::") {
                let model = code[..at]
                    .rsplit(|character| !is_name(character))
                    .next()
                    .unwrap_or_default();
                let method: String = code[at + 2..]
                    .chars()
                    .take_while(|character| is_name(*character))
                    .collect();
                let called = code[at + 2 + method.len()..].starts_with(['(', ':']);
                if called
                    && UNSCOPED.contains(&method.as_str())
                    && (model == "Self" || models.iter().any(|name| name == model))
                {
                    found.push(format!("{}:{}: {}", file.display(), number + 1, line.trim()));
                }
            }
        }
    }

    assert!(
        found.is_empty(),
        "start these queries with `scoped()`, `scoped_without(..)` or `unscoped()`:\n{}",
        found.join("\n")
    );
}
