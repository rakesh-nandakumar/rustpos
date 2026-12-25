/**
 * Makes every `<select>` searchable, whoever drew it: React, Alpine or a plain view. The select stays
 * in the page and keeps the value; only its list is replaced by one with a search box.
 */

let popup: { select: HTMLSelectElement; element: HTMLElement; destroy: () => void } | null = null;

const close = (focus = false) => {
    if (!popup) return;
    const { select, destroy } = popup;
    popup = null;
    destroy();
    if (focus) select.focus();
};

/** React, `x-model` and `wire:model` all listen for these, once the value is set past React. */
function announce(select: HTMLSelectElement) {
    select.dispatchEvent(new Event('input', { bubbles: true }));
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

function choose(select: HTMLSelectElement, option: HTMLOptionElement) {
    if (select.multiple) {
        option.selected = !option.selected;
    } else {
        const set = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value')?.set;
        set?.call(select, option.value);
        option.selected = true;
    }
    announce(select);
}

function open(select: HTMLSelectElement, typed = '') {
    if (popup?.select === select) return close(true);
    close();
    if (select.disabled) return;

    const element = document.createElement('div');
    // The filter panel stays open for clicks on a `.fi-dropdown-panel`.
    element.className = 'fi-dropdown-panel fi-search-select';
    const search = document.createElement('input');
    search.type = 'search';
    search.className = 'fi-input fi-search-select-input';
    search.placeholder = 'Start typing to search...';
    search.setAttribute('aria-label', 'Search options');
    search.value = typed;
    const list = document.createElement('div');
    list.className = 'fi-search-select-list';
    list.setAttribute('role', 'listbox');
    if (select.multiple) list.setAttribute('aria-multiselectable', 'true');
    element.append(search, list);

    let shown: { row: HTMLElement; option: HTMLOptionElement }[] = [];
    let active = 0;
    const highlight = (index: number) => {
        active = Math.max(0, Math.min(index, shown.length - 1));
        shown.forEach(({ row }, at) => row.toggleAttribute('data-active', at === active));
        shown[active]?.row.scrollIntoView?.({ block: 'nearest' });
    };
    const pick = (option: HTMLOptionElement) => {
        choose(select, option);
        if (select.multiple) draw(active);
        else close(true);
    };
    const draw = (keep?: number) => {
        const term = search.value.trim().toLocaleLowerCase();
        list.textContent = '';
        shown = [];
        let group: HTMLElement | null = null;
        for (const option of Array.from(select.options)) {
            const label = (option.label || option.text).trim();
            if (option.hidden || !label.toLocaleLowerCase().includes(term)) continue;
            const parent = option.parentElement;
            if (parent instanceof HTMLOptGroupElement && parent !== group) {
                group = parent;
                const heading = document.createElement('div');
                heading.className = 'fi-search-select-group';
                heading.textContent = parent.label;
                list.append(heading);
            }
            const row = document.createElement('div');
            row.className = 'fi-search-select-option';
            row.setAttribute('role', 'option');
            row.setAttribute('aria-selected', String(option.selected));
            row.setAttribute('aria-disabled', String(option.disabled));
            row.textContent = label;
            const at = shown.length;
            row.addEventListener('mousemove', () => highlight(at));
            row.addEventListener('click', () => !option.disabled && pick(option));
            list.append(row);
            shown.push({ row, option });
        }
        if (!shown.length) {
            const none = document.createElement('div');
            none.className = 'fi-search-select-none';
            none.textContent = 'No options match your search.';
            list.append(none);
        }
        const chosen = shown.findIndex(({ option }) => option.selected);
        highlight(keep ?? (term ? 0 : Math.max(0, chosen)));
    };

    search.addEventListener('input', (event) => {
        event.stopPropagation();
        draw();
    });
    search.addEventListener('change', (event) => event.stopPropagation());
    element.addEventListener('keydown', (event) => {
        // The list's keys are its own: Escape mustn't also shut the dialog behind it.
        event.stopPropagation();
        if (event.key === 'ArrowDown') highlight(active + 1);
        else if (event.key === 'ArrowUp') highlight(active - 1);
        else if (event.key === 'Enter') {
            const found = shown[active]?.option;
            if (found && !found.disabled) pick(found);
        } else if (event.key === 'Escape') close(true);
        else if (event.key === 'Tab') return close(true);
        else return;
        event.preventDefault();
    });

    // Inside a dialog the list has to be part of it, to be on top and to take the focus.
    const host = select.closest('dialog, .fi-modal') ?? document.body;
    host.append(element);

    const place = () => {
        if (!select.isConnected) return close();
        const from = select.getBoundingClientRect();
        Object.assign(element.style, {
            position: 'fixed',
            top: '0px',
            left: '0px',
            minWidth: `${Math.max(from.width, 192)}px`,
        });
        // A transformed ancestor moves where "fixed" counts from.
        const origin = element.getBoundingClientRect();
        const height = element.offsetHeight;
        const below = from.bottom + 4;
        const top = below + height > window.innerHeight && from.top > height ? from.top - height - 4 : below;
        const left = Math.max(8, Math.min(from.left, window.innerWidth - element.offsetWidth - 8));
        element.style.top = `${top - origin.top}px`;
        element.style.left = `${left - origin.left}px`;
    };
    const outside = (event: Event) => {
        const target = event.target as Node;
        if (!element.contains(target) && target !== select) close();
    };
    const scrolled = (event: Event) => !element.contains(event.target as Node) && place();
    document.addEventListener('mousedown', outside, true);
    window.addEventListener('scroll', scrolled, true);
    window.addEventListener('resize', place);
    popup = {
        select,
        element,
        destroy: () => {
            document.removeEventListener('mousedown', outside, true);
            window.removeEventListener('scroll', scrolled, true);
            window.removeEventListener('resize', place);
            element.remove();
        },
    };

    draw();
    place();
    search.focus();
}

const selectOf = (event: Event) => {
    const select = (event.target as Element | null)?.closest?.('select');
    return select instanceof HTMLSelectElement && !select.disabled ? select : null;
};

export function searchableSelects() {
    const pointer = (event: Event) => {
        const select = selectOf(event);
        if (!select || (event instanceof MouseEvent && event.button !== 0)) return;
        event.preventDefault();
        select.focus();
        open(select);
    };
    document.addEventListener('mousedown', pointer, true);
    document.addEventListener('touchend', pointer, { capture: true, passive: false });
    document.addEventListener(
        'keydown',
        (event) => {
            const select = selectOf(event);
            if (!select || event.ctrlKey || event.metaKey || event.altKey) return;
            const typed = event.key.length === 1 && event.key !== ' ' ? event.key : '';
            if (!typed && !['Enter', ' ', 'ArrowDown', 'ArrowUp'].includes(event.key)) return;
            event.preventDefault();
            event.stopPropagation();
            open(select, typed);
        },
        true,
    );
}
