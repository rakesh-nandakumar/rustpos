import { type CSSProperties, type ReactNode, useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { cn } from './cn';

interface DropdownProps {
    trigger: (toggle: () => void, open: boolean) => ReactNode;
    children: ReactNode | ((close: () => void) => ReactNode);
    placement?: 'bottom-start' | 'bottom-end' | 'top-start' | 'top-end' | 'right-start';
    width?: string;
    className?: string;
    /** Closes when an item is chosen. A form, such as the filters, stays open. */
    closeOnClick?: boolean;
}

export function Dropdown({
    trigger,
    children,
    placement = 'bottom-start',
    width,
    className,
    closeOnClick,
}: DropdownProps) {
    const [open, setOpen] = useState(false);
    const [style, setStyle] = useState<CSSProperties>();
    const root = useRef<HTMLDivElement>(null);
    const panel = useRef<HTMLDivElement>(null);
    const toggle = useCallback(() => setOpen((value) => !value), []);
    const close = useCallback(() => setOpen(false), []);

    useEffect(() => {
        if (!open) return;
        const outside = (event: Event) => {
            const target = event.target as HTMLElement;
            // Filament's own pickers put their panels on the body.
            if (!root.current?.contains(target) && !target.closest?.('.fi-dropdown-panel, .fi-select-input')) close();
        };
        const escape = (event: KeyboardEvent) => event.key === 'Escape' && close();
        document.addEventListener('mousedown', outside);
        document.addEventListener('keydown', escape);
        return () => {
            document.removeEventListener('mousedown', outside);
            document.removeEventListener('keydown', escape);
        };
    }, [open, close]);

    useLayoutEffect(() => {
        if (!open || !root.current || !panel.current) return setStyle(undefined);
        const place = () => {
            const from = root.current?.getBoundingClientRect();
            const box = panel.current;
            if (!from || !box) return;
            const [side, align] = placement.split('-');
            let left = align === 'end' ? from.right - box.offsetWidth : from.left;
            let top = side === 'top' ? from.top - box.offsetHeight - 8 : from.bottom + 8;
            if (side === 'right') [left, top] = [from.right + 8, from.top];
            // Flip and shift, as Alpine's anchor does.
            if (top + box.offsetHeight > window.innerHeight && from.top > box.offsetHeight) {
                top = from.top - box.offsetHeight - 8;
            }
            left = Math.max(8, Math.min(left, window.innerWidth - box.offsetWidth - 8));
            setStyle({ position: 'fixed', top: Math.max(8, top), left });
        };
        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);
        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open, placement]);

    return (
        <div className={cn('fi-dropdown', className)} ref={root}>
            <div className="fi-dropdown-trigger" aria-expanded={open}>
                {trigger(toggle, open)}
            </div>
            <div
                ref={panel}
                className={cn('fi-dropdown-panel', width && `fi-width-${width}`)}
                style={style}
                data-hidden={open ? undefined : ''}
                onClick={(event) => {
                    if (closeOnClick && (event.target as HTMLElement).closest('.fi-dropdown-list-item')) close();
                }}
            >
                {typeof children === 'function' ? children(close) : children}
            </div>
        </div>
    );
}
