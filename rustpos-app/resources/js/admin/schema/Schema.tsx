/** A schema: its components in a grid. */
import { memo, type ReactNode, useContext, useSyncExternalStore } from 'react';
import { ActionView } from '../actions';
import { useStore } from '../runtime/context';
import { evaluate } from '../runtime/expressions';
import type { Action, Columns, ComponentNode, Kind } from '../types';
import { cn } from '../ui/cn';
import { grid, gridColumn } from '../ui/layout';
import { ContainerPath } from './context';
import { Entry } from './entries';
import { Field, fieldKinds } from './fields';
import { layouts } from './layouts';

export function Component({ node }: { node: ComponentNode }): ReactNode {
    const Layout = layouts[node.type as Kind];
    if (Layout) return <Layout node={node} />;
    if (fieldKinds.has(node.type)) return <Field node={node} />;
    return <Entry node={node} />;
}

/** Whether the browser's own condition hides it. */
export function useHiddenJs(node: ComponentNode): boolean {
    const store = useStore();
    const container = useContext(ContainerPath);
    const { visibleJs, hiddenJs } = node.props ?? {};
    const hidden = () => {
        if (!visibleJs && !hiddenJs) return false;
        const own = node.path ? node.path.split('.').slice(0, -1).join('.') : container;
        return (
            (visibleJs !== undefined && !evaluate(visibleJs, store, own, node.path)) ||
            (hiddenJs !== undefined && Boolean(evaluate(hiddenJs, store, own, node.path)))
        );
    };
    return useSyncExternalStore(store.subscribe, hidden, hidden);
}

const Cell = memo(function Cell({ node }: { node: ComponentNode }) {
    const hidden = useHiddenJs(node) || node.type === 'Hidden';
    const place = gridColumn(
        node.type === 'Hidden' ? { default: 'hidden' } : node.props?.columnSpan,
        node.props?.columnStart,
    );
    return (
        <div className={cn(place.className, hidden && 'fi-hidden')} style={place.style}>
            <div className="fi-sc-component">
                <Component node={node} />
            </div>
        </div>
    );
});

/** The cells alone, for a grid whose element someone else draws. */
export function Cells({ nodes }: { nodes: ComponentNode[] | undefined }) {
    return nodes?.map((node) => <Cell key={node.key} node={node} />);
}

export function Schema({
    nodes,
    columns,
    className,
    gap = true,
}: {
    nodes: ComponentNode[] | undefined;
    columns?: Columns;
    className?: string;
    gap?: boolean;
}) {
    const layout = grid(columns, gap);
    return (
        <div className={cn(layout.className, className)} style={layout.style}>
            <Cells nodes={nodes} />
        </div>
    );
}

/** A row of texts, icons and actions beside a label or in a header: a dense, inline schema. */
export function Inline({
    align = 'end',
    actions,
    children,
}: {
    align?: 'start' | 'center' | 'end' | 'none';
    actions?: Action[];
    children?: ReactNode[];
}) {
    return (
        <div className={`${align === 'none' ? '' : `fi-align-${align} `}fi-inline fi-sc fi-sc-dense fi-sc-has-gap`}>
            {children?.map(
                (child, index) =>
                    child && (
                        <div key={index}>
                            <div className="fi-sc-component">{child}</div>
                        </div>
                    ),
            )}
            {actions?.map((action, index) => (
                <div key={`${action.name}:${index}`} className="fi-sc-action">
                    <ActionView action={action} />
                </div>
            ))}
        </div>
    );
}
