<?php

use App\Http\Controllers\Auth\DeviceTokenController;
use App\Http\Controllers\Auth\PinLoginController;
use App\Http\Controllers\BarcodeController;
use App\Http\Controllers\BarcodeLabelPrintController;
use App\Http\Controllers\BranchContextController;
use App\Http\Controllers\CancelledCartController;
use App\Http\Controllers\Central\CustomInvoiceTemplateLayoutController;
use App\Http\Controllers\Central\ImpersonationController as CentralImpersonationController;
use App\Http\Controllers\Central\TenantDataBackupController;
use App\Http\Controllers\Central\TenantDatabaseController;
use App\Http\Controllers\ChequePrintController;
use App\Http\Controllers\GrnBarcodePrintController;
use App\Http\Controllers\GrnPrintController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\InvoicePrintController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\PosSaleSyncController;
use App\Http\Controllers\PosUpdatesController;
use App\Http\Controllers\ProductBarcodePrintController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\QuotationPrintController;
use App\Http\Controllers\RepairPrintController;
use App\Http\Controllers\ReturnPrintController;
use App\Http\Controllers\TillSessionPrintController;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\CheckActiveUser;
use App\Http\Middleware\EnsureCentralAdmin;
use App\Services\CurrentContext;
use App\Services\PosSettings;
use App\Support\Pwa\PwaIcons;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

// Site home. In subdomain mode the bare tenant domain redirects to the app
// panel. In path mode the bare domain carries no tenant at all, so it points
// at the master-control panel (see docs/path-based-tenancy-plan.md Phase 2).
Route::get('/', fn (): RedirectResponse => redirect(config('tenancy.routing') === 'path'
    ? '/'.config('tenancy.central_prefix')
    : '/app'))->name('home');

// TEMPORARY: the storage:link symlink isn't being followed by Apache on this
// host, so instead this copies the already-uploaded files from
// storage/app/public into a REAL public/storage directory. Visit once,
// confirm the message, then:
//   1. Add FILESYSTEM_PUBLIC_DISK_IS_PUBLIC_PATH=true to the server .env
//      (so future uploads write straight into public/storage too).
//   2. DELETE this route block and the File import.

// Browser-triggered maintenance ops (see MaintenanceController) for hosts
// without shell access. These run global, cross-tenant commands (a schema
// migration, a menu/permission resync) — landlord-only, same guard as the
// impersonation-launch route below, not a tenant's `full_admin` role.
Route::prefix('migrate')->middleware(['auth:central', 'central'])->name('maintenance.')->group(function () {
    Route::get('/', [MaintenanceController::class, 'migrate'])->name('migrate');
    Route::get('menu', [MaintenanceController::class, 'syncMenu'])->name('menu');

    // To unblock wasana: deploy this fix, then (logged in as a landlord admin)
    // hit /migrate/documents-resync. Under the already-reserved "migrate"
    // slug so it resolves even where a bare top-level segment like "/clear"
    // would 404 as an unknown tenant workspace (see reserved_slugs in
    // config/tenancy.php) — and it's landlord-authenticated, unlike /clear.
    Route::get('documents-resync', [MaintenanceController::class, 'resyncDocuments'])->name('documents-resync');

    // One tenant's data migrations (database/migrations/tenant_data/<tenant>),
    // which /migrate leaves alone: /migrate/tenant lists the folders,
    // /migrate/tenant/crystal runs Crystal's, ?status=1 shows ran/pending,
    // ?pretend=1 shows the SQL. Same as `php artisan migrate:tenant`.
    Route::get('tenant', [MaintenanceController::class, 'tenantMigrations'])->name('tenant');
    Route::get('tenant/{tenant}', [MaintenanceController::class, 'migrateTenant'])
        ->where('tenant', '[A-Za-z0-9 _.\-]+')
        ->name('tenant.migrate');
});

