# Point Filament agent instructions

## Project

- This is a Laravel 12 application with Filament 5, Livewire, Tailwind 4, Vite 7, Pest 3, and PHP 8.2+.
- It is a multi-tenant POS, inventory, purchasing, accounting, and reporting application.
- Production supports path tenancy and can use subdomain tenancy as a rollback. Keep both routing modes working unless a task explicitly targets one mode.

## Before changing code

- Read the closest existing implementation and tests before changing a feature.
- Check `docs/` for migration plans or feature-specific behavior before design changes.
- Preserve unrelated worktree changes. This repository may contain dirty files for an in-progress feature.
- Do not run destructive Git commands or revert existing modifications.
- Keep changes scoped to the request. Do not commit secrets, `.env` files, database exports, uploaded media, or generated `public/build` assets.

## Architecture

- Tenant users and the app panel live under `app/Filament/`, `app/Models/`, `app/Services/`, and `routes/web.php`.
- Master Control uses the separate central guard and live under `app/Filament/Central/`, `app/Models/Central/`, and the central Filament panel provider.
- Follow existing Filament resource/page/widget structure: resource files, concern traits, page classes, and service classes rather than putting business logic in Blade or route closures.
- Use `App\Services\...` for reusable business workflows and transactions. Controllers and Filament classes should coordinate requests/UI, not duplicate calculations.
- Reuse existing support classes and concerns before adding new ones, especially pricing, quantity, stock, invoice, document-number, tenancy, and branch helpers.

## Tenant and branch isolation

- Tenant data is isolated by `BelongsToTenant` and `App\Models\Scopes\TenantScope`. Bind a tenant with `CurrentContext::setTenant()` or `runForTenant()`; the console and queue contexts must not silently run tenant queries without context.
- Central/landlord work must use `CurrentContext::markCentral()`, `runWithoutTenant()`, or an explicit tenant context as appropriate. Do not remove tenant scopes or use broad query bypasses without a documented cross-tenant requirement.
- Branch-scoped models use `BranchScoped` and `BranchScope`. Preserve branch selection and all-branch behavior.
- Use `CurrentContext` as the shared source for tenant, central, timezone, branch, and permission context.
- In path routing, tenant URLs contain `{workspace}`. In subdomain routing, tenant identity comes from the host. Do not hard-code one routing mode into URL or middleware changes.
- Livewire/AJAX requests can require persistent tenant middleware; follow `IdentifyTenant` and `AppServiceProvider` patterns when altering it.
- Tenant sessions must not cross workspaces. Preserve authentication and session-severance checks.

## Authorization

- Tenant permissions are enforced through resource/page authorization, policies, middleware, and existing Filament action configuration.
- Reuse `HasModulePermissions`, resource `can*()` methods, permission concerns, and named permission values. Do not add authorization only as UI visibility.
- Central panel access uses the separate `central` guard and `EnsureCentralAdmin`. It is not tenant RBAC.
- Keep full-admin and branch-access behavior consistent. Tenant full admins are still tenant-scoped.

## Database and migrations

- Use Laravel migrations and seeders for schema/data changes. Add indexes for meaningful query paths and avoid changing existing migration files that have already shipped.
- Preserve transaction boundaries and idempotency for financial, inventory, POS, and tenant-transfer operations.
- Snapshot source-of-truth values where later edits or history must remain stable.
- Be careful with decimal values and money rounding. Reuse the project's quantity/money/pricing services and existing decimal conventions.
- Use `Model::withoutGlobalScope(...)` or context opt-ins only where cross-tenant or cross-branch behavior is deliberate and tested.

## Laravel and Filament conventions

- Follow PSR-12/PHP formatting. Run Laravel Pint on changed PHP files.
- Prefer typed method arguments and return types for new or modified PHP code.
- Use Pest feature/unit patterns already in `tests/`.
- Filament resources belong in `app/Filament/Resources/`, with create/list/edit/view pages under their resource `Pages/` directory.
- Central and tenant panels have separate providers and route names. Preserve `filament.app.*` and `filament.central.*` naming where relevant.
- Do not bypass Filament authorization by adding raw routes unless there is an existing bare-document or print/export requirement.
- Keep server-side validation/calculation authoritative. UI previews and deferred Alpine/Livewire state must match PHP behavior.

## Testing

- Feature tests run in tenant context by default. `testTenant()` is called before Feature tests by `tests/Pest.php`.
- Use `testTenant()`, `currentTestTenant()`, `asCentral()`, `tenantUrl()`, `fullAdmin()`, `userWithPermissions()`, `testBranch()`, and `openTestTill()` instead of recreating common setup.
- Use `Livewire::test(...)` for Filament/Livewire pages. Set Filament's current panel and seed required menu/permission/lookups when tests depend on them.
- Run the smallest relevant test file first, then nearby suites:
  - `php artisan test --compact tests/Feature/Path/ToTest.php`
  - `php artisan test --compact tests/Feature/Filament tests/Feature/Pos`
  - `composer test`
- The full suite can be slow. Use focused tests for iteration.
- Add tests for behavior changes, tenant/branch isolation, authorization, and edge cases. Do not add tests that merely restate implementation details.

## Validation commands

Run from the repository root on Windows:

```powershell
php artisan test --compact tests/Feature/Path/ToTest.php
php vendor/bin/pint --dirty
npm.cmd run build
```

- Use `php vendor/bin/pint --dirty --test` to check formatting without changing files.
- For the Vite build in restricted Windows shells, use `npm.cmd run build -- --configLoader runner` if the normal build reports an esbuild config-directory lookup issue.
- Run migrations with `php artisan migrate --force` only where the task requires database schema changes.
- Clear relevant Laravel caches after route or config changes when local behavior depends on stale caches.

## Frontend

- Shared frontend sources are in `resources/css/` and `resources/js/`; Blade templates are in `resources/views/`.
- Build with Vite/NPM, not direct edits to `public/build/`.
- Preserve browser behavior for POS, barcode scanning, print layouts, thermal receipts, and customer display.
- Avoid adding new dependencies unless an existing package cannot satisfy the requirement.

## Deployment

- `.github/workflows/deploy-demo.yml` deploys the `development` branch to the demo environment. Production migration and data work must remain compatible with cPanel deployments.
- The deployment can include or skip `vendor/` based on `composer.lock`, so dependency and vendor-sensitive changes must be intentional.
- Deployment performs the build outside the application host and extracts it remotely. Do not assume shell access or Linux-only paths on the server.
- Use `php artisan migrate --force` and any required menu/resync commands in deployment plans. Confirm routes/config caches are handled safely if tenancy routing changes.

## Documentation

- Update directly related documentation in `docs/` when changing established workflows or deployment/validation behavior.
- Prefer existing domain terms from the codebase (tenant/workspace, Master Control, branch, till, GRN, POS, sales order, invoice).
