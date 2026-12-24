/** One screen: its state, the queue of its requests, and what an answer does. */
import type { Effects, Errors, Json, ScreenData, State, View } from '../types';
import { notifications } from './notifications';
import { equal, getPath, setPath, share } from './state';

export interface Call {
    method: string;
    arguments: Json[];
}

export interface Request {
    snapshot: string;
    checksum: string;
    updates: Record<string, Json>;
    calls: Call[];
}

export interface Host {
    /** `POST <panel url>/_screen`. */
    send(request: Request): Promise<{ status: number; body: unknown }>;
    redirect(url: string, navigate: boolean): void;
    download(url: string): void;
    script(source: string, store: ScreenStore): void;
    dispatch(event: Json): void;
}

export interface Snapshot {
    view: View | null;
    errors: Errors;
    /** The targets of the requests that are running or waiting. */
    loading: ReadonlySet<string>;
    expired: boolean;
    failure: string | null;
}

const parseState = (snapshot: string): State => (JSON.parse(snapshot) as { state?: State }).state ?? {};

/** Livewire's `commit` hook, for the scripts of the PHP app that wait for an answer. */
export interface Commit {
    component: ScreenStore;
    commit: { updates: Record<string, Json>; calls: Call[] };
    respond(callback: () => void): void;
    succeed(callback: (answer: { effects: Effects }) => void): void;
    fail(callback: () => void): void;
}

export const commitHooks = new Set<(commit: Commit) => void>();

export class ScreenStore {
    state: State;
    private server: State;
    private data: ScreenData;
    private dirty = new Map<string, Json>();
    private queue: Promise<unknown> = Promise.resolve();
    private targets: string[] = [];
    private listeners = new Set<() => void>();
    private current: Snapshot;
    private timers = new Map<string, ReturnType<typeof setTimeout>>();
    private readonly host: Host;

    constructor(data: ScreenData, host: Host) {
        this.data = data;
        this.host = host;
        this.state = parseState(data.snapshot);
        this.server = this.state;
        this.current = {
            view: data.view ?? null,
            errors: data.errors ?? {},
            loading: new Set(),
            expired: false,
            failure: null,
        };
    }

    subscribe = (listener: () => void): (() => void) => {
        this.listeners.add(listener);
        return () => this.listeners.delete(listener);
    };

    snapshot = (): Snapshot => this.current;

    get(path: string): Json | undefined {
        return getPath(this.state, path);
    }

    /** Whether the user has changed anything since the screen opened or was last saved. */
    isDirty(): boolean {
        return this.dirty.size > 0 || !equal(this.state.data, this.server.data);
    }

    private notify(patch: Partial<Snapshot> = {}): void {
        this.current = { ...this.current, ...patch };
        this.listeners.forEach((listener) => listener());
    }

    /**
     * A change in the browser. `live` says when the server hears of it: at once (`change`), when
     * the field loses focus (`blur`), after a pause, or with the next request.
     */
    set(path: string, value: Json, live?: 'change' | 'blur' | number): void {
        if (equal(this.get(path), value)) return;
        this.state = setPath(this.state, path, value);
        for (const other of this.dirty.keys()) if (other.startsWith(`${path}.`)) this.dirty.delete(other);
        this.dirty.delete(path);
        this.dirty.set(path, value);
        this.notify();
        if (live === 'change') void this.commit([path]);
        else if (typeof live === 'number') {
            clearTimeout(this.timers.get(path));
            this.timers.set(
                path,
                setTimeout(() => void this.commit([path]), live),
            );
        }
    }

    blur(path: string, live?: 'change' | 'blur' | number): void {
        if (live === 'blur' && this.dirty.has(path)) void this.commit([path]);
    }

    /** Sends what has changed. */
    commit(targets: string[] = []): Promise<Effects | null> {
        return this.request([], targets);
    }

