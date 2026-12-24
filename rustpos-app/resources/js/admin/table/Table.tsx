/** `filament/tables`' view: header, toolbar, filters, records and pagination. */
import { Fragment, useCallback, useState } from 'react';
import { ActionView } from '../actions';
import { str } from '../runtime/state';
import { useLoading, useStore, useValue } from '../runtime/context';
import { ContainerPath } from '../schema/context';
import { Cells } from '../schema/Schema';
import type { Action, Json, Summary, TableColumn, TableNode, TableRow } from '../types';
import { Badge, Button, IconButton, Link } from '../ui/Button';
import { cn } from '../ui/cn';
import { Dropdown } from '../ui/Dropdown';
import { Html } from '../ui/Html';
import { Icon, LoadingIndicator } from '../ui/Icon';
import { grid, InputWrapper } from '../ui/layout';
import { Pagination } from './Pagination';
import { alignClass, Row } from './Row';

const strings = (value: Json | undefined): string[] => (Array.isArray(value) ? value.map(String) : []);

function Search({ placeholder }: { placeholder: string }) {
    const store = useStore();
    const value = str(useValue('tableSearch'));
    const loading = useLoading('*');
    return (
        <div className="fi-ta-search-field">
            <label className="fi-sr-only">{placeholder}</label>
            <InputWrapper prefixIcon="heroicon-m-magnifying-glass" inlinePrefix loading={loading}>
                <input
                    type="search"
                    className="fi-input fi-input-has-inline-prefix"
                    autoComplete="off"
                    maxLength={1000}
                    placeholder={placeholder}
                    value={value}
                    onChange={(event) => store.set('tableSearch', event.target.value, 500)}
                />
            </InputWrapper>
        </div>
    );
}

type Filters = NonNullable<TableNode['filters']>;

function FilterPanel({ filters }: { filters: Filters }) {
    const store = useStore();
    const resetting = useLoading('resetTableFiltersForm');
    const layout = grid(filters.columns ?? { default: 1 });
    return (
        <div className="fi-ta-filters">
            <div className="fi-ta-filters-header">
                <h3 className="fi-ta-filters-heading">Filters</h3>
                <div>
                    <Link
                        label="Reset"
                        color="danger"
                        loading={resetting}
                        onClick={() => void store.call('resetTableFiltersForm')}
                    />
                </div>
            </div>
            <div className={layout.className} style={layout.style}>
                <ContainerPath.Provider value={filters.path ?? 'tableFilters'}>
                    <Cells nodes={filters.form} />
                </ContainerPath.Provider>
            </div>
            {filters.deferred && (
                <div className="fi-ta-filters-apply-action-ctn">
                    <Button
                        label="Apply filters"
                        color="primary"
                        onClick={() => void store.call('applyTableFilters')}
                    />
                </div>
            )}
        </div>
    );
}

function ColumnManager({ columns }: { columns: NonNullable<TableNode['toggleableColumns']> }) {
    const store = useStore();
    const [changed, setChanged] = useState<Record<string, boolean>>({});
    const apply = () => {
        for (const column of columns) {
            if (changed[column.name] !== undefined && changed[column.name] !== column.visible) {
                void store.call('toggleTableColumn', [column.name]);
            }
        }
        setChanged({});
    };

    return (
        <Dropdown
            className="fi-ta-col-manager-dropdown"
            width="xs"
            placement="bottom-end"
            trigger={(toggle) => (
                <IconButton
                    className="fi-ac-icon-btn-action fi-force-enabled"
                    icon="heroicon-m-view-columns"
                    label="Column manager"
                    color="gray"
                    onClick={toggle}
                />
            )}
        >
            <div className="fi-ta-col-manager">
                <div className="fi-ta-col-manager-header">
                    <h3 className="fi-ta-col-manager-heading">Columns</h3>
                    <div>
                        <Link label="Reset" color="danger" loading={false} onClick={() => setChanged({})} />
                    </div>
                </div>
                <div
                    className="fi-ta-col-manager-items fi-grid fi-grid-direction-col lg:fi-grid-cols"
                    style={{ '--cols-default': 1, '--cols-lg': 1 } as Record<string, number>}
                >
                    {columns.map((column) => (
                        <div key={column.name} className="fi-ta-col-manager-item">
                            <label className="fi-ta-col-manager-label">
                                <input
                                    type="checkbox"
                                    className="fi-checkbox-input fi-valid"
                                    checked={changed[column.name] ?? column.visible}
                                    onChange={(event) =>
                                        setChanged((old) => ({ ...old, [column.name]: event.target.checked }))
                                    }
                                />
                                <span>{column.label}</span>
                            </label>
                        </div>
                    ))}
                </div>
                <div className="fi-ta-col-manager-actions-ctn">
                    <Button className="fi-ac-btn-action" label="Apply columns" color="primary" onClick={apply} />
                </div>
            </div>
        </Dropdown>
    );
}

