/** A resource's or custom page: header, widgets, content, form actions and relation managers. */
import { type ReactNode, useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { ActionView } from '../actions';
import { Modals } from '../Modal';
import { str } from '../runtime/state';
import { useLoading, useSnapshot, useStore, useValue } from '../runtime/context';
import { Cells, Schema } from '../schema/Schema';
import type { Action, ComponentNode, Columns, PageTabs, PageView } from '../types';
import { Badge, Button } from '../ui/Button';
import { cn } from '../ui/cn';
import { Dropdown } from '../ui/Dropdown';
import { Html } from '../ui/Html';
import { Icon, LoadingIndicator } from '../ui/Icon';
import { followLink } from '../ui/link';
import { grid } from '../ui/layout';
import { ScreenView } from '../Screen';

export function Breadcrumbs({ items }: { items: NonNullable<PageView['breadcrumbs']> }) {
    return (
        <nav aria-label="Breadcrumb" className="fi-breadcrumbs">
            <ol className="fi-breadcrumbs-list">
                {items.map((item, index) => (
                    <li key={index} className="fi-breadcrumbs-item">
                        {index > 0 && (
                            <>
                                <Icon
                                    name="heroicon-m-chevron-right"
                                    className="fi-breadcrumbs-item-separator fi-ltr"
                                />
                                <Icon name="heroicon-m-chevron-left" className="fi-breadcrumbs-item-separator fi-rtl" />
                            </>
                        )}
                        {item.url ? (
                            <a
                                className="fi-breadcrumbs-item-label"
                                href={item.url}
                                onClick={(event) => followLink(event, item.url as string)}
                            >
                                {item.label}
                            </a>
                        ) : (
                            <span className="fi-breadcrumbs-item-label" aria-current="page">
                                {item.label}
                            </span>
                        )}
                    </li>
                ))}
            </ol>
        </nav>
    );
}

export function PageHeader({
    heading,
    subheading,
    breadcrumbs,
    actions,
}: {
    heading?: string | null;
    subheading?: string | null;
    breadcrumbs?: PageView['breadcrumbs'];
    actions?: Action[];
}) {
    return (
        <header className={cn('fi-header', Boolean(breadcrumbs?.length) && 'fi-header-has-breadcrumbs')}>
            <div>
                {breadcrumbs && breadcrumbs.length > 0 && <Breadcrumbs items={breadcrumbs} />}
                {heading && <h1 className="fi-header-heading">{heading}</h1>}
                {subheading && <p className="fi-header-subheading">{subheading}</p>}
            </div>
            {actions && actions.length > 0 && (
                <div className="fi-header-actions-ctn">
                    <div className="fi-ac fi-align-start">
                        {actions.map((action, index) => (
                            <ActionView key={`${action.name}:${index}`} action={action} />
                        ))}
                    </div>
                </div>
            )}
        </header>
    );
}

function Tabs({ tabs, property, label }: { tabs: PageTabs; property: string; label: string }) {
    const store = useStore();
    const chosen = useValue(property);
    const active = chosen === null || chosen === undefined ? tabs.active : str(chosen);

    return (
        <nav className="fi-tabs" aria-label={label} role="tablist">
            {tabs.items.map((tab) => (
                <button
                    key={tab.key}
                    type="button"
                    role="tab"
                    aria-selected={tab.key === active}
                    className={cn('fi-tabs-item', tab.key === active && 'fi-active')}
                    onClick={() => store.set(property, tab.key, 'change')}
                >
                    {tab.icon && <Icon name={tab.icon} />}
                    <span className="fi-tabs-item-label">{tab.label}</span>
                    {tab.badge !== null && tab.badge !== undefined && (
                        <Badge size="sm" color={('badgeColor' in tab && tab.badgeColor) || 'primary'}>
                            {tab.badge}
                        </Badge>
                    )}
                </button>
            ))}
        </nav>
    );
}

function Widgets({ nodes, columns, className }: { nodes?: ComponentNode[]; columns?: Columns; className: string }) {
    if (!nodes?.length) return null;
    const layout = grid(columns ?? { default: 1, md: 2 });
    return (
        <div className={cn(layout.className, className)} style={layout.style}>
            {nodes.map((node) =>
                // A widget places itself in the grid.
                node.type === 'Embedded' ? (
                    <Widget key={node.key} node={node} />
                ) : (
                    <Cells key={node.key} nodes={[node]} />
                ),
            )}
        </div>
    );
}

function Widget({ node }: { node: ComponentNode }): ReactNode {
    return node.screen ? <ScreenView data={node.screen} /> : null;
}

/** A screen inside the page's own HTML, at the place that the HTML keeps for it. */
function EmbeddedInHtml({ node }: { node: ComponentNode }): ReactNode {
    const [place, setPlace] = useState<Element | null>(null);
    useEffect(() => setPlace(document.querySelector(`[data-embedded="${node.key}"]`)), [node.key]);
    return place && createPortal(<Widget node={node} />, place);
}

/** The record's pages on a small screen, where the tabs are hidden. */
function SubNavigationMenu({ items }: { items: NonNullable<PageView['subNavigation']> }) {
    return (
        <>
            <div className="fi-page-main-sub-navigation-mobile-menu-render-hook-ctn" />
            <Dropdown
                className="fi-page-sub-navigation-dropdown"
                width="xs"
                trigger={(toggle) => (
                    <Button
                        color="gray"
                        icon="heroicon-m-chevron-down"
                        iconAfter
                        label={items.find((item) => item.active)?.label ?? ''}
                        onClick={toggle}
                    />
                )}
            >
                <div className="fi-dropdown-list">
                    {items.map((item) => (
                        <a
                            key={item.url}
                            href={item.url}
                            aria-current={item.active ? 'page' : undefined}
                            className="fi-dropdown-list-item"
                            onClick={(event) => followLink(event, item.url)}
                        >
                            {item.icon && <Icon name={item.icon} />}
                            <span className="fi-dropdown-list-item-label">{item.label}</span>
                        </a>
                    ))}
                </div>
            </Dropdown>
            <div className="fi-page-main-sub-navigation-mobile-menu-render-hook-ctn" />
        </>
    );
}

/** Warns before the form's changes are lost, as `unsavedChangesAlerts()` does. */
function useUnsavedAlert(enabled: boolean) {
    const store = useStore();
    useEffect(() => {
        if (!enabled) return;
        const warn = (event: BeforeUnloadEvent) => {
            if (store.isDirty()) event.preventDefault();
        };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [enabled, store]);
}

export function Page({ view, unsavedAlerts }: { view: PageView; unsavedAlerts?: boolean }) {
    const store = useStore();
    const saving = useLoading(view.submit ?? undefined);
    const busy = useSnapshot((snapshot) => snapshot.loading.size > 0);
    useUnsavedAlert(Boolean(unsavedAlerts && view.submit));

    const subNavigation = view.subNavigation?.length ? view.subNavigation : null;
    const content = view.content?.length ? <Schema nodes={view.content} /> : null;
    const actions = view.formActions?.length ? (
        <div className={cn('fi-sc-actions', view.stickyFormActions && 'fi-sticky')}>
            <div className="fi-ac">
                {view.formActions.map((action, index) => (
                    <ActionView key={`${action.name}:${index}`} action={action} />
                ))}
            </div>
        </div>
    ) : null;

    return (
        <div
            className={cn(
                'fi-page',
                subNavigation && 'fi-page-has-sub-navigation fi-page-has-sub-navigation-top',
                `fi-resource-${view.kind}`,
            )}
            aria-busy={busy || undefined}
        >
            <div className="fi-page-header-main-ctn">
                {subNavigation && <SubNavigationMenu items={subNavigation} />}
                {Boolean(view.heading || view.breadcrumbs?.length || view.headerActions?.length) && (
                    <PageHeader
                        heading={view.heading}
                        subheading={view.subheading}
                        breadcrumbs={view.breadcrumbs}
                        actions={view.headerActions}
                    />
                )}
                <div className="fi-page-main">
                    {subNavigation && (
                        <nav className="fi-tabs fi-page-sub-navigation-tabs">
                            {subNavigation.map((item) => (
                                <a
                                    key={item.url}
                                    href={item.url}
                                    aria-current={item.active ? 'page' : undefined}
                                    className={cn('fi-tabs-item', item.active && 'fi-active')}
                                    onClick={(event) => followLink(event, item.url)}
                                >
                                    {item.icon && <Icon name={item.icon} />}
                                    <span className="fi-tabs-item-label">{item.label}</span>
                                </a>
                            ))}
                        </nav>
                    )}
                    <div className="fi-page-content">
                        <Widgets
                            nodes={view.headerWidgets}
                            columns={view.headerWidgetsColumns}
                            className="fi-wi fi-header-widgets"
                        />
                        {view.tabs && <Tabs tabs={view.tabs} property="activeTab" label="Tabs" />}
                        {view.html ? (
                            <>
                                <Html html={view.html} />
                                {view.embedded?.map((node) => (
                                    <EmbeddedInHtml key={node.key} node={node} />
                                ))}
                            </>
                        ) : view.submit ? (
                            <form
                                className="fi-sc-form"
                                id="form"
                                noValidate={false}
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    if (!saving) void store.call(view.submit as string);
                                }}
                            >
                                {content}
                                {actions}
                                {saving && <LoadingIndicator loading />}
                            </form>
                        ) : (
                            <>
                                {content}
                                {actions}
                            </>
                        )}
                        {view.relationManagers && (
                            <div className="fi-resource-relation-managers">
                                <Tabs
                                    tabs={view.relationManagers}
                                    property="activeRelationManager"
                                    label="Relation managers"
                                />
                                <div className="fi-resource-relation-manager">
                                    <Schema nodes={view.relationManagers.content} />
                                </div>
                            </div>
                        )}
                        <Widgets
                            nodes={view.footerWidgets}
                            columns={view.footerWidgetsColumns}
                            className="fi-wi fi-footer-widgets"
                        />
                    </div>
                </div>
            </div>
            <Modals modals={view.modals} />
        </div>
    );
}