// php artisan config:clear
// php artisan cache:clear
// php artisan route:clear
// php artisan view:clear
Route::get('/clear', function () {
    Artisan::call('config:clear');
    Artisan::call('cache:clear');
    Artisan::call('route:clear');
    Artisan::call('view:clear');

    return response()->json(['message' => 'Cache cleared successfully.']);
})->name('clear');

// seed
// Route::get('/seed', function () {
//     $exitCode = Artisan::call('db:seed', ['--force' => true]);

//     return response()->json(['message' => 'Seeding completed successfully.', 'exit_code' => $exitCode]);
// })->name('seed');

// Landlord impersonation launch. Named with the `filament.central.`
// prefix so IdentifyTenant's central-host route-name lock (subdomain mode
// only, which only allows Filament-panel-registered central routes through)
// admits this hand-rolled route too — see docs/migration-plan.md §1. In path
// mode the prefix is harmless (no route-name lock applies) and the route
// sits at the root next to the /admin panel, never inside a workspace.
Route::post('tenants/{tenant}/impersonate', [CentralImpersonationController::class, 'start'])
    ->middleware(['auth:central', EnsureCentralAdmin::class])
    ->name('filament.central.tenants.impersonate');

// Backup file of a Master Control data purge (TenantResource → Data →
// History). Under the central prefix in path mode — IdentifyTenant reads any
// other first segment as a workspace slug — and named with the
// `filament.central.` prefix for the subdomain-mode route-name lock.
Route::prefix(config('tenancy.routing') === 'path' ? config('tenancy.central_prefix') : '')
    ->middleware(['auth:central', EnsureCentralAdmin::class])
    ->group(function () {
        Route::get('database-backups/{backup}/download', [TenantDatabaseController::class, 'download'])
            ->name('filament.central.database-backups.download');
        Route::get('tenants/{tenant}/data-backups/{purge}/download', [TenantDataBackupController::class, 'download'])
            ->name('filament.central.tenants.data-backup.download');

        // Custom invoice template layout (drag-and-drop designer) save + preview.
        Route::post('custom-invoice-templates/{template}/layout', [CustomInvoiceTemplateLayoutController::class, 'update'])
            ->name('custom-invoice-templates.update-layout');
        Route::get('custom-invoice-templates/{template}/preview', [CustomInvoiceTemplateLayoutController::class, 'preview'])
            ->name('custom-invoice-templates.preview');
    });

// Installable app (PWA) — see docs/pwa.md. Public on purpose: browsers fetch
// manifests and icons without cookies, and Google's verifier fetches
// assetlinks.json for the Android (Trusted Web Activity) build.
//
// assetlinks.json skips the `web` group: it is a static JSON document, and in
// path mode IdentifyTenant would read ".well-known" as a workspace slug.
Route::get('.well-known/assetlinks.json', [PwaController::class, 'assetLinks'])
    ->withoutMiddleware('web')
    ->name('pwa.assetlinks');

// Master Control's manifest ("/admin/manifest.webmanifest" in path mode).
// Registered BEFORE the {workspace} group so "admin" is never tried as a
// workspace. In subdomain mode this one route serves every host — the
// controller answers for whichever tenant (or none) IdentifyTenant bound —
// and the `filament.central.` name admits it past the master-control host's
// route-name lock.
Route::get((config('tenancy.routing') === 'path' ? config('tenancy.central_prefix').'/' : '').'manifest.webmanifest', [PwaController::class, 'manifest'])
    ->name('filament.central.pwa.manifest');