/** Bulk actions show once something is selected, as in Filament. */
function BulkActions({ actions, selected }: { actions: Action[]; selected: number }) {
    return (
        <span style={{ display: 'contents' }} data-hidden={selected ? undefined : ''}>
            {actions.map((action, index) => (
                <ActionView key={`${action.name}:${index}`} action={action} />
            ))}
        </span>
    );
}

function SummaryRows({ table, lead, trail }: { table: TableNode; lead: number; trail: number }) {
    const { summaries, columns } = table;
    if (!summaries) return null;
    const { page, all, label } = summaries;
    const blank = (count: number) => Array.from({ length: count }, (_, index) => <td key={index} />);
    const align = (column: TableColumn) => `fi-align-${column.alignment ?? 'start'}`;
    const summed = columns.map((_, index) => all[index].length > 0);
    // The heading reaches up to the first column with a total.
    const first = summed.indexOf(true, 1);
    const span = first === -1 ? columns.length : first;
    const row = (heading: string, values: Summary[][], striped: boolean) => (
        <tr className={cn('fi-ta-row fi-ta-summary-row', striped && 'fi-striped')}>
            {blank(lead)}
            <th
                scope="row"
                colSpan={span > 1 ? span : undefined}
                className={cn('fi-ta-cell', align(columns[0]), 'fi-ta-summary-row-heading-cell')}
            >
                {heading}
            </th>
            {columns.slice(span).map((column, index) => (
                <td key={column.name} className={cn('fi-ta-cell', align(column))}>
                    {values[span + index].map((summary, at) => (
                        <div key={at} className="fi-ta-text-summary">
                            {summary.label && <span className="fi-ta-text-summary-label">{summary.label}</span>}
                            <span>{summary.text}</span>
                        </div>
                    ))}
                </td>
            ))}
            {blank(trail)}
        </tr>
    );

    return (
        <>
            {page && (
                <tr className="fi-ta-row fi-ta-summary-header-row fi-striped">
                    {blank(lead)}
                    {columns.map((column, index) =>
                        index === 0 || summed[index] ? (
                            <th
                                key={column.name}
                                scope="col"
                                className={cn(
                                    'fi-ta-cell fi-ta-summary-header-cell',
                                    index === 0 ? 'fi-align-start' : align(column),
                                )}
                            >
                                {index === 0 ? 'Summary' : column.label}
                            </th>
                        ) : (
                            <td key={column.name} className="fi-ta-cell fi-ta-summary-header-cell" />
                        ),
                    )}
                    {blank(trail)}
                </tr>
            )}
            {page && row('This page', page, false)}
            {row(page ? `All ${label}` : 'Summary', all, !page)}
        </>
    );
}

