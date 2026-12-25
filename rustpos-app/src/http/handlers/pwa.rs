//! `App\Http\Controllers\PwaController`: what a browser reads to install the app.

use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Value, json, ser::PrettyFormatter};

use crate::services::pwa::{pwa_icons, pwa_manifest};
use crate::support::php;

/// PHP's `JSON_PRETTY_PRINT` with its slashes and letters left alone.
fn pretty(value: &impl Serialize, content_type: &'static str, cache: &'static str) -> laravel::Result<Response> {
    let mut bytes = Vec::new();
    let mut serializer = serde_json::Serializer::with_formatter(&mut bytes, PrettyFormatter::with_indent(b"    "));
    value.serialize(&mut serializer)?;

    Ok(bytes
        .into_response()
        .with_header("content-type", content_type)
        .with_header("cache-control", cache))
}

pub async fn manifest() -> laravel::Result<Response> {
    // Short, so that a renamed shop reaches installed apps the next time the browser looks.
    pretty(
        &pwa_manifest::manifest().await?,
        "application/manifest+json",
        "private, max-age=600",
    )
}

/// `app-icon/{variant}-{size}.png`: the workspace's logo as an icon, or the platform's icon.
pub async fn icon(request: Request) -> laravel::Result<Response> {
    let name = request.route("icon").unwrap_or_default();
    let (variant, size) = name
        .strip_suffix(".png")
        .and_then(|name| name.rsplit_once('-'))
        .or_abort(404)?;
    let size = php::int(size);
    if !pwa_icons::is_valid(variant, size) {
        laravel::abort!(404);
    }

    let Some(file) = pwa_manifest::tenant_icon_file(variant, size).await? else {
        let platform = pwa_icons::platform_path(variant, size);
        return Ok(Redirect::to(laravel::url::to(&format!("/{}", platform.trim_start_matches('/')))).into_response());
    };

    // The manifest links each icon with the logo's hash, so this can be kept for long.
    Ok(tokio::fs::read(file)
        .await?
        .into_response()
        .with_header("content-type", "image/png")
        .with_header("cache-control", "public, max-age=2592000, immutable"))
}

/// Digital Asset Links, which lets the Android build open the site without the browser's bar.
pub async fn asset_links() -> laravel::Result<Response> {
    let config = laravel::config();
    let pwa = config.section::<pwa_manifest::Pwa>();
    let list = |text: &str| -> Vec<String> {
        text.split(',')
            .map(str::trim)
            .filter(|item| !item.is_empty())
            .map(str::to_owned)
            .collect()
    };
    let fingerprints = list(&pwa.android_fingerprints);
    let statements: Vec<Value> = if fingerprints.is_empty() {
        Vec::new()
    } else {
        list(&pwa.android_package_names)
            .into_iter()
            .map(|package| {
                json!({
                    "relation": ["delegate_permission/common.handle_all_urls"],
                    "target": {
                        "namespace": "android_app",
                        "package_name": package,
                        "sha256_cert_fingerprints": fingerprints,
                    },
                })
            })
            .collect()
    };

    pretty(&statements, "application/json", "public, max-age=3600")
}