// Tenant-scoped routes. In path tenancy every route below carries the
// {workspace} first segment — the SAME parameter IdentifyTenant reads and
// URL::defaults() back-fills (docs/path-based-tenancy-plan.md Levers 1+2).
// Deliberately named "workspace", not "tenant", so it can never collide with
// the model-bound {tenant} of the route above, and so URL defaults can never
// clobber it.
Route::prefix(config('tenancy.routing') === 'path' ? '{workspace}' : '')->group(function () {
    // Landlord impersonation hand-off (token minted on the central panel).
    // Public: the target user is not yet authenticated on this tenant when the
    // link is hit. Under the workspace prefix so the tenant is resolvable from
    // the URL and the token's tenant_id is checked against it.
    // Ported verbatim from App\Http\Controllers\ImpersonationController.
    Route::get('impersonate/{token}', [ImpersonationController::class, 'consume'])
        ->where('token', '[A-Za-z0-9]+')
        ->name('impersonate.consume');

    // Quick PIN device login: deliberately outside both the guest and auth
    // middleware groups (see PinLoginController docblock) — reachable either way.
    Route::post('pin-login', [PinLoginController::class, 'store'])
        ->middleware('throttle:pin-login')
        ->name('pin-login');

    // The workspace's own installable-app manifest and icons (its name, theme
    // colour and logo). In subdomain mode the root-level manifest route above
    // already answers on every tenant host.
    if (config('tenancy.routing') === 'path') {
        Route::get('manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');
    }

    Route::get('app-icon/{variant}-{size}.png', [PwaController::class, 'icon'])
        ->whereIn('variant', PwaIcons::VARIANTS)
        ->whereNumber('size')
        ->name('pwa.icon');

    Route::middleware(['auth:web', CheckActiveUser::class])->group(function () {
        Route::post('impersonate/stop', [ImpersonationController::class, 'stop'])->name('impersonate.stop');

        // Invoice print. A bare document in its own tab rather than a Filament page,
        // because the print needs its own @page size and no chrome. Both stocks come
        // off the same blades the Master Control preview uses, so preview == print.
        // Permission (isms_invoices.view + the reps-see-their-own rule) is enforced
        // in the controller through InvoiceResource::canView().
        Route::get('invoices/{invoice}/print/{paper?}', InvoicePrintController::class)
            ->whereIn('paper', InvoicePrintController::PAPERS)
            ->name('invoices.print');

        Route::get('repairs/{repair}/print', RepairPrintController::class)
            ->whereNumber('repair')
            ->name('repairs.print');

        Route::get('quotations/{quotation}/print/{paper?}', QuotationPrintController::class)
            ->whereNumber('quotation')
            ->whereIn('paper', ['a5', 'thermal80'])
            ->name('quotations.print');

        Route::get('returns/{return}/print/{paper?}', ReturnPrintController::class)
            ->whereNumber('return')
            ->whereIn('paper', ReturnPrintController::PAPERS)
            ->name('returns.print');

        // A cheque onto the bank's own leaf, and a test sheet to line the
        // printer up with. Permission is enforced in the controller.
        Route::get('cheques/{cheque}/print', [ChequePrintController::class, 'cheque'])
            ->whereNumber('cheque')
            ->name('cheques.print');
        Route::get('cheque-accounts/{account}/test-print', [ChequePrintController::class, 'test'])
            ->whereNumber('account')
            ->name('cheques.test-print');

        Route::get('grns/{grn}/print/{paper?}', GrnPrintController::class)
            ->whereNumber('grn')
            ->whereIn('paper', GrnPrintController::PAPERS)
            ->name('grns.print');

        Route::get('grns/{grn}/barcode/print', GrnBarcodePrintController::class)
            ->whereNumber('grn')
            ->name('grns.barcode.print');

        // Till History printouts: one session's 80mm Z-report or A4 activity
        // report as a bare print page, and the A4 report as a PDF download.
        // Visibility and `pos_cash_movements.access` are enforced in the
        // controller through TillSessionResource.
        Route::get('till-sessions/{session}/print/{paper?}', [TillSessionPrintController::class, 'print'])
            ->whereNumber('session')
            ->whereIn('paper', TillSessionPrintController::PAPERS)
            ->name('till-sessions.print');
        Route::get('till-sessions/{session}/pdf', [TillSessionPrintController::class, 'pdf'])
            ->whereNumber('session')
            ->name('till-sessions.pdf');

        // Product barcode images. Hot-linked by the Products table thumbnails and
        // the "View Barcode" modal, and ?download=1 serves the PNG as an attachment.
        // The product (tenant-scoped via model binding) decides the value: its own
        // barcode, or the auto-generated SKU when no barcode was ever set.
        Route::get('products/{product}/barcode.{format}', [BarcodeController::class, 'show'])
            ->whereIn('format', BarcodeController::FORMATS)
            ->name('barcode.show');

        // Generic barcode generator for any code (receipt numbers, etc.)
        // Public route - barcode rendering is safe as it only shows a visual
        // representation of a code that's already visible on the receipt
        Route::get('barcode/generate', [BarcodeController::class, 'generate'])
            ->withoutMiddleware([Authenticate::class])
            ->name('barcode.generate');

        // The same image for a shop-printed label, off its own code — the one that
        // carries the lot, the serial and the quantity through a scan.
        Route::get('barcode-labels/{barcodeLabel}/barcode.{format}', [BarcodeController::class, 'label'])
            ->whereIn('format', BarcodeController::FORMATS)
            ->name('barcode-labels.image');

        // A run of labels as a bare document with its own @page size, opened in its
        // own tab. `inventory_barcode_labels.print` is enforced in the controller.
        Route::get('barcode-labels/print', BarcodeLabelPrintController::class)
            ->name('barcode-labels.print');

        // Products' own barcodes on that same sheet - same options, same
        // layout, same code behind it; only the labels differ (one per
        // product). `isms_products.access` is enforced in the controller.
        Route::get('products/barcodes/print', ProductBarcodePrintController::class)
            ->name('products.barcodes.print');

        // POS customer-facing second display. A bare, chrome-less document in
        // its own window (the cashier drags it onto the outward monitor and
        // leaves it there), NOT a Filament page: it carries no panel shell, no
        // navigation and no way to reach the rest of the app — a screen the
        // public stares at all day must not be a door into the till.
        //
        // It holds no data of its own and issues no queries: the terminal
        // pushes every figure over a same-origin BroadcastChannel, so this
        // route only decides whether the screen may exist at all (Master
        // Control -> POS -> Customer display) and whether it draws the loyalty
        // keypad. Both are re-read here rather than trusted from the opener.
        Route::get('pos/customer-display', function () {
            abort_unless(Auth::user()?->hasPermissionTo('pos.access') ?? false, 403);

            $pos = app(PosSettings::class);

            abort_unless($pos->customerDisplayEnabled(), 404);

            return response()
                ->view('pos.customer-display', [
                    'businessName' => $pos->businessName(),
                    'numpadEnabled' => $pos->customerDisplayNumpadEnabled(),
                    'mediaUrl' => $pos->customerDisplayMediaUrl(),
                    'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
                ])
                // The lane screen is public-facing furniture: never let a
                // shared browser cache hand yesterday's cart to the next shop.
                ->header('Cache-Control', 'no-store, private');
        })->name('pos.customer-display');

        // The till's catalogue, and what changed since it last asked: an open
        // till asks every few seconds. POST only because what the till already
        // has does not fit a URL; it changes nothing.
        Route::post('pos/updates', PosUpdatesController::class)->name('pos.updates');

        // Where an instant till sale arrives after the terminal has already
        // told the cashier "done". The sale is stored and committed before any
        // attempt to post it, and posting is idempotent on the sale id, so the
        // terminal can call this as often as a choppy connection needs. JSON
        // only; the contract (what lets the terminal forget a sale) is in
        // PosSaleSyncController. Permission is checked in the controller
        // (pos.access + pos.checkout).
        Route::post('pos/sales', PosSaleSyncController::class)
            ->middleware('throttle:120,1')
            ->name('pos.sales.sync');

        // Save cancelled cart for extended close report
        Route::post('pos/cancelled-cart', CancelledCartController::class)
            ->name('pos.cancelled-cart');

        // Mints the Quick PIN "trusted device" token after any full credential login.
        Route::post('device-token', [DeviceTokenController::class, 'store'])->name('device-token.store');

        // Branch context (top-bar selector). Ported verbatim from the source's
        // BranchContextController; ResolveBranchContext reads the session value.
        Route::post('branch/select', [BranchContextController::class, 'select'])->name('branch.select');

    });
});