function HeaderCell({ column }: { column: TableColumn }) {
    const store = useStore();
    const loading = useLoading('sortTable');
    return (
        <th
            {...(column.attributes as object)}
            scope="col"
            aria-sort={
                column.sortable
                    ? column.direction === 'asc'
                        ? 'ascending'
                        : column.direction === 'desc'
                          ? 'descending'
                          : 'none'
                    : undefined
            }
            className={cn(
                'fi-ta-header-cell',
                `fi-ta-header-cell-${column.name}`,
                column.direction && 'fi-ta-header-cell-sorted',
                alignClass(column.alignment),
            )}
        >
            {column.sortable ? (
                <button
                    type="button"
                    className="fi-ta-header-cell-sort-btn"
                    onClick={() => void store.call('sortTable', [column.name])}
                >
                    {column.label}
                    <Icon
                        name={
                            column.direction === 'asc'
                                ? 'heroicon-m-chevron-up'
                                : column.direction === 'desc'
                                  ? 'heroicon-m-chevron-down'
                                  : 'heroicon-m-chevron-up-down'
                        }
                    />
                    <LoadingIndicator loading={loading} />
                </button>
            ) : (
                column.label
            )}
        </th>
    );
}

function Records({
    table,
    selected,
    toggle,
    toggleAll,
}: {
    table: TableNode;
    selected: string[];
    toggle: (key: string) => void;
    toggleAll: (checked: boolean) => void;
}) {
    const hasActions = table.rows.some((row) => row.actions?.length);
    const selectable = Boolean(table.selectable) && table.rows.length > 0;
    const width = table.columns.length + Number(selectable) + Number(hasActions);
    const chosen = new Set(selected);
    const onPage = table.rows.filter((row) => row.selectable !== false).map((row) => row.key);
    let group: string | undefined;

    const groupHeader = (row: TableRow) => {
        if (!row.group || row.group.key === group) return null;
        group = row.group.key;
        return (
            <tr className="fi-ta-row fi-ta-group-header-row">
                <td colSpan={width} className="fi-ta-group-header-cell">
                    <div className="fi-ta-group-header">
                        <div>
                            <h2 className="fi-ta-group-heading">{row.group.title}</h2>
                            {row.group.description && (
                                <p className="fi-ta-group-description">{row.group.description}</p>
                            )}
                        </div>
                    </div>
                </td>
            </tr>
        );
    };

    return (
        <table className="fi-ta-table" aria-label={table.heading ?? 'records'}>
            <thead>
                <tr>
                    {selectable && (
                        <th className="fi-ta-cell fi-ta-selection-cell" scope="col">
                            <input
                                type="checkbox"
                                className="fi-checkbox-input fi-ta-page-checkbox"
                                aria-label="Select/deselect all items for bulk actions."
                                checked={onPage.length > 0 && onPage.every((key) => chosen.has(key))}
                                onChange={(event) => toggleAll(event.target.checked)}
                            />
                        </th>
                    )}
                    {table.columns.map((column) => (
                        <HeaderCell key={column.name} column={column} />
                    ))}
                    {hasActions && (
                        <th
                            className="fi-ta-actions-header-cell fi-ta-empty-header-cell"
                            scope="col"
                            aria-label="Actions"
                        />
                    )}
                </tr>
            </thead>
            {table.rows.length > 0 && (
                <tbody>
                    {table.rows.map((row, index) => (
                        <Fragment key={row.key}>
                            {groupHeader(row)}
                            <Row
                                row={row}
                                columns={table.columns}
                                striped={Boolean(table.striped) && index % 2 === 1}
                                selectable={selectable}
                                selected={chosen.has(row.key)}
                                hasActions={hasActions}
                                toggle={toggle}
                            />
                        </Fragment>
                    ))}
                    <SummaryRows table={table} lead={Number(selectable)} trail={Number(hasActions)} />
                </tbody>
            )}
        </table>
    );
}

