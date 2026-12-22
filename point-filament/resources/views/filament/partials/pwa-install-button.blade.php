{{--
    "Install app" — shown only while this browser can actually install the
    workspace (Chrome/Edge/Samsung Internet offered an install prompt) or is on
    iOS, where installing is a manual Share → Add to Home Screen and the button
    explains how. Hidden once installed and inside the installed app itself.
    State comes from window.VellixPwa (pwa-script).

    $placement: 'topbar' (panel top bar) or 'login' (under the sign-in form).
--}}
@php($placement = $placement ?? 'topbar')
<div
    x-data="{
        can: false,
        sync() { this.can = !! (window.VellixPwa && window.VellixPwa.canInstall()) },
    }"
    x-init="sync()"
    x-on:vellix-pwa:changed.window="sync()"
    x-show="can"
    x-cloak
    @class(['flex items-center', 'px-1' => $placement === 'topbar', 'mt-2' => $placement === 'login'])
>
    <button
        type="button"
        x-on:click="window.VellixPwa.install()"
        @class(['vxpwa-install', 'vxpwa-install--topbar' => $placement === 'topbar', 'vxpwa-install--block' => $placement === 'login'])
        title="Install this app on your device"
    >
        <svg fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
        </svg>
        <span class="vxpwa-install-label">{{ $placement === 'login' ? 'Install this app on your device' : 'Install app' }}</span>
    </button>
</div>
