/** `visibleJs`, `hiddenJs` and `afterStateUpdatedJs`: Filament's own JavaScript. */
import type { Json } from '../types';
import type { ScreenStore } from './store';

/** `name` is a sibling; `../name` is one level up; `/data.name` starts at the root. */
export function resolvePath(container: string, path: string): string {
    if (path.startsWith('/')) return path.slice(1);
    const segments = container ? container.split('.') : [];
    let rest = path;
    while (rest.startsWith('../')) {
        segments.pop();
        rest = rest.slice(3);
    }
    return [...segments, rest].filter(Boolean).join('.');
}

type Compiled = (get: unknown, set: unknown, state: unknown) => unknown;

const compiled = new Map<string, Compiled>();

export function evaluate(expression: string, store: ScreenStore, container: string, path?: string): unknown {
    let run = compiled.get(expression);
    if (!run) {
        const body = /(^|;)\s*(const|let|if|return)\b|;\s*\S/.test(expression) ? expression : `return (${expression})`;
        // `visibleJs()` is JavaScript by definition, written in the PHP code.
        // eslint-disable-next-line typescript/no-implied-eval
        run = new Function('$get', '$set', '$state', body) as Compiled;
        compiled.set(expression, run);
    }
    const get = (name: string) => store.get(resolvePath(container, name)) ?? null;
    const set = (name: string, value: Json) => store.set(resolvePath(container, name), value);
    try {
        return run(get, set, path ? (store.get(path) ?? null) : null);
    } catch (error) {
        console.error(error);
        return null;
    }
}
