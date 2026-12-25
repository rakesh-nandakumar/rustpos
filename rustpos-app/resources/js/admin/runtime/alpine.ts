/** Alpine, only for Filament's own JavaScript and the Alpine in HTML from the server. */
import type { AlpineLike } from '../globals';
import type { Json } from '../types';
import { sidebar } from './sidebar';
import { equal } from './state';
import { type Commit, commitHooks, type ScreenStore } from './store';

const screens = new WeakMap<Element, ScreenStore>();

/** `$wire` and `wire:*` inside `element` talk to `store`. */
export function registerScreen(element: Element, store: ScreenStore): void {
    screens.set(element, store);
}

export function screenOf(element: Element): ScreenStore | undefined {
    for (let at: Element | null = element; at; at = at.parentElement) {
        const store = screens.get(at);
        if (store) return store;
    }
    return undefined;
}

const clone = <T>(value: T): T => (value === undefined ? value : (JSON.parse(JSON.stringify(value)) as T));

/** What Alpine has read of a screen's state through `$wire`, and how often each has changed. */
const watched = new WeakMap<ScreenStore, { values: Map<string, Json | undefined>; changes: Record<string, number> }>();

/**
 * `$wire.name`. In Livewire it's reactive: an effect or `$watch` that reads it runs again when it
 * changes.
 */
function readReactively(store: ScreenStore, name: string): Json | undefined {
    const value = store.get(name);
    let known = watched.get(store);
    if (!known) {
        const values = new Map<string, Json | undefined>();
        const changes = (window.Alpine as AlpineLike).reactive<Record<string, number>>({});
        let count = 0;
        store.subscribe(() => {
            for (const [name, last] of values) {
                const next = store.get(name);
                if (equal(last, next)) continue;
                values.set(name, next);
                changes[name] = ++count;
            }
        });
        known = { values, changes };
        watched.set(store, known);
    }
    if (!known.values.has(name)) known.values.set(name, value);
    void known.changes[name];
    return value;
}

export interface Uploader {
    (file: File): Promise<string>;
}

let uploader: Uploader | null = null;

export const setUploader = (next: Uploader): void => {
    uploader = next;
};

function wire(element: Element): unknown {
    const store = screenOf(element);
    if (!store) return undefined;
    const alpine = window.Alpine as AlpineLike;

    const entangle = (path: string, live?: boolean) =>
        alpine.interceptor((_initial, getter, setter) => {
            let last = JSON.stringify(store.get(path) ?? null);
            setter(clone(store.get(path) ?? null));
            const stop = store.subscribe(() => {
                if (!element.isConnected) return stop();
                const next = JSON.stringify(store.get(path) ?? null);
                if (next !== last) {
                    last = next;
                    setter(JSON.parse(next));
                }
            });
            queueMicrotask(() =>
                alpine.effect(() => {
                    const value = JSON.stringify(getter() ?? null);
                    if (value !== last) {
                        last = value;
                        store.set(path, JSON.parse(value) as Json, live ? 'change' : undefined);
                    }
                }),
            );
            return clone(store.get(path) ?? null);
        })(null);

    const known: Record<string, unknown> = {
        $entangle: entangle,
        entangle,
        $get: (path: string) => store.get(path),
        get: (path: string) => store.get(path),
        $set: (path: string, value: Json, live = true) => store.set(path, value, live ? 'change' : undefined),
        set: (path: string, value: Json, live = true) => store.set(path, value, live ? 'change' : undefined),
        $watch: (path: string, callback: (value: unknown) => void) => {
            let last = store.get(path);
            const stop = store.subscribe(() => {
                if (!element.isConnected) return stop();
                const next = store.get(path);
                if (next !== last) callback((last = next));
            });
        },
        $call: (method: string, ...args: Json[]) => store.call(method, args),
        call: (method: string, ...args: Json[]) => store.call(method, args),
        $refresh: () => store.call('$refresh'),
        $commit: () => store.commit(),
        $dispatch: (name: string, detail?: unknown) => window.dispatchEvent(new CustomEvent(name, { detail })),
        callSchemaComponentMethod: (key: string, method: string, args: Json[] = []) =>
            store.call('callSchemaComponent', [key, method, ...args], `callSchemaComponent:${key}`),
        upload: (path: string, file: File, done: (name: string) => void = () => {}, failed: () => void = () => {}) => {
            if (!uploader) return failed();
            uploader(file).then(
                (name) => {
                    // Livewire answers an upload with the page, so previews show the file at once.
                    store.set(path, `livewire-file:${name}`, 'change');
                    done(name);
                },
                () => failed(),
            );
        },
        cancelUpload: () => {},
    };

    return new Proxy(known, {
        get(target, property) {
            if (typeof property !== 'string') return undefined;
            if (property in target) return target[property];
            if (property === 'then') return undefined;
            const value = readReactively(store, property);
            return value !== undefined ? value : (...args: Json[]) => store.call(property, args);
        },
    });
}

