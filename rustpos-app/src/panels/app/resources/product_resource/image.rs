//! The product's image: the form's two controls for it aren't the `image_url` column, so one place
//! turns them into it.

use admin::prelude::*;
use serde_json::Map;

use crate::services::storage::tenant_storage::{self, NewFile};

/// `applyImageInput()`. A form that didn't touch the image doesn't send the column at all, so it
/// can't blank it. An upload goes before "remove".
pub async fn apply(cx: &Cx, data: &mut Map<String, Value>) -> laravel::Result<()> {
    let upload = data.remove("image_upload").unwrap_or_default();
    let is_removed = data.remove("remove_image").is_some_and(|remove| remove.truthy());
    data.remove("image_url");
    if let Some(path) = store(cx, &upload).await {
        data.insert("image_url".to_owned(), path.into());
    } else if is_removed {
        data.insert("image_url".to_owned(), Value::Null);
    }

    Ok(())
}

/// The product is saved even when its image can't be: the reason shows in a notification.
async fn store(cx: &Cx, state: &Value) -> Option<String> {
    match put(state).await {
        Ok(path) => path,
        Err(error) => {
            let reason = format!("The product was still saved without the image. {error}");
            laravel::report(error);
            Notification::make()
                .title("Product image could not be saved")
                .body(reason)
                .danger()
                .send(cx);

            None
        }
    }
}

async fn put(state: &Value) -> laravel::Result<Option<String>> {
    let file = match state {
        Value::Object(files) => files.values().next(),
        Value::Array(files) => files.first(),
        file => Some(file),
    };
    let Some(upload) = Upload::from_state(file.unwrap_or(&Value::Null)).await? else {
        return Ok(None);
    };
    let bytes = upload.bytes().await?;
    let file = NewFile {
        bytes: &bytes,
        mime: upload.mime.as_deref(),
    };

    tenant_storage::put_file("products", file).await.map(Some)
}

/// `deleteStoredImage()`: a file that no product names any more, once the save is done. One that
/// can't be deleted only costs space.
pub async fn delete(path: Option<&str>) {
    let Some(path) = path.filter(|path| !path.trim().is_empty()) else {
        return;
    };
    if let Err(error) = tenant_storage::delete(path).await {
        laravel::report(error);
    }
}
