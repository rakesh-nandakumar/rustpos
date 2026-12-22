# Installable app (PWA)

Both panels can be installed as an app on a phone, tablet or computer. Once
installed, the app opens from the home screen or app list in its own
full-screen window, without the browser's address bar. You can also wrap it as
an Android app for Google Play, or as an iOS app.

## What each workspace gets

Every tenant workspace is installed as a separate app, branded for that shop:

| | Source |
|---|---|
| Name | Branding **App name**, then invoice **Business name**, then `APP_NAME` |
| Home-screen label | The name, or its first word if it is over 12 characters |
| Theme colour | The theme preset's primary colour (shade 600, converted to hex) |
| Icon | Drawn from the branding logo (or invoice logo) on a white tile; the platform icon if neither is set |
| Opens at | `/<workspace>/app` |
| Scope | `/<workspace>/`, so print pages stay inside the app |
| Shortcuts | POS Terminal and Dashboard (long-press the app icon) |

Master Control installs as its own app, called "Master Control", which opens
at `/admin`.

In subdomain mode, the tenant app opens at `/app` and its scope is the
tenant's host.

## How staff install it

- **Android (Chrome, Edge, Samsung Internet), Windows, macOS, ChromeOS
  (Chrome or Edge):** click **Install app** in the top bar, or **Install
  this app on your device** under the sign-in form. The browser's own install
  menu also works.
- **iPhone and iPad:** tap **Install app**. A short guide explains how to use
  **Share → Add to Home Screen**, because iOS has no install prompt that a
  website can show.

The button appears only where installing is possible. It is hidden inside the
installed app.

## Offline behaviour

The service worker (`public/sw.js`) caches static assets so the app opens
quickly: the Vite build, Filament and Livewire scripts, fonts, images and
icons. **It never caches pages.** Every panel page is specific to one user
and carries a CSRF token and a Livewire snapshot, so it must not be replayed
from a cache.

When the connection drops:

- A small "You're offline" notice appears at the top of the page.
- If you navigate while offline, you see `public/offline.html`. It reloads by
  itself when the connection returns.
- Sales rung up at the till are still safe. The POS outbox keeps them on the
  device and syncs them when the connection is back. That outbox works the
  same with or without the service worker.

## Files

| File | Purpose |
|---|---|
| `config/pwa.php` | Master switch, colours, description, Android app links |
| `app/Support/Pwa/PwaManifest.php` | Builds the manifest and `<head>` values for the current workspace or Master Control |
| `app/Support/Pwa/PwaIcons.php` | Draws square icons from any logo (GD) |
| `app/Http/Controllers/PwaController.php` | Manifest, icon and `assetlinks.json` endpoints |
| `app/Console/Commands/GeneratePwaIcons.php` | `php artisan pwa:icons` |
| `public/sw.js`, `public/offline.html` | Service worker and offline page |
| `public/images/pwa/*`, `public/apple-touch-icon.png` | Platform icons (committed) |
| `resources/views/filament/partials/pwa-*.blade.php` | Head tags, install script and install button |

### Routes

All of these are public, because browsers fetch manifests and icons without
cookies.

| URL (path mode) | Name |
|---|---|
| `/<workspace>/manifest.webmanifest` | `pwa.manifest` |
| `/<workspace>/app-icon/{icon\|maskable}-{96\|180\|192\|512}.png` | `pwa.icon` |
| `/admin/manifest.webmanifest` | `filament.central.pwa.manifest` |
| `/.well-known/assetlinks.json` | `pwa.assetlinks` |

In subdomain mode, `/manifest.webmanifest` serves every host and answers for
whichever tenant the host resolves to.

## Requirements and deployment

- **HTTPS is required.** Browsers register service workers only on secure
  origins. `localhost` is exempt during development.
- `public/sw.js` must be served from the site root, so its scope covers every
  workspace. Do not put it behind a CDN path prefix.
- **GD (optional).** Drawing a tenant's icon from its logo needs the PHP `gd`
  extension. Without GD, every workspace uses the platform icon, and nothing
  breaks. Rendered icons are cached in `storage/app/pwa-icons/` and
  re-rendered when the logo changes. SVG logos always use the platform icon.
- **Changing `sw.js` caching rules:** bump `VERSION` at the top of the file.
  Old caches are deleted when the new worker activates. Updated assets do not
  need a bump: their URLs are hashed or versioned.
- **Turning the feature off:** set `PWA_ENABLED=false`. This removes the
  manifest link, service-worker registration and install button from every
  page. The routes keep answering, so apps that are already installed keep
  working.

### Regenerating the platform icons

```bash
php artisan pwa:icons                       # the "V" mark from public/images/vellix-point-logo.png
php artisan pwa:icons --source=path/to/mark.png --crop=
php -d extension=gd artisan pwa:icons       # if gd is not enabled in php.ini
```

Use a square source of at least 512 px for crisp icons. The current mark is
cut from a 325 px-tall logo, so the 512 px icon is upscaled.

## Publishing to the app stores

The PWA is what goes into each store. The store package is a thin wrapper
around the live site, so app updates ship with every web deploy. You do not
need to resubmit to the store for each change.

### Google Play (Trusted Web Activity)

1. Pick the URL the app opens: one workspace
   (`https://<domain>/<workspace>/app`) or Master Control. Each Play listing
   is one start URL. A platform-wide app can start at a workspace's login page.
2. Generate the Android project with [PWABuilder](https://www.pwabuilder.com)
   (enter the URL, then **Package for stores → Android**) or with Bubblewrap:
   `npx @bubblewrap/cli init --manifest=https://<domain>/<workspace>/manifest.webmanifest`.
3. Set the fingerprints in `.env`. Use the SHA-256 fingerprint of the Play App
   Signing key (Play Console → Setup → App signing) **and** of your upload key:

   ```dotenv
   PWA_ANDROID_PACKAGE_NAMES=com.yourcompany.point
   PWA_ANDROID_SHA256_FINGERPRINTS=AB:CD:...,12:34:...
   ```

   Then run `php artisan config:clear` and check
   `https://<domain>/.well-known/assetlinks.json`. Without this file, Android
   shows a browser bar at the top of the app.
4. Some shared hosts block `/.well-known/` or serve it from disk. If the URL
   does not return the JSON, allow it in the web server, or place the same JSON
   at `public/.well-known/assetlinks.json`.

### Apple App Store

iOS can install the PWA directly from Safari, so a store listing is optional.
To publish one anyway, use PWABuilder's **iOS** package. It produces an Xcode
project that wraps the site in a WKWebView. You then build and submit it with
a Mac and an Apple Developer account. Apple reviews apps that are only a
website wrapper more strictly.

### Microsoft Store

Use PWABuilder's **Windows** package. No changes to the site are needed.

## Testing

```bash
php -d extension=gd vendor/bin/pest tests/Feature/Pwa
```

To check installability in a browser, open Chrome DevTools → **Application** →
**Manifest**. Installability errors are listed there, and the **Service
workers** pane shows the registered worker. Lighthouse's PWA checks also run
against any workspace URL.
