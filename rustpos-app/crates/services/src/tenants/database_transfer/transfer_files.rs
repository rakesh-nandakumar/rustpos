//! `App\Services\Tenancy\DatabaseTransfer\TransferFiles`: the paths of uploaded files in a row.
//!
//! The files' bytes aren't in the database. In an archive a business's own file is
//! `business-files/...`, so that a path never names another business's file.

use laravel::config;
use serde_json::{Value, json};

use super::rows::Row;
use super::{FILE_COLUMNS, refused};
use crate::config::Tenancy;
use crate::support::json::encode;

const PORTABLE: &str = "business-files/";

/// Takes a business's folder out of the row's paths, or puts `destination`'s in.
pub fn rewrite(row: &mut Row, destination: Option<u64>) -> laravel::Result<()> {
    let prefix = config()
        .section::<Tenancy>()
        .storage_prefix
        .trim_matches('/')
        .to_owned();
    for column in FILE_COLUMNS {
        let Some(Some(value)) = row.get(column) else {
            continue;
        };
        let Ok(value) = std::str::from_utf8(value) else {
            continue;
        };
        if let Some(path) = path(value, &prefix, destination)? {
            row.insert(column.to_owned(), Some(path.into_bytes()));
        }
    }

    // Custom payment methods keep the paths of their evidence in a JSON map of fields.
    let Some(Some(fields)) = row.get("custom_fields") else {
        return Ok(());
    };
    let Ok(mut fields) = serde_json::from_slice::<Value>(fields) else {
        return Ok(());
    };
    let entries: Vec<&mut Value> = match &mut fields {
        Value::Object(map) => map.values_mut().collect(),
        Value::Array(items) => items.iter_mut().collect(),
        _ => return Ok(()),
    };
    for entry in entries {
        if let Value::String(text) = entry
            && let Some(path) = path(text, &prefix, destination)?
        {
            *entry = json!(path);
        }
    }
    row.insert("custom_fields".to_owned(), Some(encode(&fields).into_bytes()));

    Ok(())
}

/// What a value becomes, or `None` when it isn't a business's file.
fn path(value: &str, prefix: &str, destination: Option<u64>) -> laravel::Result<Option<String>> {
    let portable = match own_file(value, prefix) {
        Some(rest) => format!("{PORTABLE}{rest}"),
        None => value.to_owned(),
    };
    let Some(suffix) = portable.strip_prefix(PORTABLE) else {
        return Ok(None);
    };
    if suffix.is_empty()
        || suffix.contains(['\\', '\0'])
        || suffix.split('/').any(|part| matches!(part, "." | ".." | ""))
    {
        return Err(refused("Invalid managed file path in database archive."));
    }

    Ok(Some(match destination {
        None => portable,
        Some(tenant_id) => format!("{prefix}/{tenant_id}/{suffix}"),
    }))
}

/// The rest of a path in some business's folder: `tenants/7/...`, with or without the address of
/// the bucket or `/storage/` in front.
fn own_file<'a>(value: &'a str, prefix: &str) -> Option<&'a str> {
    let after_host = ["http://", "https://"]
        .iter()
        .find_map(|scheme| value.strip_prefix(scheme))
        .and_then(|rest| {
            let slash = rest.find('/')?;

            (slash > 0).then(|| &rest[slash + 1..])
        });
    let rooted = after_host.or_else(|| value.strip_prefix('/'));

    let starts = [
        rooted.and_then(|rest| rest.strip_prefix("storage/")),
        rooted,
        Some(value),
    ];

    starts.into_iter().flatten().find_map(|start| {
        let rest = start.strip_prefix(prefix)?.strip_prefix('/')?;
        let (tenant, rest) = rest.split_once('/')?;
        let numbered = !tenant.is_empty() && tenant.bytes().all(|byte| byte.is_ascii_digit());

        (numbered && !rest.is_empty() && !rest.contains('\n')).then_some(rest)
    })
}

#[cfg(test)]
mod tests {
    use super::own_file;

    #[test]
    fn a_business_folder_is_found_as_php_finds_it() {
        for value in [
            "tenants/7/logos/a.png",
            "/tenants/7/logos/a.png",
            "/storage/tenants/7/logos/a.png",
            "https://cdn.example.com/tenants/7/logos/a.png",
            "http://cdn.example.com/storage/tenants/7/logos/a.png",
        ] {
            assert_eq!(own_file(value, "tenants"), Some("logos/a.png"), "{value}");
        }
        for value in [
            "storage/tenants/7/a.png",
            "tenants/x/a.png",
            "tenants/7/",
            "other/7/a.png",
            "https://cdn.example.com/a.png",
        ] {
            assert_eq!(own_file(value, "tenants"), None, "{value}");
        }
    }
}
