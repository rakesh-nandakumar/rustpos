<?php

namespace App\Providers\Filament;

use App\Filament\Auth\MultiFactor\EmailOtpAuthentication;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Pos;
use App\Filament\Pages\Reports\ReturnBox;
use App\Filament\Pages\WriteCheque;
use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\GrnResource\Pages\EditGrn;
use App\Filament\Resources\InvoiceResource\Pages\CreateLegacyInvoice;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Filament\Resources\QuotationResource\Pages\EditQuotation;
use App\Filament\Resources\ReturnResource\Pages\CreateReturn;
use App\Filament\Resources\SalesOrderResource\Pages\EditSalesOrder;
use App\Filament\Resources\SalesOrderResource\Pages\ListSalesOrders;
use App\Filament\Resources\SalesOrderResource\Pages\ViewSalesOrder;
use App\Filament\Resources\StockTransferResource\Pages\CreateStockTransfer;
use App\Filament\Widgets\AccountBannerWidget;
use App\Filament\Widgets\ClockWidget;
use App\Filament\Widgets\ExpiringStockWidget;
use App\Filament\Widgets\IsmsStatsOverview;
use App\Filament\Widgets\LowStockWidget;
use App\Filament\Widgets\OutstandingDashboardWidget;
use App\Filament\Widgets\ProductMovementDashboardWidget;
use App\Filament\Widgets\SalesAnalysisDashboardWidget;
use App\Http\Middleware\CheckActiveUser;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\RedirectToAccessibleHome;
use App\Http\Middleware\ResolveBranchContext;
use App\Models\Central\Tenant;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Services\Storage\TenantStorage;
use App\Support\Pwa\PwaManifest;
use App\Support\Theme\TenantTheme;
use Closure;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Facades\FilamentColor;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The tenant application (ISMS: POS, inventory, sales, purchasing, etc.).
 * Reachable on any host NOT in config('tenancy.central_domains') — no
 * ->domain() constraint, matching the source app's routes/web.php (see
 * docs/migration-plan.md §1). Registered AFTER CentralPanelProvider in
 * bootstrap/providers.php so the central, domain-bound panel takes priority
 * on its own host — mirrors the source app's "central routes registered
 * first" rule in bootstrap/app.php.
 *
 * Guard: web (App\Models\User, tenant-scoped). IdentifyTenant +
 * ResolveBranchContext bind CurrentContext before any resource query runs.
 */
class TenantPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            // Path tenancy: the {workspace} route parameter carries the tenant
            // slug on EVERY panel route (resources, pages, auth, password
            // reset). Filament's route prefix accepts a parameter as a plain
            // string; `URL::defaults(['workspace' => ...])` (IdentifyTenant)
            // back-fills it for URL generation (docs/path-based-tenancy-plan.md
            // Levers 1 + 2).
            ->path(config('tenancy.routing') === 'path' ? '{workspace}/app' : 'app')
            ->authGuard('web')
            ->login(Login::class)
            ->profile(EditProfile::class, isSimple: false)
            // The bell in the top bar. Managers are sent a notification here
            // when a till sale cannot be posted (QueuedSaleAlert) — the only way
            // they hear about it without opening Sale Sync Issues to look.
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->passwordReset()
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
                EmailOtpAuthentication::make(),
            ])
            ->bootUsing(static::registerThemeColors())
            // Resolved lazily at render time, so IdentifyTenant has already bound
            // CurrentContext by the time this closure runs. The invoice "Business
            // name" overrides the system default whenever the landlord set it —
            // the app name (explicit branding) still wins over it, then the
            // platform default is the last resort.
            ->brandName(fn (): string => static::brandName())
            // The uploaded logo was previously stored and previewed but never
            // rendered: with no brandLogo, Filament falls through to printing the
            // brand NAME as text in the sidebar header, topbar and above the
            // sign-in card. A tenant who uploaded a mark never saw it in their own
            // app. Null keeps the text fallback for tenants who have no logo. The
            // invoice business logo is the fallback mark when only that was
            // uploaded, so the tenant's own logo shows wherever branding renders.
            ->brandLogo(fn (): ?string => static::brandLogo())
            ->brandLogoHeight('1.75rem')
            ->favicon(fn (): string => asset('images/vellix-point-logo.png'))
            ->sidebarCollapsibleOnDesktop()
            ->sidebarFullyCollapsibleOnDesktop()
            // The topbar record-search box searched across resources, didn't
            // work reliably, and wasn't needed here — replaced below by a
            // menu-label search in the sidebar itself.
            ->globalSearch(false)
            // Sidebar group order, most-used first. Must stay in lockstep with
            // Database\Seeders\Menu\MenuDefinition section order — the same
            // hierarchy the permission matrix renders from.
            ->navigationGroups([
                'Point of Sale',
                'Sales',
                'Master Data',
                'HRIS',
                'Inventory',
                'Purchasing',
                'Cheque Writer',
                'Reports',
                'Analysis',
                'Promotions & Loyalty',
                'Administration',
            ])
            ->viteTheme('resources/css/filament/app/theme.css')
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): HtmlString => static::themeHeadHtml())
            // Installable app (docs/pwa.md): the workspace's own manifest,
            // service worker, install button (top bar and sign-in page) and
            // offline notice. The login page carries it too, so a shop can
            // install its workspace before anyone signs in.
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): ?View => PwaManifest::enabled() ? view('filament.partials.pwa-head') : null)
            ->renderHook(PanelsRenderHook::BODY_END, fn (): ?View => PwaManifest::enabled() ? view('filament.partials.pwa-script', ['tillOutbox' => static::carriesPosOutbox()]) : null)
            ->renderHook(PanelsRenderHook::TOPBAR_END, fn (): ?View => PwaManifest::enabled() ? view('filament.partials.pwa-install-button', ['placement' => 'topbar']) : null)
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): ?View => PwaManifest::enabled() ? view('filament.partials.pwa-install-button', ['placement' => 'login']) : null)
            ->renderHook(PanelsRenderHook::TOPBAR_LOGO_BEFORE, fn (): View => view('filament.partials.sidebar-collapse-toggle'))
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn (): View => view('filament.partials.sidebar-nav-search'))
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_END, fn (): HtmlString => new HtmlString('<script>
                document.addEventListener("DOMContentLoaded", function() {
                    const observer = new MutationObserver(function(mutations) {
                        mutations.forEach(function(mutation) {
                            mutation.addedNodes.forEach(function(node) {
                                if (node.nodeType === 1) {
                                    const links = node.querySelectorAll?.("a") || [];
                                    links.forEach(function(link) {
                                        if (link.textContent?.trim() === "Till Details") {
                                            link.closest(".fi-nav-item")?.remove();
                                        }
                                    });
                                }
                            });
                        });
                    });
                    observer.observe(document.body, { childList: true, subtree: true });
                });
            </script>'))
            ->renderHook(PanelsRenderHook::TOPBAR_BEFORE, fn (): ?View => static::renderImpersonationBanner())
            // Rendered inside .fi-topbar-end just before the user menu, so the
            // right side reads: clock, profile.
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_AFTER, fn (): View => view('filament.partials.clock'))
            ->renderHook(PanelsRenderHook::TOPBAR_END, fn (): ?View => static::renderBranchSwitcher())
            // Sales order pages: which till this device is connected to (or
            // that none is). Every payment on an order needs it, and cash
            // goes into its drawer — see SalesOrderService::createPayment().
            // The create terminal draws its own copy inside the order panel.
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                fn (): View => view('filament.partials.sales-order-till-banner', [
                    'status' => app(PosSessionService::class)->deviceTillStatus(),
                    'posUrl' => Pos::getUrl(),
                ]),
                scopes: [ListSalesOrders::class, ViewSalesOrder::class, EditSalesOrder::class],
            )
            ->renderHook(PanelsRenderHook::FOOTER, fn (): View => view('filament.partials.copyright-footer', [
                'company' => 'Vellix Global',
                'year' => now()->format('Y'),
            ]))
            ->renderHook(PanelsRenderHook::BODY_END, fn (): ?View => static::renderDeviceTokenScript())
            // Prevents the browser's native number-input behavior where
            // scrolling the mouse wheel over a focused <input type="number">
            // silently increments/decrements its value. Blurs the input on
            // wheel (capture phase, before the browser applies the delta) and
            // leaves the event uncancelled so the page still scrolls normally.
            ->renderHook(PanelsRenderHook::BODY_END, fn (): HtmlString => static::numberInputWheelGuardScript())
            // Page-wide USB barcode-scanner capture — a scan reaches
            // window.VellixScan's registered handlers no matter what has
            // focus. Rendered on every tenant page so a scanner works the
            // instant a surface registers with it; inert until one does.
            // Not on the central panel — Master Control has no scanning
            // surface.
            ->renderHook(PanelsRenderHook::BODY_END, fn (): View => view('filament.partials.scan-capture-script'))
            // Scan-to-select for every Filament searchable dropdown outside
            // the two terminals — Returns, GRNs, purchase orders, stock
            // moves. A scan into an open product/invoice picker resolves and
            // selects itself instead of leaving the operator a row to click,
            // and says so when nothing (or more than one thing) matches.
            // Registers with VellixScan above, so it must render after it.
            ->renderHook(PanelsRenderHook::BODY_END, fn (): View => view('filament.partials.scan-select-script'))
            // window.VellixCatalog: the shared search index, filter and render
            // cap the three product pickers (POS terminal, Sales Order create
            // terminal, Sales Order edit grid) run on, so they cannot drift
            // apart. Inert until a picker calls it.
            ->renderHook(PanelsRenderHook::BODY_END, fn (): View => view('filament.partials.catalog-search-script'))
            // window.VellixUnlisted: the "unlisted item" builder's arithmetic —
            // the default "Other N" naming and the solve-for-the-missing-number
            // maths behind quantity / unit price / discount / net. Shared by
            // the same three surfaces as VellixCatalog so a line typed at the
            // till and a line typed on an order add up identically. Inert until
            // a builder calls it.
            ->renderHook(PanelsRenderHook::BODY_END, fn (): View => view('filament.partials.unlisted-item-script'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.partials.return-document-script'), scopes: [
                CreateReturn::class,
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.partials.grn-editor-script'), scopes: [
                CreateGrn::class,
                EditGrn::class,
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.partials.quotation-editor-script'), scopes: [
                CreateQuotation::class,
                EditQuotation::class,
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.partials.stock-transfer-editor-script'), scopes: [
                CreateStockTransfer::class,
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.partials.legacy-invoice-editor-script'), scopes: [
                CreateLegacyInvoice::class,
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.partials.cheque-writer-script'), scopes: [
                WriteCheque::class,
            ])
            // window.VellixDraft / vellixFormDraft: keeps unsaved work — the POS
            // and Sales Order carts, a half-entered GRN — in localStorage so a
            // refresh, crash or stray navigation does not throw it away. Also
            // where a saved form asks the next page to delete its draft (see
            // App\Support\DraftKey). Inert until a surface calls it.
            ->renderHook(PanelsRenderHook::BODY_END, fn (): View => view('filament.partials.draft-storage-script'))
            // window.VellixOutbox: the till sales rung up instantly that are
            // still only on this device, sent to the server in the background
            // until it confirms it holds them — plus the list, the sign-out /
            // close-tab guards and the backup tools. Sellers only (see
            // carriesPosOutbox()).
            ->renderHook(PanelsRenderHook::BODY_END, fn (): ?View => static::renderPosOutbox())
            ->renderHook(PanelsRenderHook::SCRIPTS_BEFORE, fn (): ?View => view('filament.partials.sales-analysis-charts-script'))
            ->renderHook(PanelsRenderHook::SCRIPTS_BEFORE, fn (): ?View => view('filament.partials.product-movement-charts-script'))
            ->renderHook(PanelsRenderHook::SCRIPTS_BEFORE, fn (): ?View => view('filament.partials.outstanding-charts-script'))
            ->renderHook(PanelsRenderHook::TOPBAR_END, fn (): ?View => static::renderPosOutboxBadge())
            ->renderHook(PanelsRenderHook::HEAD_START, fn (): HtmlString => new HtmlString('<style>.native-styled-export-btn{display:inline-flex!important;flex-direction:row!important;align-items:center;justify-content:center;gap:.5rem!important;width:auto!important;height:2.5rem!important;min-width:0;padding:0 1rem!important;border-radius:.5rem!important;font-size:.875rem;font-weight:500;line-height:1;white-space:nowrap;cursor:pointer;transition:all .2s;background:rgba(59,130,246,.12)!important;border:1px solid rgba(59,130,246,.35)!important;color:#60a5fa!important}.native-styled-export-btn:hover{background:rgba(59,130,246,.24)!important}.native-styled-export-btn svg{width:1.25rem!important;height:1.25rem!important;flex-shrink:0;margin:0!important;order:-1}</style>'))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
                ReturnBox::class,
            ])
            ->widgets([
                AccountBannerWidget::class,
                ClockWidget::class,
                IsmsStatsOverview::class,
                SalesAnalysisDashboardWidget::class,
                ProductMovementDashboardWidget::class,
                OutstandingDashboardWidget::class,
                LowStockWidget::class,
                ExpiringStockWidget::class,
            ])
            ->spa()
            ->unsavedChangesAlerts(false)
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                IdentifyTenant::class,
                ResolveBranchContext::class,
                RedirectToAccessibleHome::class,
                CheckActiveUser::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /**
     * Hand Filament the tenant's brand and neutral shade ramps.
     *
     * The timing here is the whole point, and it is why ->colors() cannot be used
     * for this. Panel::boot() calls FilamentColor::register($this->getColors()),
     * and Panel::getColors() evaluates its closures EAGERLY — but boot() is driven
     * by the SetUpPanel middleware, which HasMiddleware places first in the stack,
     * ahead of this panel's own IdentifyTenant. So anything read through ->colors()
     * sees a null tenant and silently themes every tenant identically. That is one
     * of the two reasons saving a preset appeared to do nothing.
     *
     * Registering a Closure instead defers evaluation to ColorManager::getColors(),
     * which nothing calls until render — component colour maps and
     * AssetManager::renderStyles() — by which point the tenant is bound.
     *
     * Two ordering details this relies on:
     *
     *  - bootUsing() callbacks run at the END of Panel::boot(), after the panel's
     *    own colour registration, and ColorManager overwrites per name. So these
     *    ramps win even though nothing else registers `primary` or `gray` now.
     *  - boot() runs only for the panel handling the request, so Master Control
     *    keeps its own palette rather than inheriting a tenant's.
     */
    protected static function registerThemeColors(): Closure
    {
        return static function (): void {
            FilamentColor::register(fn (): array => static::currentTheme()->filamentColors());
        };
    }

    /**
     * The current request's tenant, resolved through the theme engine
     * (App\Support\Theme\ThemePresets/ThemePalette/ThemeFonts) built for the
     * Central "Theme" tab live preview — this is the single place that
     * applies it to the real, rendered tenant app instead of leaving it
     * dormant. Falls back to the default preset for central/CLI/no-tenant
     * contexts (no different from any other tenant reading a stale/unset key).
     */
    public static function currentTheme(): TenantTheme
    {
        return TenantTheme::fromSettings(static::currentTenantSettings());
    }

    /**
     * Nested {branding, invoice, locale, theme, pos} settings for the
     * current tenant, cached under the same key EditTenant already invalidates
     * via Tenant::flushEntitlementCache() on every settings save.
     *
     * On a universal (non-tenant) host — e.g. the platform's own bare domain —
     * the tenant is resolved from the `slug` / `tenant` query parameter before
     * authentication, so the login page can brand itself with the workspace the
     * visitor is signing into instead of the platform default.
     *
     * @return array<string, mixed>
     */
    protected static function currentTenantSettings(): array
    {
        $tenant = static::resolveBrandingTenant();

        if ($tenant === null) {
            return [];
        }

        return Cache::remember(
            Tenant::settingsCacheKey($tenant->id),
            now()->addHour(),
            fn (): array => $tenant->settingsRow?->toNestedArray() ?? [],
        );
    }

    /**
     * The tenant whose branding this request should show: the subdomain-bound
     * tenant (normal case, set by IdentifyTenant), or — on a universal host
     * where no tenant is bound yet — the tenant named by the `slug` (or
     * `tenant`) query parameter, e.g. `/app/login?slug=acme`.
     */
    protected static function resolveBrandingTenant(): ?Tenant
    {
        return app(CurrentContext::class)->brandingTenant();
    }

    /**
     * The display name for the tenant panel chrome: branding "App name",
     * falling back to the invoice "Business name", then the platform default.
     */
    public static function brandName(): string
    {
        $branding = static::currentBranding();

        return trim((string) ($branding['app_name'] ?? '')) !== ''
            ? $branding['app_name']
            : (trim((string) ($branding['business_name'] ?? '')) !== ''
                ? $branding['business_name']
                : (string) config('app.name'));
    }

    /**
     * The logo URL for the tenant panel chrome, or null for the text fallback.
     */
    public static function brandLogo(): ?string
    {
        $branding = static::currentBranding();

        return trim((string) ($branding['logo_url'] ?? '')) !== ''
            ? $branding['logo_url']
            : (trim((string) ($branding['business_logo'] ?? '')) !== ''
                ? $branding['business_logo']
                : null);
    }

    /**
     * The current tenant's {app_name, business_name, logo_url, business_logo} —
     * set on the Master Control "Branding" / "Invoice" tabs (EditTenant) and
     * uploaded via the same TenantStorage pipeline as every other tenant file.
     * The invoice "Business name" is the branding override when no explicit app
     * name was set, and the invoice business logo is the fallback mark when no
     * branding logo was uploaded — so a tenant that only ever filled in its
     * business identity still sees its own name/logo, never the system default.
     * Falls back to the platform default logo/name (via ?: in the panel config)
     * when the tenant has set neither.
     *
     * @return array{app_name: ?string, business_name: ?string, logo_url: ?string, business_logo: ?string}
     */
    protected static function currentBranding(): array
    {
        $settings = static::currentTenantSettings();
        $branding = $settings['branding'] ?? [];
        $invoice = $settings['invoice'] ?? [];

        return [
            'app_name' => $branding['app_name'] ?? null,
            'business_name' => $invoice['business_name'] ?? null,
            // Stored as a path on the tenant's storage source (older rows hold an
            // already-resolved URL, which resolveUrl() passes through), so the
            // mark follows the tenant when it is moved between sources.
            'logo_url' => app(TenantStorage::class)->resolveUrl($branding['logo_url'] ?? null),
            'business_logo' => app(TenantStorage::class)->resolveUrl($invoice['business_logo'] ?? null),
        ];
    }

    /**
     * The <style> block (typography + both colour modes) plus a webfont
     * <link>, injected at panels::head.end — included by both the
     * authenticated app shell and the login page's layout, so a preset
     * applies on first paint even on a hard refresh of /login.
     */
    protected static function themeHeadHtml(): HtmlString
    {
        $theme = static::currentTheme();
        $fontLink = $theme->fontUrl();

        return new HtmlString(
            ($fontLink !== null ? '<link rel="stylesheet" href="'.e($fontLink).'">' : '')
            .'<style>'.$theme->css().'</style>'
        );
    }

    /**
     * Red banner + "End impersonation" button, rendered while a central admin
     * session is impersonating a tenant user (see ImpersonationController).
     * The `impersonator` session key is set by consume() and cleared by stop().
     */
    protected static function renderImpersonationBanner(): ?View
    {
        if (! auth('web')->check() || ! session()->has('impersonator')) {
            return null;
        }

        return view('filament.partials.impersonation-banner');
    }

    /**
     * The top-bar operational branch selector, mirroring the source's
     * BranchSwitcher component: rendered only when the current user has access
     * to more than one active branch (single branch → used implicitly, no UI).
     * POSTs to /branch/select, which ResolveBranchContext reads on every
     * subsequent request.
     */
    protected static function renderBranchSwitcher(): ?View
    {
        if (! auth('web')->check()) {
            return null;
        }

        $context = app(CurrentContext::class);
        $branches = $context->branches();

        if ($branches->count() <= 1) {
            return null;
        }

        $selectedId = session('selected_branch_id') ?? request()->query('branch_id');
        $currentName = $branches->firstWhere('id', $selectedId)?->name;

        return view('filament.partials.branch-switcher', [
            'branches' => $branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values()->all(),
            'selectedId' => $selectedId !== null ? (int) $selectedId : null,
            'currentName' => $currentName,
        ]);
    }

    /**
     * Mints/rebinds the Quick PIN "trusted device" token, mirroring
     * leolanka-inertia's useDeviceToken() hook. Server-side skip on
     * impersonation (ImpersonationController::consume() sets the
     * `impersonator` session key) instead of the source's client-side
     * check — same rule, enforced earlier.
     */
    protected static function renderDeviceTokenScript(): ?View
    {
        if (! auth('web')->check() || session()->has('impersonator')) {
            return null;
        }

        return view('filament.partials.device-token-script', [
            'userId' => auth('web')->id(),
            'hasPin' => auth('web')->user()?->canUseQuickLogin() ?? false,
        ]);
    }

    /**
     * Whether this session should carry the till outbox: the user can ring up
     * sales. That includes a landlord signed in from Master Control — their
     * sales are kept on their own computer under the tenant user they are
     * signed in as, and sync the same way.
     */
    protected static function carriesPosOutbox(): bool
    {
        if (! auth('web')->check()) {
            return false;
        }

        $user = auth('web')->user();

        return (bool) ($user?->hasPermissionTo('pos.access') && $user->hasPermissionTo('pos.checkout'));
    }

    /**
     * The till's outbox: instant sales waiting on this device to reach the
     * server, their sync engine, and the list a cashier can open. On every
     * tenant page for a seller, because a sale rung up on the POS keeps syncing
     * — and must stay visible, printable and backed up — on whatever page the
     * cashier goes to next.
     */
    protected static function renderPosOutbox(): ?View
    {
        return static::carriesPosOutbox() ? view('filament.partials.pos-outbox-script') : null;
    }

    /** The "⚠ N pending sync" badge for the top bar — hidden while nothing is waiting. */
    protected static function renderPosOutboxBadge(): ?View
    {
        return static::carriesPosOutbox() ? view('filament.partials.pos-outbox-badge') : null;
    }

    /**
     * Guards every <input type="number"> in the panel against the browser's
     * native "scroll wheel over a focused number input silently changes its
     * value" behavior. Listens on `wheel` in the CAPTURE phase (before the
     * browser applies the increment/decrement) and blurs the input instead of
     * calling preventDefault(), so the page keeps scrolling normally — only
     * the accidental value change is suppressed. A module-level guard flag
     * keeps the listener idempotent if this hook is ever rendered more than
     * once on the same page.
     */
    protected static function numberInputWheelGuardScript(): HtmlString
    {
        return new HtmlString(<<<'HTML'
            <script>
                (() => {
                    if (window.__vellixNumberInputWheelGuard) {
                        return;
                    }

                    window.__vellixNumberInputWheelGuard = true;

                    document.addEventListener(
                        'wheel',
                        (event) => {
                            const input = event.target;

                            if (
                                input instanceof HTMLInputElement &&
                                input.type === 'number' &&
                                document.activeElement === input
                            ) {
                                /*
                                 * Remove focus before the browser performs the
                                 * number-input wheel increment/decrement.
                                 *
                                 * The wheel event is NOT cancelled, so the page
                                 * continues scrolling normally.
                                 */
                                input.blur();
                            }
                        },
                        {
                            capture: true,
                            passive: true,
                        }
                    );
                })();
            </script>
        HTML);
    }
}