type SchemaMethod = (given: object) => Promise<unknown>;

let booted: Promise<void> | null = null;

const loadScript = (source: string) =>
    new Promise<void>((resolve, reject) => {
        const script = document.createElement('script');
        script.src = source;
        script.onload = () => resolve();
        script.onerror = () => reject(new Error(`Couldn't load ${source}`));
        document.head.appendChild(script);
    });

/** Once per page, in the browser. */
export function bootAlpine(): Promise<void> {
    booted ??= (async () => {
        // `support.js` expects these of Livewire.
        window.Livewire = {
            interceptMessage: () => () => {},
            hook: (name: string, callback: (commit: Commit) => void) => {
                if (name !== 'commit') return () => {};
                commitHooks.add(callback);
                return () => commitHooks.delete(callback);
            },
            on: () => () => {},
            dispatch: (name: string, detail?: unknown) => window.dispatchEvent(new CustomEvent(name, { detail })),
        };
        window.filamentData = window.filamentData ?? {};
        const source = '/vendor/admin/alpine.js';
        const { Alpine, plugins } = (await import(/* @vite-ignore */ source)) as {
            Alpine: AlpineLike;
            plugins: unknown[];
        };
        window.Alpine = Alpine;
        plugins.forEach((plugin) => Alpine.plugin(plugin));
        await loadScript('/js/filament/support/support.js');
        document.dispatchEvent(new CustomEvent('alpine:init'));
        Alpine.magic('wire', wire);
        // What `filamentSchemaComponent()` gives a field's script in Filament.
        const methods = (element: Element) => {
            const root = element.closest('[data-schema-methods]');
            const known = root?.getAttribute('data-schema-methods');
            return known ? (Alpine.evaluate(root as Element, known) as Record<string, SchemaMethod>) : {};
        };
        Alpine.magic(
            'callSchemaComponentMethod',
            (element) =>
                (name: string, given: object = {}) =>
                    methods(element)[name]?.(given),
        );
        for (const name of ['deleteUploadedFile', 'removeUploadedFile', 'reorderUploadedFiles']) {
            Alpine.magic(name, (element) => methods(element)[name]);
        }
        Alpine.store('theme', document.documentElement.classList.contains('dark') ? 'dark' : 'light');
        window.addEventListener('theme-changed', () =>
            Alpine.store('theme', document.documentElement.classList.contains('dark') ? 'dark' : 'light'),
        );
        Alpine.store('sidebar', {
            isOpen: sidebar.get().open,
            collapsedGroups: [...sidebar.get().collapsed],
            open: () => sidebar.setOpen(true),
            close: () => sidebar.setOpen(false),
            groupIsCollapsed: (label: string) => sidebar.get().collapsed.includes(label),
            toggleCollapsedGroup: (label: string) => sidebar.toggleGroup(label),
        });
        sidebar.subscribe(() => {
            const store = Alpine.store('sidebar') as { isOpen: boolean; collapsedGroups: string[] };
            store.isOpen = sidebar.get().open;
            store.collapsedGroups = [...sidebar.get().collapsed];
        });
        Alpine.start();
    })();
    return booted;
}

let scripted: Promise<void> | null = null;

/** The panel's own scripts, once per page: after Alpine and the scripts in the page's HTML. */
export function runPanelScripts(sources: string[]): Promise<void> {
    scripted ??= (async () => {
        await bootAlpine();
        for (const source of sources) await loadScript(source);
        document.dispatchEvent(new CustomEvent('livewire:init'));
    })();
    return scripted;
}