export function TableView({ table }: { table: TableNode }) {
    const store = useStore();
    const selected = strings(useValue('selectedTableRecords'));
    const grouping = str(useValue('tableGrouping'));
    const filters = table.filters;
    const [filtersOpen, setFiltersOpen] = useState(Boolean(filters?.open));
    const selecting = useLoading('getAllSelectableTableRecordKeys');
    const removing = useLoading('removeTableFilters');
    const above = filters?.layout?.startsWith('aboveContent');
    const collapsible = filters?.layout === 'aboveContentCollapsible';
    const indicators = filters?.indicators ?? [];
    const pages = table.pagination;

    const select = useCallback((keys: string[]) => store.set('selectedTableRecords', keys), [store]);
    const toggle = useCallback(
        (key: string) => {
            const now = strings(store.get('selectedTableRecords'));
            select(now.includes(key) ? now.filter((other) => other !== key) : [...now, key]);
        },
        [store, select],
    );
    const toggleAll = (checked: boolean) => {
        const onPage = table.rows.filter((row) => row.selectable !== false).map((row) => row.key);
        select(checked ? [...new Set([...selected, ...onPage])] : selected.filter((key) => !onPage.includes(key)));
    };
    const selectEverything = () =>
        void store.call('getAllSelectableTableRecordKeys').then((keys) => select(strings(keys)));

    const hasHeader = Boolean(table.heading || table.descriptionHtml || table.headerActions?.length);
    const hasToolbar = Boolean(
        table.search || table.bulkActions?.length || table.toggleableColumns?.length || table.groups?.length || filters,
    );
    const count = indicators.length;
    const trigger = (click: () => void, label?: string) =>
        label ? (
            <Button
                className="fi-ac-btn-action fi-force-enabled"
                label={label}
                icon="heroicon-c-funnel"
                color="gray"
                outlined
                size="sm"
                badge={count || undefined}
                onClick={click}
            />
        ) : (
            <IconButton
                className="fi-ac-icon-btn-action"
                icon="heroicon-m-funnel"
                label="Filter"
                color="gray"
                badge={count || undefined}
                onClick={click}
            />
        );

    return (
        <div className="fi-ta">
            <input type="hidden" value={pages?.total ?? (table.rows.length || '')} readOnly />
            <div
                className={cn('fi-ta-ctn fi-ta-ctn-with-footer', (hasHeader || hasToolbar) && 'fi-ta-ctn-with-header')}
            >
                <div className="fi-ta-main">
                    {(hasHeader || hasToolbar) && (
                        <div className="fi-ta-header-ctn">
                            {hasHeader && (
                                <div className="fi-ta-header fi-ta-header-adaptive-actions-position">
                                    {(table.heading || table.descriptionHtml) && (
                                        <div>
                                            {table.heading && <h2 className="fi-ta-header-heading">{table.heading}</h2>}
                                            {table.descriptionHtml && (
                                                <p
                                                    className="fi-ta-header-description"
                                                    dangerouslySetInnerHTML={{ __html: table.descriptionHtml }}
                                                />
                                            )}
                                        </div>
                                    )}
                                    {table.headerActions && (
                                        <div className="fi-ta-actions fi-align-start fi-wrapped">
                                            {table.headerActions.map((action, index) => (
                                                <ActionView key={`${action.name}:${index}`} action={action} />
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}
                            {filters && above && (
                                <div className="fi-ta-filters-above-content-ctn">
                                    <div
                                        style={{ display: 'contents' }}
                                        data-hidden={collapsible && !filtersOpen ? '' : undefined}
                                    >
                                        <FilterPanel filters={filters} />
                                    </div>
                                    {collapsible && (
                                        <span className="fi-ta-filters-trigger-action-ctn">
                                            {trigger(() => setFiltersOpen(!filtersOpen), 'Show / hide filters')}
                                        </span>
                                    )}
                                </div>
                            )}
                            {hasToolbar && (
                                <div className="fi-ta-header-toolbar">
                                    <div className="fi-ta-actions fi-align-start fi-wrapped">
                                        {table.bulkActions && (
                                            <BulkActions actions={table.bulkActions} selected={selected.length} />
                                        )}
                                        {table.groups && table.groups.length > 0 && (
                                            <label className="fi-ta-grouping-settings-fields">
                                                <InputWrapper prefix="Group by">
                                                    <select
                                                        className="fi-select-input"
                                                        value={grouping}
                                                        onChange={(event) =>
                                                            store.set(
                                                                'tableGrouping',
                                                                event.target.value || null,
                                                                'change',
                                                            )
                                                        }
                                                    >
                                                        <option value="">-</option>
                                                        {table.groups.map((group) => (
                                                            <option key={group.value} value={group.value}>
                                                                {group.label}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </InputWrapper>
                                            </label>
                                        )}
                                    </div>
                                    <div>
                                        {table.search && <Search placeholder={table.search.placeholder} />}
                                        {filters && !above && (
                                            <Dropdown
                                                className="fi-ta-filters-dropdown"
                                                width={filters.width ?? 'xs'}
                                                placement="bottom-end"
                                                trigger={(open) => trigger(open)}
                                            >
                                                <FilterPanel filters={filters} />
                                            </Dropdown>
                                        )}
                                        {table.toggleableColumns && table.toggleableColumns.length > 0 && (
                                            <ColumnManager columns={table.toggleableColumns} />
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                    {table.selectable && (
                        <div
                            className="fi-ta-selection-indicator"
                            role="status"
                            aria-live="polite"
                            aria-atomic="true"
                            data-hidden={selected.length ? undefined : ''}
                        >
                            <div>
                                <LoadingIndicator loading={selecting} />
                                <span>
                                    {selected.length > 0 &&
                                        `${selected.length} record${selected.length === 1 ? '' : 's'} selected`}
                                </span>
                            </div>
                            <div>
                                <div className="fi-ta-selection-indicator-actions-ctn">
                                    <Link
                                        label={`Select all ${pages?.total ?? table.rows.length}`}
                                        color="primary"
                                        onClick={selectEverything}
                                    />
                                    <Link label="Deselect all" color="danger" onClick={() => select([])} />
                                </div>
                            </div>
                        </div>
                    )}
                    {indicators.length > 0 && (
                        <div className="fi-ta-filter-indicators">
                            <div>
                                <span className="fi-ta-filter-indicators-label">Active filters</span>
                                <div className="fi-ta-filter-indicators-badges-ctn">
                                    {indicators.map((indicator) => (
                                        <Badge
                                            key={`${indicator.filter}:${indicator.field}:${indicator.label}`}
                                            deleteLabel="Remove filter"
                                            onDelete={() =>
                                                void store.call(
                                                    'removeTableFilter',
                                                    indicator.field
                                                        ? [indicator.filter, indicator.field]
                                                        : [indicator.filter],
                                                )
                                            }
                                        >
                                            {indicator.label}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                            <IconButton
                                className="fi-ac-icon-btn-action"
                                icon="heroicon-m-x-mark"
                                label="Remove all filters"
                                loading={removing}
                                color="gray"
                                size="sm"
                                onClick={() => void store.call('removeTableFilters')}
                                attributes={{ title: undefined }}
                            />
                        </div>
                    )}
                    <div className="fi-ta-content-ctn fi-fixed-positioning-context">
                        <div className="fi-sr-only" role="status" aria-live="polite" aria-atomic="true">
                            {(pages?.total ?? table.rows.length) === 0
                                ? 'No results'
                                : `${pages?.total ?? table.rows.length} results`}
                        </div>
                        {table.contentHtml ? (
                            <Html html={table.contentHtml} />
                        ) : (
                            <Records table={table} selected={selected} toggle={toggle} toggleAll={toggleAll} />
                        )}
                    </div>
                    {table.rows.length === 0 && table.empty && (
                        <div className="fi-ta-empty-state" role="status">
                            <div className="fi-ta-empty-state-content">
                                <div className="fi-ta-empty-state-icon-bg">
                                    <Icon name={table.empty.icon ?? 'heroicon-o-x-mark'} size="lg" />
                                </div>
                                <h2 className="fi-ta-empty-state-heading">{table.empty.heading}</h2>
                                {table.empty.description && (
                                    <p className="fi-ta-empty-state-description">{table.empty.description}</p>
                                )}
                                {table.empty.actions && (
                                    <div className="fi-ta-actions fi-align-center fi-wrapped">
                                        {table.empty.actions.map((action, index) => (
                                            <ActionView key={`${action.name}:${index}`} action={action} />
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                    )}
                    {pages && pages.total > 0 && (
                        <Pagination
                            pages={pages}
                            go={(page) => void store.call('gotoPage', [page])}
                            perPage={(value) => store.set('tableRecordsPerPage', value, 'change')}
                        />
                    )}
                </div>
            </div>
        </div>
    );
}
