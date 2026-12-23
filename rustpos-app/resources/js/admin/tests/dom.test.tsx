/** Our markup against what Filament printed for the same definition. */
import { readFileSync, writeFileSync } from 'node:fs';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, test } from 'vite-plus/test';
import { setPalettes } from '../ui/colors';
import { CaseView } from './CaseView';
import { cases } from './cases';
import { find, outline, parse, type Element } from './dom';

const read = (name: string) => readFileSync(new URL(`fixtures/${name}`, import.meta.url), 'utf8');

setPalettes(JSON.parse(read('palette.json')) as Parameters<typeof setPalettes>[0]);

/** What the browser's scripts add or change after the server's HTML, and what only forms submit. */
const settle = (element: Element): Element => {
    const classes = (element.attributes.class ?? '').split(/\s+/).filter(Boolean);
    let kept = classes;
    if (classes.includes('fi-toggle'))
        kept = kept.filter((name) => !/^(dark:)?fi-(toggle-o|color|bg-|text-|border-)/.test(name));
    if (classes.includes('fi-tabs-item') || classes.includes('fi-sc-tabs-tab'))
        kept = kept.filter((name) => name !== 'fi-active');
    if (classes.includes('fi-theme-switcher-btn')) kept = kept.filter((name) => name !== 'fi-active');
    const attributes = { ...element.attributes };
    if (classes.length) attributes.class = kept.join(' ');
    delete attributes['aria-selected'];
    delete attributes['aria-pressed'];
    delete attributes.list;
    // Alpine makes a switch focusable.
    if (classes.includes('fi-toggle')) delete attributes.tabindex;
    if (classes.includes('fi-main-sidebar'))
        attributes.class = kept.filter((name) => name !== 'fi-sidebar-open').join(' ');
    if (classes.includes('fi-sidebar-group-dropdown-trigger-btn')) delete attributes.type;
    delete attributes.draggable;
    // Folding is Alpine's, and a dialog is named by `aria-labelledby` there.
    if (classes.includes('fi-section')) attributes.class = kept.filter((name) => name !== 'fi-collapsed').join(' ');
    if (classes.includes('fi-modal')) delete attributes['aria-label'];
    // Values come from Livewire's script in Filament's page, and from React's state in ours.
    if (attributes.type === 'hidden') delete attributes.readonly;
    delete attributes.checked;
    delete attributes.selected;
    if (element.tag === 'input' && !['radio', 'checkbox'].includes(attributes.type)) delete attributes.value;
    if (classes.includes('fi-revealable')) delete attributes.type;
    // Alpine writes this text.
    const scripted = classes.includes('fi-fo-helper-info');
    // Alpine lists the columns from its own state.
    const listed = classes.includes('fi-ta-col-manager-items');
    const children = (listed ? [] : element.children)
        .filter((child) => {
            if (typeof child === 'string') return true;
            const names = child.attributes.class ?? '';
            // React's preload hint, and the place where Livewire puts a component's modals.
            if (child.tag === 'link' && child.attributes.rel === 'preload') return false;
            if (
                child.tag === 'div' &&
                /^height:\s*0;?$/.test(child.attributes.style ?? '') &&
                child.children.every((other) => typeof other === 'string' || other.tag === 'template')
            )
                return false;
            // Hidden inputs hold what Livewire binds to; ours are React's state.
            if (child.tag === 'input' && child.attributes.type === 'hidden') return names.includes('fi-fo-hidden');
            if (scripted && names === 'fi-sr-only') return false;
            // Alpine draws the chips and the suggestions from its state.
            if (
                names === 'fi-fo-tags-input-tags-ctn' ||
                (element.tag === 'datalist' && classes.length === 0 && 'x-data' in element.attributes)
            )
                return false;
            if (child.tag === 'option' && element.tag === 'datalist') return false;
            return !(names.includes('fi-toggle') && names.split(' ').includes('fi-hidden'));
        })
        .flatMap((child) => {
            if (typeof child === 'string') return child.trim() === 'Processing...' ? [] : [child];
            const settled = settle(child);
            // Our wrappers that only hide or group have no box of their own.
            if (/^display:\s*contents;?$/.test(child.attributes.style ?? '')) return settled.children;
            return [settled];
        });
    return { ...element, attributes, children };
};

const byId = (root: Element, id: string): Element => {
    const found = find(root, (element) => element.attributes.id === id);
    if (!found) throw new Error(`No #${id}`);
    return found;
};

describe('the markup is Filament’s', () => {
    for (const item of cases) {
        test(item.name, () => {
            const theirs = byId(parse(read(`${item.name}.html`)), 'modals' in item ? 'modals' : 'fx');
            const ours = parse(renderToStaticMarkup(<CaseView item={item} />));
            const [mine, filament] = [ours, theirs].map((element) => outline(settle(element)).join('\n') + '\n');
            const dump = process.env.KIT_DUMP;
            if (dump) {
                writeFileSync(`${dump}/${item.name}.ours`, mine);
                writeFileSync(`${dump}/${item.name}.theirs`, filament);
            }
            expect(mine).toBe(filament);
        });
    }
});
