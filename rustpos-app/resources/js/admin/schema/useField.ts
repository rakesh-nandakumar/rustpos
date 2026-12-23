import { useCallback } from 'react';
import { useErrors, useStore, useValue } from '../runtime/context';
import { evaluate } from '../runtime/expressions';
import type { ComponentNode, Json } from '../types';

/** A field's value, and how a change reaches the state and the server. */
export function useField(node: ComponentNode) {
    const store = useStore();
    const path = node.path ?? node.key;
    const value = useValue(path) ?? null;
    const invalid = Boolean(useErrors(path)?.length);
    const live = node.props?.live;
    const script = node.props?.afterStateUpdatedJs;

    const set = useCallback(
        (next: Json) => {
            store.set(path, next, live);
            if (script) evaluate(script, store, path.split('.').slice(0, -1).join('.'), path);
        },
        [store, path, live, script],
    );
    const blur = useCallback(() => store.blur(path, live), [store, path, live]);

    return { path, value, invalid, set, blur, store };
}

export const text = (value: Json): string =>
    value === null || value === undefined || typeof value === 'object' ? '' : String(value);
