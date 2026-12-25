/** Filament's theme, the panel's colours, and what Livewire would have injected. */
import { useEffect } from 'react';

const SHEETS = ['/vendor/admin/theme.css', '/fonts/filament/filament/inter/index.css'];

/** Livewire's and Alpine's own rules, plus `data-hidden` for what's drawn but not shown. */
export const BASE_CSS = `
[x-cloak], [data-hidden] { display: none !important; }
[wire\\:loading], [wire\\:loading\\.delay], [wire\\:loading\\.delay\\.default], [wire\\:loading\\.flex] { display: none; }
/* The theme hides a notification until Filament's script reveals it. */
.fi-no-notification { visibility: visible; }
`;

/** Puts elements in `<head>` once, and takes them out with the panel. */
export function PanelStyles({ css, favicon, head }: { css: string; favicon?: string | null; head?: string }) {
    useEffect(() => {
        const added: Element[] = [];
        const add = <T extends Element>(element: T): T => {
            element.setAttribute('data-panel', '');
            document.head.append(element);
            added.push(element);
            return element;
        };
        for (const href of SHEETS) {
            const link = add(document.createElement('link'));
            link.rel = 'stylesheet';
            link.href = href;
        }
        add(document.createElement('style')).textContent = BASE_CSS + css;
        if (favicon) {
            const link = add(document.createElement('link'));
            link.rel = 'icon';
            link.href = favicon;
        }
        if (head) {
            const fragment = document.createRange().createContextualFragment(head);
            for (const node of Array.from(fragment.children)) add(node);
        }
        return () => added.forEach((element) => element.remove());
    }, [css, favicon, head]);

    return null;
}
