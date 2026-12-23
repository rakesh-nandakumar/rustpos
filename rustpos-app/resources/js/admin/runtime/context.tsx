import { createContext, useContext, useSyncExternalStore } from 'react';
import type { Json } from '../types';
import type { Snapshot, ScreenStore } from './store';

export const ScreenContext = createContext<ScreenStore | null>(null);

export function useStore(): ScreenStore {
    const store = useContext(ScreenContext);
    if (!store) throw new Error('No screen around this component');
    return store;
}

/** A part of the screen; it redraws only when that part changes. */
export function useSnapshot<T>(select: (snapshot: Snapshot) => T): T {
    const store = useStore();
    return useSyncExternalStore(
        store.subscribe,
        () => select(store.snapshot()),
        () => select(store.snapshot()),
    );
}

export function useValue(path: string): Json | undefined {
    const store = useStore();
    return useSyncExternalStore(
        store.subscribe,
        () => store.get(path),
        () => store.get(path),
    );
}

export const useErrors = (path: string | undefined): string[] | undefined =>
    useSnapshot((snapshot) => (path ? snapshot.errors[path] : undefined));

export const useLoading = (target: string | undefined): boolean =>
    useSnapshot((snapshot) => target !== undefined && snapshot.loading.has(target));
