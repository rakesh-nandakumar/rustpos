/** `Repeater`: its rows as cards, as a table, or as single fields. */
import { useState } from 'react';
import { ActionView, mountAction } from '../actions';
import type { Action, ComponentNode, Row } from '../types';
import { Button, IconButton } from '../ui/Button';
import { cn } from '../ui/cn';
import { grid } from '../ui/layout';
import { ContainerPath } from './context';
import { Cells, Schema } from './Schema';
import { useField } from './useField';

/** The repeater's own actions, which work through `mountAction`. */
function useItems(node: ComponentNode) {
    const field = useField(node);
    const props = node.props ?? {};
    const actions = node.itemActions ?? {};
    const rows = node.rows ?? [];
    const can = (name: string, allowed: boolean | undefined, fallback: boolean) =>
        !node.disabled && (allowed ?? fallback) && (actions[name] !== undefined || node.itemActions === undefined);

    const run = (name: string, args: Record<string, string | string[]> = {}) => {
        const mount = actions[name]?.mount ?? { name, context: { schemaComponent: node.key } };
        void mountAction(field.store, { ...mount, arguments: { ...mount.arguments, ...args } });
    };

    return {
        rows,
        run,
        add: can('add', props.addable, true) && (props.maxItems === undefined || rows.length < props.maxItems),
        delete: can('delete', props.deletable, true),
        clone: can('clone', props.cloneable, false),
        reorder: can('reorder', props.reorderable, true) && node.itemActions?.reorder !== undefined,
        buttons: can('moveUp', props.reorderableWithButtons, false),
        addLabel: props.addActionLabel ?? actions.add?.label ?? `Add to ${node.label?.toLowerCase() ?? ''}`,
    };
}

function ItemButton({
    name,
    icon,
    label,
    color,
    disabled,
    loading,
    onClick,
}: {
    name: string;
    icon: string;
    label: string;
    color?: string;
    disabled?: boolean;
    loading?: boolean;
    onClick?: () => void;
}) {
    return (
        <IconButton
            className="fi-ac-icon-btn-action"
            icon={icon}
            label={label}
            size="sm"
            color={color ?? 'gray'}
            disabled={disabled}
            loading={loading}
            onClick={onClick}
            attributes={{ 'data-action': name }}
        />
    );
}

/** What of `useDrag` goes on the element itself. */
const rowProps = (moving: ReturnType<ReturnType<typeof useDrag>>) => ({ ...moving, handle: undefined });

/** Dragging a row onto another moves it there. */
function useDrag(rows: Row[], reorder: (keys: string[]) => void) {
    const [dragged, setDragged] = useState<string | null>(null);
    return (key: string) => ({
        draggable: dragged === key,
        onDragOver: (event: React.DragEvent) => dragged && event.preventDefault(),
        onDrop: (event: React.DragEvent) => {
            event.preventDefault();
            if (!dragged || dragged === key) return;
            const keys = rows.map((row) => row.key);
            keys.splice(keys.indexOf(dragged), 1);
            keys.splice(
                rows.findIndex((row) => row.key === key),
                0,
                dragged,
            );
            reorder(keys);
        },
        onDragEnd: () => setDragged(null),
        handle: () => setDragged(key),
    });
}

interface RowControls {
    items: ReturnType<typeof useItems>;
    row: Row;
    index: number;
}

function Handle({ onPress }: { onPress: () => void }) {
    return (
        <span style={{ display: 'contents' }} onMouseDown={onPress}>
            <ItemButton name="reorder" icon="heroicon-m-arrows-up-down" label="Move" />
        </span>
    );
}

function moves({ items, row, index }: RowControls) {
    return [
        <ItemButton
            key="up"
            name="moveUp"
            icon="heroicon-m-arrow-up"
            label="Move up"
            disabled={index === 0}
            loading={false}
            onClick={() => items.run('moveUp', { item: row.key })}
        />,
        <ItemButton
            key="down"
            name="moveDown"
            icon="heroicon-m-arrow-down"
            label="Move down"
            disabled={index === items.rows.length - 1}
            loading={false}
            onClick={() => items.run('moveDown', { item: row.key })}
        />,
    ];
}

const rowActions = (row: Row, place: string): Action[] => row.actions?.[place] ?? [];

const deleteButton = ({ items, row }: RowControls) => (
    <ItemButton
        name="delete"
        icon="heroicon-m-trash"
        label="Delete"
        color="danger"
        loading={false}
        onClick={() => items.run('delete', { item: row.key })}
    />
);

