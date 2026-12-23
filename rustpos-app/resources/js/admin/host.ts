/** The browser's side of a screen: requests with the CSRF header, redirects, downloads, scripts. */
import { router } from '@inertiajs/react';
import { setUploader } from './runtime/alpine';
import type { Host } from './runtime/store';
import type { Json } from './types';

/** The token for a form that posts by itself. */
export function csrfToken(): string {
    const headers = typeof document === 'undefined' ? {} : csrfHeaders();
    return headers['X-CSRF-TOKEN'] ?? headers['X-XSRF-TOKEN'] ?? '';
}

/** "The usual CSRF header": the cookie's token, or else the page's `meta`. */
export function csrfHeaders(): Record<string, string> {
    const cookie = /(?:^|;\s*)XSRF-TOKEN=([^;]*)/.exec(document.cookie)?.[1];
    if (cookie) return { 'X-XSRF-TOKEN': decodeURIComponent(cookie) };
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
    return token ? { 'X-CSRF-TOKEN': token } : {};
}

const headers = () => ({ Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...csrfHeaders() });

async function body(response: Response): Promise<unknown> {
    return response.headers.get('content-type')?.includes('json') ? response.json() : response.text();
}

export function createHost(panelUrl: string): Host {
    const base = panelUrl.replace(/\/$/, '');
    // KIT.md has no upload protocol: one file per request, answered with its temporary name.
    setUploader(async (file: File) => {
        const form = new FormData();
        form.append('file', file);
        const response = await fetch(`${base}/_upload`, {
            method: 'POST',
            headers: headers(),
            body: form,
            credentials: 'same-origin',
        });
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        return ((await response.json()) as { name: string }).name;
    });

    return {
        async send(request) {
            const response = await fetch(`${base}/_screen`, {
                method: 'POST',
                headers: { ...headers(), 'Content-Type': 'application/json' },
                body: JSON.stringify(request),
                credentials: 'same-origin',
            });
            return { status: response.status, body: await body(response) };
        },
        redirect(url, navigate) {
            if (navigate) router.visit(url);
            else window.location.assign(url);
        },
        download(url) {
            const link = document.createElement('a');
            link.href = url;
            link.download = '';
            document.body.append(link);
            link.click();
            link.remove();
        },
        script(source) {
            // `->js()` of the PHP code: the server's own script, run as Livewire runs it.
            // eslint-disable-next-line typescript/no-implied-eval
            (new Function(source) as () => void)();
        },
        dispatch(event: Json) {
            const { name, params } = (event ?? {}) as { name?: string; params?: Json };
            if (name) window.dispatchEvent(new CustomEvent(name, { detail: params }));
        },
    };
}
