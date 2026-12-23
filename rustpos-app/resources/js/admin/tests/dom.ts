/** A small HTML reader and normaliser, enough to compare Filament's markup with ours. */

export type Node = Element | string;

export interface Element {
    tag: string;
    attributes: Record<string, string>;
    children: Node[];
}

const VOID = new Set(['area', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
const RAW = new Set(['script', 'style']);
const ENTITIES: Record<string, string> = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ' };

const decode = (text: string): string =>
    text.replace(/&(#x?[0-9a-f]+|\w+);/gi, (whole, name: string) => {
        if (name.startsWith('#')) {
            return String.fromCodePoint(
                name[1] === 'x' || name[1] === 'X' ? parseInt(name.slice(2), 16) : Number(name.slice(1)),
            );
        }
        return ENTITIES[name] ?? whole;
    });

export function parse(html: string): Element {
    const root: Element = { tag: '#root', attributes: {}, children: [] };
    const stack = [root];
    const tag =
        /<!--[\s\S]*?-->|<\/([\w:-]+)\s*>|<([a-zA-Z][\w:-]*)((?:\s+[^\s"'<>/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*(\/?)>/g;
    let last = 0;
    const text = (end: number) => {
        const value = html.slice(last, end);
        if (value !== '') stack[stack.length - 1].children.push(decode(value));
    };
    for (let match = tag.exec(html); match; match = tag.exec(html)) {
        text(match.index);
        last = tag.lastIndex;
        const [, closing, opening, attributes, selfClosing] = match;
        if (closing) {
            const at = stack.map((element) => element.tag).lastIndexOf(closing);
            if (at > 0) stack.length = at;
            continue;
        }
        if (!opening) continue;
        const element: Element = { tag: opening, attributes: {}, children: [] };
        for (const attribute of attributes.matchAll(/([^\s"'<>/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g)) {
            element.attributes[attribute[1].toLowerCase()] = decode(attribute[2] ?? attribute[3] ?? attribute[4] ?? '');
        }
        stack[stack.length - 1].children.push(element);
        if (RAW.has(opening)) {
            const end = html.indexOf(`</${opening}`, last);
            tag.lastIndex = last = end < 0 ? html.length : end;
        }
        if (!VOID.has(opening) && !selfClosing) stack.push(element);
    }
    text(html.length);
    return root;
}

/** Attributes that only Livewire or Alpine read, ids they generate, and what a browser ignores. */
const IGNORED =
    /^(wire:|x-|:|@|data-|aria-(controls|labelledby|describedby|expanded|activedescendant)$|id$|for$|form$|xmlns|ax-load)/;
const BOOLEAN = new Set([
    'required',
    'disabled',
    'readonly',
    'checked',
    'selected',
    'multiple',
    'autofocus',
    'novalidate',
    'open',
    'hidden',
    'inert',
]);

const squash = (value: string): string => value.replace(/\s+/g, ' ').trim();

const style = (value: string): string =>
    value
        .split(';')
        .map((rule) => rule.replace(/\s*:\s*/, ':').trim())
        .filter(Boolean)
        .sort()
        .join(';');

/** One line per element and text, indented by depth. */
export function outline(element: Element, depth = 0): string[] {
    const lines: string[] = [];
    let text = '';
    const flush = () => {
        if (squash(text) !== '') lines.push(`${'  '.repeat(depth)}"${squash(text)}"`);
        text = '';
    };
    for (const child of element.children) {
        if (typeof child === 'string') {
            text += child;
            continue;
        }
        // A `<template>` is Alpine's; what it holds is never in the page itself.
        if (child.tag === 'template' || child.tag === 'script' || child.tag === 'style') continue;
        flush();
        const attributes = Object.entries(child.attributes)
            .filter(([name]) => !IGNORED.test(name))
            .map(([name, value]) => {
                if (name === 'class') return `.${squash(value).split(' ').sort().join('.')}`;
                if (name === 'style') return style(value) === '' ? '' : `style="${style(value)}"`;
                if (BOOLEAN.has(name)) return name;
                return `${name}="${squash(value)}"`;
            })
            .filter((attribute) => attribute !== '' && attribute !== '.')
            .sort();
        lines.push(`${'  '.repeat(depth)}${[child.tag, ...attributes].join(' ')}`);
        // An icon is its element; its paths come from the same files.
        if (child.tag !== 'svg') lines.push(...outline(child, depth + 1));
    }
    flush();
    return lines;
}

export function find(element: Element, matches: (element: Element) => boolean): Element | null {
    for (const child of element.children) {
        if (typeof child === 'string') continue;
        const found = matches(child) ? child : find(child, matches);
        if (found) return found;
    }
    return null;
}
