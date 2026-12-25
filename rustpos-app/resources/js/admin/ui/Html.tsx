/** HTML from the server, inserted as it is. */
import { type HTMLAttributes, memo, useContext, useEffect, useRef, useState } from 'react';
import { ScreenContext } from '../runtime/context';
import { fillModels, listen } from '../runtime/wire';
import { withColors } from './colors';

/** A script in inserted HTML doesn't run by itself. */
function runScripts(root: Element): void {
    for (const old of root.querySelectorAll('script')) {
        if (old.type && !/javascript|module/.test(old.type)) continue;
        const script = document.createElement('script');
        for (const attribute of old.attributes) script.setAttribute(attribute.name, attribute.value);
        script.text = old.text;
        old.replaceWith(script);
    }
}

/**
 * Puts the server's next HTML in place as Livewire does: what stays the same keeps its Alpine state
 * (an open section, the page of a list) and its scripts don't run again.
 */
function replaceHtml(root: Element, html: string): void {
    if (!window.Alpine) {
        root.innerHTML = html;
        runScripts(root);
        return;
    }
    const next = root.cloneNode(false) as Element;
    next.innerHTML = html;
    window.Alpine.morph(root, next, {
        key: (element: Element) => element.getAttribute?.('wire:key') ?? element.id,
        lookahead: false,
        // What a script or another screen draws in there is theirs.
        updating(element: Element, _next: Element, _childrenOnly: () => void, skip: () => void) {
            if (element.nodeType === 1 && element.hasAttribute('wire:ignore')) skip();
        },
    });
}

export const Html = memo(function Html({
    html: sent,
    as: Tag = 'div',
    ...attributes
}: HTMLAttributes<HTMLElement> & {
    html: string;
    as?: 'div' | 'span';
}) {
    const html = withColors(sent);
    const element = useRef<HTMLDivElement>(null);
    const store = useContext(ScreenContext);
    // React writes the first HTML and then leaves the element alone.
    const [first] = useState(html);
    const shown = useRef<string | null>(null);

    useEffect(() => {
        const root = element.current;
        if (!root || shown.current === html) return;
        if (shown.current === null) runScripts(root);
        else replaceHtml(root, html);
        shown.current = html;
    }, [html]);

    useEffect(() => {
        const root = element.current;
        if (!root || !store) return;
        const stop = listen(root, store);
        const fill = () => fillModels(root, store);
        fill();
        const unsubscribe = store.subscribe(fill);
        return () => {
            stop();
            unsubscribe();
        };
    }, [store, html]);

    return (
        <Tag
            {...attributes}
            ref={element as never}
            style={Tag === 'div' && !attributes.className ? { display: 'contents' } : attributes.style}
            dangerouslySetInnerHTML={{ __html: first }}
        />
    );
});
