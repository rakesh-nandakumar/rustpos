//! Port of `App\Services\CurrentContext`: who is acting, for which tenant and branch.
//!
//! PHP keeps one mutable object per request. Here each request, command or test runs inside
//! [`CurrentContext::scope`], and `run_for_tenant`, `run_without_tenant` and `run_for_branch` run
//! their callback in a changed copy, so the previous context always comes back.

use std::collections::HashMap;
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};

use laravel::db::{Builder, col};
use laravel::time::tz::TimeZone;
use serde::Serialize;

use crate::config::PhpApp;
use crate::models::central::{CentralAdmin, Tenant, TenantSetting};
use crate::models::sales::Till;
use crate::models::{Branch, User};
use crate::services::storage::storage_config;
use crate::support::{php, shared};
use crate::tenancy::scope::{Scoped, never};

tokio::task_local! {
    static CONTEXT: Arc<CurrentContext>;
}

/// The context of the running request, command or test.
///
/// Code that runs outside [`CurrentContext::scope`] gets an empty console context, in which a
/// query on a tenant's model fails instead of reading every tenant's rows.
pub fn current() -> Arc<CurrentContext> {
    CONTEXT
        .try_with(Arc::clone)
        .unwrap_or_else(|_| Arc::new(CurrentContext::console()))
}

/// The signed-in account of Laravel's default guard, as `Auth::user()` returns it.
#[derive(Clone, Debug)]
pub enum Principal {
    /// A tenant's user, on the `web` guard.
    User(Arc<User>),
    /// A landlord operator, on the `central` guard.
    Central(Arc<CentralAdmin>),
}

impl Principal {
    pub fn id(&self) -> u64 {
        match self {
            Self::User(user) => user.id,
            Self::Central(admin) => admin.id,
        }
    }

    pub fn user(&self) -> Option<&Arc<User>> {
        match self {
            Self::User(user) => Some(user),
            Self::Central(_) => None,
        }
    }
}

#[derive(Clone, Debug)]
struct State {
    /// `Auth::user()`.
    principal: Option<Principal>,
    /// `Auth::guard('web')->user()`, which user stamps read even in the central panel.
    web_user: Option<Arc<User>>,
    tenant_id: Option<u64>,
    tenant: Option<Arc<Tenant>>,
    central: bool,
    branch_override: Option<u64>,
    explicit: bool,
    all_branches: bool,
    /// PHP's default timezone: the tenant's in a web request, UTC in a command.
    app_timezone: TimeZone,
    /// `app()->runningInConsole()`.
    console: bool,
    /// `Request::ip()`.
    ip: Option<String>,
    /// `session()->getId()` of a web request.
    session_id: Option<String>,
    pos_branch_id: Option<u64>,
    pos_till_id: Option<u64>,
    /// The workspace that the request's `slug` or `tenant` query parameter names.
    requested_tenant: Option<String>,
}

/// Answers that don't change during a request, by user id.
#[derive(Debug, Default)]
struct Memo {
    full_admin: HashMap<u64, bool>,
    all_branches: HashMap<u64, bool>,
    permissions: HashMap<u64, Arc<Vec<String>>>,
    /// By tenant id.
    entitlements: HashMap<u64, Arc<Vec<String>>>,
    accessible_branches: HashMap<u64, Vec<u64>>,
    branches: Option<Vec<Branch>>,
    /// By tenant id.
    settings: HashMap<u64, Option<Arc<TenantSetting>>>,
    storage: Option<storage_config::Remembered>,
}

/// What the archived-invoice (TA) mode does to the amounts that the signed-in user sees.
#[derive(Clone, Copy, Debug, PartialEq, Serialize)]
pub struct TaSettings {
    pub enabled: bool,
    pub is_ta_user: bool,
    pub percentage: Option<f64>,
}

#[derive(Debug)]
pub struct CurrentContext {
    state: Mutex<State>,
    memo: Arc<Mutex<Memo>>,
}

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(PoisonError::into_inner)
}

