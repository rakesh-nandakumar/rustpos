/** Reading and writing the screen's one JSON value by Livewire's dotted paths. */
import type { Json, State } from '../types';

export function getPath(state: Json | undefined, path: string): Json | undefined {
    let value: Json | undefined = state;
    for (const segment of path.split('.')) {
        if (value === null || typeof value !== 'object') return undefined;
        value = (value as Record<string, Json>)[segment];
    }
    return value;
}

/** A copy with the value at `path`; what isn't on the way keeps its identity. */
export function setPath(state: State, path: string, value: Json): State {
    const write = (target: Json | undefined, segments: string[]): Json => {
        const [head, ...rest] = segments;
        if (head === undefined) return value;
        if (Array.isArray(target) && /^\d+$/.test(head)) {
            const copy = [...target];
            copy[Number(head)] = write(copy[Number(head)], rest);
            return copy;
        }
        const object =
            target !== null && typeof target === 'object' && !Array.isArray(target)
                ? target
                : Object.fromEntries(Object.entries(Array.isArray(target) ? target : {}));
        return { ...object, [head]: write((object as State)[head], rest) };
    };
    return write(state, path.split('.')) as State;
}

export function equal(a: unknown, b: unknown): boolean {
    if (a === b) return true;
    if (a === null || b === null || typeof a !== 'object' || typeof b !== 'object') return false;
    const keys = Object.keys(a);
    return (
        Array.isArray(a) === Array.isArray(b) &&
        keys.length === Object.keys(b).length &&
        keys.every((key) => key in b && equal((a as Record<string, unknown>)[key], (b as Record<string, unknown>)[key]))
    );
}

/** `next`, with every part that didn't change taken from `before`, so React can skip it. */
export function share<T>(before: unknown, next: T): T {
    if (before === next) return next;
    if (before === null || next === null || typeof before !== 'object' || typeof next !== 'object') return next;
    if (Array.isArray(before) !== Array.isArray(next)) return next;
    const old = before as Record<string, unknown>;
    const node = next as Record<string, unknown>;
    // A screen inside this one that the server didn't send again stays as it is.
    if (node.type === 'Embedded' && node.keep === true && node.key === old.key) return before as T;
    const copy = (Array.isArray(next) ? [...next] : { ...next }) as Record<string, unknown>;
    let same = Object.keys(old).length === Object.keys(copy).length;
    for (const key of Object.keys(copy)) {
        copy[key] = share(old[key], copy[key]);
        same &&= key in old && copy[key] === old[key];
    }
    return (same ? before : copy) as T;
}

/** A scalar as text; anything else is nothing. */
export const str = (value: unknown): string =>
    typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean' ? String(value) : '';
