/** Alpine, which Filament's own JavaScript runs on. */
export interface AlpineLike {
    plugin(plugin: unknown): void;
    morph(from: Element, to: Element, options?: Record<string, unknown>): void;
    magic(name: string, callback: (element: HTMLElement) => unknown): void;
    store(name: string, value?: unknown): unknown;
    data(name: string, callback: (...args: unknown[]) => unknown): void;
    interceptor(
        callback: (
            initialValue: unknown,
            getter: () => unknown,
            setter: (value: unknown) => void,
            path: string,
            key: string,
        ) => unknown,
    ): (initialValue: unknown) => unknown;
    effect(callback: () => void): unknown;
    release(effect: unknown): void;
    reactive<T>(value: T): T;
    evaluate(element: Element, expression: string, extras?: Record<string, unknown>): unknown;
    initTree(element: Element): void;
    destroyTree(element: Element): void;
    start(): void;
}

declare global {
    interface Window {
        Alpine?: AlpineLike;
        Livewire?: unknown;
        filamentData?: unknown;
    }
}
