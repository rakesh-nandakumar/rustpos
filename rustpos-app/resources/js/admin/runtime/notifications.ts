/** The messages in the corner, shared by every screen on the page. */
import type { Notification } from '../types';

export type Shown = Notification & { id: string };

const CARRIED = 'admin.notifications';

/** What the page before this one left, once. */
function carried(): Shown[] {
    try {
        const left = sessionStorage.getItem(CARRIED);
        sessionStorage.removeItem(CARRIED);
        return left ? (JSON.parse(left) as Shown[]) : [];
    } catch {
        return [];
    }
}

let shown: Shown[] = carried();
let next = 0;
const listeners = new Set<() => void>();
const changed = () => listeners.forEach((listener) => listener());

export const notifications = {
    subscribe(this: void, listener: () => void): () => void {
        listeners.add(listener);
        return () => listeners.delete(listener);
    },
    get: (): Shown[] => shown,
    send(notification: Notification): void {
        const id = notification.id ?? `n${++next}`;
        shown = [...shown.filter((other) => other.id !== id), { ...notification, id }];
        changed();
    },
    /** For the page that's loaded next, as Filament keeps them in the session over a redirect. */
    carry(list: Notification[]): void {
        const left = list.map((notification, index) => ({ ...notification, id: notification.id ?? `c${index}` }));
        if (left.length > 0) sessionStorage.setItem(CARRIED, JSON.stringify(left));
    },
    close(id: string): void {
        shown = shown.filter((other) => other.id !== id);
        changed();
    },
};
