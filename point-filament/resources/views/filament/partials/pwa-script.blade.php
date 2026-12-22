{{--
    Installable-app runtime, on every page of both panels (see docs/pwa.md):

     - registers the service worker (public/sw.js);
     - window.VellixPwa: whether the app can be installed here, and install(),
       which raises the browser's own install prompt — or, on iOS, which has
       none, a two-step "Share → Add to Home Screen" guide;
     - an "offline" notice while the connection is down ($tillOutbox: mention
       that till sales are safe, on the tenant panel).

    The panels run in SPA mode, which re-executes body scripts on every
    wire:navigate and swaps <body>, so this sets itself up once and recreates
    its notice after each navigation instead of holding element references.
--}}
<script>
    (() => {
        if (window.VellixPwa) {
            window.dispatchEvent(new CustomEvent('vellix-pwa:changed'));

            return;
        }

        const SW_URL = @js(asset('sw.js'));
        const OFFLINE_MESSAGE = @js(($tillOutbox ?? false)
            ? "You're offline. Till sales are kept on this device; other changes need the connection."
            : "You're offline. Changes can't be saved until the connection is back.");
        let deferredPrompt = null;
        let installed = false;

        const isStandalone = () =>
            window.matchMedia('(display-mode: standalone)').matches ||
            window.matchMedia('(display-mode: minimal-ui)').matches ||
            window.navigator.standalone === true;

        // iPadOS reports itself as a Mac; the touch points give it away.
        const isIos = () =>
            /iphone|ipad|ipod/i.test(navigator.userAgent) ||
            (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

        const changed = () => window.dispatchEvent(new CustomEvent('vellix-pwa:changed'));

        const iosGuide = () => {
            document.getElementById('vxpwa-ios')?.remove();

            const shareIcon = '<svg fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 8.25H7.5a2.25 2.25 0 0 0-2.25 2.25v9a2.25 2.25 0 0 0 2.25 2.25h9a2.25 2.25 0 0 0 2.25-2.25v-9a2.25 2.25 0 0 0-2.25-2.25H15m0-3-3-3m0 0-3 3m3-3V15"/></svg>';
            const addIcon = '<svg fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v6m3-3H9m12 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/></svg>';

            const dialog = document.createElement('div');
            dialog.id = 'vxpwa-ios';
            dialog.className = 'vxpwa-dialog';
            dialog.setAttribute('role', 'dialog');
            dialog.setAttribute('aria-modal', 'true');
            dialog.setAttribute('aria-labelledby', 'vxpwa-ios-title');
            dialog.innerHTML =
                '<div class="vxpwa-dialog-card">' +
                '<h2 id="vxpwa-ios-title">Install this app</h2>' +
                '<ol>' +
                '<li>Tap the <strong>Share</strong> button ' + shareIcon + ' in the browser toolbar.</li>' +
                '<li>Choose <strong>Add to Home Screen</strong> ' + addIcon + '.</li>' +
                '<li>Tap <strong>Add</strong>. The app opens from your home screen, full screen.</li>' +
                '</ol>' +
                '<button type="button">Got it</button>' +
                '</div>';

            const close = () => dialog.remove();
            dialog.addEventListener('click', (event) => {
                if (event.target === dialog || event.target.closest('button')) {
                    close();
                }
            });
            document.addEventListener('keydown', function onKey(event) {
                if (event.key === 'Escape') {
                    close();
                    document.removeEventListener('keydown', onKey);
                }
            });

            document.body.appendChild(dialog);
            dialog.querySelector('button').focus();
        };

        window.VellixPwa = {
            isStandalone,

            canInstall() {
                return ! isStandalone() && ! installed && (deferredPrompt !== null || isIos());
            },

            async install() {
                if (deferredPrompt) {
                    const prompt = deferredPrompt;
                    // A prompt can be shown only once; the browser fires a new
                    // beforeinstallprompt if the user dismisses it.
                    deferredPrompt = null;
                    prompt.prompt();

                    const { outcome } = await prompt.userChoice;
                    changed();

                    return outcome;
                }

                if (isIos()) {
                    iosGuide();
                }

                return 'unavailable';
            },
        };

        // Take over the browser's own mini-infobar: the "Install app" button
        // offers it at a moment that suits the user, not mid-sale.
        window.addEventListener('beforeinstallprompt', (event) => {
            event.preventDefault();
            deferredPrompt = event;
            changed();
        });

        window.addEventListener('appinstalled', () => {
            installed = true;
            deferredPrompt = null;
            changed();
        });

        // Service workers need a secure context (https, or localhost in dev).
        if ('serviceWorker' in navigator && window.isSecureContext) {
            const register = () =>
                navigator.serviceWorker.register(SW_URL).catch((error) => console.warn('Service worker registration failed', error));

            document.readyState === 'complete' ? register() : window.addEventListener('load', register, { once: true });
        }

        const renderOffline = () => {
            const existing = document.getElementById('vxpwa-offline');

            if (navigator.onLine) {
                existing?.remove();

                return;
            }

            if (existing) {
                return;
            }

            const notice = document.createElement('div');
            notice.id = 'vxpwa-offline';
            notice.className = 'vxpwa-offline';
            notice.setAttribute('role', 'status');
            notice.textContent = OFFLINE_MESSAGE;
            document.body.appendChild(notice);
        };

        window.addEventListener('online', renderOffline);
        window.addEventListener('offline', renderOffline);
        document.addEventListener('livewire:navigated', () => {
            renderOffline();
            changed();
        });

        renderOffline();

        // Alpine may have initialised the install button before this ran.
        changed();
        document.addEventListener('alpine:initialized', changed, { once: true });
    })();
</script>