export function Repeater({ node }: { node: ComponentNode }) {
    const items = useItems(node);
    const props = node.props ?? {};
    const [collapsed, setCollapsed] = useState<Record<string, boolean>>({});
    const drag = useDrag(items.rows, (keys) => items.run('reorder', { items: keys }));
    const isCollapsed = (key: string) => collapsed[key] ?? props.collapsed ?? false;
    const all = (value: boolean) => setCollapsed(Object.fromEntries(items.rows.map((row) => [row.key, value])));
    const columns = typeof props.columns === 'number' ? props.columns : undefined;

    const add = (className: string) =>
        items.add && (
            <div className={className}>
                <Button
                    className="fi-ac-btn-action"
                    label={items.addLabel}
                    size="sm"
                    color="gray"
                    loading={false}
                    onClick={() => items.run('add')}
                />
            </div>
        );

    if (props.tableColumns) {
        // As in Filament: nothing to reorder with one row.
        const reorderColumn = items.rows.length > 1 && (items.reorder || items.buttons);
        return (
            <div role="group" className="fi-fo-table-repeater">
                {items.rows.length > 0 && (
                    <table>
                        <thead>
                            <tr>
                                {reorderColumn && <th className="fi-fo-table-repeater-empty-header-cell" />}
                                {props.tableColumns.map((column) => (
                                    <th
                                        key={column.label}
                                        scope="col"
                                        className={cn(column.alignment && `fi-align-${column.alignment}`)}
                                        style={column.width ? { width: column.width } : undefined}
                                    >
                                        {column.hiddenLabel ? (
                                            <span className="fi-sr-only">{column.label}</span>
                                        ) : (
                                            column.label
                                        )}
                                        {column.markAsRequired && (
                                            <sup className="fi-fo-table-repeater-header-required-mark">*</sup>
                                        )}
                                    </th>
                                ))}
                                <th scope="col" className="fi-fo-table-repeater-empty-header-cell">
                                    <span className="fi-sr-only">Actions</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {items.rows.map((row, index) => {
                                const moving = drag(row.key);
                                const controls = { items, row, index };
                                return (
                                    <tr key={row.key} {...rowProps(moving)}>
                                        {reorderColumn && (
                                            <td>
                                                <div className="fi-fo-table-repeater-actions">
                                                    {items.reorder && (
                                                        <div>
                                                            <Handle onPress={moving.handle} />
                                                        </div>
                                                    )}
                                                    {items.buttons &&
                                                        moves(controls).map((button, at) => (
                                                            <div key={at}>{button}</div>
                                                        ))}
                                                </div>
                                            </td>
                                        )}
                                        <ContainerPath.Provider value={row.path}>
                                            {row.children.map((child) => (
                                                <td
                                                    key={child.key}
                                                    className={cn(child.type === 'Hidden' && 'fi-hidden')}
                                                >
                                                    <Cells nodes={[child]} />
                                                </td>
                                            ))}
                                        </ContainerPath.Provider>
                                        <td>
                                            <div className="fi-fo-table-repeater-actions">
                                                {rowActions(row, 'extra').map((action) => (
                                                    <div key={action.name}>
                                                        <ActionView action={action} view="iconButton" />
                                                    </div>
                                                ))}
                                                {items.clone && (
                                                    <div>
                                                        <ItemButton
                                                            name="clone"
                                                            icon="heroicon-m-square-2-stack"
                                                            label="Clone"
                                                            loading={false}
                                                            onClick={() => items.run('clone', { item: row.key })}
                                                        />
                                                    </div>
                                                )}
                                                {items.delete && <div>{deleteButton(controls)}</div>}
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                )}
                {add('fi-fo-table-repeater-add')}
            </div>
        );
    }

    const layout = grid({ default: 1 }, false);

    if (props.simple) {
        return (
            <div role="group" className="fi-fo-simple-repeater">
                {items.rows.length > 0 && (
                    <ul className={cn('fi-fo-simple-repeater-items', layout.className)} style={layout.style}>
                        {items.rows.map((row, index) => {
                            const moving = drag(row.key);
                            const controls = { items, row, index };
                            return (
                                <li key={row.key} className="fi-fo-simple-repeater-item" {...rowProps(moving)}>
                                    <div className="fi-fo-simple-repeater-item-content">
                                        <ContainerPath.Provider value={row.path}>
                                            <Schema nodes={row.children} />
                                        </ContainerPath.Provider>
                                    </div>
                                    <ul className="fi-fo-simple-repeater-item-actions">
                                        {items.reorder && (
                                            <li>
                                                <Handle onPress={moving.handle} />
                                            </li>
                                        )}
                                        {items.buttons &&
                                            moves(controls).map((button, at) => <li key={at}>{button}</li>)}
                                        {items.delete && <li>{deleteButton(controls)}</li>}
                                    </ul>
                                </li>
                            );
                        })}
                    </ul>
                )}
                {add('fi-fo-simple-repeater-add')}
            </div>
        );
    }

    return (
        <div role="group" className={cn('fi-fo-repeater', props.collapsible && 'fi-collapsible')}>
            {props.collapsible && items.rows.length > 1 && (
                <div className="fi-fo-repeater-actions">
                    {[true, false].map((value) => (
                        <span key={String(value)}>
                            <button
                                type="button"
                                className="fi-ac-link-action fi-link fi-size-sm"
                                onClick={() => all(value)}
                            >
                                <span className="fi-link-label">{value ? 'Collapse all' : 'Expand all'}</span>
                            </button>
                        </span>
                    ))}
                </div>
            )}
            {items.rows.length > 0 && (
                <ul className={cn('fi-fo-repeater-items', layout.className)} style={layout.style}>
                    {items.rows.map((row, index) => {
                        const moving = drag(row.key);
                        const controls = { items, row, index };
                        const hasHeader =
                            items.reorder ||
                            items.buttons ||
                            items.clone ||
                            items.delete ||
                            props.collapsible ||
                            row.label;
                        return (
                            <li
                                key={row.key}
                                className={cn('fi-fo-repeater-item', {
                                    'fi-fo-repeater-item-has-header': hasHeader,
                                    'fi-collapsed': isCollapsed(row.key),
                                })}
                                {...rowProps(moving)}
                            >
                                {hasHeader && (
                                    <div className="fi-fo-repeater-item-header">
                                        {(items.reorder || items.buttons) && (
                                            <ul className="fi-fo-repeater-item-header-start-actions">
                                                {items.reorder && (
                                                    <li>
                                                        <Handle onPress={moving.handle} />
                                                    </li>
                                                )}
                                                {items.buttons &&
                                                    moves(controls).map((button, at) => <li key={at}>{button}</li>)}
                                            </ul>
                                        )}
                                        {row.label && (
                                            <h2 className="fi-fo-repeater-item-header-label fi-truncated">
                                                {row.label}
                                            </h2>
                                        )}
                                        <ul className="fi-fo-repeater-item-header-end-actions">
                                            {rowActions(row, 'extra').map((action) => (
                                                <li key={action.name}>
                                                    <ActionView action={action} view="iconButton" />
                                                </li>
                                            ))}
                                            {items.clone && (
                                                <li>
                                                    <ItemButton
                                                        name="clone"
                                                        icon="heroicon-m-square-2-stack"
                                                        label="Clone"
                                                        loading={false}
                                                        onClick={() => items.run('clone', { item: row.key })}
                                                    />
                                                </li>
                                            )}
                                            {items.delete && <li>{deleteButton(controls)}</li>}
                                            {props.collapsible && (
                                                <li className="fi-fo-repeater-item-header-collapsible-actions">
                                                    {[true, false].map((value) => (
                                                        <div
                                                            key={String(value)}
                                                            className={`fi-fo-repeater-item-header-${value ? 'collapse' : 'expand'}-action`}
                                                        >
                                                            <ItemButton
                                                                name={value ? 'collapse' : 'expand'}
                                                                icon={
                                                                    value
                                                                        ? 'heroicon-m-chevron-up'
                                                                        : 'heroicon-m-chevron-down'
                                                                }
                                                                label={value ? 'Collapse' : 'Expand'}
                                                                onClick={() =>
                                                                    setCollapsed((old) => ({
                                                                        ...old,
                                                                        [row.key]: value,
                                                                    }))
                                                                }
                                                            />
                                                        </div>
                                                    ))}
                                                </li>
                                            )}
                                        </ul>
                                    </div>
                                )}
                                <div className="fi-fo-repeater-item-content">
                                    <ContainerPath.Provider value={row.path}>
                                        <Schema nodes={row.children} columns={columns} />
                                    </ContainerPath.Provider>
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}
            {add('fi-fo-repeater-add')}
        </div>
    );
}
