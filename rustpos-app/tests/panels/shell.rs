//! What surrounds a page, compared with PHP's.

use serde_json::Value;

use crate::browser::{Page, admin, fixture, on_demo_data};

fn list(value: &Value) -> impl Iterator<Item = &Value> {
    value.as_array().into_iter().flatten()
}

/// Only the path: PHP writes whole addresses, and the fixture keeps their paths.
fn path(url: &Value) -> &str {
    let url = url.as_str().unwrap_or_default();

    url.strip_prefix("http://localhost:8000")
        .or_else(|| url.strip_prefix("http://localhost"))
        .unwrap_or(url)
}

#[laravel::test]
async fn the_menu_has_phps_groups_items_and_order() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let admin = admin().await?;
        let page = Page::open(app, &admin, "/vellix/app").await;
        let php = fixture();
        let is_ported = |item: &Value| {
            list(&page.panel["navigation"]).any(|group| list(&group["items"]).any(|own| own["url"] == item["url"]))
        };
        // Resources that aren't ported yet aren't in the menu.
        let expected: Vec<(Value, Vec<Value>)> = list(&php["navigation"])
            .map(|group| {
                (
                    group["label"].clone(),
                    list(&group["items"]).filter(|item| is_ported(item)).cloned().collect(),
                )
            })
            .filter(|(_, items): &(_, Vec<_>)| !items.is_empty())
            .collect();
        let own: Vec<(Value, Vec<Value>)> = list(&page.panel["navigation"])
            .map(|group| {
                let items = list(&group["items"]).cloned().map(|mut item| {
                    item.as_object_mut().expect("an item is an object").remove("active");
                    item
                });
                (group["label"].clone(), items.collect())
            })
            .collect();
        assert_eq!(own, expected);

        let active = &page.panel["navigation"][0]["items"][0];
        assert_eq!(
            (&active["label"], &active["active"]),
            (&"Dashboard".into(), &true.into())
        );

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_brand_and_the_user_are_phps() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let admin = admin().await?;
        let page = Page::open(app, &admin, "/vellix/app").await;
        let php = fixture();
        let (brand, user) = (&page.panel["brand"], &page.panel["user"]);
        assert_eq!(brand["name"], php["brand"]["name"]);
        assert_eq!(brand["logoHeight"], php["brand"]["logoHeight"]);
        assert_eq!(path(&brand["logo"]), php["brand"]["logo"]);
        assert_eq!(path(&brand["favicon"]), php["brand"]["favicon"]);
        assert_eq!(user["name"], php["user"]["name"]);
        assert_eq!(user["avatar"], php["user"]["avatar"]);
        for (own, php) in list(&user["menu"]).zip(list(&php["user"]["menu"])) {
            assert_eq!(
                (&own["name"], &own["label"], &own["url"]),
                (&php["name"], &php["label"], &php["url"])
            );
        }

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_colours_are_phps() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let admin = admin().await?;
        let page = Page::open(app, &admin, "/vellix/app").await;
        let words = |css: &str| css.split_whitespace().collect::<Vec<_>>().join(" ");
        let php = fixture();
        let php = php["css"].as_str().expect("a text");
        let php = php.split_once("<style>").expect("a style").1.replace("</style>", "");
        assert_eq!(words(page.panel["css"].as_str().expect("a text")), words(&php));

        Ok(())
    })
    .await
}
