{{--
    Installable-app (PWA) head tags, on every page of both panels — the login
    page included, so a shop can install its workspace before anyone signs in.
    The manifest, theme colour and Apple icon are the current workspace's own
    (App\Support\Pwa\PwaManifest). See docs/pwa.md.
--}}
@php($pwa = app(\App\Support\Pwa\PwaManifest::class)->head())
<link rel="manifest" href="{{ $pwa['manifest'] }}">
<meta name="theme-color" content="{{ $pwa['theme_color'] }}">
<meta name="application-name" content="{{ $pwa['name'] }}">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="{{ $pwa['short_name'] }}">
<link rel="apple-touch-icon" href="{{ $pwa['apple_icon'] }}">
{{-- Invoice and receipt numbers are not phone numbers; iOS must not link them. --}}
<meta name="format-detection" content="telephone=no">
<style>
    /* Installed app: no grey flash on every tap, like a native app. */
    @media (display-mode: standalone) {
        html { -webkit-tap-highlight-color: transparent; }
    }

    .vxpwa-install {
        display: inline-flex;
        align-items: center;
        gap: .375rem;
        height: 2.25rem;
        padding: 0 .75rem;
        border-radius: .5rem;
        border: 1px solid var(--gray-200, #e5e7eb);
        background: transparent;
        color: var(--gray-700, #374151);
        font-size: .875rem;
        font-weight: 500;
        white-space: nowrap;
        cursor: pointer;
        transition: background-color .15s;
    }

    .vxpwa-install:hover { background: var(--gray-50, #f9fafb); }
    .dark .vxpwa-install { border-color: var(--gray-700, #374151); color: var(--gray-200, #e5e7eb); }
    .dark .vxpwa-install:hover { background: var(--gray-800, #1f2937); }
    .vxpwa-install svg { width: 1.125rem; height: 1.125rem; flex-shrink: 0; }

    .vxpwa-install--block { width: 100%; justify-content: center; margin-top: .25rem; }

    @media (max-width: 639px) {
        .vxpwa-install--topbar { padding: 0 .5rem; }
        .vxpwa-install--topbar .vxpwa-install-label { display: none; }
    }

    .vxpwa-offline {
        position: fixed;
        left: 50%;
        top: max(.5rem, env(safe-area-inset-top));
        z-index: 60;
        transform: translateX(-50%);
        display: flex;
        align-items: center;
        gap: .5rem;
        max-width: calc(100vw - 2rem);
        padding: .5rem 1rem;
        border-radius: 999px;
        background: #1f2937;
        color: #f9fafb;
        font-size: .8125rem;
        line-height: 1.3;
        box-shadow: 0 8px 24px rgb(0 0 0 / .2);
        pointer-events: none;
    }

    .vxpwa-offline::before {
        content: "";
        width: .5rem;
        height: .5rem;
        flex-shrink: 0;
        border-radius: 999px;
        background: #f59e0b;
    }

    .vxpwa-dialog {
        position: fixed;
        inset: 0;
        z-index: 70;
        display: flex;
        align-items: flex-end;
        justify-content: center;
        padding: 1rem;
        background: rgb(0 0 0 / .45);
    }

    @media (min-width: 640px) { .vxpwa-dialog { align-items: center; } }

    .vxpwa-dialog-card {
        width: 100%;
        max-width: 24rem;
        padding: 1.25rem 1.25rem 1rem;
        border-radius: 1rem;
        background: #fff;
        color: #111827;
        font-size: .9375rem;
        line-height: 1.5;
        box-shadow: 0 20px 40px rgb(0 0 0 / .25);
    }

    .dark .vxpwa-dialog-card { background: #111827; color: #f3f4f6; }
    .vxpwa-dialog-card h2 { margin: 0 0 .75rem; font-size: 1.0625rem; font-weight: 600; }
    .vxpwa-dialog-card ol { margin: 0 0 1rem; padding-left: 1.25rem; list-style: decimal; }
    .vxpwa-dialog-card li { margin: .375rem 0; }
    .vxpwa-dialog-card svg { display: inline-block; width: 1.125rem; height: 1.125rem; vertical-align: -3px; }

    .vxpwa-dialog-card button {
        width: 100%;
        padding: .625rem;
        border: 0;
        border-radius: .5rem;
        background: var(--primary-600, #2563eb);
        color: #fff;
        font-weight: 600;
        cursor: pointer;
    }
</style>
