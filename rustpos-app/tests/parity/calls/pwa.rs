use app::services::pwa::{pwa_icons, pwa_manifest};
use serde::Serialize;
use serde_json::Value;

use super::json;
use crate::args::Args;

pub async fn icons(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let text = |value: Option<Vec<u8>>| value.map(|bytes| String::from_utf8_lossy(&bytes).into_owned());

    match method {
        "canRender" => json(Ok(pwa_icons::can_render())),
        "isValid" => json(Ok(pwa_icons::is_valid(&args.text(0, "variant"), args.to(1, "size")))),
        "platformPath" => json(Ok(pwa_icons::platform_path(
            &args.text(0, "variant"),
            args.to(1, "size"),
        ))),
        "render" => json(
            pwa_icons::render(
                args.text(0, "source").as_bytes(),
                args.to(1, "size"),
                &args.text(2, "variant"),
                "#ffffff",
                None,
            )
            .map(text),
        ),
        "fetch" => json(pwa_icons::fetch(&args.text(0, "url")).await.map(text)),
        "rgb" => json(Ok(pwa_icons::rgb(&args.text(0, "hex")))),
        _ => None,
    }
}

/// PHP runs with `APP_URL=http://localhost`; a result's URLs are compared under that origin.
fn at_php_origin<T: Serialize>(result: laravel::Result<T>) -> Option<laravel::Result<Value>> {
    let origin = laravel::url::to("");

    json(result.and_then(|result| {
        let text = serde_json::to_string(&result)?.replace(&origin, "http://localhost");

        Ok(serde_json::from_str::<Value>(&text)?)
    }))
}

pub async fn manifest(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "enabled" => json(Ok(pwa_manifest::enabled())),
        "manifest" => at_php_origin(pwa_manifest::manifest().await),
        "head" => at_php_origin(pwa_manifest::head().await),
        "tenantIconFile" => json(pwa_manifest::tenant_icon_file(&args.text(0, "variant"), args.to(1, "size")).await),
        "cssColorToHex" => json(Ok(pwa_manifest::css_color_to_hex(&args.text(0, "color")))),
        _ => None,
    }
}
