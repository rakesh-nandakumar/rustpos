//! A panel's requests: opening a page, `POST _screen`, and the files on their way into a form.
//! See `crates/admin/KIT.md`.

use laravel::auth::Auth;
use laravel::http::{Download, UploadedFile};
use laravel::inertia::{self, props};
use laravel::prelude::*;
use laravel::session::Session;
use serde_json::{Map, Value, json};

use admin::panel;
use admin::runtime::{self, Message};
use admin::upload::{self, Upload};
use admin::value::{self, State};
use admin::{download, export};

use crate::models::User;
use crate::panels;

/// Every page of a panel. The router only sends the addresses that it has.
pub async fn show(session: Session, request: Request) -> laravel::Result<Response> {
    let path = request.path().trim_matches('/').to_owned();
    let base = panel::current()?.url().await?;
    let path = path.strip_prefix(base.trim_start_matches('/')).unwrap_or_default();
    let query = query_string(request.uri().query().unwrap_or_default());
    let previous = request
        .header("referer")
        .map(str::to_owned)
        .or_else(|| session.previous_url());
    let previous = previous.unwrap_or_else(|| request.origin());

    let name = runtime::screen_at(path)?;
    let screen = runtime::open(path, query, Some(&previous)).await?;
    if let Some(url) = screen["effects"]["redirect"].as_str() {
        return Ok(Redirect::to(url).into_response());
    }
    let shell = runtime::shell(&name, panels::look(&name, &session).await?).await?;

    Ok(inertia::render("admin/Screen", props! { panel => shell, screen => screen }).into_response())
}

/// The query string as PHP's `$_GET`, trimmed and with `null` for a blank value, as Laravel's
/// middleware leave it: `filters[is_active][value]=1` is `{"filters": {"is_active": {"value": "1"}}}`.
fn query_string(query: &str) -> Value {
    let mut all = Value::Object(Map::new());
    for (name, value) in form_urlencoded::parse(query.as_bytes()) {
        let path = name.replace("][", ".").replace('[', ".").replace(']', "");
        let path = match path.strip_suffix('.') {
            Some(list) => format!("{list}.{}", value::entries(all.at(list)).len()),
            None => path,
        };
        let text = value.trim();
        value::set(&mut all, &path, if text.is_empty() { Value::Null } else { text.into() });
    }

    all
}

/// Everything after a page has opened. The texts are taken as they were typed, as Livewire does.
pub async fn update(request: Request) -> laravel::Result<Json<Value>> {
    let body = request.content().or_abort(400)?;
    let message: Message = serde_json::from_slice(body).ok().or_abort(400)?;

    Ok(Json(runtime::answer(message).await?))
}

/// A file that a form's field got. Livewire's own limit is 12 MB.
#[laravel::input]
#[validate(anyone)]
pub struct Uploading {
    #[validate(required, max_kilobytes(12288))]
    file: UploadedFile,
}

/// Livewire's `upload-file`: keeps the file until its form is saved.
pub async fn upload(Valid(form): Valid<Uploading>) -> laravel::Result<Json<Value>> {
    Ok(Json(json!({ "name": upload::receive(&form.file).await? })))
}

/// Livewire's `preview-file`: an image that a form got and hasn't kept yet. Its name can't be
/// guessed.
pub async fn preview(request: Request) -> laravel::Result<Response> {
    let id = request.route("upload").unwrap_or_default();
    let upload = Upload::find(id).await?.or_abort(404)?;
    let content_type = upload.preview_type().or_abort(404)?.to_owned();

    Ok(upload
        .bytes()
        .await?
        .into_response()
        .with_header("content-type", content_type)
        .with_header("x-content-type-options", "nosniff")
        .with_header("cache-control", "private, max-age=1800"))
}

/// A file that an action made for the browser: PHP's `response()->streamDownload(..)`.
pub async fn download(request: Request) -> laravel::Result<Response> {
    let id = request.route("download").unwrap_or_default();
    let file = download::find(id).await?.or_abort(404)?;

    Ok(Download::new(file.name, file.bytes)
        .into_response()
        .with_header("content-type", file.mime)
        .with_header("cache-control", "no-store, private"))
}

/// `Filament\Actions\Exports\Http\Controllers\DownloadExport`. Only the user who asked for the
/// export gets it.
pub async fn download_export(auth: Auth<User>, request: Request) -> laravel::Result<Response> {
    let user = auth
        .user()
        .await?
        .filter(|user| user.deleted_at.is_none())
        .or_abort(401)?;
    let export = request.route("export").and_then(|id| id.parse().ok()).or_abort(404)?;
    let query = query_string(request.uri().query().unwrap_or_default());
    let format = query.at("format").text();
    let (name, bytes) = export::download(export, &format, user.id).await?.or_abort(404)?;

    Ok(Download::new(name, bytes).into_response())
}
