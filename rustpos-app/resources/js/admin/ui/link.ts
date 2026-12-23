/** Links inside the panel stay in the single-page app, as `wire:navigate` does. */
import type { MouseEvent } from 'react';

export type Navigate = (url: string) => void;

let navigate: Navigate | null = null;
let inside: string | null = null;

export function setNavigator(next: Navigate | null, panelUrl: string | null): void {
    navigate = next;
    inside = panelUrl;
}

export function followLink(event: MouseEvent, url: string, newTab?: boolean): void {
    if (!navigate || inside === null || newTab || event.defaultPrevented) return;
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const target = new URL(url, window.location.href);
    const panel = new URL(inside, window.location.href);
    if (target.origin !== panel.origin || !target.pathname.startsWith(panel.pathname)) return;
    event.preventDefault();
    navigate(target.href);
}
