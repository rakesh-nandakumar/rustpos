use laravel::foundation::ApplicationBuilder;
use laravel::{Application, inertia, model};

use data::DataServiceProvider;
use services::ServicesServiceProvider;
use views::ViewsServiceProvider;

use crate::http::middleware::{HandleInertiaRequests, example_middleware};
use crate::models::User;
use crate::{panels, routes};

laravel::db::migrations!(fn migrations = "database/migrations");

pub fn configure() -> ApplicationBuilder {
    panels::install();

    Application::configure()
        .with_migrations(migrations())
        .with_schema(laravel::db::schema!("database/schema"))
        .with_providers(|providers| {
            providers.add(DataServiceProvider);
            providers.add(ServicesServiceProvider);
            providers.add(ViewsServiceProvider);
        })
        .with_auth(|auth, _| {
            auth.session::<model::Users<User>>();
        })
        .with_routing(|routing, _| {
            routing
                .web(routes::web::routes)
                .api(routes::api::routes)
                .channels(routes::channels::routes)
                .health("/up");
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests))
                    .append(example_middleware);
            });
        })
}

pub fn create() -> Application {
    configure().create()
}
