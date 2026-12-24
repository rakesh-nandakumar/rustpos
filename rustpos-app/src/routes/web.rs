use laravel::prelude::*;

use super::panels;
use crate::http::handlers::welcome;

pub fn routes(route: &mut Router) {
    route.get("/", welcome::show);
    panels::routes(route);

    route.fallback(async || laravel::abort(404));
}
