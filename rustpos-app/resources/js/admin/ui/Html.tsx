/** HTML from the server, inserted as it is. */
import { type HTMLAttributes, memo, useContext, useEffect, useRef } from 'react';
import { ScreenContext } from '../runtime/context';
import { fillModels, listen } from '../runtime/wire';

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

export const Html = memo(function Html({
    html,
    as: Tag = 'div',
    ...attributes
}: HTMLAttributes<HTMLElement> & {
    html: string;
    as?: 'div' | 'span';
}) {
    const element = useRef<HTMLDivElement>(null);
    const store = useContext(ScreenContext);

    useEffect(() => {
        const root = element.current;
        if (!root) return;
        runScripts(root);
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
            dangerouslySetInnerHTML={{ __html: html }}
        />
    );
});
