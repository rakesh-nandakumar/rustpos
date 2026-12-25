/** `wire:click`, `wire:submit` and `wire:model` in HTML that the server sent. */
import { str } from './state';
import type { Json } from '../types';
import type { ScreenStore } from './store';

function directive(element: Element, name: string): { value: string; modifiers: string[] } | null {
    for (const attribute of element.attributes) {
        const [head, ...modifiers] = attribute.name.split('.');
        if (head === name) return { value: attribute.value, modifiers };
    }
    return null;
}

/** `remove(3, 'a')` as a method and its arguments. */
export function parseCall(expression: string): { method: string; args: Json[] } {
    const match = /^\s*([$\w]+)\s*(?:\(([\s\S]*)\))?\s*$/.exec(expression);
    if (!match) return { method: expression.trim(), args: [] };
    const [, method, args] = match;
    // The arguments are a literal the server wrote in its own `wire:click`.
    // eslint-disable-next-line typescript/no-implied-eval
    return { method, args: args?.trim() ? (new Function(`return [${args}]`)() as Json[]) : [] };
}

const liveOf = (modifiers: string[]): 'change' | 'blur' | number | undefined => {
    const debounce = modifiers.indexOf('debounce');
    if (debounce >= 0) return parseInt(modifiers[debounce + 1] ?? '250', 10);
    if (modifiers.includes('blur')) return 'blur';
    return modifiers.includes('live') ? 'change' : undefined;
};

type Control = HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement;

function read(control: Control, current: Json | undefined): Json {
    if (control instanceof HTMLInputElement && control.type === 'checkbox') {
        if (!Array.isArray(current)) return control.checked;
        const others = current.filter((value) => str(value) !== control.value);
        return control.checked ? [...others, control.value] : others;
    }
    return control.value;
}

/** Whether the element belongs to the screen of `root`, and not to one that is embedded in its HTML. */
const isOwn = (element: Element, root: Element): boolean =>
    element.closest('[data-screen]') === root.closest('[data-screen]');

/** Puts the state's values into the HTML's controls. */
export function fillModels(root: Element, store: ScreenStore): void {
    for (const element of root.querySelectorAll<Control>('input, select, textarea')) {
        const model = directive(element, 'wire:model');
        if (!model || element === document.activeElement || !isOwn(element, root)) continue;
        const value = store.get(model.value) ?? '';
        if (element instanceof HTMLInputElement && (element.type === 'checkbox' || element.type === 'radio')) {
            element.checked = Array.isArray(value)
                ? value.map(String).includes(element.value)
                : element.type === 'radio'
                  ? str(value) === element.value
                  : Boolean(value);
        } else if (!(element instanceof HTMLInputElement && element.type === 'file')) {
            element.value = str(value);
        }
    }
}

export function listen(root: Element, store: ScreenStore): () => void {
    const call = (event: Event, name: 'wire:click' | 'wire:submit') => {
        if (!isOwn(event.target as Element, root)) return;
        for (let at = event.target as Element | null; at && at !== root; at = at.parentElement) {
            const found = directive(at, name);
            if (!found) continue;
            if (name === 'wire:submit' || at.tagName === 'A' || found.modifiers.includes('prevent')) {
                event.preventDefault();
            }
            event.stopPropagation();
            const { method, args } = parseCall(found.value);
            void store.call(method, args);
            return;
        }
    };
    const input = (event: Event) => {
        const element = event.target as Control;
        if (!isOwn(element, root)) return;
        const model = directive(element, 'wire:model');
        if (model) store.set(model.value, read(element, store.get(model.value)), liveOf(model.modifiers));
    };
    const blur = (event: Event) => {
        if (!isOwn(event.target as Element, root)) return;
        const model = directive(event.target as Element, 'wire:model');
        if (model) store.blur(model.value, liveOf(model.modifiers));
    };
    const events: [string, (event: Event) => void][] = [
        ['click', (event) => call(event, 'wire:click')],
        ['submit', (event) => call(event, 'wire:submit')],
        ['input', input],
        ['change', input],
        ['focusout', blur],
    ];
    events.forEach(([name, handler]) => root.addEventListener(name, handler));
    return () => events.forEach(([name, handler]) => root.removeEventListener(name, handler));
}
