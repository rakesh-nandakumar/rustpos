/** Action nodes: `Filament\Actions`, however they're drawn. */
import { memo, type ReactNode } from 'react';
import { useLoading, useStore } from './runtime/context';
import type { ScreenStore } from './runtime/store';
import type { Action, Mount } from './types';
import { Badge, Button, type ButtonProps, IconButton, Link } from './ui/Button';
import { cn } from './ui/cn';
import { colorClasses } from './ui/colors';
import { Dropdown } from './ui/Dropdown';
import { Icon, LoadingIndicator } from './ui/Icon';
import { followLink } from './ui/link';

export const targetOf = (mount: Mount) => `mountAction:${mount.name}:${JSON.stringify(mount.context ?? {})}`;

export function mountAction(store: ScreenStore, mount: Mount) {
    return store.call('mountAction', [mount.name, mount.arguments ?? {}, mount.context ?? {}], targetOf(mount));
}

/** What a click does: an action of the server, or a script of the browser. */
function useAction(action: Action) {
    const store = useStore();
    const loading = useLoading(action.mount ? targetOf(action.mount) : undefined);
    const click = () => {
        if (action.script) window.Alpine?.evaluate(document.body, action.script);
        else if (action.mount && !action.url) void mountAction(store, action.mount);
        else if (action.call) void store.call(action.call.method, action.call.arguments);
    };
    return { click, loading: action.mount && !action.url ? loading : undefined };
}

function buttonProps(action: Action): ButtonProps {
    return {
        label: action.label,
        color: action.color === undefined ? 'primary' : action.color,
        size: action.size,
        icon: action.icon,
        iconAfter: action.iconPosition === 'after',
        outlined: action.outlined,
        disabled: action.disabled,
        tooltip: action.tooltip,
        badge: action.badge,
        badgeColor: action.badgeColor,
        url: action.url,
        newTab: action.newTab,
        attributes: action.attributes as ButtonProps['attributes'],
    };
}

export const ActionView = memo(function ActionView({
    action,
    view,
    size,
}: {
    action: Action;
    view?: Action['view'];
    /** Where an action is, such as a table's row, may set the size it has by default. */
    size?: string;
}) {
    const { click, loading } = useAction(action);
    if (action.type !== 'action') return <ActionGroup group={action} />;

    const props = {
        ...buttonProps(action),
        size: action.size ?? size,
        loading,
        onClick: click,
        type: action.submit ? ('submit' as const) : undefined,
    };
    if (action.submit) props.attributes = { ...props.attributes, form: action.submit };
    switch (view ?? action.view ?? 'button') {
        case 'link':
            return <Link {...props} className="fi-ac-link-action" />;
        case 'iconButton':
            return (
                <IconButton
                    {...props}
                    label={action.label}
                    icon={action.icon ?? 'heroicon-m-ellipsis-vertical'}
                    className="fi-ac-icon-btn-action"
                />
            );
        case 'badge':
            return (
                <Badge {...props} size={action.size ?? ''} className="fi-ac-badge-action">
                    {action.label}
                </Badge>
            );
        case 'grouped':
            return <GroupedAction action={action} />;
        default:
            return <Button {...props} className="fi-ac-btn-action" />;
    }
});

/** One row of a dropdown's list. */
export function DropdownItem({
    label,
    icon,
    color,
    url,
    newTab,
    disabled,
    onClick,
    loading,
    type,
    badge,
    badgeColor,
    className,
}: {
    label: ReactNode;
    icon?: string | null;
    color?: string | null;
    url?: string | null;
    newTab?: boolean;
    disabled?: boolean;
    onClick?: () => void;
    loading?: boolean;
    type?: 'button' | 'submit';
    badge?: ReactNode;
    badgeColor?: string | null;
    className?: string;
}) {
    const classes = cn(
        className,
        'fi-dropdown-list-item',
        { 'fi-disabled': disabled },
        colorClasses('dropdownItem', color),
    );
    const content = (
        <>
            {icon && <Icon name={icon} />}
            {loading !== undefined && <LoadingIndicator loading={loading} />}
            <span className="fi-dropdown-list-item-label">{label}</span>
            {badge !== undefined && badge !== null && (
                <Badge color={badgeColor ?? 'primary'} size="sm">
                    {badge}
                </Badge>
            )}
        </>
    );
    if (url && !disabled) {
        return (
            <a
                className={classes}
                href={url}
                target={newTab ? '_blank' : undefined}
                onClick={(event) => followLink(event, url, newTab)}
            >
                {content}
            </a>
        );
    }
    return (
        <button type={type ?? 'button'} className={classes} disabled={disabled} onClick={onClick}>
            {content}
        </button>
    );
}

function GroupedAction({ action }: { action: Action }) {
    const { click, loading } = useAction(action);
    return (
        <DropdownItem
            className="fi-ac-grouped-action"
            label={action.label}
            icon={action.icon}
            color={action.color}
            url={action.url}
            newTab={action.newTab}
            disabled={action.disabled}
            loading={loading}
            onClick={click}
            badge={action.badge}
            badgeColor={action.badgeColor}
        />
    );
}

export function ActionGroup({ group }: { group: Action }) {
    const color = group.color === undefined ? 'primary' : group.color;
    const view = group.view ?? (group.type === 'bulkGroup' ? 'button' : 'iconButton');
    const icon = group.icon ?? 'heroicon-m-ellipsis-vertical';
    if (!group.actions?.length) return null;

    return (
        <Dropdown
            closeOnClick
            trigger={(toggle) =>
                group.type === 'bulkGroup' ? (
                    <>
                        <IconButton
                            className="fi-ac-btn-group"
                            icon={icon}
                            label={group.label}
                            color="gray"
                            onClick={toggle}
                            attributes={{ 'aria-label': undefined }}
                        />
                        <Button
                            className="fi-ac-btn-group fi-labeled-from-sm"
                            icon={icon}
                            label={group.label}
                            color={group.color ?? 'gray'}
                            onClick={toggle}
                        />
                    </>
                ) : view === 'button' ? (
                    <Button className="fi-ac-btn-group" {...buttonProps(group)} color={color} onClick={toggle} />
                ) : view === 'link' ? (
                    <Link className="fi-ac-link-group" {...buttonProps(group)} color={color} onClick={toggle} />
                ) : (
                    <IconButton
                        className="fi-ac-icon-btn-group"
                        icon={icon}
                        label={group.label || 'Actions'}
                        color={color}
                        size={group.size}
                        tooltip={group.tooltip}
                        onClick={toggle}
                    />
                )
            }
        >
            <div className="fi-dropdown-list">
                {group.actions.map((action, index) =>
                    action.type === 'action' ? (
                        <GroupedAction key={`${action.name}:${index}`} action={action} />
                    ) : (
                        <ActionGroup key={index} group={action} />
                    ),
                )}
            </div>
        </Dropdown>
    );
}

/** A row of actions: `fi-ac`. */
export function Actions({ actions, className }: { actions: Action[]; className?: string }) {
    return (
        <div className={cn('fi-ac', className)}>
            {actions.map((action, index) => (
                <ActionView key={`${action.name}:${index}`} action={action} />
            ))}
        </div>
    );
}

export const actionList = (actions: Action[] | undefined, view?: Action['view']): ReactNode[] =>
    (actions ?? []).map((action, index) => <ActionView key={`${action.name}:${index}`} action={action} view={view} />);