    call(method: string, args: Json[] = [], target: string = method): Promise<Json | undefined> {
        return this.request([{ method, arguments: args }], [target]).then((effects) => effects?.returns?.[0]);
    }

    /** Requests of one screen run one after another. */
    request(calls: Call[], targets: string[]): Promise<Effects | null> {
        this.targets.push(...targets, '*');
        this.notify({ loading: new Set(this.targets) });
        const done = this.queue.then(() => this.perform(calls));
        this.queue = done.catch(() => null);
        return done.finally(() => {
            for (const target of [...targets, '*']) this.targets.splice(this.targets.indexOf(target), 1);
            this.notify({ loading: new Set(this.targets) });
        });
    }

    private async perform(calls: Call[]): Promise<Effects | null> {
        if (this.current.expired) return null;
        const updates = Object.fromEntries(this.dirty);
        // A lazy screen's first request has nothing to say.
        if (calls.length === 0 && this.dirty.size === 0 && this.current.view) return null;
        const sent = this.dirty;
        this.dirty = new Map();
        const waiting = {
            respond: [] as (() => void)[],
            succeed: [] as ((answer: { effects: Effects }) => void)[],
            fail: [] as (() => void)[],
        };
        commitHooks.forEach((hook) =>
            hook({
                component: this,
                commit: { updates, calls },
                respond: (callback) => waiting.respond.push(callback),
                succeed: (callback) => waiting.succeed.push(callback),
                fail: (callback) => waiting.fail.push(callback),
            }),
        );
        let answer: { status: number; body: unknown };
        try {
            answer = await this.host.send({
                snapshot: this.data.snapshot,
                checksum: this.data.checksum,
                updates,
                calls,
            });
        } catch (error) {
            this.dirty = new Map([...sent, ...this.dirty]);
            this.notify({ failure: error instanceof Error ? error.message : String(error) });
            waiting.fail.forEach((callback) => callback());
            return null;
        }
        waiting.respond.forEach((callback) => callback());
        if (answer.status < 200 || answer.status >= 300) waiting.fail.forEach((callback) => callback());
        if (answer.status === 419) {
            this.notify({ expired: true });
            return null;
        }
        if (answer.status < 200 || answer.status >= 300) {
            this.dirty = new Map([...sent, ...this.dirty]);
            this.notify({ failure: typeof answer.body === 'string' ? answer.body : `HTTP ${answer.status}` });
            return null;
        }
        const effects = this.receive(answer.body as ScreenData);
        // Once the answer is on the page.
        if (waiting.succeed.length > 0) {
            setTimeout(() => waiting.succeed.forEach((callback) => callback({ effects })));
        }
        return effects;
    }

    receive(data: ScreenData): Effects {
        this.data = data;
        const server = parseState(data.snapshot);
        // What the user typed while the request ran stays over the server's older value.
        let state = server;
        for (const [path, value] of this.dirty) state = setPath(state, path, value);
        this.state = share(this.state, state);
        this.server = share(this.server, server);
        this.notify({
            view: data.view ? share(this.current.view, data.view) : this.current.view,
            errors: share(this.current.errors, data.errors ?? {}),
            failure: null,
        });
        const effects = data.effects ?? {};
        this.apply(effects);
        return effects;
    }

    private apply(effects: Effects): void {
        const leaves = Boolean(effects.redirect) && !effects.navigate;
        if (leaves) notifications.carry(effects.notifications ?? []);
        else effects.notifications?.forEach((notification) => notifications.send(notification));
        effects.dispatches?.forEach((event) => this.host.dispatch(event));
        effects.scripts?.forEach((source) => this.host.script(source, this));
        if (effects.download) this.host.download(effects.download);
        if (effects.redirect) {
            this.dirty.clear();
            this.server = this.state;
            this.host.redirect(effects.redirect, effects.navigate ?? false);
        }
    }

    clearFailure(): void {
        this.notify({ failure: null });
    }
}