impl CurrentContext {
    /// A command, queue worker or test, with no tenant.
    pub fn console() -> Self {
        Self::new(true)
    }

    /// A web request, before `IdentifyTenant`.
    pub fn web() -> Self {
        Self::new(false)
    }

    fn new(console: bool) -> Self {
        Self {
            state: Mutex::new(State {
                principal: None,
                web_user: None,
                tenant_id: None,
                tenant: None,
                central: false,
                branch_override: None,
                explicit: false,
                all_branches: false,
                app_timezone: TimeZone::UTC,
                console,
                // Symfony's request outside a web request.
                ip: Some("127.0.0.1".to_owned()),
                session_id: None,
                pos_branch_id: None,
                pos_till_id: None,
                requested_tenant: None,
            }),
            memo: Arc::default(),
        }
    }

    /// Runs `future` with this context as [`current`].
    pub async fn scope<F: Future>(self, future: F) -> F::Output {
        CONTEXT.scope(Arc::new(self), future).await
    }

    fn state(&self) -> MutexGuard<'_, State> {
        lock(&self.state)
    }

    /// The same context for work that goes on after the request: see [`scope`](Self::scope).
    #[must_use]
    pub fn copy(&self) -> Self {
        self.changed(|_| {})
    }

    /// A copy with some state changed, which shares the per-request answers.
    fn changed(&self, change: impl FnOnce(&mut State)) -> Self {
        let mut state = self.state().clone();
        change(&mut state);

        Self {
            state: Mutex::new(state),
            memo: Arc::clone(&self.memo),
        }
    }

    // ----------------------------------------------------------- who

    /// `Auth::user()`.
    pub fn principal(&self) -> Option<Principal> {
        self.state().principal.clone()
    }

    /// `Auth::check()`.
    pub fn check(&self) -> bool {
        self.state().principal.is_some()
    }

    /// The signed-in tenant user, or `None` for a guest or a landlord operator.
    pub fn user(&self) -> Option<Arc<User>> {
        self.state().principal.as_ref().and_then(Principal::user).cloned()
    }

    /// `Auth::id()`.
    pub fn user_id(&self) -> Option<u64> {
        self.state().principal.as_ref().map(Principal::id)
    }

    /// `Auth::guard('web')->user()`.
    pub fn web_user(&self) -> Option<Arc<User>> {
        self.state().web_user.clone()
    }

    /// Signs a tenant user in on the default guard: `Auth::setUser($user)`.
    pub fn set_user(&self, user: Arc<User>) {
        let mut state = self.state();
        state.web_user = Some(Arc::clone(&user));
        state.principal = Some(Principal::User(user));
    }

    /// Makes a landlord operator the default guard's account. A tenant user who is signed in on
    /// the same browser stays on the `web` guard.
    pub fn set_central_admin(&self, admin: Arc<CentralAdmin>) {
        self.state().principal = Some(Principal::Central(admin));
    }

    /// Sets the `web` guard's account without changing the default guard.
    pub fn set_web_user(&self, user: Option<Arc<User>>) {
        self.state().web_user = user;
    }

    pub fn forget_user(&self) {
        let mut state = self.state();
        state.principal = None;
        state.web_user = None;
    }

    // -------------------------------------------------------- tenant

    pub fn set_tenant(&self, tenant: Arc<Tenant>) {
        let mut state = self.state();
        state.tenant_id = Some(tenant.id);
        state.tenant = Some(tenant);
        state.central = false;
    }

    /// Binds a tenant by id. [`tenant`](Self::tenant) loads it when something asks for it.
    pub fn set_tenant_id(&self, tenant_id: u64) {
        let mut state = self.state();
        state.tenant_id = Some(tenant_id);
        state.tenant = None;
        state.central = false;
    }

    pub fn forget_tenant(&self) {
        let mut state = self.state();
        state.tenant_id = None;
        state.tenant = None;
    }

    pub fn tenant_id(&self) -> Option<u64> {
        self.state().tenant_id
    }

    pub fn has_tenant(&self) -> bool {
        self.tenant_id().is_some()
    }

    pub async fn tenant(&self) -> laravel::Result<Option<Arc<Tenant>>> {
        let (id, tenant) = {
            let state = self.state();
            (state.tenant_id, state.tenant.clone())
        };
        let (Some(id), None) = (id, &tenant) else {
            return Ok(tenant);
        };

        let tenant = Tenant::scoped().await?.find(id).await?.map(Arc::new);
        self.state().tenant.clone_from(&tenant);

        Ok(tenant)
    }

    /// `$this->tenant()?->settingsRow`.
    pub async fn settings(&self) -> laravel::Result<Option<Arc<TenantSetting>>> {
        match self.tenant().await? {
            Some(tenant) => self.settings_of(tenant.id).await,
            None => Ok(None),
        }
    }

    /// A tenant's settings row, which a request reads once. Saving the model reads it again
    /// next time. After any other write, call [`forget_settings`](Self::forget_settings).
    pub async fn settings_of(&self, tenant_id: u64) -> laravel::Result<Option<Arc<TenantSetting>>> {
        let known = lock(&self.memo).settings.get(&tenant_id).cloned();
        if let Some(settings) = known {
            return Ok(settings);
        }

        let settings = TenantSetting::scoped()
            .await?
            .filter(TenantSetting::tenant_id.eq(tenant_id))
            .first()
            .await?
            .map(Arc::new);
        lock(&self.memo).settings.insert(tenant_id, settings.clone());

        Ok(settings)
    }

    pub fn forget_settings(&self, tenant_id: u64) {
        lock(&self.memo).settings.remove(&tenant_id);
    }

    /// Where files are stored, once this request has asked.
    pub fn storage(&self) -> Option<storage_config::Remembered> {
        lock(&self.memo).storage.clone()
    }

    pub fn remember_storage(&self, storage: storage_config::Remembered) {
        lock(&self.memo).storage = Some(storage);
    }

    pub fn forget_storage(&self) {
        lock(&self.memo).storage = None;
    }

    // ------------------------------------------- branding and locale

    /// Sets the workspace that the request's `slug` query parameter names, or else `tenant`.
    pub fn set_requested_tenant(&self, slug: Option<String>) {
        self.state().requested_tenant = slug;
    }

    /// The tenant to brand the page for: the current one or, where none is bound, the one that
    /// the request names. The login page then shows its logo before anyone signs in.
    pub async fn branding_tenant(&self) -> laravel::Result<Option<Arc<Tenant>>> {
        let tenant = self.tenant().await?;
        if tenant.is_some() {
            return Ok(tenant);
        }
        let slug = self.state().requested_tenant.clone().unwrap_or_default();
        let slug = php::trim(&slug).to_lowercase();
        if slug.is_empty() {
            return Ok(None);
        }

        let tenant = Tenant::scoped().await?.filter(Tenant::slug.eq(slug)).first().await?;

        Ok(tenant.map(Arc::new))
    }

    /// A text setting of the branding tenant, or `None` when it's blank.
    async fn branding_text(
        &self,
        setting: impl FnOnce(&TenantSetting) -> Option<&String>,
    ) -> laravel::Result<Option<String>> {
        let Some(tenant) = self.branding_tenant().await? else {
            return Ok(None);
        };
        let settings = self.settings_of(tenant.id).await?;
        let text = settings.as_deref().and_then(setting).map(|text| php::trim(text));

        Ok(text.filter(|text| !text.is_empty()).map(str::to_owned))
    }

    /// The tenant's ISO 4217 currency code, or `LKR`.
    pub async fn currency_code(&self) -> laravel::Result<String> {
        let code = self.branding_text(|settings| settings.locale_currency.as_ref()).await?;

        Ok(code.map_or_else(|| "LKR".to_owned(), |code| code.to_ascii_uppercase()))
    }

    /// The symbol of the tenant's currency, or `Rs.`.
    pub async fn currency_symbol(&self) -> laravel::Result<String> {
        let symbol = self
            .branding_text(|settings| settings.locale_currency_symbol.as_ref())
            .await?;

        Ok(symbol.unwrap_or_else(|| "Rs.".to_owned()))
    }

    /// The tenant's IANA timezone, or the application's.
    pub async fn timezone(&self) -> laravel::Result<String> {
        let timezone = self.branding_text(|settings| settings.locale_timezone.as_ref()).await?;

        Ok(timezone.unwrap_or_else(|| {
            // `IdentifyTenant` puts the request's timezone in `app.timezone`.
            self.app_timezone().iana_name().unwrap_or(PhpApp::TIMEZONE).to_owned()
        }))
    }

    /// The tenant's BCP 47 locale, such as `en-LK`, or the application's.
    pub async fn locale_tag(&self) -> laravel::Result<String> {
        let locale = self.branding_text(|settings| settings.locale_locale.as_ref()).await?;

        Ok(locale.unwrap_or_else(|| laravel::config().section::<PhpApp>().locale.replace('_', "-")))
    }

    pub fn mark_central(&self, central: bool) {
        self.state().central = central;
    }

    pub fn is_central(&self) -> bool {
        self.state().central
    }

    pub fn running_in_console(&self) -> bool {
        self.state().console
    }

    /// `Request::ip()`: the address of the request's client, which audit entries record.
    pub fn ip(&self) -> Option<String> {
        self.state().ip.clone()
    }

    pub fn set_ip(&self, ip: Option<String>) {
        self.state().ip = ip;
    }

    /// `session()->getId()`: the browser's own session, among the ones that a list shows.
    pub fn session_id(&self) -> Option<String> {
        self.state().session_id.clone()
    }

    pub fn set_session_id(&self, id: String) {
        self.state().session_id = Some(id);
    }

    /// `session('pos_branch_id')`: the branch of the till that the browser sells at.
    pub fn pos_branch_id(&self) -> Option<u64> {
        self.state().pos_branch_id
    }

    pub fn set_pos_branch_id(&self, id: Option<u64>) {
        self.state().pos_branch_id = id;
    }

    /// `session('pos_till_id')`: the till that the browser works on.
    pub fn pos_till_id(&self) -> Option<u64> {
        self.state().pos_till_id
    }

    pub fn set_pos_till_id(&self, id: Option<u64>) {
        self.state().pos_till_id = id;
    }

    /// PHP's default timezone, which `now()` and every stored time use.
    pub fn app_timezone(&self) -> TimeZone {
        self.state().app_timezone.clone()
    }

    /// `date_default_timezone_set($timezone)`.
    pub fn set_app_timezone(&self, timezone: TimeZone) {
        self.state().app_timezone = timezone;
    }

    /// Runs `callback` bound to a tenant, then restores the previous context.
    pub async fn run_for_tenant<T>(&self, tenant: Arc<Tenant>, callback: impl Future<Output = T>) -> T {
        self.changed(|state| {
            state.tenant_id = Some(tenant.id);
            state.tenant = Some(tenant);
            state.central = false;
        })
        .scope(callback)
        .await
    }

    /// [`run_for_tenant`](Self::run_for_tenant) by id.
    pub async fn run_for_tenant_id<T>(&self, tenant_id: u64, callback: impl Future<Output = T>) -> T {
        self.changed(|state| {
            state.tenant_id = Some(tenant_id);
            state.tenant = None;
            state.central = false;
        })
        .scope(callback)
        .await
    }

    /// Runs `callback` with tenant scoping off, for landlord and global work.
    pub async fn run_without_tenant<T>(&self, callback: impl Future<Output = T>) -> T {
        self.changed(|state| {
            state.tenant_id = None;
            state.tenant = None;
            state.central = true;
        })
        .scope(callback)
        .await
    }

    // -------------------------------------------------------- branch

    /// `setBranch($branchId)`, an explicit choice.
    pub fn set_branch(&self, branch_id: u64) {
        self.set_branch_as(branch_id, true);
    }

    /// `setBranch($branchId, $explicit)`.
    pub fn set_branch_as(&self, branch_id: u64, explicit: bool) {
        let mut state = self.state();
        state.branch_override = Some(branch_id);
        state.explicit = explicit;
        state.all_branches = false;
    }

    /// Runs `callback` for a branch the caller has authorized, then restores the context.
    pub async fn run_for_branch<T>(&self, branch_id: u64, callback: impl Future<Output = T>) -> T {
        self.changed(|state| {
            state.branch_override = Some(branch_id);
            state.explicit = true;
            state.all_branches = false;
        })
        .scope(callback)
        .await
    }

    /// The aggregate "All branches" mode of dashboards and reports.
    pub fn set_all_branches(&self) {
        let mut state = self.state();
        state.all_branches = true;
        state.explicit = true;
        state.branch_override = None;
    }

    pub fn is_all_branches(&self) -> bool {
        self.state().all_branches
    }

    pub fn has_explicit_branch(&self) -> bool {
        self.state().explicit
    }

    /// The branch that new rows belong to and queries are limited to.
    pub async fn branch_id(&self) -> laravel::Result<Option<u64>> {
        let (all_branches, branch_override, principal) = {
            let state = self.state();
            (state.all_branches, state.branch_override, state.principal.clone())
        };
        if all_branches {
            return Ok(None);
        }
        if branch_override.is_some() {
            return Ok(branch_override);
        }
        let Some(principal) = principal else {
            return Ok(None);
        };

        // PHP reads `$user->default_warehouse_id` first. No such column exists, so it's null.

        // Exactly one active branch: use it.
        let active = Branch::scoped()
            .await?
            .filter(Branch::is_active.eq(true))
            .limit(2)
            .pluck(Branch::id)
            .await?;
        if let [only] = active[..] {
            return Ok(Some(only));
        }

        // Otherwise the first branch the user can access.
        shared::table("user_warehouse_access")
            .filter(col("user_id").eq(principal.id()))
            .value("warehouse_id")
            .await
    }

    /// The active branches the user may view, by name: the branch selector's options.
    pub async fn branches(&self) -> laravel::Result<Vec<Branch>> {
        let known = lock(&self.memo).branches.clone();
        if let Some(branches) = known {
            return Ok(branches);
        }

        let mut query = Branch::scoped().await?;
        if self.check() {
            query = query.filter(Branch::is_active.eq(true)).order_by(Branch::name);
            if let Some(accessible) = self.accessible_branch_ids().await? {
                query = query.filter(Branch::id.is_in(accessible));
            }
        } else {
            query = query.filter(never());
        }
        let branches = query.get().await?;
        lock(&self.memo).branches = Some(branches.clone());

        Ok(branches)
    }

    /// Forgets what this request remembers about branches and access.
    pub fn clear_branch_cache(&self) {
        let mut memo = lock(&self.memo);
        memo.full_admin.clear();
        memo.all_branches.clear();
        memo.accessible_branches.clear();
        memo.branches = None;
    }

    /// The branches the user is limited to, or `None` when there is no limit. An empty list
    /// means no branch at all.
    pub async fn accessible_branch_ids(&self) -> laravel::Result<Option<Vec<u64>>> {
        let Some(principal) = self.principal() else {
            return Ok(Some(Vec::new()));
        };
        if self.has_unrestricted_branch_access().await? {
            return Ok(None);
        }
        let id = principal.id();
        let known = lock(&self.memo).accessible_branches.get(&id).cloned();
        if known.is_some() {
            return Ok(known);
        }

        let ids: Vec<u64> = shared::table("user_warehouse_access")
            .filter(col("user_id").eq(id))
            .pluck("warehouse_id")
            .await?;
        lock(&self.memo).accessible_branches.insert(id, ids.clone());

        Ok(Some(ids))
    }

    /// Whether branch limits don't apply: a full admin, or an all-branches grant.
    pub async fn has_unrestricted_branch_access(&self) -> laravel::Result<bool> {
        let Some(user) = self.user() else {
            return Ok(false);
        };

        Ok(self.is_full_admin(&user).await? || self.has_all_branch_access(&user).await?)
    }

    /// `$user->isFullAdmin()`.
    ///
    /// PHP caches this for an hour and clears the cache when a role changes. Rust can't see PHP
    /// clear its cache, so it asks once per request.
    pub async fn is_full_admin(&self, user: &User) -> laravel::Result<bool> {
        let known = lock(&self.memo).full_admin.get(&user.id).copied();
        if let Some(known) = known {
            return Ok(known);
        }
        // Boxed: the role query applies scopes, which can ask this again.
        let is = Box::pin(user.has_active_role_with("is_full_admin")).await?;
        lock(&self.memo).full_admin.insert(user.id, is);

        Ok(is)
    }

    /// `$user->hasAllBranchAccess()`, remembered like [`is_full_admin`](Self::is_full_admin).
    pub async fn has_all_branch_access(&self, user: &User) -> laravel::Result<bool> {
        let known = lock(&self.memo).all_branches.get(&user.id).copied();
        if let Some(known) = known {
            return Ok(known);
        }
        let has = user.is_all_branches || Box::pin(user.has_active_role_with("is_all_branches")).await?;
        lock(&self.memo).all_branches.insert(user.id, has);

        Ok(has)
    }

    /// `$user->cachedPermissionNames()`, remembered like [`is_full_admin`](Self::is_full_admin).
    pub async fn permission_names(&self, user: &User) -> laravel::Result<Arc<Vec<String>>> {
        let known = lock(&self.memo).permissions.get(&user.id).cloned();
        if let Some(known) = known {
            return Ok(known);
        }
        let names = Arc::new(user.compute_effective_permission_names().await?);
        lock(&self.memo).permissions.insert(user.id, Arc::clone(&names));

        Ok(names)
    }

    /// `Tenant::entitledPermissionNamesFor($tenantId)`, remembered for this request: each
    /// permission check asks for it.
    pub async fn entitled_permission_names(&self, tenant_id: u64) -> laravel::Result<Arc<Vec<String>>> {
        let known = lock(&self.memo).entitlements.get(&tenant_id).cloned();
        if let Some(known) = known {
            return Ok(known);
        }
        let names = Arc::new(Tenant::entitled_permission_names_for(tenant_id).await?);
        lock(&self.memo).entitlements.insert(tenant_id, Arc::clone(&names));

        Ok(names)
    }

    /// Forgets what this request remembers about a user's roles and permissions.
    pub fn forget_access_of(&self, user_id: u64) {
        let mut memo = lock(&self.memo);
        memo.full_admin.remove(&user_id);
        memo.all_branches.remove(&user_id);
        memo.permissions.remove(&user_id);
    }

    /// Forgets what this request remembers about a tenant's entitlements.
    pub fn forget_entitlements_of(&self, tenant_id: u64) {
        lock(&self.memo).entitlements.remove(&tenant_id);
    }

    /// Whether the user may operate in the branch.
    pub async fn can_access_branch(&self, branch_id: u64) -> laravel::Result<bool> {
        Ok(self.branches().await?.iter().any(|branch| branch.id == branch_id))
    }

    /// Picks the branch that a request names, in its `X-Branch-Id` header or else its
    /// `branch_id` query parameter. A branch that the user can't access is ignored.
    pub async fn resolve_from_request(&self, header: Option<&str>, query: Option<&str>) -> laravel::Result<()> {
        if let Some(branch) = header.or(query).filter(|branch| !php::empty(Some(branch)))
            && let Ok(branch_id) = u64::try_from(php::int(branch))
            && self.can_access_branch(branch_id).await?
        {
            self.set_branch(branch_id);
        }

        Ok(())
    }

    pub async fn has_multiple_branches(&self) -> laravel::Result<bool> {
        Ok(self.branches().await?.len() > 1)
    }

    /// The only branch the user can access, which forms fill in and lock.
    pub async fn sole_branch_id(&self) -> laravel::Result<Option<u64>> {
        Ok(match &self.branches().await?[..] {
            [only] => Some(only.id),
            _ => None,
        })
    }

    // --------------------------------------------------------- tills

    /// The tills the user is limited to: `None` for a full admin, empty for a guest or a user
    /// with no till assigned yet.
    pub async fn accessible_till_ids(&self) -> laravel::Result<Option<Vec<u64>>> {
        let Some(principal) = self.principal() else {
            return Ok(Some(Vec::new()));
        };
        if let Principal::User(user) = &principal
            && self.is_full_admin(user).await?
        {
            return Ok(None);
        }

        shared::table("user_till_access")
            .filter(col("user_id").eq(principal.id()))
            .pluck("till_id")
            .await
            .map(Some)
    }

    /// Limits a query to the user's tills. No limit applies to guests, the central panel, full
    /// admins, and users with no till assigned yet, so a new till shows up at once.
    pub async fn restrict_to_accessible_tills<M>(
        &self,
        query: Builder<M>,
        column: &str,
    ) -> laravel::Result<Builder<M>> {
        if !self.check() || self.is_central() {
            return Ok(query);
        }

        Ok(match self.accessible_till_ids().await? {
            Some(ids) if !ids.is_empty() => query.filter(col(column).is_in(ids)),
            _ => query,
        })
    }

    /// The branch's active tills that the user may use, by name.
    pub async fn tills_for_branch(&self, branch_id: u64) -> laravel::Result<Vec<Till>> {
        let mut query = Till::scoped()
            .await?
            .filter(Till::branch_id.eq(branch_id))
            .filter(Till::is_active.eq(true))
            .order_by(Till::name);
        if let Some(ids) = self.accessible_till_ids().await?
            && !ids.is_empty()
        {
            query = query.filter(Till::id.is_in(ids));
        }

        query.get().await
    }

    // ----------------------------------------------- archived (TA) mode

    pub async fn is_ta_enabled(&self) -> laravel::Result<bool> {
        Ok(self.tenant().await?.is_some_and(|tenant| tenant.is_ta_enabled))
    }

    /// Whether the tenant's archived invoices are in quarantine, whatever the TA switch says.
    pub async fn is_ta_quarantined(&self) -> laravel::Result<bool> {
        Ok(self.tenant().await?.is_some_and(|tenant| tenant.is_ta_quarantined))
    }

    /// Whether the signed-in user is limited to normal invoices.
    pub async fn is_ta_user(&self) -> laravel::Result<bool> {
        match self.user() {
            Some(user) => self.is_ta_user_for(&user).await,
            None => Ok(false),
        }
    }

    /// Whether `user` is limited to normal invoices. In quarantine, everyone is.
    pub async fn is_ta_user_for(&self, user: &User) -> laravel::Result<bool> {
        Ok(self.is_ta_enabled().await? && (self.is_ta_quarantined().await? || user.is_ta_user))
    }

    pub async fn ta_percentage(&self) -> laravel::Result<Option<f64>> {
        Ok(self
            .tenant()
            .await?
            .filter(|tenant| tenant.is_ta_enabled)
            .and_then(|tenant| tenant.ta_percentage.clone())
            .map(crate::support::php::float))
    }

    pub async fn ta_settings(&self) -> laravel::Result<Option<TaSettings>> {
        if !self.is_ta_enabled().await? {
            return Ok(None);
        }

        Ok(Some(TaSettings {
            enabled: true,
            is_ta_user: self.is_ta_user().await?,
            percentage: self.ta_percentage().await?,
        }))
    }

    pub async fn apply_ta(&self, amount: f64) -> laravel::Result<f64> {
        Ok(match self.ta_settings().await? {
            Some(TaSettings {
                is_ta_user: true,
                percentage: Some(percentage),
                ..
            }) => amount * (percentage / 100.0),
            _ => amount,
        })
    }
}
