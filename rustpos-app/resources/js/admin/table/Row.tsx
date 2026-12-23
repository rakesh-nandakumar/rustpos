/** One record's row, redrawn only when its record or its selection changes. */
import { memo, useEffect, useState } from 'react';
import { ActionView, mountAction } from '../actions';
import { str } from '../runtime/state';
import { useStore } from '../runtime/context';
import type { Cell, Json, TableColumn, TableRow } from '../types';
import { tooltipProps } from '../ui/Button';
import { CellContent } from '../ui/cell';
import { cn } from '../ui/cn';
import { colorClasses } from '../ui/colors';
import { followLink } from '../ui/link';
import { choices } from './choices';

const EDITABLE = ['ToggleColumn', 'SelectColumn', 'TextInputColumn', 'CheckboxColumn'];

export const alignClass = (alignment?: string) => alignment && alignment !== 'start' && `fi-align-${alignment}`;

/** A column that saves as it's changed, through `updateTableColumnState`. */
function Editable({ cell, column, record }: { cell: Cell; column: TableColumn; record: string }) {
    const store = useStore();
    const [value, setValue] = useState<Json>(cell.state ?? null);
    useEffect(() => setValue(cell.state ?? null), [cell.state]);
    const save = (next: Json) => {
        setValue(next);
        void store.call('updateTableColumnState', [column.name, record, next]);
    };
    const hidden = <input type="hidden" value={value === true ? 1 : value === false ? 0 : str(value)} />;

    if (cell.type === 'ToggleColumn') {
        const on = Boolean(value);
        return (
            <div className="fi-ta-toggle">
                {hidden}
                <div
                    role="switch"
                    tabIndex={0}
                    aria-checked={on}
                    aria-label={column.label}
                    aria-disabled={cell.disabled || undefined}
                    className={cn(
                        'fi-toggle',
                        on ? 'fi-toggle-on' : 'fi-toggle-off',
                        on && colorClasses('toggle', 'primary'),
                    )}
                    onClick={() => !cell.disabled && save(!on)}
                    onKeyDown={(event) => {
                        if (event.key === ' ' && !cell.disabled) {
                            event.preventDefault();
                            save(!on);
                        }
                    }}
                >
                    <div>
                        <div aria-hidden="true" />
                        <div aria-hidden="true" />
                    </div>
                </div>
            </div>
        );
    }
    if (cell.type === 'CheckboxColumn') {
        return (
            <div className="fi-ta-checkbox">
                {hidden}
                <input
                    type="checkbox"
                    className="fi-checkbox-input"
                    aria-label={column.label}
                    disabled={cell.disabled}
                    checked={Boolean(value)}
                    onChange={(event) => save(event.target.checked)}
                />
            </div>
        );
    }
    if (cell.type === 'SelectColumn') {
        return (
            <div className="fi-ta-select">
                {hidden}
                <div className={cn('fi-input-wrp', cell.disabled && 'fi-disabled')}>
                    <select
                        className="fi-select-input"
                        aria-label={column.label}
                        disabled={cell.disabled}
                        value={str(value)}
                        onChange={(event) => save(event.target.value || null)}
                    >
                        <option value="">{cell.placeholder ?? 'Select an option'}</option>
                        {choices(cell.options ?? [])}
                    </select>
                </div>
            </div>
        );
    }
    return (
        <div className="fi-ta-text-input">
            {hidden}
            <div className={cn('fi-input-wrp', cell.disabled && 'fi-disabled')}>
                <div className="fi-input-wrp-content-ctn">
                    <input
                        type="text"
                        className="fi-input"
                        aria-label={column.label}
                        disabled={cell.disabled}
                        value={str(value)}
                        onChange={(event) => setValue(event.target.value)}
                        onBlur={() => value !== (cell.state ?? null) && save(value)}
                    />
                </div>
            </div>
        </div>
    );
}

function CellElement({ row, cell, column }: { row: TableRow; cell: Cell; column: TableColumn }) {
    const store = useStore();
    const editable = EDITABLE.includes(cell.type);
    const url = cell.url ?? row.url;
    const content = editable ? (
        <Editable cell={cell} column={column} record={row.key} />
    ) : (
        <CellContent cell={cell} prefix="fi-ta" />
    );
    const newTab = cell.url ? cell.newTab : row.newTab;
    // A tooltip of a badge or a copyable value is on the value itself.
    const tooltip = cell.badge ? null : editable ? cell.tooltip : null;

    return (
        <td
            {...(column.attributes as object)}
            className={cn('fi-ta-cell', `fi-ta-cell-${column.name}`, alignClass(cell.alignment ?? column.alignment))}
        >
            {!editable && url ? (
                <a
                    className="fi-ta-col"
                    href={url}
                    target={newTab ? '_blank' : undefined}
                    onClick={(event) => followLink(event, url, newTab)}
                >
                    {content}
                </a>
            ) : !editable && row.action ? (
                <button type="button" className="fi-ta-col" onClick={() => void mountAction(store, row.action!)}>
                    {content}
                </button>
            ) : (
                <div {...tooltipProps(tooltip)} className="fi-ta-col">
                    {content}
                </div>
            )}
        </td>
    );
}

export const Row = memo(function Row({
    row,
    columns,
    striped,
    selectable,
    selected,
    hasActions,
    toggle,
}: {
    row: TableRow;
    columns: TableColumn[];
    striped: boolean;
    selectable: boolean;
    selected: boolean;
    hasActions: boolean;
    toggle: (key: string) => void;
}) {
    return (
        <tr
            className={cn(
                'fi-ta-row',
                { 'fi-clickable': row.url || row.action, 'fi-striped': striped, 'fi-selected': selected },
                row.classes,
            )}
        >
            {selectable && (
                <td className="fi-ta-cell fi-ta-selection-cell">
                    {row.selectable !== false && (
                        <input
                            type="checkbox"
                            className="fi-checkbox-input fi-ta-record-checkbox"
                            aria-label={`Select/deselect item ${row.key} for bulk actions.`}
                            value={row.key}
                            checked={selected}
                            onChange={() => toggle(row.key)}
                        />
                    )}
                </td>
            )}
            {columns.map((column, index) => (
                <CellElement key={column.name} row={row} cell={row.cells[index]} column={column} />
            ))}
            {hasActions && (
                <td className="fi-ta-cell">
                    <div className="fi-ta-actions">
                        {row.actions?.map((action, index) => (
                            <ActionView key={`${action.name}:${index}`} action={action} size="sm" />
                        ))}
                    </div>
                </td>
            )}
        </tr>
    );
});
