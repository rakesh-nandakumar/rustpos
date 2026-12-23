/** Filament's `$store.sidebar`: whether it's open, and which groups are folded. */

export interface SidebarState {
    open: boolean;
    collapsed: readonly string[];
}

const desktop = () => typeof window !== 'undefined' && window.matchMedia('(min-width: 1024px)').matches;
const read = <T>(key: string, fallback: T): T => {
    if (typeof localStorage === 'undefined') return fallback;
    try {
        return (JSON.parse(localStorage.getItem(key) ?? 'null') as T) ?? fallback;
    } catch {
        return fallback;
    }
};
const write = (key: string, value: unknown) => {
    if (typeof localStorage !== 'undefined') localStorage.setItem(key, JSON.stringify(value));
};

const initial: SidebarState = { open: false, collapsed: [] };
let state = initial;
const listeners = new Set<() => void>();
const change = (patch: Partial<SidebarState>) => {
    state = { ...state, ...patch };
    listeners.forEach((listener) => listener());
};

export const sidebar = {
    subscribe(this: void, listener: () => void): () => void {
        listeners.add(listener);
        return () => listeners.delete(listener);
    },
    get: (): SidebarState => state,
    server: (): SidebarState => ({ open: true, collapsed: [] }),
    /** Reads what the user left; `defaults` are the groups that start folded. */
    load(defaults: string[]): void {
        change({
            open: desktop() && read('isOpenDesktop', true),
            collapsed: read<string[] | null>('collapsedGroups', null) ?? defaults,
        });
    },
    setOpen(open: boolean): void {
        if (desktop()) write('isOpenDesktop', open);
        change({ open });
    },
    toggleGroup(label: string): void {
        const collapsed = state.collapsed.includes(label)
            ? state.collapsed.filter((other) => other !== label)
            : [...state.collapsed, label];
        write('collapsedGroups', collapsed);
        change({ collapsed });
    },
};

export type Theme = 'light' | 'dark' | 'system';

export const currentTheme = (): Theme =>
    typeof localStorage === 'undefined' ? 'system' : ((localStorage.getItem('theme') as Theme | null) ?? 'system');

export function applyTheme(theme: Theme = currentTheme()): 'light' | 'dark' {
    localStorage.setItem('theme', theme);
    const dark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
    window.dispatchEvent(new CustomEvent('theme-changed', { detail: theme }));
    return dark ? 'dark' : 'light';
}
