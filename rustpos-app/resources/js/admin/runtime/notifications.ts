/** The messages in the corner, shared by every screen on the page. */
import type { Notification } from '../types';

export type Shown = Notification & { id: string };

let shown: Shown[] = [];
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
    close(id: string): void {
        shown = shown.filter((other) => other.id !== id);
        changed();
    },
};
