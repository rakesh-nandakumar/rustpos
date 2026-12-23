/** `Filament\Livewire\Sidebar`: the brand and the navigation. */
import { memo, useSyncExternalStore } from 'react';
import { sidebar } from '../runtime/sidebar';
import type { NavigationGroup, NavigationItem, Shell } from '../types';
import { Badge, IconButton, tooltipProps } from '../ui/Button';
import { cn } from '../ui/cn';
import { Dropdown } from '../ui/Dropdown';
import { Html } from '../ui/Html';
import { Icon } from '../ui/Icon';
import { followLink } from '../ui/link';
import { Logo } from './Logo';

export const useSidebar = () => useSyncExternalStore(sidebar.subscribe, sidebar.get, sidebar.server);

/** On a small screen, following a link closes the sidebar. */
const closeOnMobile = () => {
    if (window.matchMedia('(max-width: 1024px)').matches) sidebar.setOpen(false);
};

function Item({
    item,
    open,
    grouped,
    child,
}: {
    item: NavigationItem;
    open: boolean;
    grouped: boolean;
    child?: boolean;
}) {
    const icon = item.active ? (item.activeIcon ?? item.icon) : item.icon;

    return (
        <li
            className={cn('fi-sidebar-item fi-sidebar-item-has-url', {
                'fi-active': item.active,
                'fi-sidebar-item-has-active-child-items': item.children?.some((other) => other.active),
            })}
        >
            <a
                href={item.url}
                target={item.newTab ? '_blank' : undefined}
                aria-current={item.active ? 'page' : undefined}
                aria-label={open ? undefined : item.label}
                title={open ? undefined : item.label}
                className="fi-sidebar-item-btn"
                onClick={(event) => {
                    closeOnMobile();
                    followLink(event, item.url, item.newTab);
                }}
            >
                {icon && !child && <Icon name={icon} size="lg" className="fi-sidebar-item-icon" />}
                {(child || (!icon && grouped)) && (
                    <div className="fi-sidebar-item-grouped-border">
                        <div className="fi-sidebar-item-grouped-border-part" />
                    </div>
                )}
                <span className="fi-sidebar-item-label" data-hidden={open ? undefined : ''}>
                    {item.label}
                </span>
                {item.badge !== null && item.badge !== undefined && (
                    <span className="fi-sidebar-item-badge-ctn" data-hidden={open ? undefined : ''}>
                        {item.badgeTooltip ? (
                            <span {...tooltipProps(item.badgeTooltip)}>
                                <Badge color={item.badgeColor ?? 'primary'}>{item.badge}</Badge>
                            </span>
                        ) : (
                            <Badge color={item.badgeColor ?? 'primary'}>{item.badge}</Badge>
                        )}
                    </span>
                )}
            </a>
            {item.children && item.children.length > 0 && item.active && (
                <ul className="fi-sidebar-sub-group-items">
                    {item.children.map((other) => (
                        <Item key={other.url} item={other} open={open} grouped={grouped} child />
                    ))}
                </ul>
            )}
        </li>
    );
}

function Group({ group, open, collapsed }: { group: NavigationGroup; open: boolean; collapsed: boolean }) {
    const label = group.label ?? '';
    const active = group.items.some((item) => item.active || item.children?.some((child) => child.active));
    const collapsible = group.collapsible !== false;
    const toggle = () => sidebar.toggleGroup(label);

    return (
        <li
            className={cn('fi-sidebar-group', {
                'fi-active': active,
                'fi-collapsible': collapsible,
                'fi-collapsed': collapsible && collapsed,
            })}
        >
            {group.label && (
                <div
                    className="fi-sidebar-group-btn"
                    data-hidden={open ? undefined : ''}
                    onClick={collapsible ? toggle : undefined}
                >
                    {group.icon && <Icon name={group.icon} size="lg" />}
                    <span className="fi-sidebar-group-label">{group.label}</span>
                    {collapsible && (
                        <IconButton
                            className="fi-sidebar-group-collapse-btn"
                            icon="heroicon-m-chevron-up"
                            label={label}
                            color="gray"
                            attributes={{ 'aria-expanded': !collapsed }}
                            onClick={(event) => {
                                event.stopPropagation();
                                toggle();
                            }}
                        />
                    )}
                </div>
            )}
            {group.label && group.icon && (
                // A closed sidebar shows a group as its icon, with the items in a menu.
                <span style={{ display: 'contents' }} data-hidden={open ? '' : undefined}>
                    <Dropdown
                        placement="right-start"
                        trigger={(show) => (
                            <button
                                type="button"
                                aria-label={label}
                                className="fi-sidebar-group-dropdown-trigger-btn"
                                onClick={show}
                            >
                                <Icon name={group.icon as string} size="lg" />
                            </button>
                        )}
                    >
                        <div className="fi-dropdown-header">
                            <span>{group.label}</span>
                        </div>
                        <div className="fi-dropdown-list">
                            {group.items.map((item) => (
                                <a
                                    key={item.url}
                                    href={item.url}
                                    className="fi-dropdown-list-item"
                                    onClick={(event) => followLink(event, item.url)}
                                >
                                    <span className="fi-dropdown-list-item-label">{item.label}</span>
                                </a>
                            ))}
                        </div>
                    </Dropdown>
                </span>
            )}
            <ul
                className="fi-sidebar-group-items"
                data-hidden={(open ? collapsible && collapsed : Boolean(group.label && group.icon)) ? '' : undefined}
            >
                {group.items.map((item) => (
                    <Item key={item.url} item={item} open={open} grouped={Boolean(group.icon)} />
                ))}
            </ul>
        </li>
    );
}

export const Sidebar = memo(function Sidebar({ shell }: { shell: Shell }) {
    const { open, collapsed } = useSidebar();

    return (
        <div className={cn('fi-sidebar fi-main-sidebar', open && 'fi-sidebar-open')} id="fi-main-sidebar">
            <div className="fi-sidebar-header-ctn">
                <header className="fi-sidebar-header">
                    <div className="fi-sidebar-header-logo-ctn" data-hidden={open ? undefined : ''}>
                        <Logo brand={shell.brand} url={shell.url} />
                    </div>
                </header>
            </div>
            <nav aria-label="Sidebar navigation" className="fi-sidebar-nav">
                {shell.hooks?.sidebarNavStart && <Html html={shell.hooks.sidebarNavStart} />}
                <ul className="fi-sidebar-nav-groups">
                    {shell.navigation.map((group, index) => (
                        <Group
                            key={group.label ?? index}
                            group={group}
                            open={open}
                            collapsed={collapsed.includes(group.label ?? '')}
                        />
                    ))}
                </ul>
                {shell.hooks?.sidebarNavEnd && <Html html={shell.hooks.sidebarNavEnd} />}
            </nav>
            {shell.hooks?.sidebarFooter && <Html html={shell.hooks.sidebarFooter} />}
        </div>
    );
});
